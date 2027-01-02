# What an upgrade will change

`bin/p202-upgrade-plan` says what upgrading your database to the version it
comes with will change, before anything does. It only reads: it writes nothing
and takes no lock, so you can run it while the site takes traffic.

```bash
php bin/p202-upgrade-plan
```

It needs the new version's files. To ask before you replace the old ones,
unpack the new release into a folder that is not served, copy your
`202-config.php` into it, and run the command there.

## What it tells you

- **Where the database stands.** At an older version, in the middle of an
  upgrade that did not finish, up to date, made by a newer version, or not
  readable as a Prosper202 database. Nothing may run on the last two.
- **The operations**, in the order they run: tables made, columns and keys
  added or changed.
- **What takes longest**, largest table first, with the server's estimate of
  the rows. "Copies the table, writes wait" means clicks and conversions wait
  while that table is changed.
- **What only a backup brings back**, and what the version before cannot go on
  working beside.
- **Your own changes.** Columns, keys, tables, views and triggers you added,
  and columns you made wider, are listed and kept.
- **What is in the way.** For example, a column you made wider that an older
  step would make narrower again. Nothing should run until it is settled.
- **What the upgrade will not mend**: a part this version needs that is missing
  and that no step adds back.

Steps from versions before 1.9.55 run as they always have, but what they change
is not written down, and the command says so.

## Keep a plan, or plan from elsewhere

```bash
php bin/p202-upgrade-plan --json > plan.json      # every operation, as JSON
php bin/p202-upgrade-plan --check=plan.json       # does it still hold?

php bin/p202-upgrade-plan --save-schema=schema.json   # tables and columns, no rows
php bin/p202-upgrade-plan --schema=schema.json        # plan from it, with no database
```

A plan holds for one database and one copy of the files. When either changes,
`--check` says which, and you make a new one.

The exit status is 0 when nothing is in the way, 1 when something is (or the
plan no longer holds), 2 for a wrong option, and 3 when the database or a file
could not be read.

Back up the database before you upgrade, whatever the plan says: see
[Database backups](../features/backups.md).
