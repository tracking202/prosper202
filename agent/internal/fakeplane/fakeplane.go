// Package fakeplane is a control plane for the tests: PROTOCOL.md's other
// side, in memory. Nothing hosted speaks this protocol yet.
package fakeplane

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync"
	"time"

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
	Requests   []string
	Results    map[string]map[string]any

	codes  map[string]bool
	nonces map[string]bool
	queue  []map[string]string
}

// New starts one, over TLS.
func New() (*Plane, error) {
	_, key, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		return nil, err
	}
	p := &Plane{
		Key: key, Kid: "fake-1", LoseAnswer: map[string]bool{}, Results: map[string]map[string]any{},
		codes: map[string]bool{}, nonces: map[string]bool{},
	}
	p.Server = httptest.NewTLSServer(http.HandlerFunc(p.serve))
	return p, nil
}

// ID is a random id.
func ID() string { return rand.Text() }

// PairingCode makes a code, changed by edit before it is signed.
func (p *Plane) PairingCode(edit func(claims map[string]any)) (string, error) {
	now := time.Now().Unix()
	claims := map[string]any{"iss": p.Server.URL, "aud": "p202-agent", "jti": ID(), "iat": now, "exp": now + 600}
	if edit != nil {
		edit(claims)
	}
	token, err := protocol.Sign(protocol.TypePairing, p.Kid, p.Key, claims)
	return protocol.PairingPrefix + token, err
}

// Claims are a job's, for this host, now.
func (p *Plane) Claims(operation string, parameters map[string]any) map[string]any {
	now := time.Now().Unix()
	return map[string]any{
		"iss": p.Server.URL, "aud": p.Host, "jti": ID(), "lease_id": ID(), "iat": now, "exp": now + 600,
		"operation": operation, "parameters": parameters,
	}
}

// Enqueue signs claims as a job and queues it.
func (p *Plane) Enqueue(claims map[string]any) (envelope string, err error) {
	envelope, err = protocol.Sign(protocol.TypeJob, p.Kid, p.Key, claims)
	if err == nil {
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
		refuse(w, 400, "bad_body")
		return
	}
	if path == "/.well-known/p202-agent-keys.json" {
		p.answer(w, path, map[string]any{"keys": []protocol.Key{protocol.NewKey(p.Kid, p.Key.Public().(ed25519.PublicKey))}})
		return
	}
	var sent map[string]any
	if len(body) > 0 && json.Unmarshal(body, &sent) != nil {
		refuse(w, 400, "bad_body")
		return
	}
	text := func(name string) string { value, _ := sent[name].(string); return value }

	if path == "/agent/v1/enroll" {
		public, err := protocol.B64.DecodeString(text("public_key"))
		if err != nil || !p.signed(r, body, public) {
			refuse(w, 401, "bad_signature")
			return
		}
		code := text("pairing_code")
		keys := []protocol.Key{protocol.NewKey(p.Kid, p.Key.Public().(ed25519.PublicKey))}
		if protocol.CheckPairing(code, p.Server.URL, keys, time.Now()) != nil || p.codes[code] {
			refuse(w, 410, "pairing_not_open")
			return
		}
		p.codes[code] = true
		p.Host, p.HostKey, p.Revoked = "host_"+ID(), public, false
		p.answer(w, path, map[string]any{"host_id": p.Host, "poll_seconds": 30})
		return
	}
	if p.Revoked && r.Header.Get("P202-Host-Id") == p.Host {
		refuse(w, 401, "host_revoked")
		return
	}
	if r.Header.Get("P202-Host-Id") != p.Host || !p.signed(r, body, p.HostKey) {
		refuse(w, 401, "bad_signature")
		return
	}
	switch {
	case path == "/agent/v1/jobs/lease":
		jobs := p.queue
		p.queue = nil
		if jobs == nil {
			jobs = []map[string]string{}
		}
		p.answer(w, path, map[string]any{"jobs": jobs})
	case strings.HasPrefix(path, "/agent/v1/jobs/") && strings.HasSuffix(path, "/result"):
		p.Results[strings.TrimSuffix(strings.TrimPrefix(path, "/agent/v1/jobs/"), "/result")] = sent
		p.answer(w, path, map[string]any{"recorded": true})
	case path == "/agent/v1/keys/rotate":
		next, err := protocol.B64.DecodeString(text("public_key"))
		proof, proofErr := protocol.B64.DecodeString(text("proof"))
		if err != nil || proofErr != nil || len(next) != ed25519.PublicKeySize {
			refuse(w, 422, "bad_key")
			return
		}
		if string(next) != string(p.HostKey) { // taken already when it is
			old := protocol.B64.EncodeToString(p.HostKey)
			if !ed25519.Verify(next, protocol.RotationText(p.Host, old, text("public_key")), proof) {
				refuse(w, 422, "bad_proof")
				return
			}
			p.HostKey = next
		}
		p.answer(w, path, map[string]any{"rotated": true})
	case path == "/agent/v1/revoke":
		p.Revoked = true
		p.answer(w, path, map[string]any{"revoked": true})
	default:
		refuse(w, 404, "not_found")
	}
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
