# Database backups

From 1.9.82 Prosper202 backs up its own database: every day on a schedule,
when you ask for one, and before the 1-click upgrade changes anything. Each
backup is the whole database, encrypted on your server before it is stored.

## Turn it on

Account › Settings › Backups. Choose where backups go, then **Save**:

- **S3-compatible storage** (Amazon S3, Cloudflare R2, Backblaze B2, MinIO and
  others): the endpoint, region and bucket, and an access key that can write,
  read and delete objects in that bucket and nothing else. Both keys are
  sealed in the [integration secrets](integration-secrets.md) store and never
  shown again.
- **A directory on this server**. The default is `202-config/temp/backups`;
  a directory outside the web root is better. Such a backup undoes an upgrade.
  It is lost with the server, so do not make it your only one.

The cron job makes the daily backup, from the hour set under Advanced (UTC),
and tries again an hour after one that failed. The last 7 of each kind (daily,
by hand, before an upgrade) are kept, or the number set under Advanced (1 to
365); older ones are deleted only once a new one is made.

A backup that fails is recorded as failed, with the reason, and Home and
Settings say so to everyone who may open Settings until one succeeds. So does
a daily backup that has not been made for more than a day.
`php bin/p202-backup status` exits 1 in the same cases, for your monitoring.

## Keep a copy of the backup key

**Without its key no backup opens, for you or for anyone else.** The key is
never in the database, since a key inside the backup it locks is no use.

The first backup makes a key in `202-config-backup-key.php`, beside
`202-config.php`, readable only by the user PHP runs as. Copy that file to a
password manager, or anywhere that is neither this server nor the place the
backups go, then press **I have a copy of the key** on the Backups panel. The
panel warns until you do.

To keep the key somewhere else, set one of these before the first backup (more
than one is refused):

- `P202_BACKUP_KEY` in the environment of both the web server and the cron job:
  64 hexadecimal characters (`openssl rand -hex 32`);
- `P202_BACKUP_KEY_FILE`, in that environment or in `202-config.php`: the
  absolute path of a file holding such a key.

A key that is set and cannot be used is an error, never replaced by a new one.
Each backup carries its key's id, and `php bin/p202-backup key` prints the id
of the key in use, so you can tell which key opens which backup. If you change
the key, keep the old one as long as you keep the backups it made.

Someone who can read both this server's files and the backups can open them:
the encryption protects the backups where they are stored, not the server.

## Restore

You need the backup file, the key and an empty database. The old server and
the old database are not needed.

1. On a server with the Prosper202 files (the version the backup was made with,
   or a newer one), download the backup if it is in a bucket.
2. Check it. This reads the whole file and changes nothing:

   ```bash
   php bin/p202-backup verify prosper202-….p202backup --key-file /path/to/your-copy
   ```
3. Make a new, empty database, and restore into it:

   ```bash
   P202_RESTORE_DB_PASS='…' php bin/p202-backup restore prosper202-….p202backup \
     --key-file /path/to/your-copy --db-name prosper202_restored \
     --db-host 127.0.0.1 --db-user prosper202
   ```

   A database that is not empty is refused, a damaged or incomplete backup is
   refused before anything is written, and every table's rows are counted
   against the backup at the end.
4. Point `$dbname` in `202-config.php` at the restored database and sign in.
   With newer files, `202-config/upgrade.php` upgrades it first. To undo an
   upgrade, put the old version's files back too.
5. Restart memcached before taking traffic: tracking links cache the ids of
   the rows they look up. Do not empty the API's state directory
   (`P202_SERVER_STATE_DIR`): what the API recorded after the backup is set
   aside on its own, and the `ga4-refunds` and `ga4-refund-proofs`
   directories in it are what stops a refund Google Analytics already has from
   being sent again. Read [GA4 refunds after a database
   restore](destinations.md#ga4-refunds-after-a-database-restore) before the
   delivery workers run on the restored database.
6. If you set `P202_SECRETS_KEY` or `P202_SECRETS_KEY_FILE`, the restored
   install needs that key too, to open its integration secrets. Keep a copy of
   it beside the backup key.

`php bin/p202-backup decrypt FILE --out dump.sql` writes a backup as plain SQL
for the `mysql` client. That file is your whole database unencrypted: delete it
when you are done.

Try a restore into a spare database once, before you need one.

## Before the 1-click upgrade

The 1-click upgrade makes a backup in the place set above (this server's
directory when nothing is set) after it has checked the download and before it
replaces a file. If the backup fails the upgrade stops with nothing changed and
says why. Put that right and press the button again, or tick **Upgrade without
a backup** to go on without one.

When you upgrade by hand, run `php bin/p202-backup run` before you replace the
files. The first upgrade to 1.9.82 is made by the version you are leaving, so
back up yourself that time.

## In containers

A container's own disk is gone after the next deploy. Where the 1-click upgrade
is off (`P202_DISABLE_AUTO_UPGRADE=1`, as in `docker-compose.coolify.yaml`),
Prosper202 refuses to make a key or to use the default directory there. Set
`P202_BACKUP_KEY` for both the web and the cron container, and use
S3-compatible storage, or a directory on a volume both containers mount.

## What a backup holds

Every table's definition and rows, as they were at one moment: clicks and
conversions recorded while it runs are in the next one. Views, triggers and
stored routines are left out, since Prosper202 has none; when there are some,
the backup's record names them. Files are not in it: keep `202-config.php`, and
the MaxMind ISP database if you use one, yourself. The GA4 refund records in
`P202_SERVER_STATE_DIR` stay out on purpose: keep them on storage of their own.

A backup is compressed and encrypted as it is read, so the unencrypted data is
never written to a disk. The file is gzip inside libsodium's secretstream
(XChaCha20-Poly1305): a changed, reordered or shortened file does not open.

One backup runs at a time, on a lock in the database. The backup reads the
database without locking your tables. On a big database it takes a while, and
the 1-click upgrade waits for it. A backup to a directory stops while 256 MB
of the disk are still free.

If the server dies during an upload, the bucket keeps the parts that arrived.
Add a lifecycle rule to the bucket that removes incomplete multipart uploads
after a few days. A bucket on a private address needs
`P202_WEBHOOK_ALLOW_NETWORKS`, as any other address inside your network does.
