package cmd

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"
)

type customerIDVectors struct {
	LinkingKey string `json:"linking_key"`
	Cases      []struct {
		Name   string  `json:"name"`
		ID     string  `json:"id"`
		Type   *string `json:"type"`
		Expect *string `json:"expect"`
	} `json:"cases"`
	Signatures []struct {
		Canonical string `json:"canonical"`
		Signature string `json:"signature"`
		Valid     bool   `json:"valid"`
	} `json:"signatures"`
}

func loadCustomerIDVectors(t *testing.T) customerIDVectors {
	t.Helper()
	raw, err := os.ReadFile(repoPath("tests", "fixtures", "app-sdk-contract", "customer-id.json"))
	if err != nil {
		t.Fatal(err)
	}
	var v customerIDVectors
	if err := json.Unmarshal(raw, &v); err != nil {
		t.Fatal(err)
	}
	if len(v.Cases) < 10 || len(v.Signatures) < 10 {
		t.Fatalf("customer-id.json has %d cases and %d signatures", len(v.Cases), len(v.Signatures))
	}
	return v
}

func TestCustSigHelpIsTheSharedVector(t *testing.T) {
	v := loadCustomerIDVectors(t)
	if v.LinkingKey != custSigExampleKey {
		t.Errorf("the help's key is not customer-id.json's")
	}
	found := false
	for _, s := range v.Signatures {
		found = found || (s.Valid && s.Canonical == "custom:"+custSigExampleID && s.Signature == custSigExampleSig)
	}
	if !found {
		t.Errorf("the help's signature is not one customer-id.json lists as valid")
	}
	for _, cmd := range []string{userIdentityKeyCmd.Long, userIdentityKeyGetCmd.Long, userIdentityKeySignCmd.Long} {
		for _, want := range []string{custSigExampleKey, custSigExampleSig, "custom:" + custSigExampleID} {
			if !strings.Contains(cmd, want) {
				t.Errorf("a help page lacks %q", want)
			}
		}
	}

	setTestHome(t, t.TempDir())
	answerPrompts(t, custSigExampleKey+"\n")
	stdout, _, err := executeCommand("user", "identity-key", "sign", "--key-stdin", "--cust", custSigExampleID, "-q")
	if err != nil {
		t.Fatal(err)
	}
	if strings.TrimSpace(stdout) != custSigExampleSig {
		t.Errorf("sign printed %q, the help says %q", stdout, custSigExampleSig)
	}
}

func TestSignAgreesWithTheSharedCustomerIDVectors(t *testing.T) {
	v := loadCustomerIDVectors(t)
	known := map[string]bool{}
	for _, typ := range ltvAliasTypes {
		known[typ] = true
	}
	for _, c := range v.Cases {
		typ := "custom"
		if c.Type != nil {
			typ = strings.ToLower(strings.TrimSpace(*c.Type))
		}
		if !known[typ] {
			continue // --cust-type refuses it by its value list
		}
		got, err := canonicalCust(c.ID, typ)
		if c.Expect == nil {
			if err == nil {
				t.Errorf("%s: accepted as %q", c.Name, got)
			} else if exitCodeForError(err) != ExitValidation || hintFor(err) == "" {
				t.Errorf("%s: exit %d, hint %q", c.Name, exitCodeForError(err), hintFor(err))
			}
			continue
		}
		if err != nil || typ+":"+got != *c.Expect {
			t.Errorf("%s: %q (%v), want %q", c.Name, typ+":"+got, err, *c.Expect)
		}
	}
	for _, s := range v.Signatures {
		typ, id, _ := strings.Cut(s.Canonical, ":")
		got, err := signCust(v.LinkingKey, typ, id)
		if err != nil {
			t.Fatal(err)
		}
		if (got == strings.ToLower(s.Signature)) != s.Valid {
			t.Errorf("%s: signature %s, the file says %s is valid=%v", s.Canonical, got, s.Signature, s.Valid)
		}
	}
}

func TestSignReadsTheAccountsOwnKey(t *testing.T) {
	var paths []string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		paths = append(paths, r.URL.Path)
		w.Header().Set("Content-Type", "application/json")
		if strings.HasSuffix(r.URL.Path, "/capabilities") {
			_, _ = w.Write([]byte(`{"data":{"principal":{"user_id":7,"roles":["Super user"],"scopes":["*"]}}}`))
			return
		}
		_, _ = w.Write([]byte(`{"data":{"linking_key":"` + custSigExampleKey + `"}}`))
	}))
	defer srv.Close()
	tmp := t.TempDir()
	setTestHome(t, tmp)
	writeTestConfig(t, tmp, srv.URL, "test-key")

	stdout, _, err := executeCommand("user", "identity-key", "sign", "--cust", "a b&c", "--json")
	if err != nil {
		t.Fatal(err)
	}
	var answer struct {
		Data map[string]string `json:"data"`
	}
	if err := json.Unmarshal([]byte(stdout), &answer); err != nil {
		t.Fatalf("%v in %s", err, stdout)
	}
	if answer.Data["signed"] != "custom:a b&c" || !strings.HasPrefix(answer.Data["parameters"], "cust=a+b%26c&cust_type=custom&cust_sig=") {
		t.Errorf("answer = %v", answer.Data)
	}
	if strings.Contains(stdout, custSigExampleKey) {
		t.Error("the answer shows the linking key")
	}
	joined := strings.Join(paths, " ")
	if !strings.Contains(joined, "/users/7/identity-key") || strings.Contains(joined, "a b") {
		t.Errorf("requests = %v", paths)
	}
}

func TestSignRefusesWhatItCannotSign(t *testing.T) {
	setTestHome(t, t.TempDir())
	for name, tc := range map[string]struct {
		stdin string
		args  []string
		want  string
	}{
		"no id":             {"", nil, "--cust is required"},
		"an unknown type":   {"", []string{"--cust", "u", "--cust-type", "phone"}, "phone"},
		"an email address":  {"", []string{"--cust", "ada@example.com", "--cust-type", "email_md5"}, "32 hex"},
		"a malformed key":   {"abc\n", []string{"--cust", "u", "--key-stdin"}, "64 lower-case hex"},
		"a key and an id":   {custSigExampleKey + "\n", []string{"7", "--cust", "u", "--key-stdin"}, "--key-stdin"},
		"an id not a digit": {"", []string{"x", "--cust", "u"}, "numeric"},
	} {
		t.Run(name, func(t *testing.T) {
			answerPrompts(t, tc.stdin)
			stdout, _, err := executeCommand(append([]string{"user", "identity-key", "sign"}, tc.args...)...)
			if err == nil {
				t.Fatalf("accepted: %s", stdout)
			}
			if !strings.Contains(err.Error(), tc.want) || hintFor(err) == "" || stdout != "" {
				t.Errorf("err %q, hint %q, stdout %q; want %q", err, hintFor(err), stdout, tc.want)
			}
		})
	}
}

func TestAPIKeyCreateHelpSaysWhereTheKeyIs(t *testing.T) {
	help := userAPIKeyCreateCmd.Long + userAPIKeyCreateCmd.Example
	for _, want := range []string{"data.api_key", "shown once", "-q prints the user", "jq -r .data.api_key"} {
		if !strings.Contains(help, want) {
			t.Errorf("the help lacks %q", want)
		}
	}
}
