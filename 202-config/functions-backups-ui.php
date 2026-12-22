<?php

/**
 * Settings' Backups panel and its posts, and the notice Home shows when the
 * backups are failing (Prosper202\Backup). The storage's keys are never shown
 * back, nor is the backup key: the panel names it by its id and says where it is.
 */

declare(strict_types=1);

use Prosper202\Backup\BackupFailed;
use Prosper202\Backup\BackupKey;
use Prosper202\Backup\BackupResult;
use Prosper202\Backup\BackupSettings;
use Prosper202\Backup\BackupStatus;
use Prosper202\Backup\BackupStore;
use Prosper202\Backup\Destination;
use Prosper202\Backup\LocalDestination;

const P202_BACKUPS_ANCHOR = '202-account/administration.php#backups';

/** @return array<string, mixed> what the settings form shows, for its version */
function p202_backups_shown(BackupStore $store): array
{
    $settings = $store->settings();

    return [
        $settings->enabled, $settings->hour, $settings->destination, $settings->directory, $settings->endpoint,
        $settings->region, $settings->bucket, $settings->prefix, $settings->keep, $store->storageKeyVersions(),
    ];
}

/** A posted whole number, or -1 for anything else, which no field takes. */
function p202_backups_number(mixed $value): int
{
    return is_string($value) && preg_match('/^[0-9]{1,4}$/D', trim($value)) === 1 ? (int) trim($value) : -1;
}

/**
 * Answers a post of the panel.
 *
 * @param array<string, mixed> $post
 * @param \Closure(): void $requireShown redirects unless the form is of the settings as they are now
 * @return array<string, string> the errors of a refused save, by field; every other answer is a redirect
 */
function p202_backups_posted(\mysqli $db, int $by, array $post, \Closure $requireShown): array
{
    $store = new BackupStore(new \Prosper202\Database\Connection($db));
    $text = static fn (string $name): string => is_string($post[$name] ?? null) ? trim($post[$name]) : '';
    try {
        switch ($post['backup_action'] ?? null) {
            case 'save':
                $requireShown();
                $settings = new BackupSettings(
                    ($post['backup_enabled'] ?? null) === '1',
                    p202_backups_number($post['backup_hour'] ?? null),
                    $text('backup_destination'),
                    $text('backup_directory'),
                    rtrim($text('backup_s3_endpoint'), '/'),
                    $text('backup_s3_region'),
                    $text('backup_s3_bucket'),
                    $text('backup_s3_prefix'),
                    p202_backups_number($post['backup_keep'] ?? null),
                );
                $errors = $settings->errors();
                $stored = $store->storageKeyVersions();
                $storedFor = $store->settings()->endpoint;
                $typed = [];
                foreach (['access', 'secret'] as $which) {
                    $typed[$which] = $text('backup_s3_' . $which . '_key');
                    if ($typed[$which] !== '' && preg_match('/^[\x21-\x7e]{1,512}$/D', $typed[$which]) !== 1) {
                        $errors['backup_s3_' . $which . '_key'] = 'That has a space or a character no storage key has.';
                    } elseif (
                        $typed[$which] === '' && $stored[$which] === null
                        && $settings->destination === Destination::S3
                    ) {
                        $errors['backup_s3_' . $which . '_key'] = 'Enter the ' . $which . ' key: the storage needs it.';
                    } elseif (
                        $typed[$which] === '' && $stored[$which] !== null
                        && $settings->endpoint !== '' && $storedFor !== $settings->endpoint
                    ) {
                        // A key is not sent to a host it was not entered for.
                        $errors['backup_s3_' . $which . '_key'] = 'The stored ' . $which . ' key is for '
                            . ($storedFor === '' ? 'another endpoint' : $storedFor) . '. Enter the one for this'
                            . ' endpoint.';
                    }
                }
                if ($errors !== []) {
                    return $errors;
                }
                if ($settings->enabled) {
                    try {
                        BackupKey::ensure(!auto_upgrade_disabled());
                    } catch (BackupFailed $e) {
                        return ['backup_enabled' => $e->getMessage()];
                    }
                }
                $store->save(
                    $settings,
                    $typed['access'] === '' ? null : $typed['access'],
                    $typed['secret'] === '' ? null : $typed['secret'],
                    $by,
                    time()
                );
                p202_account_flash('ok', $settings->enabled
                    ? 'Saved. The cron job makes the first backup within a few minutes.'
                    : 'Saved. No daily backup is made; the 1-click upgrade still makes one first.');
                break;
            case 'now':
                $store->requestRun(time());
                p202_account_flash('ok', 'The cron job starts a backup at its next run. How it went shows here.');
                break;
            case 'copied':
                $key = BackupKey::find();
                if ($key === null || $text('backup_key_id') !== $key->id()) {
                    p202_account_flash('bad', 'The backup key is not the one that was shown, so nothing was changed.');
                    break;
                }
                $store->keyCopied($key->id());
                p202_account_flash('ok', 'Noted. Keep that copy as long as you keep the backups.');
                break;
            default:
                p202_account_flash('bad', 'The Backups form sent an action this page does not know, so nothing was'
                    . ' changed.');
        }
    } catch (BackupFailed $e) {
        p202_account_flash('bad', $e->getMessage());
    } catch (\Throwable $e) {
        error_log('Settings: the backups could not be read or saved: ' . $e->getMessage());
        p202_account_flash('bad', 'The backup settings could not be read or saved just now; the server log says why.');
    }
    p202_account_redirect(P202_BACKUPS_ANCHOR);
}

/** What is wrong with the backups, for an admin's Home and Settings; '' when nothing is. */
function p202_backups_notice(\mysqli $db): string
{
    try {
        $problem = BackupStatus::read(new BackupStore(new \Prosper202\Database\Connection($db)), time());
    } catch (\Throwable $e) {
        error_log('The state of the backups could not be read: ' . $e->getMessage());

        return p202_flash('warn', 'Whether the database backups are working could not be read just now; the server'
            . ' log says why.');
    }
    if ($problem === null) {
        return '';
    }

    return '<div class="alert alert-danger p202-flash" role="alert" id="backup-problem"><i class="bi bi-x-circle"></i>'
        . '<div class="p202-flash__body">' . htmlspecialchars($problem, ENT_QUOTES, 'UTF-8') . ' <a href="'
        . htmlspecialchars(get_absolute_url() . P202_BACKUPS_ANCHOR, ENT_QUOTES, 'UTF-8') . '">Backups</a></div></div>';
}

/** The key's line, and what is wrong with it. @return array{0: ?BackupKey, 1: ?string} */
function p202_backups_key(): array
{
    try {
        return [BackupKey::find(), null];
    } catch (BackupFailed $e) {
        return [null, $e->getMessage()];
    }
}

/**
 * @param array<string, mixed> $run a row of BackupStore::runs()
 * @return array{0: string, 1: string, 2: string} its pill, the pill's word, and where it is or why there is none
 */
function p202_backups_run(array $run, bool $running): array
{
    if ($run['status'] === BackupStore::OK) {
        return [
            'good',
            $run['removed_at'] === null ? 'Kept' : 'Deleted since',
            $run['location'] . ' (' . BackupResult::size((int) $run['bytes']) . ', key ' . $run['key_id'] . ')'
                . ($run['note'] === null ? '' : ' ' . $run['note']),
        ];
    }
    if ($run['status'] === BackupStore::RUNNING && $running) {
        return ['warn', 'Running', ''];
    }

    return ['bad', 'Failed', (string) ($run['error'] ?? 'It was stopped before it finished.')];
}

/**
 * @param array<string, string> $errors a refused save's
 * @param array<string, mixed> $post what it sent
 */
function p202_backups_panel(\mysqli $db, array $errors, array $post, string $self): void
{
    $e = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $store = new BackupStore(new \Prosper202\Database\Connection($db));
    try {
        $settings = $store->settings();
        $stored = $store->storageKeyVersions();
        $runs = $store->runs(5);
        $running = $store->isRunning();
        $shown = p202_backups_shown($store);
    } catch (\Throwable $failure) {
        error_log('Settings: the backups could not be read: ' . $failure->getMessage());
        echo '<section class="p202-panel" id="backups"><div class="p202-panel__head"><h2'
            . ' class="p202-panel__title">Backups</h2>'
            . '</div><div class="p202-panel__body">' . p202_flash('bad', 'The backup settings could not be read just'
            . ' now; the server log says why. Reload the page to try again.') . '</div></section>';

        return;
    }
    [$key, $keyError] = p202_backups_key();
    $refused = $errors !== [];
    $field = static fn (string $name, string $value): string => $refused
        ? (is_string($post[$name] ?? null) ? $post[$name] : '') : $value;
    $enabled = $refused ? ($post['backup_enabled'] ?? null) === '1' : $settings->enabled;
    $destination = $field('backup_destination', $settings->destination);
    $when = static fn (mixed $at): string => gmdate('M j, Y H:i', (int) $at) . ' UTC';
    $kinds = [
        BackupStore::SCHEDULED => 'daily',
        BackupStore::MANUAL => 'by hand',
        BackupStore::UPGRADE => 'before an upgrade',
    ];
    $storedPill = '<span class="p202-pill p202-pill--good">Stored</span>';
    $input = static function (
        string $name,
        string $label,
        string $value,
        string $help,
        string $placeholder = ''
    ) use (
        $e,
        $errors
    ): void {
        ?>
        <label class="form-label" for="<?php echo $e($name); ?>"><?php echo $e($label); ?></label>
        <input type="text" class="form-control<?php echo p202_account_invalid($errors, $name); ?>"
            id="<?php echo $e($name); ?>" name="<?php echo $e($name); ?>" autocomplete="off" spellcheck="false"
            placeholder="<?php echo $e($placeholder); ?>" value="<?php echo $e($value); ?>">
        <?php echo p202_account_field_error($errors, $name); ?>
        <?php if ($help !== '') { ?>
            <div class="form-text"><?php echo $e($help); ?></div>
        <?php }
    };
    ?>
    <section class="p202-panel" id="backups">
        <div class="p202-panel__head">
            <h2 class="p202-panel__title">Backups</h2>
            <span class="p202-pill<?php echo $settings->enabled ? ' p202-pill--good' : ' p202-pill--warn'; ?>"><?php
                echo $settings->enabled ? 'Daily' : 'Off'; ?></span>
        </div>
        <div class="p202-panel__body">
            <p class="text-secondary">The whole database, encrypted on this server before it is stored. The 1-click
                upgrade makes one first, whether or not the daily backup is on. Restore with
                <code>php bin/p202-backup restore</code> on the server.</p>

            <?php if ($keyError !== null) { ?>
                <?php echo p202_flash('bad', $keyError); ?>
            <?php } elseif ($key !== null) { ?>
                <div class="p202-strip mb-3">
                    <div class="p202-strip__row">
                        <span class="p202-strip__label">Backup key</span>
                        <span class="p202-strip__value" id="backup-key"><?php
                            echo $e($key->id() . ', from ' . $key->source); ?></span>
                    </div>
                </div>
                <?php if ($settings->copiedKeyId !== $key->id()) { ?>
                    <?php echo p202_flash('warn', 'Copy the backup key off this server now, to a password manager or'
                        . ' anywhere that is not where the backups go. If this server is lost and you have no copy,'
                        . ' no backup opens.'); ?>
                    <form method="post" class="mb-3" action="<?php echo $e($self . '#backups'); ?>">
                        <?php echo p202_account_token_field(); ?>
                        <input type="hidden" name="backup_action" value="copied">
                        <input type="hidden" name="backup_key_id" value="<?php echo $e($key->id()); ?>">
                        <button class="btn btn-secondary btn-sm" type="submit">I have a copy of the key</button>
                    </form>
                <?php } ?>
            <?php } ?>

            <form method="post" action="<?php echo $e($self . '#backups'); ?>">
                <?php echo p202_account_token_field(); ?>
                <?php echo p202_account_shown_field('backups', $shown); ?>
                <input type="hidden" name="backup_action" value="save">
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" value="1" id="backup_enabled"
                        name="backup_enabled"<?php
                        echo $enabled ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="backup_enabled">Back up the database every day</label>
                    <?php echo p202_account_field_error($errors, 'backup_enabled'); ?>
                </div>
                <label class="form-label" for="backup_destination">Keep backups in</label>
                <select class="form-select<?php echo p202_account_invalid($errors, 'backup_destination'); ?>"
                    id="backup_destination" name="backup_destination">
                    <?php if (!in_array($destination, [Destination::LOCAL, Destination::S3], true)) { ?>
                        <option value="<?php echo $e($destination); ?>" selected><?php
                            echo $e($destination); ?> (not known)</option>
                    <?php } ?>
                    <option value="<?php echo Destination::S3; ?>"<?php
                        echo $destination === Destination::S3 ? ' selected' : ''; ?>>S3-compatible storage</option>
                    <option value="<?php echo Destination::LOCAL; ?>"<?php
                        echo $destination === Destination::LOCAL ? ' selected' : ''; ?>>A directory on this
                        server</option>
                </select>
                <?php echo p202_account_field_error($errors, 'backup_destination'); ?>
                <div class="form-text">A backup on this server is lost with the server. It is enough to undo an
                    upgrade, and not enough for anything else.</div>

                <details class="p202-disclosure mt-3"<?php echo $destination === Destination::S3 ? ' open' : ''; ?>>
                    <summary>S3-compatible storage
                        <span class="p202-disclosure__hint">Amazon S3, Cloudflare R2, Backblaze B2, MinIO</span>
                    </summary>
                    <div class="p202-disclosure__body">
                        <div class="row g-3">
                            <div class="col-12 col-md-8">
                                <?php
                                $input(
                                    'backup_s3_endpoint',
                                    'Endpoint',
                                    $field('backup_s3_endpoint', $settings->endpoint),
                                    '',
                                    'https://s3.us-east-1.amazonaws.com'
                                );
                                ?>
                            </div>
                            <div class="col-12 col-md-4">
                                <?php
                                $input(
                                    'backup_s3_region',
                                    'Region',
                                    $field('backup_s3_region', $settings->region),
                                    '',
                                    'us-east-1'
                                );
                                ?>
                            </div>
                            <div class="col-12 col-md-6">
                                <?php
                                $input(
                                    'backup_s3_bucket',
                                    'Bucket',
                                    $field('backup_s3_bucket', $settings->bucket),
                                    ''
                                );
                                ?>
                            </div>
                            <div class="col-12 col-md-6">
                                <?php
                                $input(
                                    'backup_s3_prefix',
                                    'Folder (optional)',
                                    $field('backup_s3_prefix', $settings->prefix),
                                    '',
                                    'prosper202/'
                                );
                                ?>
                            </div>
                            <?php foreach (['access' => 'Access key', 'secret' => 'Secret key'] as $which => $label) {
                                $name = 'backup_s3_' . $which . '_key'; ?>
                                <div class="col-12 col-md-6">
                                    <label class="form-label" for="<?php echo $name; ?>"><?php echo $label; ?>
                                        <?php echo $stored[$which] !== null ? $storedPill : ''; ?></label>
                                    <input type="password"
                                        class="form-control<?php echo p202_account_invalid($errors, $name); ?>"
                                        id="<?php echo $name; ?>" name="<?php echo $name; ?>"
                                        autocomplete="new-password"
                                        spellcheck="false" placeholder="<?php echo $stored[$which] !== null
                                            ? 'stored; type a new one to replace it' : ''; ?>">
                                    <?php echo p202_account_field_error($errors, $name); ?>
                                </div>
                            <?php } ?>
                        </div>
                        <div class="form-text">Both keys are sealed on this server and never shown again. Use a key
                            that can only read, write and delete in this bucket.</div>
                    </div>
                </details>

                <?php $advanced = array_intersect_key(
                    $errors,
                    ['backup_directory' => 1, 'backup_hour' => 1, 'backup_keep' => 1]
                ) !== []; ?>
                <details class="p202-disclosure mt-3"<?php echo $advanced ? ' open' : ''; ?>>
                    <summary>Advanced
                        <span class="p202-disclosure__hint">the hour, how many to keep, the directory</span></summary>
                    <div class="p202-disclosure__body">
                        <div class="row g-3">
                            <div class="col-6 col-md-3">
                                <?php
                                $input(
                                    'backup_hour',
                                    'Hour (UTC)',
                                    $field('backup_hour', (string) $settings->hour),
                                    '0 to 23'
                                );
                                ?>
                            </div>
                            <div class="col-6 col-md-3">
                                <?php
                                $input(
                                    'backup_keep',
                                    'Keep the last',
                                    $field('backup_keep', (string) $settings->keep),
                                    'of each kind: daily, by hand, before an upgrade'
                                );
                                ?>
                            </div>
                            <div class="col-12 col-md-6">
                                <?php
                                $input(
                                    'backup_directory',
                                    'Directory on this server',
                                    $field('backup_directory', $settings->directory),
                                    'Outside the web root is best. Empty: the one shown.',
                                    LocalDestination::defaultDirectory()
                                );
                                ?>
                            </div>
                        </div>
                    </div>
                </details>
                <div class="p202-toolbar mt-3">
                    <button class="btn btn-primary btn-sm" type="submit">Save</button>
                </div>
            </form>
            <form method="post" class="mt-2" action="<?php echo $e($self . '#backups'); ?>">
                <?php echo p202_account_token_field(); ?>
                <input type="hidden" name="backup_action" value="now">
                <button class="btn btn-secondary btn-sm" type="submit"<?php
                    echo $running || $settings->requestedAt !== null ? ' disabled' : ''; ?>><?php echo match (true) {
                        $running => 'A backup is running',
                        $settings->requestedAt !== null => 'Waiting for the cron job',
                        default => 'Back up now',
                    }; ?></button>
            </form>

            <?php if ($runs !== []) { ?>
                <div class="p202-table-wrap mt-3">
                    <table class="table p202-table" id="backup-runs">
                        <thead><tr><th>Started</th><th>Made</th><th>Result</th><th>Where, or why not</th></tr></thead>
                        <tbody>
                        <?php foreach ($runs as $run) { ?>
                            <?php [$pill, $word, $detail] = p202_backups_run($run, $running); ?>
                            <tr>
                                <td><?php echo $e($when($run['started_at'])); ?></td>
                                <td><?php echo $e($kinds[$run['kind']] ?? $run['kind']); ?></td>
                                <td><span class="p202-pill p202-pill--<?php echo $pill; ?>"><?php
                                    echo $word; ?></span></td>
                                <td class="text-break"><?php echo $e($detail); ?></td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
    </section>
    <?php
}
