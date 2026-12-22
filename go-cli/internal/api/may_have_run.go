package api

import (
	"crypto/tls"
	"errors"
	"net"
	"net/http"
	"strings"
)

// MayHaveRun reports whether the server may have carried out the request err
// is about: no whole answer came back, or a failure stands in for one. False
// when nothing was connected to, TLS was not agreed on (no request goes out
// before it is), the server refused the request, or it said what stopped it
// (an upgrade to run, an outside service not reached).
func MayHaveRun(err error) bool {
	var apiErr *APIError
	if errors.As(err, &apiErr) {
		upgrade := apiErr.Code == "upgrade_pending" || strings.Contains(apiErr.Message, "the database needs an upgrade")
		return apiErr.Status >= http.StatusInternalServerError && !upgrade && upstreamOf(apiErr) == ""
	}
	var reqErr *RequestError
	if !errors.As(err, &reqErr) || reqErr.Kind != "network" {
		return false
	}
	var certErr *tls.CertificateVerificationError
	if errors.As(err, &certErr) || errors.Is(err, http.ErrSchemeMismatch) {
		return false
	}
	var opErr *net.OpError
	return !errors.As(err, &opErr) || (opErr.Op != "dial" && opErr.Op != "proxyconnect")
}
