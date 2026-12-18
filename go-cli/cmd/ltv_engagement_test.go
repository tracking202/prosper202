package cmd

import (
	"encoding/json"
	"io"
	"strings"
	"testing"
)

const (
	ltvEngagementAnswer = `{"data":{"browsing":[{"aff_campaign_id":7,"aff_campaign_name":"Spring catalog","clicks":3}],"events":[{"event":"demo_requested","value":12.5}]},"window_days":30}`
	ltvNextOfferAnswer  = `{"data":{"campaign_id":8,"name":"Annual plan","url":"https://shop.example.com/annual","why":{"reason":"bought_together"}}}`
)

// oneJSONDocument decodes text as a strict parser does: one JSON value and
// nothing after it but whitespace.
func oneJSONDocument(t *testing.T, text string) map[string]interface{} {
	t.Helper()
	dec := json.NewDecoder(strings.NewReader(text))
	var doc map[string]interface{}
	if err := dec.Decode(&doc); err != nil {
		t.Fatalf("not a JSON object: %v\n%s", err, text)
	}
	if tok, err := dec.Token(); err != io.EOF {
		t.Fatalf("more after the first JSON document (next token %v, err %v):\n%s", tok, err, text)
	}
	return doc
}

// ltvEngagementServer answers the two reads `ltv engagement` sends; offer is
// the next-offer answer.
func ltvEngagementServer(t *testing.T, offerStatus int, offerBody string) *ltvServer {
	t.Helper()
	return newLtvServer(t, func(r ltvRequest) (int, string) {
		if strings.HasSuffix(r.Path, "/next-offer") {
			return offerStatus, offerBody
		}
		return 200, ltvEngagementAnswer
	})
}

func TestLtvEngagementJSONIsOneDocument(t *testing.T) {
	for _, mode := range []string{"--json", "--ndjson"} {
		srv := ltvEngagementServer(t, 200, ltvNextOfferAnswer)
		stdout, stderr, code := runAsMain("ltv", "engagement", "42", "--days", "30", "--pool", "shop", mode)
		if code != ExitOK || stderr != "" {
			t.Fatalf("%s: exit %d, stderr %q", mode, code, stderr)
		}
		doc := oneJSONDocument(t, stdout)
		data := doc
		if mode == "--json" {
			if doc["window_days"] != float64(30) {
				t.Fatalf("window_days = %v, want 30:\n%s", doc["window_days"], stdout)
			}
			data, _ = doc["data"].(map[string]interface{})
		}
		engagement, _ := data["engagement"].(map[string]interface{})
		offer, _ := data["next_offer"].(map[string]interface{})
		if len(engagement["browsing"].([]interface{})) != 1 || len(engagement["events"].([]interface{})) != 1 {
			t.Fatalf("%s: engagement = %v", mode, engagement)
		}
		if offer["campaign_id"] != float64(8) {
			t.Fatalf("%s: next_offer = %v", mode, data["next_offer"])
		}
		if v, present := data["next_offer_error"]; !present || v != nil {
			t.Fatalf("%s: next_offer_error = %v (present %v), want null", mode, v, present)
		}
		reqs := srv.seen()
		if len(reqs) != 2 || reqs[0].Path != "/ltv/customers/42/engagement" || reqs[0].RawQuery != "days=30" ||
			reqs[1].Path != "/ltv/customers/42/next-offer" || reqs[1].RawQuery != "pool=shop" {
			t.Fatalf("%s: requests %+v", mode, reqs)
		}
	}
}

// No eligible offer is an answer, not a failure: null with no error.
func TestLtvEngagementJSONWithNoOffer(t *testing.T) {
	ltvEngagementServer(t, 200, `{"data":null}`)
	stdout, stderr, code := runAsMain("ltv", "engagement", "42", "--json")
	if code != ExitOK || stderr != "" {
		t.Fatalf("exit %d, stderr %q", code, stderr)
	}
	data, _ := oneJSONDocument(t, stdout)["data"].(map[string]interface{})
	offer, hasOffer := data["next_offer"]
	offerErr, hasErr := data["next_offer_error"]
	if !hasOffer || offer != nil || !hasErr || offerErr != nil {
		t.Fatalf("want next_offer and next_offer_error both null:\n%s", stdout)
	}
}

// A next-offer answer without the data key is not "no offer": it was not read.
func TestLtvEngagementNextOfferWithoutDataIsPartial(t *testing.T) {
	for _, body := range []string{`{"rows":[]}`, `{}`, `null`} {
		for _, mode := range []string{"--json", "--ndjson"} {
			srv := ltvEngagementServer(t, 200, body)
			stdout, stderr, code := runAsMain("ltv", "engagement", "42", mode)
			if code != ExitPartialFailure {
				t.Fatalf("%s %s: exit %d, want %d\nstdout: %s\nstderr: %s", body, mode, code, ExitPartialFailure, stdout, stderr)
			}
			data := oneJSONDocument(t, stdout)
			if mode == "--json" {
				data, _ = data["data"].(map[string]interface{})
			}
			engagement, _ := data["engagement"].(map[string]interface{})
			if _, ok := engagement["browsing"].([]interface{}); !ok {
				t.Fatalf("%s %s: the engagement that was read is not printed:\n%s", body, mode, stdout)
			}
			if offer, present := data["next_offer"]; !present || offer != nil {
				t.Fatalf("%s %s: next_offer = %v (present %v), want null", body, mode, offer, present)
			}
			offerErr, _ := data["next_offer_error"].(map[string]interface{})
			message, _ := offerErr["message"].(string)
			if !strings.Contains(message, "GET /ltv/customers/42/next-offer") {
				t.Fatalf("%s %s: next_offer_error = %v, want it to name the next-offer request", body, mode, data["next_offer_error"])
			}
			envelope, _ := oneJSONDocument(t, stderr)["error"].(map[string]interface{})
			if envelope["category"] != "partial_failure" {
				t.Fatalf("%s %s: stderr envelope = %v", body, mode, envelope)
			}
			if len(srv.seen()) != 2 {
				t.Fatalf("%s %s: requests %+v", body, mode, srv.seen())
			}
		}
	}
}

func TestLtvEngagementNextOfferFailureIsPartial(t *testing.T) {
	cases := []struct {
		status   int
		body     string
		category string
	}{
		{422, `{"error":true,"message":"Invalid offer pool","status":422,"field_errors":{"pool":"Use the pool key from Setup"}}`, "validation"},
		{500, `{"error":true,"message":"Internal server error","status":500}`, "server"},
		{429, `{"error":true,"message":"Too many requests","status":429,"retry_after_seconds":17}`, "rate_limited"},
	}
	for _, tt := range cases {
		srv := ltvEngagementServer(t, tt.status, tt.body)
		stdout, stderr, code := runAsMain("ltv", "engagement", "42", "--pool", "Shop!", "--json")
		if code != ExitPartialFailure {
			t.Fatalf("%d: exit %d, want %d\nstderr: %s", tt.status, code, ExitPartialFailure, stderr)
		}
		doc := oneJSONDocument(t, stdout)
		data, _ := doc["data"].(map[string]interface{})
		engagement, _ := data["engagement"].(map[string]interface{})
		if _, ok := engagement["browsing"].([]interface{}); !ok || doc["window_days"] != float64(30) {
			t.Fatalf("%d: the engagement that was read is not in the document:\n%s", tt.status, stdout)
		}
		if offer, present := data["next_offer"]; !present || offer != nil {
			t.Fatalf("%d: next_offer = %v (present %v), want null", tt.status, offer, present)
		}
		offerErr, _ := data["next_offer_error"].(map[string]interface{})
		if offerErr["category"] != tt.category || offerErr["http_status"] != float64(tt.status) || offerErr["message"] == "" {
			t.Fatalf("%d: next_offer_error = %v", tt.status, data["next_offer_error"])
		}
		for _, key := range []string{"exit_code", "command"} {
			if _, present := offerErr[key]; present {
				t.Fatalf("%d: next_offer_error carries %s, which is the process's, not this read's: %v", tt.status, key, offerErr)
			}
		}
		if fields, _ := offerErr["field_errors"].(map[string]interface{}); tt.status == 422 && fields["pool"] == nil {
			t.Fatalf("422: next_offer_error = %v, want the field the server named", offerErr)
		}
		if tt.status == 429 && offerErr["retry_after_seconds"] != float64(17) {
			t.Fatalf("429: next_offer_error = %v, want retry_after_seconds 17", offerErr)
		}

		envelope, _ := oneJSONDocument(t, stderr)["error"].(map[string]interface{})
		if envelope["category"] != "partial_failure" || envelope["exit_code"] != float64(ExitPartialFailure) ||
			envelope["http_status"] != float64(tt.status) || envelope["command"] != "p202 ltv engagement" {
			t.Fatalf("%d: stderr envelope = %v", tt.status, envelope)
		}
		hint, _ := envelope["hint"].(string)
		if !strings.Contains(hint, "p202 ltv next-offer get 42") {
			t.Fatalf("%d: hint %q does not name the command that reads the offer alone", tt.status, hint)
		}
		if len(srv.seen()) != 2 {
			t.Fatalf("%d: requests %+v", tt.status, srv.seen())
		}
	}
}

// The exit code does not depend on the output format.
func TestLtvEngagementNextOfferFailureInATable(t *testing.T) {
	ltvEngagementServer(t, 500, `{"error":true,"message":"Internal server error","status":500}`)
	stdout, stderr, code := runAsMain("ltv", "engagement", "42", "--table")
	if code != ExitPartialFailure {
		t.Fatalf("exit %d, want %d\nstderr: %s", code, ExitPartialFailure, stderr)
	}
	if !strings.Contains(stdout, "demo_requested") {
		t.Fatalf("the engagement that was read is not on stdout:\n%s", stdout)
	}
	if !strings.Contains(stderr, "Error [partial_failure]: ") || !strings.Contains(stderr, "Hint: ") {
		t.Fatalf("stderr = %q", stderr)
	}
}

func TestLtvEngagementFailureAsksForNoOffer(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) {
		return 404, `{"error":true,"message":"Customer not found","status":404}`
	})
	stdout, stderr, code := runAsMain("ltv", "engagement", "42", "--json")
	if code != ExitValidation || stdout != "" {
		t.Fatalf("exit %d, stdout %q", code, stdout)
	}
	envelope, _ := oneJSONDocument(t, stderr)["error"].(map[string]interface{})
	if envelope["http_status"] != float64(404) || envelope["category"] != "validation" {
		t.Fatalf("stderr envelope = %v", envelope)
	}
	if r := srv.only(t); r.Path != "/ltv/customers/42/engagement" {
		t.Fatalf("sent %+v", r)
	}
}

// An answer this command cannot read is refused naming the engagement request,
// before anything else is asked.
func TestLtvEngagementAnswerOfAnotherShapeIsRefused(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 200, `{"rows":[]}` })
	stdout, stderr, code := runAsMain("ltv", "engagement", "42", "--json")
	if code != ExitServer || stdout != "" {
		t.Fatalf("exit %d, stdout %q", code, stdout)
	}
	envelope, _ := oneJSONDocument(t, stderr)["error"].(map[string]interface{})
	message, _ := envelope["message"].(string)
	if !strings.Contains(message, "GET /ltv/customers/42/engagement") {
		t.Fatalf("message %q does not name the request", message)
	}
	srv.only(t)
}

func TestLtvEngagementTableShowsBothAnswers(t *testing.T) {
	ltvEngagementServer(t, 200, ltvNextOfferAnswer)
	stdout, stderr, code := runAsMain("ltv", "engagement", "42", "--table")
	if code != ExitOK || stderr != "" {
		t.Fatalf("exit %d, stderr %q", code, stderr)
	}
	for _, want := range []string{"demo_requested", "Annual plan"} {
		if !strings.Contains(stdout, want) {
			t.Fatalf("table lacks %q:\n%s", want, stdout)
		}
	}
}
