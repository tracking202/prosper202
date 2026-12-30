package protocol

import (
	"crypto/ed25519"
	"crypto/x509"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"os"
	"reflect"
	"strconv"
	"strings"
	"testing"
	"time"
)

type vectors struct {
	SigningKey     Key    `json:"signing_key"`
	SigningPrivate string `json:"signing_key_pkcs8"`
	HostPrivate    string `json:"host_key_pkcs8"`
	NextPrivate    string `json:"next_host_key_pkcs8"`
	Request        struct {
		Host      string `json:"host_id"`
		Timestamp string `json:"timestamp"`
		Nonce     string `json:"nonce"`
		Method    string `json:"method"`
		Target    string `json:"target"`
		Body      string `json:"body"`
		Signature string `json:"signature"`
	} `json:"request"`
	Rotate struct {
		Host  string `json:"host_id"`
		From  string `json:"from"`
		To    string `json:"to"`
		Proof string `json:"proof"`
	} `json:"rotate"`
	Tokens []struct {
		Type   string         `json:"typ"`
		Claims map[string]any `json:"claims"`
		Token  string         `json:"token"`
	} `json:"tokens"`
}

func readVectors(t *testing.T) vectors {
	t.Helper()
	data, err := os.ReadFile("testdata/agent-vectors.json")
	if err != nil {
		t.Fatal(err)
	}
	var v vectors
	if err := json.Unmarshal(data, &v); err != nil {
		t.Fatal(err)
	}
	return v
}

func private(t *testing.T, text string) ed25519.PrivateKey {
	t.Helper()
	der, err := base64.StdEncoding.DecodeString(text)
	if err != nil {
		t.Fatal(err)
	}
	key, err := x509.ParsePKCS8PrivateKey(der)
	if err != nil {
		t.Fatal(err)
	}
	return key.(ed25519.PrivateKey)
}

func public(key ed25519.PrivateKey) string {
	return B64.EncodeToString(key.Public().(ed25519.PublicKey))
}

// The same file is in the control plane's repository, whose own tests make
// and read the same bytes.
func TestWhatTheControlPlaneSignsIsReadHere(t *testing.T) {
	v := readVectors(t)
	server, now := "https://partners.p202.test", time.Unix(1798113700, 0)
	want := map[Operation]Job{
		Provision: {Tenant: "ten_" + strings.Repeat("b", 32), Domain: "track.customer.com", Folder: "p202", Email: "ana@customer.com", Version: "1.9.83", SHA256: strings.Repeat("a", 64)},
		Verify:    {Domain: "track.customer.com"},
		Suspend:   {KeepRedirects: true},
		Resume:    {},
		Invite:    {},
		Terminate: {Reason: "partner_terminated", RetainDays: 30},
		Upgrade:   {Version: "1.9.84", SHA256: strings.Repeat("b", 64)},
	}
	jobs := 0
	for _, token := range v.Tokens {
		if token.Type == TypeLicence {
			got, err := OpenLicence(token.Token, server, v.SigningKey, now)
			if want := (Licence{"ten_" + strings.Repeat("b", 32), "dep_" + strings.Repeat("c", 32), "track.customer.com"}); err != nil || got != want {
				t.Errorf("the licence: %+v %v", got, err)
			}
			if _, err := OpenJob(token.Token, server, "hst_"+strings.Repeat("a", 32), v.SigningKey, now); err == nil {
				t.Error("a licence was taken as a job")
			}
			continue
		}
		jobs++
		got, err := OpenJob(token.Token, server, "hst_"+strings.Repeat("a", 32), v.SigningKey, now)
		if err != nil {
			t.Errorf("%v: %v", token.Claims["operation"], err)
			continue
		}
		wanted := want[got.Operation]
		wanted.Operation, wanted.Attempt, wanted.Expires = got.Operation, 1, time.Unix(1798115400, 0)
		wanted.ID, wanted.LeaseID, wanted.Deployment = token.Claims["jti"].(string), token.Claims["lease_id"].(string), "dep_"+strings.Repeat("c", 32)
		if !reflect.DeepEqual(got, wanted) {
			t.Errorf("%s:\n%+v\n%+v", got.Operation, got, wanted)
		}
		if _, err := OpenLicence(token.Token, server, v.SigningKey, now); err == nil {
			t.Error("a job was taken as a licence")
		}
	}
	if jobs != len(Operations) {
		t.Errorf("%d jobs for %d operations", jobs, len(Operations))
	}
	if public(private(t, v.SigningPrivate)) != v.SigningKey.X {
		t.Error("the signing key is not its private key's")
	}
}

func TestWhatThisHostSignsIsTheControlPlanes(t *testing.T) {
	v := readVectors(t)
	host, next := private(t, v.HostPrivate), private(t, v.NextPrivate)
	stamp := v.Request.Timestamp
	text := signedText(v.Request.Host, stamp, v.Request.Nonce, v.Request.Method, v.Request.Target, []byte(v.Request.Body))
	if got := B64.EncodeToString(ed25519.Sign(host, text)); got != v.Request.Signature {
		t.Errorf("the request's signature is %s", got)
	}
	if public(host) != v.Rotate.From || public(next) != v.Rotate.To {
		t.Error("the keys of the rotation are not these")
	}
	if got := B64.EncodeToString(ed25519.Sign(next, RotationText(v.Rotate.Host, v.Rotate.From, v.Rotate.To))); got != v.Rotate.Proof {
		t.Errorf("the rotation's proof is %s", got)
	}

	// The same through the function that signs a real request.
	seconds, err := strconv.ParseInt(stamp, 10, 64)
	if err != nil {
		t.Fatal(err)
	}
	request, err := http.NewRequest(v.Request.Method, "https://partners.p202.test"+v.Request.Target, strings.NewReader(v.Request.Body))
	if err != nil {
		t.Fatal(err)
	}
	if err := SignRequest(request, []byte(v.Request.Body), v.Request.Host, host, time.Unix(seconds, 0)); err != nil {
		t.Fatal(err)
	}
	if _, ok := VerifyRequest(request, []byte(v.Request.Body), host.Public().(ed25519.PublicKey), time.Unix(seconds, 0)); !ok {
		t.Error("a request signed here is not read here")
	}
	if request.URL.RequestURI() != v.Request.Target {
		t.Errorf("the target is sent as %s", request.URL.RequestURI())
	}
}
