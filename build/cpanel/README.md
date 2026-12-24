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

Built from cPanel's published API reference and run against a stand-in with a
real database, release zip and crontab. On a test server, check that:

1. the icon appears, and disappears when Feature Manager switches it off;
2. an install in a folder ends with a link that opens the account page;
3. the cron job shows in cPanel's Cron Jobs, and "Check the install" says it ran;
4. it works for an account in CageFS or a jailed shell, where PHP and `crontab` may differ
   and `/usr/local/prosper202-cpanel` may have to be added to what the cage shows;
5. a server that keeps MySQL on another machine is found.

### The host agent on a real server (58NA)

`tests/live/whm-provision.sh` passes with stand-ins for `whmapi1` and `uapi`. The
same test has to pass on a real, licensed WHM server that can be thrown away:
a current cPanel, `ea-php83` with `mysqli`, `curl`, `mbstring` and
`zip` installed in EasyApache 4, and a domain whose DNS points at it.

1. In a checkout, on any Linux machine with Go 1.27.5:

   ```bash
   cd agent
   go test -c -o real.test .
   CGO_ENABLED=0 go build -ldflags "-X main.releases=https://127.0.0.1:18999" -o p202-agent .
   ```

2. Copy to the server's `/root/p202`: `real.test`, `p202-agent`,
   `bin/p202-bootstrap`, `agent/packaging/p202-agent.sudoers` and a release zip of
   1.9.83 or newer. There, as root:

   ```bash
   cd /root/p202
   useradd --system --home-dir /var/lib/p202-agent --shell /usr/sbin/nologin p202-agent
   install -m 0755 p202-agent /usr/local/bin/
   install -D -m 0644 p202-bootstrap /usr/local/lib/p202-agent/p202-bootstrap
   install -m 0440 p202-agent.sudoers /etc/sudoers.d/p202-agent
   ```

3. Run it. The username must be new, 8 characters or fewer, and not begin with
   `test`:

   ```bash
   P202_AGENT_THROWAWAY=yes P202_AGENT_RELEASE=$PWD/prosper202-1.9.83.zip P202_AGENT_VERSION=1.9.83 \
   P202_AGENT_DOMAIN=<domain> P202_AGENT_USERNAME=<name> P202_AGENT_EMAIL=<address> \
     ./real.test -test.v -test.run TestOnAWHMServer
   ```

   It makes the account and its install, sends the job again and checks that
   nothing changed, has the install record a click and a sale and waits for its
   cron job, suspends and resumes it, then makes a second account and ends it,
   and has a job fail after its account was made: both of those accounts must be
   gone. It must end with `PASS`. The output holds the claim
   link: do not paste it anywhere before it is used.
4. While it runs, `ps -eo args | grep -E 'uapi|whmapi1'` in another terminal shows
   no password.
5. `whmapi1 start_autossl_check_for_one_user username=<name>`, and wait for the
   certificate. Open the claim link in a browser and create the account.
6. Make a tracking link there and open it once. Then, as root:

   ```bash
   su -s /bin/bash <name> -c '/opt/cpanel/ea-php83/root/usr/bin/php ~/public_html/p202/bin/p202-install verify'
   ```

   It must show the cron job's last run and the first click.
7. In cPanel, as the account (WHM, List Accounts, the cPanel icon), look for the
   database under MySQL Databases and the line under Cron Jobs.
8. Repeat step 3 with another username and domain on a server with CageFS, if
   customers' servers have it, after `p202-agent revoke`.

Send back the output of steps 3 and 6 without the link, and cPanel's version
(`/usr/local/cpanel/cpanel -V`). What it cannot show is a request from the hosted
control plane: the test signs the job itself. That is the last step, once there
is one: install the service with
`agent/packaging/p202-agent-whm.conf`, pair with `--whm`, and send one request.
