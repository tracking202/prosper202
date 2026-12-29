# The cPanel plugin

Puts "Prosper202" under Software in cPanel (Jupiter). It is the same install as
`bin/p202-install`; cPanel's API only makes the database and its user.

```bash
sudo build/cpanel/install.sh --zip=prosper202-<version>.zip --sha256=<digest from the release page>
```

It needs 1.9.83 or newer. Run it again with a newer release to change what new
installs get; existing installs upgrade themselves as they always do. A host
with a partner account at Prosper202 uses [`--agent`](#where-the-host-agent-installs)
instead. `sudo build/cpanel/install.sh --remove` takes either out and leaves
every install as it is.

| File | What it does |
|------|--------------|
| `install.sh` | Run by root: puts either kind down, with the zip's SHA-256 checked and a copy accounts can only read, or takes it out |
| `install.json`, `prosper202.svg` | The icon's entry |
| `plugin/index.live.php` | The page, run as the account by cPanel's own PHP |
| `plugin/PanelInstall.php` | Database, unpacking, `p202-install`, and clean-up when it fails |
| `plugin/agent.live.php`, `plugin/PanelAgent.php` | The page with `--agent`, which only asks |
| `perl/Prosper202.pm`, `perl/Panel.pm` | With `--agent`: UAPI's `Prosper202::ask`, and the admin module that starts `p202-agent panel` as root |
| `whm/index.php`, `whm/prosper202.conf` | With `--agent`: WHM's page for root, which only reads |

An account needs the MySQL feature and PHP 8.3 on the domain. The page says so
when one is missing, and gives the cron command when the account may not run
`crontab`. The site is made in the account's home directory and moved in once it
has its configuration, so a failure leaves neither files nor a database. A host that offers none of this still has the setup wizard.

## Where the host agent installs

```bash
sudo build/cpanel/install.sh --agent
```

For a server whose `p202-agent` is paired with `--whm`: the installs are the
partner account's, so they are billed to it, licensed and seen in the partner
API like every other. The page asks the control plane for one through the agent,
which then installs it, and shows where that stands: the link for the first
account, what went wrong with "Try again", and a new link when one ran out.
WHM has a page under Plugins with every account's install and its problem.

1. The partner opens it for the server and says which plan such an install is:
   `POST /v1/hosts/{id}/panel` with `{"plan_code": "..."}`. Until then the page
   says the host does not offer it. `null` closes it again; installs stay.
2. In WHM's Feature Manager, `Prosper202` decides which accounts see it. An
   account that has it can start one install, and the partner pays for it.

An account cannot end its install there: the partner does. Its name comes from
cPanel, never from the page, and its domain has to be its own, which the admin
module and the agent both ask cPanel. An account's requests are limited
to 20 a minute. `p202-agent panel` as root prints what WHM's page shows.

## Accounts made by the host agent

The plugin is for an account that is there. To make the account too, from a
signed request and with no API token, pair the server's host agent with `--whm`:
see "cPanel servers" in [`agent/PROTOCOL.md`](../../agent/PROTOCOL.md).

## Not yet seen on a real cPanel server

Built from cPanel's published API reference and run against stand-ins
(`tests/live/whm-provision.sh`) with a real database, release zip and crontab.
The pages of `--agent` ran against stand-ins for UAPI, admin modules and WHM
(`tests/Install/fixtures/cpanel-perl`).
`tests/live/cpanel-server.sh` runs both on a real server that can be thrown
away: AlmaLinux 9 on x86_64, 4 GB of memory, 40 GB of disk, one fixed public address, and three
names whose DNS points at it.

1. In a checkout with Go 1.27.5, `tests/live/cpanel-server.sh pack prosper202-<version>.zip`
   makes `p202-cpanel-test.tar.gz`. Unpack it on the server.
2. There, as root, run its steps in order: `prepare`, `cpanel`, `agent`, `plugin`,
   `results`. Each says what comes next, and refuses to start before its turn.

### What to look at by hand

For the account the agent made (`cptest`):

1. the link opens the page where the owner starts, under a valid certificate;
2. in cPanel as the account, the database is under MySQL Databases and the line under Cron Jobs.

For the plugin, in the account `cpplug`:

3. the icon is under Software, and goes when WHM's Feature Manager switches it off;
4. an install in the folder `p202` ends with a link that opens the account page;
5. "Check the install" says the cron job ran, a minute later;
6. on a server with CageFS or a jailed shell, the same: PHP and `crontab` may differ there,
   and `/usr/local/prosper202-cpanel` may have to be added to what the cage shows;
7. on a server that keeps MySQL on another machine, it is found.

With `--agent`, on a server paired with a control plane that has opened it:

8. `uapi --user=<account> Prosper202 ask` answers with JSON, and a wrong
   `domain=` in it is refused, with the reason in `/usr/local/cpanel/logs/error_log`;
9. WHM shows Prosper202 under Plugins to root, and its link opens the page
   (`entryurl` in `whm/prosper202.conf`); a reseller does not see it, and is
   refused at its address;
10. an install asked for in cPanel is `Running` after a few minutes, and its link
    makes the first account;
11. both pages and the icon are still there after `/scripts/upcp --force`, and gone after `--remove`.

Making the first Prosper202 account needs `my.prosper202.com` to answer, for the
licence key. What this cannot show is a request from the hosted
control plane: the test signs the job itself. That is the last step, once there
is one: install the service with
`agent/packaging/p202-agent-whm.conf`, pair with `--whm`, and send one request.
