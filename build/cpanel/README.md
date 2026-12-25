# The cPanel plugin

Puts "Prosper202" under Software in cPanel (Jupiter). It is the same install as
`bin/p202-install`; cPanel's API only makes the database and its user.

```bash
sudo build/cpanel/install.sh --zip=prosper202-<version>.zip --sha256=<digest from the release page>
```

It needs 1.9.83 or newer. Run it again with a newer release to change what new
installs get; existing installs upgrade themselves as they always do. Take it
out with `/usr/local/cpanel/scripts/uninstall_plugin <this directory> --theme=jupiter`,
then remove `/usr/local/prosper202-cpanel` and the theme's `prosper202` folder.

| File | What it does |
|------|--------------|
| `install.sh` | Run by root: checks the zip's SHA-256, keeps a copy accounts can only read, registers the plugin |
| `install.json`, `prosper202.svg` | The icon's entry |
| `plugin/index.live.php` | The page, run as the account by cPanel's own PHP |
| `plugin/PanelInstall.php` | Database, unpacking, `p202-install`, and clean-up when it fails |

An account needs the MySQL feature and PHP 8.3 on the domain. The page says so
when one is missing, and gives the cron command when the account may not run
`crontab`. The site is made in the account's home directory and moved in once it
has its configuration, so a failure leaves neither files nor a database. A host that offers none of this still has the setup wizard.

## Accounts made by the host agent

The plugin is for an account that is there. To make the account too, from a
signed request and with no API token, pair the server's host agent with `--whm`:
see "cPanel servers" in [`agent/PROTOCOL.md`](../../agent/PROTOCOL.md).

## Not yet seen on a real cPanel server

Built from cPanel's published API reference and run against stand-ins
(`tests/live/whm-provision.sh`) with a real database, release zip and crontab.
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

Making the first Prosper202 account needs `my.prosper202.com` to answer, for the
licence key. What this cannot show is a request from the hosted
control plane: the test signs the job itself. That is the last step, once there
is one: install the service with
`agent/packaging/p202-agent-whm.conf`, pair with `--whm`, and send one request.
