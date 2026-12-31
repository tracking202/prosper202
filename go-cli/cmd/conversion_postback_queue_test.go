package cmd

import (
	"io"
	"net/http"
	"net/http/httptest"
	"reflect"
	"strings"
	"testing"
)

const postbackQueueAnswer = `{"data":{"enabled":true,"waiting":2,"oldest_waiting_at":1790000000,"failed":1,` +
	`"failed_receipts":[{"receipt_id":512,"endpoint":"gpb","click_id":77,"transaction_id":"S1","attempts":8,"received_at":1790000001,"error":"the click is gone"}]}}`

func postbackQueueFake(t *testing.T, status int, answer string) *[]string {
	t.Helper()
	hits := &[]string{}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)
		switch r.URL.Path {
		case "/api/versions":
			_, _ = w.Write([]byte(`{"data":{"preferred":"v3","supported":["v3"]}}`))
			return
		case "/api/v3/capabilities":
			_, _ = w.Write([]byte(`{"data":{"principal":{"user_id":4,"roles":["Admin"],"scopes":["*"]}}}`))
			return
		}
		*hits = append(*hits, strings.TrimSpace(r.Method+" "+strings.TrimPrefix(r.URL.RequestURI(), "/api/v3/")+" "+string(body)))
		w.WriteHeader(status)
		_, _ = w.Write([]byte(answer))
	}))
	t.Cleanup(srv.Close)
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key-123456")
	return hits
}

func TestPostbackQueueShowsWhatWaitsAndWhyOthersFailed(t *testing.T) {
	hits := postbackQueueFake(t, 200, postbackQueueAnswer)
	out, _, err := executeCommand("conversion", "postback-queue")
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"waiting", "2", "512", "the click is gone"} {
		if !strings.Contains(out, want) {
			t.Errorf("no %q in\n%s", want, out)
		}
	}
	out, _, err = executeCommand("conversion", "postback-queue", "--json")
	if err != nil || !strings.Contains(out, `"error": "the click is gone"`) || !strings.Contains(out, `"oldest_waiting_at": 1790000000`) {
		t.Errorf("--json gives the answer whole: %v\n%s", err, out)
	}
	if want := []string{"GET conversions/postback-queue", "GET conversions/postback-queue"}; !reflect.DeepEqual(*hits, want) {
		t.Errorf("requests %v", *hits)
	}
}

func TestPostbackQueueRetryNamesOneOrAll(t *testing.T) {
	hits := postbackQueueFake(t, 200, `{"data":{"queued":1,"message":"1 postback is waiting again."}}`)
	for _, args := range [][]string{{}, {"--receipt-id", "512"}} {
		if _, _, err := executeCommand(append([]string{"conversion", "postback-queue", "retry"}, args...)...); err != nil {
			t.Fatal(err)
		}
	}
	if want := []string{"POST conversions/postback-queue/retry {}", `POST conversions/postback-queue/retry {"receipt_id":512}`}; !reflect.DeepEqual(*hits, want) {
		t.Errorf("requests %v", *hits)
	}
	*hits = nil
	for _, id := range []string{"0", "-3", "12x", ""} {
		_, _, err := executeCommand("conversion", "postback-queue", "retry", "--receipt-id="+id)
		if exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
			t.Errorf("--receipt-id %q: %v", id, err)
		}
	}
	if len(*hits) != 0 {
		t.Errorf("a refused id was sent: %v", *hits)
	}
}

func TestPostbackQueueRefusalsSayWhatToDo(t *testing.T) {
	for status, want := range map[int]string{403: "role with both", 404: "lists the receipt_id"} {
		postbackQueueFake(t, status, `{"error":true,"message":"no","status":400}`)
		_, _, err := executeCommand("conversion", "postback-queue", "retry", "--receipt-id", "9")
		if err == nil || !strings.Contains(hintFor(err), want) {
			t.Errorf("%d: %v, hint %q", status, err, hintFor(err))
		}
	}
}
