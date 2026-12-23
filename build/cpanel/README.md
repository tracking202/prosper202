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

## Not yet seen on a real cPanel server

Built from cPanel's published API reference and run against a stand-in with a
real database, release zip and crontab. On a test server, check that:

1. the icon appears, and disappears when Feature Manager switches it off;
2. an install in a folder ends with a link that opens the account page;
3. the cron job shows in cPanel's Cron Jobs, and "Check the install" says it ran;
4. it works for an account in CageFS or a jailed shell, where PHP and `crontab` may differ
   and `/usr/local/prosper202-cpanel` may have to be added to what the cage shows;
5. a server that keeps MySQL on another machine is found.
