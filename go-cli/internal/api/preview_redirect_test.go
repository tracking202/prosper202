package api

import (
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
)

// A preview's capability check vouches for the server the DELETE goes to, so
// a redirect during discovery must not lend another server's feature flag.
func TestDeletePreviewRefusesRedirectedDiscoveryUnpinned(t *testing.T) {
	SetTaskTarget("", false)
	var deletes, vouches int32
	other := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		atomic.AddInt32(&vouches, 1)
		w.Header().Set("Content-Type", "application/json")
		if strings.HasSuffix(r.URL.Path, "/versions") {
			_, _ = w.Write([]byte(`{"data":{"preferred":"v3"}}`))
			return
		}
		_, _ = w.Write([]byte(`{"data":{"features":{"delete_dry_run":true}}}`))
	}))
	defer other.Close()
	old := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodDelete {
			atomic.AddInt32(&deletes, 1)
			w.WriteHeader(http.StatusNoContent)
			return
		}
		http.Redirect(w, r, other.URL+r.URL.Path, http.StatusTemporaryRedirect)
	}))
	defer old.Close()

	c := newTestClient(old.URL + "/api/v3")
	c.rootURL = old.URL
	_, err := c.DeletePreview("campaigns/7")
	if err == nil {
		t.Fatal("DeletePreview succeeded on a server whose capabilities answer was a redirect")
	}
	if n := atomic.LoadInt32(&deletes); n != 0 {
		t.Fatalf("sent %d DELETE requests after a redirected discovery, want 0", n)
	}
	if n := atomic.LoadInt32(&vouches); n != 0 {
		t.Fatalf("followed %d redirects during discovery, want 0", n)
	}
	if !strings.Contains(err.Error(), "redirect") {
		t.Fatalf("error does not name the redirect: %v", err)
	}
}

func TestDeletePreviewStillSendsOnDirectDiscovery(t *testing.T) {
	SetTaskTarget("", false)
	var deletes int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodDelete {
			if r.URL.Query().Get("dry_run") != "1" {
				t.Errorf("DELETE without dry_run=1: %s", r.URL.RawQuery)
			}
			atomic.AddInt32(&deletes, 1)
			w.Header().Set("Content-Type", "application/json")
			_, _ = w.Write([]byte(`{"data":{"would_delete":1}}`))
			return
		}
		w.Header().Set("Content-Type", "application/json")
		if strings.HasSuffix(r.URL.Path, "/versions") {
			_, _ = w.Write([]byte(`{"data":{"preferred":"v3"}}`))
			return
		}
		_, _ = w.Write([]byte(`{"data":{"features":{"delete_dry_run":true}}}`))
	}))
	defer srv.Close()
	c := newTestClient(srv.URL + "/api/v3")
	c.rootURL = srv.URL
	if _, err := c.DeletePreview("campaigns/7"); err != nil {
		t.Fatalf("DeletePreview on a direct server: %v", err)
	}
	if n := atomic.LoadInt32(&deletes); n != 1 {
		t.Fatalf("sent %d previews, want 1", n)
	}
}
