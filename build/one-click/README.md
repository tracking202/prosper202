# One-click installs

Templates for the platforms that run Prosper202, filled in for one release:

```bash
build/one-click/make.py --version 1.9.83 --sha256 <digest of prosper202-1.9.83.zip on GitHub> --out <new directory>
```

They need 1.9.83 or newer. Nothing here is published or submitted by a script.

| Platform | What it is | Checked | Not checked |
|----------|------------|---------|-------------|
| Docker (`docker/`) | One compose file on the published image | Started for real; the link, the cron and a recreated container work | `docker compose` networking and the port (the containers shared one network) |
| Hetzner (`hetzner/`) | Cloud config for Ubuntu 24.04 | cloud-init's schema; the scripts it runs, in an Ubuntu 24.04 container | A Hetzner server; certbot against Let's Encrypt |
| DigitalOcean (`digitalocean/`) | Packer template of a Droplet 1-Click | Syntax; the same scripts | `packer build`; DigitalOcean's image check |
| Render (`render/`) | Blueprint | Render's published schema | A deploy, the plan sizes under load, the proxy ranges |
| Railway (`railway/`) | `.railway/railway.ts` | Type-checks against the `railway` 3.26.0 SDK | `railway config plan`, a deploy, the proxy ranges |
| Coolify | `../coolify-service-template/` | See its README | See its README |

Hetzner and DigitalOcean run the same `server/setup.sh`: packages, a release
whose SHA-256 is checked, then `bin/p202-install`. The owner then runs
`prosper202-finish <domain> <email>` for HTTPS and the link that creates the
account. Render, Railway and Docker print that link in the web service's log.
Passwords are made on each server or by the platform, never in a template.

**Cloudflare has no template, because it cannot run Prosper202 today.** Workers
do not run PHP. Containers would run the image, but their disk is emptied on
every restart, Cloudflare has no MySQL (D1 is SQLite), and a container may be
stopped at any time. Cloudflare in front of an install works, and is the
default in `P202_TRUSTED_PROXIES`.

## Order

DigitalOcean and Docker first, then Hetzner, Render, Railway and Coolify.

## What listing needs from the owner

- **All of them:** a published release of 1.9.83 or newer, and its digest.
- **Docker:** nothing to run it. A catalog (Portainer, CasaOS) takes a pull request.
- **DigitalOcean:** a Vendor Portal account, an API token for the Packer build,
  a support contact and the listing's text and logo.
- **Hetzner:** nothing; the file is pasted when a server is made. Hetzner takes
  no third-party apps through a portal we know of.
- **Render:** a public repository with `render.yaml`, for a Deploy to Render button.
- **Railway:** an account, a project made from `railway.ts`, and publishing it as
  a template.
- **A trial deploy on each**, by somebody with an account. Check that the clicks'
  addresses are the visitors' and not the platform's proxy.

## Measuring

The number that counts is installs that track a first click. An install knows
its own: `php bin/p202-install verify --json` answers `first_click_at`. No
template sends it anywhere. Counting across installs needs a place to receive it
and the owner's decision on what an install may report and how it is told.
