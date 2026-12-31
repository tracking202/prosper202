# What a host must pass

For hosting companies that offer Prosper202 to their customers. These are the
technical checks, each one a command you can run yourself on an account like
the ones you sell. They are not a contract and passing them does not by itself
let you use the Prosper202 name or a badge.

Run them in the install's directory, as the account's own user, never as root.

| # | The account must | Command | Passes when |
| --- | --- | --- | --- |
| 1 | have the PHP, extensions, database and HTTPS Prosper202 needs | `php bin/p202-preflight --url=https://track.example.com` | exit 0 |
| 2 | install with nobody clicking anything | `php bin/p202-install install … --json` ([how](../installing-from-a-terminal.md#2-install)) | exit 0 and `"complete": true` |
| 3 | keep `202-config.php` private, hold the database user to one database, and run the cron job every minute | `php bin/p202-install verify --json` | exit 0; exit 3 means something could not be confirmed |
| 4 | record a click and a sale | `php bin/p202-install verify --recording --json` | exit 0 |
| 5 | never cache a tracking link | open one link twice: `curl -so /dev/null -D - "$LINK"` | each answers 302, and Prosper202 shows two clicks |
| 6 | pass on each visitor's own address | open the link from two networks | the two clicks show two addresses. Behind a proxy of yours, set [`P202_TRUSTED_PROXIES`](../tutorials-and-guides/11-frequently-asked-questions-faq.md) |
| 7 | make a backup that can be read and restored | `php bin/p202-backup run`, then `restore <file> --db-name <empty database>` | both exit 0 |
| 8 | upgrade from a zip and stay as released | `php bin/p202-install upgrade --zip=… --sha256=… --backup-taken`, then `verify --json` | exit 0, and `core_files_changed` is 0 |
| 9 | stay tracking while it is suspended | `php bin/p202-install pause`, open a tracking link, `php bin/p202-install resume` | the pages are closed, the link still answers 302 |

Two things no command can show, and we ask about them:

- **One customer cannot read another's files or database.** Each account has
  its own system user and database user.
- **Somebody applies security releases.** Say who, and how soon.

Extensions have a test of their own:
[Test it before you publish it](../features/extensions.md#test-it-before-you-publish-it).
