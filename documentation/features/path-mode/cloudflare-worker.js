// NOT RUN: syntax-checked only. Prosper202 has not tried this on Cloudflare.
//
// Prosper202 under a path of a site that Cloudflare already serves. Give the
// Worker two routes in the site's zone: www.example.com/t and
// www.example.com/t/*. ORIGIN is a DNS name in the SAME zone pointing at the
// Prosper202 server; Cloudflare ignores resolveOverride for any other name.
//
// The address, the Host header, cookies and redirects go through as they are,
// so the Prosper202 server sees /t/ and needs nginx-origin.conf or
// P202_BASE_PATH in the container. P202_TRUSTED_PROXIES: `cloudflare`, which
// is what it is when unset.

const ORIGIN = 'prosper202-origin.example.com';

export default {
  fetch(request) {
    return fetch(request, { cf: { resolveOverride: ORIGIN } });
  },
};
