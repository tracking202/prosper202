# NOT RUN: linted with falco only. Prosper202 has not tried this on Fastly.
#
# Prosper202 under a path of a site that Fastly already serves. Add the
# Prosper202 server as a host named `prosper202` with TLS on, its certificate
# hostname and SNI set to the site's name, and no host header override. Then add
# this as a VCL snippet of type `recv`.
#
# Fastly passes /t/ on, so the server needs nginx-origin.conf or
# P202_BASE_PATH in the container. P202_TRUSTED_PROXIES: Fastly's ranges, from
# https://api.fastly.com/public-ip-list, separated by commas.

if (req.url.path == "/t" || req.url.path ~ "^/t/") {
  if (fastly.ff.visits_this_service == 0) {
    # A visitor can send this header too, so it is set here, at the edge.
    if (fastly_info.edge.is_tls) {
      set req.http.X-Forwarded-Proto = "https";
    } else {
      set req.http.X-Forwarded-Proto = "http";
    }
  }
  set req.backend = F_prosper202;
  # Every click and page is its own answer: nothing here is cached.
  return(pass);
}
