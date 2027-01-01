package cmd

import (
	"strings"
	"testing"
)

func TestConversionCreateSendsTheCurrencyAndTheHashedContacts(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 201, `{"data":{"conv_id":1}}` })
	a, b := strings.Repeat("a", 64), strings.Repeat("B", 64)
	if _, _, err := executeCommand("conversion", "create", "--click-id", "7", "--payout", "40", "--currency", "EUR",
		"--hashed-email", a, "--hashed-email", b, "--hashed-phone", a); err != nil {
		t.Fatal(err)
	}
	assertJSON(t, srv.only(t).Body, `{"click_id":7,"payout":"40","currency":"EUR","hashed_email":["`+a+`","`+b+`"],"hashed_phone":["`+a+`"]}`)
}

func TestConversionCreateRefusesWhatTheServerWouldBeforeAskingIt(t *testing.T) {
	srv := newLtvServer(t, func(ltvRequest) (int, string) { return 500, `{}` })
	hash := strings.Repeat("a", 64)
	for name, args := range map[string][]string{
		"--payout":       {"--currency", "EUR"},
		"--hashed-email": {"--hashed-email", "jane@example.com"},
		"not a reversal": {"--status", "reversed", "--transaction-id", "T", "--hashed-phone", hash},
	} {
		_, _, err := executeCommand(append([]string{"conversion", "create", "--click-id", "7"}, args...)...)
		if err == nil || exitCodeForError(err) != ExitValidation || !strings.Contains(err.Error(), name) || hintFor(err) == "" {
			t.Errorf("%v: %v (hint %q)", args, err, hintFor(err))
		}
		if err != nil && strings.Contains(err.Error(), "jane@example.com") {
			t.Errorf("the address is repeated: %v", err)
		}
	}
	if n := len(srv.seen()); n != 0 {
		t.Errorf("%d requests were sent", n)
	}
}
