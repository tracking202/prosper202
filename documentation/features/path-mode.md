# Serving Prosper202 under a path of your own site

Path mode puts Prosper202 at a path of a site you already have, such as
`https://www.example.com/t/`. Your site's web server or CDN sends that path to
the Prosper202 server and answers everything else itself. This is the setup to
use for a new install when you can change your site's web server or CDN.

The other setup, Prosper202 on [a domain of its own](#a-domain-of-its-own), is
the older one. It still works, and an install that has it needs no change.

## Why a path

Links, pixels and cookies then belong to the site your visitors are on:

- A pixel on your thank-you page is on the same site as the click, so the
  browser sends Prosper202 its cookies. That includes the visitor cookie, which
  lets a pixel with no subid be
  [matched to the visitor's own click](../api/10-conversions.md).
- There is one name to buy, certify and keep in good standing.

### What Safari does to a separate tracking domain

This is what WebKit, the engine in Safari, says of its tracking prevention on
[Tracking Prevention in WebKit](https://webkit.org/tracking-prevention/), read
on 2026-12-23:

- All third-party cookies are blocked by default. A pixel on another site than
  your tracking domain gets none of its cookies.
- A domain seen redirecting visitors from site to site (WebKit calls it bounce
  tracking) can be classified as able to track. All website data of a
  classified domain is deleted when the visitor has not interacted with it as
  a first party in the last 30 days of browser use. A tracking domain that only
  redirects is never interacted with.
- Cookies set in an HTTP response are capped at 7 days when a request to a
  subdomain of the site is "third-party CNAME cloaking" or "third-party IP
  address cloaking". A subdomain such as `track.example.com` that points
  somewhere else than the site does can fall under it.

A path is on the site's own host name, so the first and third do not describe
it. That is a reading of WebKit's page, not something Prosper202 has measured
in Safari. Your site's own domain can still be classified if it redirects
visitors between sites, and cookies written by JavaScript are deleted after 7
days without interaction wherever they come from.

## Set it up

1. **Choose the path.** Letters, digits, `.`, `_`, `~` and `-`; `/t/` is used
   below. It may be deeper (`/go/t/`). It may not start with a directory of
   Prosper202's own (`api`, `tracking202`, anything beginning `202-`).
2. **Send the path to the Prosper202 server** with one of the configs below.
3. **List the proxy** in `P202_TRUSTED_PROXIES` on the Prosper202 server.
   Without it every click has the proxy's address
   ([how the list works](../tutorials-and-guides/11-frequently-asked-questions-faq.md)).
4. **Install.** Open the installer, choose **A path on an existing domain** and
   enter the full address, such as `https://www.example.com/t/`. Until that is
   saved the pages do not know their path, so the installer's own styling is
   missing when you open it through the proxy; set `P202_BASE_PATH` first, or
   open it on the Prosper202 server's own address, to have it.

### Where the path is kept

| Where | When |
| --- | --- |
| `P202_BASE_PATH` in the server's environment | Containers, and any server where you would rather not have PHP write the file. It wins over the file. `/` means the root of the domain. |
| `202-config/base-path.php` | Written by the installer when the variable is not set |

**Account › Settings** shows the path in use, and why one is not used if it
cannot be read. No request header can set it. The site's name is the **Tracking
domain** in Personal Settings, which the installer fills in from the address you
enter.

In a container set the variable: the file is lost at the next deploy. The
Docker and Coolify files pass `P202_BASE_PATH` on, and the container then
answers with the path and without it.

To move an existing install to a path, set `P202_BASE_PATH`, restart PHP, and
set **Tracking domain** to the site's name. Links already published on the old
domain keep working for as long as that domain still reaches the server.
Everyone signs in again, because the sign-in cookie moves to the path.

### Prefix taken off, or passed on

A proxy may take `/t` off before it passes a request on, or leave it there.
Prosper202 reads both, and writes the path into its links either way. A proxy
that leaves it there needs a server that answers under `/t/`:

- nginx: the `rewrite` line in [nginx-origin.conf](path-mode/nginx-origin.conf)
- the Prosper202 container: `P202_BASE_PATH`
- another Apache: `Alias "/t" "/path/to/prosper202"`

## Reference configs

| For | File | Prefix | Checked |
| --- | --- | --- | --- |
| nginx, the site's own server | [nginx-brand-site.conf](path-mode/nginx-brand-site.conf) | taken off | **Run**: nginx 1.24, PHP-FPM 8.3 |
| nginx, the Prosper202 server | [nginx-origin.conf](path-mode/nginx-origin.conf) | either | **Run**: same |
| Cloudflare Worker | [cloudflare-worker.js](path-mode/cloudflare-worker.js) | passed on | **Not run.** Syntax only |
| Fastly VCL snippet | [fastly-recv.vcl](path-mode/fastly-recv.vcl) | passed on | **Not run.** Linted with falco |
| AWS CloudFront, CloudFormation | [cloudfront.yaml](path-mode/cloudfront.yaml) | passed on | **Not run.** Checked with cfn-lint |

The nginx pair was run with the installer, sign-in, a tracking link and its
redirect, the three pixels, a server postback, the API and the `p202` command
line. The other three are written from each vendor's documentation and have
never carried a request. Try them on a test path first: click a link, fire a
pixel, then read the click's address and the conversion.

What each of them has to do, if you write your own:

- **Pass the visitor's `Host`.** Links are for the site, not for the server
  behind it.
- **Pass cookies, the query string and every method.** The API uses `PUT`,
  `PATCH` and `DELETE`, and needs the `Authorization` header.
- **Cache nothing under the path.** A cached redirect sends every visitor on
  with the first one's click.
- **Name the visitor** in `X-Forwarded-For`, and HTTPS in `X-Forwarded-Proto`
  unless the proxy reaches the server over HTTPS itself.

A CDN that reaches the server over HTTPS with the visitor's `Host` needs a
certificate for the site's name on the Prosper202 server.

## What stays at the root of the domain

Apple sends its app postbacks (SKAdNetwork, AdAttributionKit) to fixed
addresses at the root of a domain. If you measure iOS apps, send these two to
the Prosper202 server as well, without a prefix:

```nginx
location ~ ^/\.well-known/(skadnetwork|appattribution)/ {
    proxy_pass http://127.0.0.1:8481;
    proxy_set_header Host $http_host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $remote_addr;
}
```

## The command line and the API

The path is part of the address:

```bash
p202 config set-url https://www.example.com/t
curl -H "Authorization: Bearer $KEY" https://www.example.com/t/api/v3/campaigns
```

An app's SDK takes the same address as its server URL.

## A domain of its own

Prosper202 on a domain such as `track.example.com`, with nothing else on it, is
the older setup. Use it when you cannot change the site's web server or CDN, or
when one install serves several unrelated sites. In the installer choose **A
domain of its own**. Expect the limits
[described above](#what-safari-does-to-a-separate-tracking-domain), and pass the
subid in your pixels and postbacks instead of relying on cookies.
