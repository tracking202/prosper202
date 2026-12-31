// Package fakeplane is a control plane for the tests: PROTOCOL.md's other
// side, in memory, as strict about an answer as the real one.
package fakeplane

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"maps"
	"net/http"
	"net/http/httptest"
	"regexp"
	"slices"
	"strings"
	"sync"
	"time"
	"unicode/utf16"

	"p202-agent/internal/protocol"
)

// Plane is the fake. Its fields are read and set under Lock.
type Plane struct {
	sync.Mutex
	Server *httptest.Server
	Key    ed25519.PrivateKey
	Kid    string

	Host       string
	HostKey    ed25519.PublicKey
	Revoked    bool
	LoseAnswer map[string]bool // a path whose next answer is lost after it was acted on
	Refuse     map[string]string
	Requests   []string
	Results    map[string]map[string]any

	Licences    map[string]string // by deployment
	Documents   map[string]any    // nil while none are published
	Panel       map[string]any    // what the pages in cPanel are told
	Asked       []map[string]any  // what they asked, each with the query under "?"
	operations  map[string]string // of each job, for what its result has to hold
	pairedWith  map[string]string // code to key, once used
	nonces      map[string]bool
	queue       []map[string]string
	openPairing string
}

// New starts one, over TLS.
func New() (*Plane, error) {
	_, key, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return nil, err
	}
	p := &Plane{
		Key: key, Kid: "fake-1", LoseAnswer: map[string]bool{}, Refuse: map[string]string{}, Results: map[string]map[string]any{},
		Licences: map[string]string{}, operations: map[string]string{}, pairedWith: map[string]string{}, nonces: map[string]bool{},
	}
	p.Server = httptest.NewTLSServer(http.HandlerFunc(p.serve))
	return p, nil
}

// ID is a random id of one kind.
func ID(kind string) string {
	raw := make([]byte, 16)
	_, _ = rand.Read(raw)
	return kind + "_" + hex.EncodeToString(raw)
}

// SigningKey is the key a host is given.
func (p *Plane) SigningKey() protocol.Key {
	return protocol.NewKey(p.Kid, p.Key.Public().(ed25519.PublicKey))
}

// PairingCode makes a code, and closes the one before.
func (p *Plane) PairingCode() string {
	raw := make([]byte, 32)
	_, _ = rand.Read(raw)
	p.Lock()
	defer p.Unlock()
	p.openPairing = "p202pair_" + protocol.B64.EncodeToString(raw)
	return p.openPairing
}

// Claims are a job's, for this host, now.
func (p *Plane) Claims(deployment, operation string, parameters map[string]any) map[string]any {
	now := time.Now().Unix()
	return map[string]any{
		"iss": p.Server.URL, "aud": p.Host, "jti": ID("job"), "lease_id": ID("lea"), "attempt": 1, "deployment_id": deployment,
		"iat": now, "exp": now + 1800, "operation": operation, "parameters": parameters,
	}
}

// Enqueue signs claims as a job and queues it.
func (p *Plane) Enqueue(claims map[string]any) (envelope string, err error) {
	envelope, err = protocol.Sign(protocol.TypeJob, p.Kid, p.Key, claims)
	if err == nil {
		p.Lock()
		p.operations[claims["jti"].(string)] = claims["operation"].(string)
		p.Unlock()
		p.EnqueueRaw(claims["jti"].(string), claims["lease_id"].(string), envelope)
	}
	return envelope, err
}

// EnqueueRaw queues an envelope as it is.
func (p *Plane) EnqueueRaw(job, lease, envelope string) {
	p.Lock()
	defer p.Unlock()
	p.queue = append(p.queue, map[string]string{"job_id": job, "lease_id": lease, "envelope": envelope})
}

func (p *Plane) serve(w http.ResponseWriter, r *http.Request) {
	p.Lock()
	defer p.Unlock()
	path := r.URL.Path
	p.Requests = append(p.Requests, r.Method+" "+path)
	body, err := io.ReadAll(io.LimitReader(r.Body, 1<<20))
	if err != nil {
		refuse(w, 400, "invalid_json")
		return
	}
	if path == "/entitlements/v1/documents" {
		if p.Documents == nil {
			refuse(w, 404, "not_found")
			return
		}
		p.answer(w, path, p.Documents)
		return
	}
	var sent map[string]any
	if len(body) > 0 && json.Unmarshal(body, &sent) != nil {
		refuse(w, 400, "invalid_json")
		return
	}
	text := func(name string) string { value, _ := sent[name].(string); return value }

	if path == "/agent/v1/enroll" {
		public, err := protocol.B64.DecodeString(text("public_key"))
		if err != nil || r.Header.Get("P202-Host-Id") != "" || !p.signed(r, body, public) {
			refuse(w, 401, "unauthorized")
			return
		}
		code := text("pairing_code")
		if p.pairedWith[code] != text("public_key") {
			if code == "" || code != p.openPairing {
				refuse(w, 410, "pairing_not_open")
				return
			}
			p.openPairing, p.pairedWith[code] = "", text("public_key")
			p.Host, p.HostKey, p.Revoked = ID("hst"), public, false
		}
		p.answer(w, path, map[string]any{"host_id": p.Host, "signing_key": p.SigningKey(), "poll_seconds": 30})
		return
	}
	if r.Header.Get("P202-Host-Id") != p.Host || !p.signed(r, body, p.HostKey) {
		refuse(w, 401, "unauthorized")
		return
	}
	if p.Revoked {
		refuse(w, 401, "host_revoked")
		return
	}
	if code := p.Refuse[path]; code != "" {
		delete(p.Refuse, path)
		refuse(w, 409, code)
		return
	}
	switch r.Method + " " + path {
	case "POST /agent/v1/jobs/lease":
		jobs := p.queue
		p.queue = nil
		if jobs == nil {
			jobs = []map[string]string{}
		}
		p.answer(w, path, map[string]any{"jobs": jobs})
	case "GET /agent/v1/entitlements":
		licences := []map[string]string{}
		for _, deployment := range slices.Sorted(maps.Keys(p.Licences)) {
			licences = append(licences, map[string]string{"deployment_id": deployment, "token": p.Licences[deployment], "expires_at": "2027-01-01T00:00:00Z"})
		}
		p.answer(w, path, map[string]any{"entitlements": licences})
	case "GET /agent/v1/panel":
		p.Asked = append(p.Asked, map[string]any{"?": r.URL.RawQuery})
		p.answer(w, path, p.Panel)
	case "POST /agent/v1/panel":
		p.Asked = append(p.Asked, sent)
		p.answer(w, path, map[string]any{"deployment_id": ID("dep"), "state": "requested"})
	case "POST /agent/v1/keys/rotate":
		next, err := protocol.B64.DecodeString(text("public_key"))
		proof, proofErr := protocol.B64.DecodeString(text("proof"))
		if err != nil || proofErr != nil || len(next) != ed25519.PublicKeySize {
			refuse(w, 422, "invalid_field")
			return
		}
		if string(next) != string(p.HostKey) { // taken already when it is
			old := protocol.B64.EncodeToString(p.HostKey)
			if !ed25519.Verify(next, protocol.RotationText(p.Host, old, text("public_key")), proof) {
				refuse(w, 422, "invalid_field")
				return
			}
			p.HostKey = next
		}
		p.answer(w, path, map[string]any{"host_id": p.Host, "rotated": true})
	case "POST /agent/v1/revoke":
		p.Revoked = true
		p.answer(w, path, map[string]any{"host_id": p.Host, "status": "revoked"})
	default:
		job, isResult := strings.CutSuffix(strings.TrimPrefix(path, "/agent/v1/jobs/"), "/result")
		if !isResult {
			refuse(w, 404, "not_found")
			return
		}
		if problem := wrong(p.operations[job], sent); problem != "" {
			p.Results[job] = map[string]any{"status": "not taken", "error": problem}
			refuse(w, 422, "invalid_field")
			return
		}
		p.Results[job] = sent
		p.answer(w, path, map[string]any{"job_id": job, "recorded": true})
	}
}

var (
	lease   = regexp.MustCompile(`\Alea_[0-9a-f]{32}\z`)
	ownLink = regexp.MustCompile(`\Ahttps://[a-z0-9./-]+/202-config/claim\.php#code=p202own_[A-Za-z0-9_-]{43}\z`)
	version = regexp.MustCompile(`\A[0-9]+\.[0-9]+\.[0-9]+\z`)
	line    = regexp.MustCompile(`\A[^\s\x00-\x1f\x7f](?:[^\x00-\x1f\x7f]*[^\s\x00-\x1f\x7f])?\z`)
)

// evidence is what a success has to show, by operation: true for a field that
// has to be there. An operation that is not here shows none.
var evidence = map[string]map[string]bool{
	"provision": {"clickserver_version": true, "url": false, "cpanel_username": false, "owned": false, "claim_url": false},
	"invite":    {"owned": true, "claim_url": false},
	"upgrade": {
		"clickserver_version": true, "core_files_changed": false, "extensions_enabled": false, "extensions_failing": false,
	},
	"verify": {
		"clickserver_version": true, "preflight": true, "synthetic_click_id": true, "synthetic_conversion_id": true,
		"conversion_persisted": true, "workers_healthy": true,
		"core_files_changed": false, "extensions_enabled": false, "extensions_failing": false,
	},
}

// wrong says why the control plane would not take a result.
func wrong(operation string, sent map[string]any) string {
	fields := map[string]bool{"lease_id": true, "status": true}
	switch sent["status"] {
	case "failed":
		fields["error"], fields["retryable"] = true, true
		text, _ := sent["error"].(string)
		if _, ok := sent["retryable"].(bool); !ok || !line.MatchString(text) || len(utf16.Encode([]rune(text))) > 500 {
			return fmt.Sprintf("a failure needs one line of error and a retryable: %q", text)
		}
	case "succeeded":
		if evidence[operation] != nil {
			fields["evidence"] = true
		}
	default:
		return "no status"
	}
	if id, _ := sent["lease_id"].(string); !lease.MatchString(id) {
		return "no lease_id"
	}
	if problem := misses(fields, sent); problem != "" || sent["status"] == "failed" || evidence[operation] == nil {
		return problem
	}
	shown, _ := sent["evidence"].(map[string]any)
	if problem := misses(evidence[operation], shown); problem != "" {
		return "evidence: " + problem
	}
	for name, value := range shown {
		if value == false && name != "owned" || value == "" {
			return "evidence: " + name + " is not so"
		}
	}
	if text, given := shown["clickserver_version"].(string); given && !version.MatchString(text) {
		return "evidence: " + text + " is not a version"
	}
	link, linked := shown["claim_url"].(string)
	if linked && (!ownLink.MatchString(link) || shown["owned"] == true) || operation == "invite" && shown["owned"] == linked {
		return "evidence: claim_url goes with an install that has no owner"
	}
	return ""
}

func misses(fields map[string]bool, given map[string]any) string {
	for name, required := range fields {
		if _, there := given[name]; required && !there {
			return name + " is missing"
		}
	}
	for name := range given {
		if _, known := fields[name]; !known {
			return name + " is not a field of it"
		}
	}
	return ""
}

func (p *Plane) signed(r *http.Request, body []byte, key ed25519.PublicKey) bool {
	nonce, ok := protocol.VerifyRequest(r, body, key, time.Now())
	if !ok || p.nonces[nonce] {
		return false
	}
	p.nonces[nonce] = true
	return true
}

func (p *Plane) answer(w http.ResponseWriter, path string, value any) {
	if p.LoseAnswer[path] {
		p.LoseAnswer[path] = false
		panic(http.ErrAbortHandler)
	}
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(value)
}

func refuse(w http.ResponseWriter, status int, code string) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]any{"error": map[string]string{"code": code, "message": code}})
}
