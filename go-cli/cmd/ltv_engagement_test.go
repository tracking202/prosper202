package cmd

import (
	"encoding/json"
	"io"
	"strings"
	"testing"
)

// oneJSONDocument decodes stdout the way a standard parser does: one value,
// then end of input. Two concatenated objects fail the second read.
func oneJSONDocument(t *testing.T, stdout string) map[string]json.RawMessage {
	t.Helper()
	dec := json.NewDecoder(strings.NewReader(stdout))
	var doc map[string]json.RawMessage
	if err := dec.Decode(&doc); err != nil {
		t.Fatalf("stdout is not a JSON object: %v\n%s", err, stdout)
	}
	var extra json.RawMessage
	if err := dec.Decode(&extra); err != io.EOF {
		t.Fatalf("stdout holds more than one JSON document (second read: %v)\n%s", err, stdout)
	}
	return doc
}

func engagementResponder(nextOfferStatus int, nextOfferBody string) func(ltvRequest) (int, string) {
	return func(r ltvRequest) (int, string) {
		if strings.HasSuffix(r.Path, "/next-offer") {
			return nextOfferStatus, nextOfferBody
		}
		return 200, `{"data":{"customer_id":42,"events":[{"event":"demo_requested"}]}}`
	}
}

func TestLtvEngagementJSONIsOneDocument(t *testing.T) {
	for _, flag := range []string{"--json", "--ndjson"} {
		t.Run(flag, func(t *testing.T) {
			srv := newLtvServer(t, engagementResponder(200, `{"data":{"product":{"product_id":7}}}`))
			stdout, _, err := executeCommand("ltv", "engagement", "42", "--days", "30", flag)
			if err != nil {
				t.Fatalf("ltv engagement: %v", err)
			}
			doc := oneJSONDocument(t, stdout)
			if len(doc) != 2 {
				t.Fatalf("want exactly engagement and next_offer, got %v", doc)
			}
			var engagement struct {
				Data struct {
					CustomerID int `json:"customer_id"`
				} `json:"data"`
			}
			if err := json.Unmarshal(doc["engagement"], &engagement); err != nil || engagement.Data.CustomerID != 42 {
				t.Fatalf("engagement is not the engagement answer whole: %s (%v)", doc["engagement"], err)
			}
			var nextOffer struct {
				Data struct {
					Product struct {
						ProductID int `json:"product_id"`
					} `json:"product"`
				} `json:"data"`
			}
			if err := json.Unmarshal(doc["next_offer"], &nextOffer); err != nil || nextOffer.Data.Product.ProductID != 7 {
				t.Fatalf("next_offer is not the next-offer answer whole: %s (%v)", doc["next_offer"], err)
			}
			seen := srv.seen()
			if len(seen) != 2 || seen[0].Path != "/ltv/customers/42/engagement" || seen[0].RawQuery != "days=30" || seen[1].Path != "/ltv/customers/42/next-offer" {
				t.Fatalf("requests: %+v", seen)
			}
		})
	}
}

// A next-offer failure is the command's failure: nothing on stdout, the
// server's exit code, even though the engagement answer was already in hand.
func TestLtvEngagementPrintsNothingWhenNextOfferFails(t *testing.T) {
	for _, flags := range [][]string{{"--json"}, {}} {
		newLtvServer(t, engagementResponder(500, `{"error":{"message":"boom"}}`))
		stdout, _, err := executeCommand(append([]string{"ltv", "engagement", "42"}, flags...)...)
		if err == nil {
			t.Fatalf("%v: want the next-offer failure", flags)
		}
		if got := exitCodeForError(err); got != ExitServer {
			t.Errorf("%v: exit code %d, want %d (%v)", flags, got, ExitServer, err)
		}
		if strings.TrimSpace(stdout) != "" {
			t.Errorf("%v: stdout is not empty on failure:\n%s", flags, stdout)
		}
	}
}

func TestLtvEngagementTablePrintsBothAnswers(t *testing.T) {
	newLtvServer(t, engagementResponder(200, `{"data":{"product":{"product_id":7}}}`))
	stdout, _, err := executeCommand("ltv", "engagement", "42")
	if err != nil {
		t.Fatalf("ltv engagement: %v", err)
	}
	for _, want := range []string{"customer_id", "product"} {
		if !strings.Contains(stdout, want) {
			t.Errorf("table output lacks %q:\n%s", want, stdout)
		}
	}
}
