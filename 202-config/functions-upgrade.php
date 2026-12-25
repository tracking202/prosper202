<?php

declare(strict_types=1);

// Include DataEngine class if not already loaded
if (!class_exists('DataEngine')) {
    include_once(__DIR__ . '/class-dataengine.php');
}

// p202FailedQueryMessage() and p202RedactedStatement(), for a failed statement's log line.
require_once __DIR__ . '/mysql-error-args.php';

if (!defined('_UPGRADE_ALREADY_APPLIED')) {
    /**
     * Errors a re-run of an applied step answers, which the steps rely on being
     * quiet: the table, column or key is already there (1050, 1060, 1061, 1068),
     * or the one dropped already gone (1091).
     */
    define('_UPGRADE_ALREADY_APPLIED', [1050, 1060, 1061, 1068, 1091]);
}

if (!function_exists('_upgrade_note')) {
    /**
     * Something the upgrade could not do: logged, and kept for the page that
     * ran it (UPGRADE::failures()). $shown may be read by a signed-out
     * visitor of the upgrade page, so it holds the code's own words and
     * table names only; an exception's message goes in $logOnly.
     */
    function _upgrade_note(string $shown, string $logOnly = ''): void
    {
        error_log('Prosper202 upgrade: ' . $shown . $logOnly);
        UPGRADE::noteFailure($shown);
    }

    /**
     * The stored version for a page drawn after the upgrade answered false:
     * null when the database cannot say (the connection was lost), which the
     * page then says, instead of failing on the read.
     */
    function _upgrade_stored_version_or_null(): ?string
    {
        try {
            return (string) PROSPER202::prosper202_version();
        } catch (\Throwable $e) {
            error_log('Prosper202 upgrade page: the stored version could not be read after the upgrade stopped: '
                . p202FailedQueryMessage((int) $e->getCode(), $e->getMessage()));

            return null;
        }
    }

    /**
     * A failed statement for the upgrade page: redacted as its log line is,
     * without the database's name, and the statement cut to what names it.
     */
    function _upgrade_shown_statement_failure(int $errno, string $error, string $sql): string
    {
        $message = $errno === 1049 ? 'Unknown database' : p202FailedQueryMessage($errno, $error);
        $message = (string) preg_replace(
            ["/'[^'.`]+\\.([^'.]+)'/", '/`[^`]+`\.(`[^`]+`)/'],
            ["'$1'", '$1'],
            $message
        );

        return 'a statement failed [errno ' . $errno . ']: ' . $message . ' | ' . p202RedactedStatement($sql, 110);
    }
}

if (!function_exists('_upgrade_query_run')) {
    /**
     * Testable core of the upgrade query runner. Kept free of globals, real sleeps
     * and _die() so the retry/classification logic can be unit-tested: the caller
     * supplies the connection, the backoff sleeper, and the "give up" handler.
     *
     * Retries transient lock-wait (1205) / deadlock (1213) errors — for those the
     * statement provably did not apply, so re-running the identical SQL is safe even
     * when it isn't idempotent. Every other outcome preserves _mysqli_query()'s
     * contract exactly (the mysqli_result, or false). A transient error that never
     * clears hands off to $onExhausted instead of silently skipping a step.
     *
     * @param  object   $conn        anything exposing query(), ->errno and ->error (a mysqli in production)
     * @param  string   $sql
     * @param  callable $sleeper     fn(int $seconds): void — invoked with the backoff before each retry
     * @param  callable $onExhausted fn(int $errno, string $error): mixed — invoked when a transient error never clears
     * @param  int      $maxAttempts total attempts (1 + retries)
     * @return \mysqli_result|bool|mixed
     */
    function _upgrade_query_run($conn, string $sql, callable $sleeper, callable $onExhausted, int $maxAttempts = 4)
    {
        $maxAttempts    = max(1, $maxAttempts); // always make at least one attempt
        $transientCodes = [1205, 1213];         // lock wait timeout, deadlock

        for ($attempt = 1; ; $attempt++) {
            $errno = 0;
            $error = '';

            try {
                if ($conn instanceof \mysqli) {
                    \Prosper202\Edge\ConfigChanges::beforeQuery($conn, $sql);
                }
                $result = $conn->query($sql);
                if ($result !== false) {
                    return $result;
                }
            } catch (\mysqli_sql_exception $e) {
                // Covers environments that also enable MYSQLI_REPORT_ERROR.
                $errno  = (int) $e->getCode();
                $error  = $e->getMessage();
            }

            if ($errno === 0) {
                $errno = (int) $conn->errno;
                $error = (string) $conn->error;
            }

            $isTransient = in_array($errno, $transientCodes, true);

            // Transient with attempts left: back off and re-run the same statement.
            if ($isTransient && $attempt < $maxAttempts) {
                error_log('Prosper202 upgrade: transient DB error ' . $errno . ' (' . $error
                    . '); retry ' . $attempt . ' of ' . ($maxAttempts - 1));
                $sleeper(2 ** ($attempt - 1)); // 1s, 2s, 4s
                continue;
            }

            // Transient but exhausted: hand off to the caller to stop loudly.
            if ($isTransient) {
                return $onExhausted($errno, $error);
            }

            // Non-transient failure: preserve _mysqli_query()'s legacy contract so the
            // upgrade's "ignore already-applied" steps behave exactly as before. Every
            // other failure is logged with its errno, message and statement, redacted.
            if (!in_array($errno, _UPGRADE_ALREADY_APPLIED, true)) {
                error_log('Prosper202 upgrade: statement failed [errno ' . $errno . ']: '
                    . p202FailedQueryMessage($errno, $error) . ' | ' . p202RedactedStatement($sql));
                UPGRADE::noteFailure(_upgrade_shown_statement_failure($errno, $error, $sql));
            }
            return false;
        }
    }
}

if (!function_exists('_upgrade_query')) {
    /**
     * Resilient query runner for the upgrade path.
     *
     * Runs the same global-$db query that _mysqli_query() does, but transparently
     * retries transient lock-wait (1205) / deadlock (1213) errors — the failures a
     * live, loaded server produces mid-migration — with exponential backoff. A
     * transient error that never clears stops with a clear, resumable message
     * instead of silently skipping a migration step; every other outcome preserves
     * _mysqli_query()'s contract exactly (the mysqli_result, or false).
     *
     * Only autocommit statements flow through here: the one upgrade step
     * that calls Connection::transaction(), the one place a transaction
     * begins (TransactionsBeginOnlyInConnectionTest), is the PurLink
     * carry-over, which runs no _upgrade_query() inside one, so a
     * per-statement retry never runs inside one.
     *
     * @param  string|mixed $sql
     * @return \mysqli_result|bool
     */
    function _upgrade_query($sql)
    {
        global $db;

        $conn = ($db instanceof \mysqli) ? $db : $db->getConnection();

        return _upgrade_query_run(
            $conn,
            (string) $sql,
            static function (int $seconds): void {
                sleep($seconds);
            },
            static function (int $errno, string $error) {
                // Transient error that never cleared: the server stayed locked. Stop
                // loudly — the upgrade resumes (IF [NOT] EXISTS / existence guards) on
                // re-run. The errno/error go only to the log, never to the user.
                error_log('Prosper202 upgrade: persistent transient DB error ' . $errno . ': ' . $error);
                _die("<h6>Upgrade paused</h6>
                    <small>The database stayed locked after several retries, which usually means the server is busy right now. Please re-run the upgrade in a few minutes — it resumes where it left off. <a href='" . get_absolute_url() . "202-login.php'>Back to login</a></small>");
            }
        );
    }
}

if (!function_exists('_upgrade_edge_partitions')) {
    /**
     * The tables partitioned by click_id get the partitions a new install
     * gives the edge's click ids (PartitionStrategy::splitAtEdge()), cut
     * from their last one. A table that is not partitioned, or has them, is
     * left as it is.
     *
     * The split copies the rows of the last partition, and no click can be
     * written to the table while it does: 22 s for 3 million rows of
     * 202_clicks_advance, 18 s for 202_clicks_record, 0.05 s for an empty
     * one (MariaDB 10.11, a loaded 4-core machine). That partition is empty until the
     * install has given out 50 million ids; one estimated to hold more than
     * $mostRows is left for the operator to split when
     * clicks can wait, with the statement in the log: only an install that
     * sets up an edge gains from it, and its edge clicks are stored in the
     * last partition until then.
     *
     * @return bool false when a table could not be read or split
     */
    function _upgrade_edge_partitions(int $mostRows = 1000000): bool
    {
        $ok = true;
        foreach (\Prosper202\Database\Schema\PartitionStrategy::getRangePartitionTables() as $config) {
            if ($config['column'] !== 'click_id') {
                continue;
            }
            $table = $config['table'];
            // How it is partitioned is compared here: MySQL 8 refuses to compare PARTITION_METHOD with a
            // string on a server set to utf8_unicode_ci (errno 1267).
            $read = _upgrade_query('SELECT PARTITION_NAME AS name, PARTITION_DESCRIPTION AS below, TABLE_ROWS AS held,'
                . ' PARTITION_METHOD AS method, PARTITION_EXPRESSION AS cut_by'
                . ' FROM INFORMATION_SCHEMA.PARTITIONS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'' . $table . '\''
                . ' ORDER BY PARTITION_ORDINAL_POSITION');
            if (!$read instanceof \mysqli_result) {
                _upgrade_note('could not read the partitions of ' . $table . '; the 1.9.82 upgrade will retry.');
                $ok = false;
                continue;
            }
            $partitions = array_filter(
                $read->fetch_all(MYSQLI_ASSOC),
                static fn (array $row): bool => $row['method'] === 'RANGE' && trim((string) $row['cut_by'], '`') === 'click_id'
            );
            $last = array_pop($partitions);
            $below = $partitions === [] ? '0' : (string) $partitions[count($partitions) - 1]['below'];
            // The boundary before the last is past the edge's first id once the table is split.
            if ($last === null || $last['below'] !== 'MAXVALUE' || \Prosper202\Click\ClickId::isEdge((int) $below)) {
                continue;
            }
            $split = \Prosper202\Database\Schema\PartitionStrategy::splitAtEdge($table, (string) $last['name']);
            if ((int) $last['held'] > $mostRows) {
                error_log('Prosper202 upgrade: ' . $table . ' keeps one partition for the click ids past '
                    . $below . ', about ' . (int) $last['held'] . ' rows. Splitting it copies them and holds clicks back'
                    . ' meanwhile, so it was not done. If you set up an edge, run this when clicks can wait: ' . $split);
                continue;
            }
            if (_upgrade_query($split) === false) {
                _upgrade_note('could not give ' . $table . ' its partitions for edge clicks; the 1.9.82 upgrade will retry.');
                $ok = false;
            }
        }

        return $ok;
    }
}

if (!function_exists('_upgrade_openai_pixel_type')) {
    /**
     * The ChatGPT Ads Pixel traffic source pixel type at its id, 7
     * (Prosper202\Conversion\OpenAiPixelId), for the 1.9.81 rung. A row
     * already at 7 under another name is not taken for it: the step fails,
     * named, rather than firing ChatGPT Ads events for that type's pixels.
     */
    function _upgrade_openai_pixel_type(): bool
    {
        if (_upgrade_query(\Prosper202\Conversion\OpenAiPixelId::seedStatement()) === false) {
            _upgrade_note('the ChatGPT Ads Pixel type could not be added to 202_pixel_types.');

            return false;
        }
        $read = _upgrade_query(\Prosper202\Conversion\OpenAiPixelId::seededSql());
        if (!$read instanceof \mysqli_result) {
            _upgrade_note('202_pixel_types could not be read back after adding the ChatGPT Ads Pixel type.');

            return false;
        }
        $row = $read->fetch_assoc();
        if (!\Prosper202\Conversion\OpenAiPixelId::seededAsExpected($row['pixel_type'] ?? null)) {
            _upgrade_note('202_pixel_types holds another type at id ' . \Prosper202\Conversion\OpenAiPixelId::PIXEL_TYPE
                . ', where 1.9.81 puts the ChatGPT Ads Pixel; rename or move that row, then run the upgrade again.');

            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_seed_bot202_facebook_pixel_lookups')) {
    /**
     * The Bot202 Facebook Pixel Assistant's lookup rows, as DataSeeder
     * writes them on a fresh install, for the 1.9.80 rung; rows already
     * there are kept. Logged, never fatal: the assistant reads its ids from
     * FacebookPixelAssistantSettings, not from these rows.
     */
    function _upgrade_seed_bot202_facebook_pixel_lookups(): void
    {
        foreach (\Prosper202\Setup\FacebookPixelAssistantSettings::seedStatements() as $sql) {
            if (_upgrade_query($sql) === false) {
                _upgrade_note('a Bot202 Facebook Pixel Assistant lookup row could not be written.');
            }
        }
    }
}

if (!function_exists('_upgrade_complete_landing_page_urls')) {
    /**
     * Landing page URLs stored without a scheme take https://
     * (Prosper202\Setup\LandingPageUrlRepair), for the 1.9.80 rung. Best
     * effort: a failure is logged and never stops the upgrade, and a URL
     * left as it was is completed when its page is next saved.
     */
    function _upgrade_complete_landing_page_urls(): void
    {
        global $db;

        try {
            $conn = ($db instanceof \mysqli) ? $db : $db->getConnection();
            \Prosper202\Setup\LandingPageUrlRepair::run(new \Prosper202\Database\Connection($conn));
        } catch (\Throwable $e) {
            _upgrade_note(
                'landing page URLs stored without a scheme could not be completed',
                ': ' . $e->getMessage()
            );
        }
    }
}

if (!function_exists('_upgrade_trim_rotator_criteria')) {
    /**
     * Redirector criterion values stored untrimmed, or with `all` in another
     * case, rewritten as the writers store them (Prosper202\Rotator\
     * CriterionRepair), for the 1.9.81 rung. Each rewrite is logged by the
     * repair. Best effort: the redirects already read such a value as meant,
     * so a failure is noted and never stops the upgrade.
     */
    function _upgrade_trim_rotator_criteria(): void
    {
        global $db;

        try {
            $conn = ($db instanceof \mysqli) ? $db : $db->getConnection();
            \Prosper202\Rotator\CriterionRepair::run(new \Prosper202\Database\Connection($conn));
        } catch (\Throwable $e) {
            _upgrade_note(
                'redirector criterion values stored untrimmed could not be rewritten',
                ': ' . $e->getMessage()
            );
        }
    }
}

if (!function_exists('_upgrade_seed_licence_answers')) {
    /**
     * Copy the licence answers cached on disk within the grace period into
     * 202_licence_answers (ShellAccessCache::seedAnswers()), for the 1.9.79
     * rung. Best effort: a failure is logged and never stops the upgrade.
     */
    function _upgrade_seed_licence_answers(): void
    {
        global $db;

        try {
            $conn = ($db instanceof \mysqli) ? $db : $db->getConnection();
            $answers = new \Prosper202\License\MysqlLicenceAnswerStore($conn);
            \Prosper202\License\ShellAccessCache::seedAnswers($answers);
        } catch (\Throwable $e) {
            _upgrade_note('the cached licence answers could not be copied', ': ' . $e->getMessage());
        }
    }

    /**
     * Hash the API keys still stored whole (ApiKeyStore::hashStoredKeys()),
     * and convert a label column that cannot hold every name
     * (ApiKeyStore::widenLabel()), for the 1.9.80 rung. False when a key is
     * left whole or the column unconverted.
     */
    function _upgrade_hash_api_keys(): bool
    {
        global $db;

        try {
            $conn = ($db instanceof \mysqli) ? $db : $db->getConnection();
            // Both run, so one failure does not hide the other.
            $named = \Prosper202\User\ApiKeyStore::widenLabel($conn);
            return \Prosper202\User\ApiKeyStore::hashStoredKeys($conn) && $named;
        } catch (\Throwable $e) {
            _upgrade_note('the API keys could not be hashed', ': ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('_upgrade_shopify_secret_into_store')) {
    /**
     * The Shopify webhook secret leaves 202_users_pref for the sealed
     * integration secrets store (Prosper202\Security\IntegrationSecretStore):
     * every account's value moved and read back in one transaction
     * (PreferenceSecretMigration), then the plaintext column dropped. It
     * makes the store's tables itself, as it runs before the step's
     * reconcile, which converges them after. A database that never had the
     * column (upgraded from a tag before 1.9.80) has nothing to move. Any
     * failure keeps the column and answers false, so the version stays and
     * the next run retries; a run after a failed drop moves nothing twice.
     */
    function _upgrade_shopify_secret_into_store(): bool
    {
        global $db;

        foreach ([
            \Prosper202\Database\Tables\SecretTables::integrationSecrets(),
            \Prosper202\Database\Tables\SecretTables::integrationSecretEvents(),
        ] as $definition) {
            if (_upgrade_query($definition->createStatement) === false) {
                _upgrade_note('could not create ' . $definition->tableName . ' for the Shopify webhook secrets; they move on the next run.');
                return false;
            }
        }

        $column = _upgrade_query("SHOW COLUMNS FROM `202_users_pref` LIKE 'shopify\\_webhook\\_secret'");
        if (!$column instanceof \mysqli_result) {
            _upgrade_note('could not read whether 202_users_pref still holds the Shopify webhook secret; it moves on the next run.');
            return false;
        }
        $present = $column->num_rows > 0;
        $column->free();
        if (!$present) {
            return true;
        }
        try {
            $conn = new \Prosper202\Database\Connection(($db instanceof \mysqli) ? $db : $db->getConnection());
            $counts = \Prosper202\Security\PreferenceSecretMigration::move(
                $conn,
                new \Prosper202\Security\IntegrationSecretStore($conn),
                'shopify_webhook_secret',
                \Prosper202\PaymentNotification\Shopify\ShopifyWebhookSecret::NAME,
                time()
            );
        } catch (\Throwable $e) {
            _upgrade_note('the Shopify webhook secrets could not be moved into the encrypted store; none was, and the'
                . ' next run retries', ': ' . $e->getMessage());
            return false;
        }
        if ($counts['kept'] > 0) {
            error_log('Prosper202 upgrade: ' . $counts['kept'] . ' account(s) already had a Shopify webhook secret in the'
                . ' encrypted store, saved after this code was deployed; that one is kept.');
        }
        if (_upgrade_query('ALTER TABLE `202_users_pref` DROP COLUMN `shopify_webhook_secret`') === false) {
            _upgrade_note('the Shopify webhook secrets were moved into the encrypted store, but their plaintext column'
                . ' could not be dropped; the next run drops it.');
            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_drop_revcontent_credentials')) {
    /**
     * 1.9.82 drops the RevContent id and secret from 202_users_pref: the
     * push that used them is gone, and nothing reads or writes them. False
     * leaves the version, so the next run drops what is left.
     */
    function _upgrade_drop_revcontent_credentials(): bool
    {
        $columns = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_users_pref`', 'Field', 'Null');
        if ($columns === null) {
            _upgrade_note('could not read whether 202_users_pref still holds the RevContent credentials; they are dropped on the next run.');
            return false;
        }
        $left = array_intersect(['revcontent_user_id', 'revcontent_user_secret'], array_keys($columns));
        if ($left === []) {
            return true;
        }
        if (_upgrade_query('ALTER TABLE `202_users_pref` DROP COLUMN `' . implode('`, DROP COLUMN `', $left) . '`') === false) {
            _upgrade_note('the unused RevContent credentials could not be dropped from 202_users_pref; the next run drops them.');
            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_purlink_carryover')) {
    /**
     * Paid 1.9.56's pending PurLink click-outs, carried into the PurLink
     * tables (Prosper202\Click\PurLinkPaidCarryOver) so the postbacks of
     * clicks still in flight convert. It makes 202_purlink_exit_order itself,
     * as it runs before the step's reconcile. 202_clicks_purlink is left in place.
     * No such table (a free install, or a paid one whose CREATE the server
     * refused for its charset clause) is nothing to do. What was skipped is
     * counted on a line of its own, which is not a failure.
     */
    function _upgrade_purlink_carryover(): bool
    {
        global $db;

        $table = _upgrade_query("SHOW TABLES LIKE '202\\_clicks\\_purlink'");
        if (!$table instanceof \mysqli_result) {
            _upgrade_note('could not read whether 202_clicks_purlink exists; its pending PurLink'
                . ' clicks will be carried over on the next run.');
            return false;
        }
        $exists = $table->num_rows > 0;
        $table->free();
        if (!$exists) {
            return true;
        }
        // CREATE TABLE IF NOT EXISTS; the step's reconcile converges it after.
        if (_upgrade_query(\Prosper202\Database\Tables\ClickTables::purLinkExitOrder()->createStatement) === false) {
            _upgrade_note('could not create 202_purlink_exit_order for the paid PurLink clicks;'
                . ' they will be carried over on the next run.');
            return false;
        }
        try {
            $conn = new \Prosper202\Database\Connection(($db instanceof \mysqli) ? $db : $db->getConnection());
            $counts = (new \Prosper202\Click\PurLinkPaidCarryOver($conn))->carry(time());
        } catch (\Throwable $e) {
            _upgrade_note('the pending PurLink clicks of paid 1.9.56 (202_clicks_purlink) could not'
                . ' all be carried over', ': ' . $e->getMessage());
            return false;
        }
        if (isset($counts['unknown_shape'])) {
            error_log('Prosper202 PurLink carry-over: 202_clicks_purlink does not have paid 1.9.56\'s columns;'
                . ' nothing carried. The table is left in place.');
        } elseif ($counts !== []) {
            $carried = $counts['carried'] ?? 0;
            unset($counts['carried']);
            $skipped = [];
            foreach ($counts as $why => $rows) {
                $skipped[] = "$why $rows";
            }
            error_log('Prosper202 PurLink carry-over: ' . $carried . ' pending click(s) of 202_clicks_purlink carried'
                . ($skipped === [] ? '' : '; skipped ' . array_sum($counts) . ' row(s): ' . implode(', ', $skipped))
                . '. The table is left in place.');
        }

        return true;
    }
}

if (!function_exists('_upgrade_conversion_ledger_columns')) {
    /**
     * The ledger columns _upgrade_conversion_ledger() adds to
     * 202_conversion_logs, in the order it adds them. ConversionTables
     * declares them in the same order after customer_id, so an upgraded
     * table and a fresh one list them alike. dedupe_key is added nullable
     * here and made NOT NULL once every row holds a key. match_method came
     * with 1.9.79, last, so a table any earlier step made gets it here too,
     * every row it holds reading 'unknown'.
     *
     * @return array<int, array{0: string, 1: string}> [column, definition]
     */
    function _upgrade_conversion_ledger_columns(): array
    {
        return [
            ['source', "`source` varchar(32) NOT NULL DEFAULT ''"],
            ['source_ref', '`source_ref` varchar(255) DEFAULT NULL'],
            ['event_name', '`event_name` varchar(255) DEFAULT NULL'],
            ['payable', "`payable` tinyint(1) NOT NULL DEFAULT '1'"],
            ['reverses_conv_id', '`reverses_conv_id` int(11) unsigned DEFAULT NULL'],
            ['superseded_by', '`superseded_by` int(11) unsigned DEFAULT NULL'],
            ['superseded_reason', '`superseded_reason` varchar(16) DEFAULT NULL'],
            ['dedupe_key', '`dedupe_key` varchar(320) COLLATE utf8mb4_bin DEFAULT NULL'],
            ['match_method', "`match_method` varchar(16) NOT NULL DEFAULT 'unknown'"],
        ];
    }
}

if (!function_exists('_upgrade_currency_history_start')) {
    /**
     * Where each account's currency history begins, for the 1.9.80 rung:
     * one 'upgrade' row (202_currency_changes) holding the account's
     * currency now, since nothing recorded what it was before. A conversion
     * recorded later on a click from before it then takes that currency as
     * a guess the owner can correct (RowCurrency::inForceAt()), never as a
     * fact. Makes the table as UserTables declares it, so the reconcile
     * finds it done; an account that already has its row is left alone, so
     * a re-run adds nothing.
     */
    function _upgrade_currency_history_start(): bool
    {
        if (_upgrade_query(\Prosper202\Database\Tables\UserTables::currencyChanges()->createStatement) === false) {
            _upgrade_note('could not make 202_currency_changes; the currency history step will retry.');
            return false;
        }
        $prefs = _upgrade_query('SELECT p.`user_id`, p.`user_account_currency` FROM `202_users_pref` p'
            . " WHERE NOT EXISTS (SELECT 1 FROM `202_currency_changes` c WHERE c.`user_id` = p.`user_id` AND c.`kind` = 'upgrade')");
        if (!$prefs instanceof \mysqli_result) {
            _upgrade_note('could not read the accounts\' currencies; the currency history step will retry.');
            return false;
        }
        $rows = [];
        $now = time();
        while (($row = $prefs->fetch_row()) !== null && $row !== false) {
            $currency = \Api\V3\Controllers\UsersController::normalizeCurrency($row[1]);
            $rows[] = '(' . (int) $row[0] . ', ' . $now . ", '" . $currency . "', '" . $currency . "', 'upgrade')";
        }
        $prefs->free();
        foreach (array_chunk($rows, 1000) as $chunk) {
            if (_upgrade_query('INSERT INTO `202_currency_changes` (`user_id`, `changed_at`, `from_currency`, `to_currency`, `kind`)'
                . ' VALUES ' . implode(', ', $chunk)) === false) {
                _upgrade_note('failed to record where the accounts\' currency history begins; the step will retry.');
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('_upgrade_publisher_grants')) {
    /**
     * The publishers each account's links may credit, for the 1.9.81 rung
     * (Prosper202\Click\PublisherCredit). Until 1.9.81 any active Publisher
     * of the install could be credited on the link of any account that may
     * grant one, so every such pair is granted here, and a link made before
     * the upgrade (a paid 1.9.56 one included) credits as it did; a pair
     * after it is granted by making a link for it in Get Links or giving the
     * user the Publisher role. A
     * switched-off user is granted too, as reactivating them credited again.
     * Filled under another name first, so a run that stops partway leaves no
     * empty table that a later one would take for finished. A table that
     * already holds grants is left alone, and on a database already stamped
     * 1.9.81 (PrereleaseRepair) so is an empty one: its grants were taken back.
     */
    function _upgrade_publisher_grants(): bool
    {
        $exists = _upgrade_query("SHOW TABLES LIKE '202\\_publisher\\_grants'");
        $stored = _upgrade_query('SELECT version FROM 202_version');
        if (!$exists instanceof \mysqli_result || !$stored instanceof \mysqli_result) {
            _upgrade_note('could not read whether 202_publisher_grants exists; the publisher grants step will retry.');
            return false;
        }
        $made = $exists->num_rows > 0;
        $exists->free();
        $climbing = ($stored->fetch_row()[0] ?? null) === '1.9.80';
        $stored->free();
        if ($made && !$climbing) {
            return true;
        }
        if ($made) {
            $held = _upgrade_query('SELECT 1 FROM `202_publisher_grants` LIMIT 1');
            if (!$held instanceof \mysqli_result) {
                _upgrade_note('could not read 202_publisher_grants; the publisher grants step will retry.');
                return false;
            }
            $seeded = $held->num_rows > 0;
            $held->free();
            if ($seeded) {
                return true;
            }
        }
        $create = \Prosper202\Database\Tables\UserTables::publisherGrants()->createStatement;
        if (_upgrade_query('DROP TABLE IF EXISTS `202_publisher_grants_new`') === false
            || _upgrade_query(str_replace('`202_publisher_grants`', '`202_publisher_grants_new`', $create)) === false) {
            _upgrade_note('could not make 202_publisher_grants; the publisher grants step will retry.');
            return false;
        }
        $granting = "SELECT 1 FROM `202_user_role` ur"
            . " INNER JOIN `202_role_permission` rp ON rp.`role_id` = ur.`role_id`"
            . " INNER JOIN `202_permissions` pm ON pm.`permission_id` = rp.`permission_id`"
            . " WHERE ur.`user_id` = o.`user_id` AND pm.`permission_description` = '"
            . \Prosper202\Click\PublisherCredit::GRANT_PERMISSION . "'";
        $publisher = 'SELECT 1 FROM `202_user_role` pr WHERE pr.`user_id` = p.`user_id` AND pr.`role_id` = '
            . \Prosper202\Click\PublisherCredit::PUBLISHER_ROLE_ID;
        $seed = 'INSERT INTO `202_publisher_grants_new` (`user_id`, `publisher_user_id`, `granted_at`)'
            . ' SELECT o.`user_id`, p.`user_id`, ' . time()
            . ' FROM `202_users` o INNER JOIN `202_users` p'
            . ' ON CAST(p.`install_hash` AS BINARY) = CAST(o.`install_hash` AS BINARY)'
            . ' AND p.`user_id` <> o.`user_id`'
            . " WHERE o.`install_hash` <> '' AND o.`user_deleted` = 0 AND p.`user_deleted` = 0"
            . " AND EXISTS ($granting) AND EXISTS ($publisher)"
            . ' ON DUPLICATE KEY UPDATE `granted_at` = `granted_at`';
        if (_upgrade_query($seed) === false) {
            _upgrade_note('failed to grant the publishers each account could credit before 1.9.81;'
                . ' the step will retry.');
            return false;
        }
        $placed = $made
            ? _upgrade_query('INSERT INTO `202_publisher_grants` (`user_id`, `publisher_user_id`, `granted_at`)'
                . ' SELECT `user_id`, `publisher_user_id`, `granted_at` FROM `202_publisher_grants_new`')
            : _upgrade_query('RENAME TABLE `202_publisher_grants_new` TO `202_publisher_grants`');
        if ($placed === false) {
            _upgrade_note('could not put 202_publisher_grants in place; the publisher grants step will retry.');
            return false;
        }
        if ($made && _upgrade_query('DROP TABLE `202_publisher_grants_new`') === false) {
            _upgrade_note('the publisher grants are in; their working table 202_publisher_grants_new could not be'
                . ' dropped and can be deleted by hand.');
        }

        return true;
    }
}

if (!function_exists('_upgrade_retire_hide_login')) {
    /**
     * Personal Settings' "Hide Ads On Login Screen" (hide_login) hid nothing:
     * the sign-in page has no signed-in user. Its rows show every ad, as
     * show_all says; the install's setting replaces it.
     */
    function _upgrade_retire_hide_login(): bool
    {
        $rewritten = _upgrade_query("UPDATE `202_users_pref` SET `user_pref_ad_settings` = 'show_all'"
            . " WHERE `user_pref_ad_settings` = 'hide_login'") !== false;
        if (!$rewritten) {
            _upgrade_note('could not rewrite the retired hide_login ad choice; the 1.9.81 upgrade will retry.');
        }

        return $rewritten;
    }
}

if (!function_exists('_upgrade_record_step')) {
    /** Record that this build's step finished here (PrereleaseRepair); unrecorded, the next run takes it again. */
    function _upgrade_record_step(): bool
    {
        try {
            \Prosper202\Database\PrereleaseRepair::record(DB::getInstance()->getConnection());
        } catch (\RuntimeException $e) {
            _upgrade_note('the finished upgrade could not be recorded, so the next run takes its last step again.', ' ' . $e->getMessage());

            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_campaign_currency_notice')) {
    /**
     * Mark, for the 1.9.80 rung, every campaign paid in another currency
     * than its account's (aff_campaign_foreign_payout <> 0), most of them
     * left so by a change of the account's currency. Before 1.9.80 a
     * postback's amount on such a campaign was recorded as sent; from 1.9.80
     * it is converted from the campaign's currency, as paid 1.9.56 did.
     * Personal settings lists the marked campaigns
     * (User\CampaignCurrencyNotice) so the owner can switch them to the
     * account's currency when their networks now report in it, or keep them.
     * The column is added as CampaignTables declares it. A re-run marks the
     * same campaigns: the rung runs only until the version is recorded,
     * before anyone can answer the notice.
     */
    function _upgrade_campaign_currency_notice(): bool
    {
        $columns = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_aff_campaigns`', 'Field', 'Null');
        if ($columns === null) {
            _upgrade_note('could not read the columns of 202_aff_campaigns; the campaign currency step will retry.');
            return false;
        }
        if (!array_key_exists('aff_campaign_currency_notice', $columns)
            && _upgrade_query("ALTER TABLE `202_aff_campaigns` ADD COLUMN `aff_campaign_currency_notice` tinyint(1) NOT NULL DEFAULT '0' AFTER `app_registration_id`") === false) {
            _upgrade_note('failed to add 202_aff_campaigns.aff_campaign_currency_notice; the campaign currency step will retry.');
            return false;
        }
        // A campaign saved before the field returned carries the column
        // default (USD) with no foreign payout. With a payout it is in the
        // account's currency, so it says so, as every save since writes it.
        // One paid by its postbacks' amounts (payout 0) cannot be told from
        // one an earlier change of currency left in the old one: on an
        // account that shows such a change (a campaign keeping a payout in
        // another currency, the backfill's sign) it keeps its currency and
        // is listed with the others, to be switched or kept; elsewhere it is
        // in the account's, as its amounts were recorded before.
        $supported = "'" . implode("', '", \Api\V3\Controllers\UsersController::SUPPORTED_CURRENCIES) . "'";
        $accountSql = "CASE WHEN UPPER(TRIM(p.`user_account_currency`)) IN ($supported) THEN UPPER(TRIM(p.`user_account_currency`)) ELSE 'USD' END";
        $changed = _upgrade_query('SELECT DISTINCT `user_id` FROM `202_aff_campaigns` WHERE `aff_campaign_foreign_payout` <> 0');
        if (!$changed instanceof \mysqli_result) {
            _upgrade_note('could not read which accounts changed their currency; the campaign currency step will retry.');
            return false;
        }
        $shows = [];
        while (($row = $changed->fetch_row()) !== null && $row !== false) {
            $shows[] = (int) $row[0];
        }
        $changed->free();
        // Every such campaign, but one paid by its postbacks' amounts on an account that shows a change.
        $kept = $shows === [] ? '' : ' AND (c.`aff_campaign_payout` <> 0 OR c.`user_id` NOT IN (' . implode(', ', $shows) . '))';
        if (_upgrade_query('UPDATE `202_aff_campaigns` c JOIN `202_users_pref` p ON p.`user_id` = c.`user_id`'
            . " SET c.`aff_campaign_currency` = $accountSql WHERE c.`aff_campaign_foreign_payout` = 0" . $kept) === false) {
            _upgrade_note('failed to give the campaigns in the account\'s currency that currency; the campaign currency step will retry.');
            return false;
        }
        if (_upgrade_query('UPDATE `202_aff_campaigns` c JOIN `202_users_pref` p ON p.`user_id` = c.`user_id`'
            . ' SET c.`aff_campaign_currency_notice` = 1 WHERE c.`aff_campaign_deleted` = 0'
            . " AND c.`aff_campaign_currency` <> $accountSql"
            . ' AND (c.`aff_campaign_foreign_payout` <> 0 OR c.`aff_campaign_payout` = 0)') === false) {
            _upgrade_note('failed to mark the campaigns paid in another currency; the campaign currency step will retry.');
            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_ledger_currency_backfill')) {
    /**
     * Add 202_conversion_logs' currency columns where they are missing, and
     * give the ledger rows that have no currency their account's, for the
     * 1.9.80 rung. It runs before the reconcile, which then adds the key
     * over the column: with the key there first, every row the backfill
     * writes moves an index entry too, and a range of 50,000 rows took 1.2 s
     * rather than 0.17 (measured on MySQL 8.0, where a million rows are then
     * about 4 s and the key 2). The columns are added as
     * ConversionTables declares them, after match_method, so the reconcile
     * finds nothing to add but the key.
     *
     * Nothing recorded which currency an amount was written in; every reader
     * labelled it with the account's at the time of reading. For an account
     * whose currency shows no sign of having changed, that is the currency
     * its rows were written in, and they take it. A change of currency
     * usually left a sign: it kept each campaign's payout as it was in
     * aff_campaign_foreign_payout (CurrencyChange). An account with such a
     * campaign, a deleted one too, may have counted in more than one
     * currency over its history, and which rows were written under which
     * cannot be known, so its rows keep '' (not recorded, RowCurrency): they
     * are shown without a currency, and Personal settings lets the owner say
     * which one they were. So does a row whose account has no preferences
     * row. The sign is not reliable either way, and nothing else recorded a
     * change: a change that cleared it is not seen (every campaign already
     * in the new currency, campaigns paid only by postback amounts with a
     * payout of 0, or none left), and those rows take the current currency;
     * one foreign-paid campaign with no change at all leaves the rows
     * unrecorded. So every row this labels is marked as labelled
     * (currency_basis, RowCurrency::BASIS_UPGRADE), and Personal settings
     * lets the owner say which currency the conversions before a date were
     * in, for those rows and the unrecorded ones (RowCurrency::recordBefore()).
     * From 1.9.80 a change of currency is recorded when it is made
     * (CurrencyChange::record()).
     *
     * Only rows with no currency are touched, so a re-run changes nothing
     * (0.05 s a range), and rows the new code wrote are left alone. In
     * primary-key ranges, as the ledger's own backfill is, so no write to an
     * old conversion waits for the whole table.
     */
    function _upgrade_ledger_currency_backfill(): bool
    {
        $columns = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_conversion_logs`', 'Field', 'Null');
        if ($columns === null) {
            _upgrade_note('could not read the columns of 202_conversion_logs; the ledger currency step will retry.');
            return false;
        }
        foreach ([
            ['currency', "`currency` char(3) NOT NULL DEFAULT '' AFTER `match_method`"],
            ['stated_amount', '`stated_amount` decimal(11,5) DEFAULT NULL AFTER `currency`'],
            ['stated_currency', '`stated_currency` char(3) DEFAULT NULL AFTER `stated_amount`'],
            ['currency_basis', "`currency_basis` tinyint(1) unsigned NOT NULL DEFAULT '0' AFTER `stated_currency`"],
        ] as [$column, $ddl]) {
            if (array_key_exists($column, $columns)) {
                continue;
            }
            if (_upgrade_query('ALTER TABLE `202_conversion_logs` ADD COLUMN ' . $ddl) === false) {
                _upgrade_note('failed to add 202_conversion_logs.' . $column . '; the ledger currency step will retry.');
                return false;
            }
        }

        $changed = _upgrade_query('SELECT DISTINCT `user_id` FROM `202_aff_campaigns` WHERE `aff_campaign_foreign_payout` <> 0');
        if (!$changed instanceof \mysqli_result) {
            _upgrade_note('could not read which accounts changed their currency;'
                . ' the ledger currency step will retry.');
            return false;
        }
        $skip = [];
        while (($row = $changed->fetch_row()) !== null && $row !== false) {
            $skip[(int) $row[0]] = true;
        }
        $changed->free();

        // Each account's currency as every page read it
        // (UsersController::normalizeCurrency()), and the accounts of each.
        $prefs = _upgrade_query('SELECT `user_id`, `user_account_currency` FROM `202_users_pref`');
        if (!$prefs instanceof \mysqli_result) {
            _upgrade_note('could not read the accounts\' currencies; the ledger currency step will retry.');
            return false;
        }
        $accounts = [];
        while (($row = $prefs->fetch_row()) !== null && $row !== false) {
            if (!isset($skip[(int) $row[0]])) {
                $accounts[\Api\V3\Controllers\UsersController::normalizeCurrency($row[1])][] = (int) $row[0];
            }
        }
        $prefs->free();
        if ($accounts === []) {
            return true;
        }

        $bounds = _upgrade_query('SELECT MIN(`conv_id`) AS lo, MAX(`conv_id`) AS hi FROM `202_conversion_logs`');
        $range = $bounds instanceof \mysqli_result ? $bounds->fetch_assoc() : null;
        if (!is_array($range)) {
            _upgrade_note('could not read the conv_id range of 202_conversion_logs;'
                . ' the ledger currency step will retry.');
            return false;
        }
        $bounds->free();
        if ($range['lo'] === null) {
            return true;
        }
        $hi = (int) $range['hi'];
        $chunk = 50000;
        $ranges = [];
        for ($from = (int) $range['lo']; $from <= $hi; $from += $chunk) {
            $ranges[] = ' AND `conv_id` BETWEEN ' . $from . ' AND ' . min($hi, $from + $chunk - 1);
        }
        // Rows written past the range read, by code that did not stamp them.
        $ranges[] = ' AND `conv_id` > ' . $hi;
        foreach ($ranges as $where) {
            foreach ($accounts as $currency => $users) {
                // A constant per statement, by primary-key range: a join to
                // the preferences took three times as long (0.58 s a range).
                $sql = "UPDATE `202_conversion_logs` SET `currency` = '" . $currency . "', `currency_basis` = "
                    . \Prosper202\Conversion\Ledger\RowCurrency::BASIS_UPGRADE . " WHERE `currency` = ''"
                    . ' AND `user_id` IN (' . implode(',', $users) . ')' . $where;
                if (_upgrade_query($sql) === false) {
                    _upgrade_note('failed to give the ledger rows their currency; the step will retry.');
                    return false;
                }
            }
        }

        return true;
    }
}

if (!function_exists('_upgrade_conversion_ledger_backfill_sql')) {
    /**
     * The one statement that gives every pre-ledger conversion row its
     * ledger values. It touches only rows that have no dedupe key yet, so a
     * re-run changes nothing.
     *
     * - source: from what the row carried, exactly as
     *   ConversionSource::fromLegacyRow() maps it (a test holds the two
     *   equal).
     * - dedupe_key: tx:<transaction_id> where the network sent an id,
     *   row:<conv_id> where it did not — each unique per click, because
     *   (click_id, transaction_id) was already unique, so nothing merges.
     * - superseded_reason = pre_ledger: the click's value was set by writes
     *   that left no row or overwrote each other, so these rows cannot be
     *   re-added into it. The first ledger write on such a click carries the
     *   cached value in as a legacy_baseline row instead
     *   (MysqlConversionLedger::ensureManaged()).
     */
    function _upgrade_conversion_ledger_backfill_sql(): string
    {
        return "UPDATE `202_conversion_logs` SET "
            . "`source` = CASE WHEN `pixel_type` = 1 THEN 'pixel' WHEN `pixel_type` = 2 THEN 'postback' "
            . "WHEN `pixel_type` = 3 THEN 'universal_pixel' WHEN `user_agent` = 'subid-upload' THEN 'subid_upload' "
            . "ELSE 'api' END, "
            . "`dedupe_key` = CASE WHEN `transaction_id` IS NOT NULL AND `transaction_id` <> '' "
            . "THEN CONCAT('tx:', `transaction_id`) ELSE CONCAT('row:', `conv_id`) END, "
            . "`superseded_reason` = 'pre_ledger' "
            . "WHERE `dedupe_key` IS NULL";
    }
}

if (!function_exists('_upgrade_conversion_ledger')) {
    /**
     * Turn an existing 202_conversion_logs into the ledger, and give
     * campaigns their payout mode.
     *
     * The schema reconciler cannot do this on its own: it would add
     * dedupe_key NOT NULL (every existing row gets '') and the UNIQUE
     * (click_id, dedupe_key) key in one pass, and the key fails on the
     * first click with two rows. So the steps run in the order the database
     * can accept, each one probed first so a re-run after a failure resumes
     * where it stopped:
     *
     *   1. add each missing ledger column (dedupe_key nullable);
     *   2. backfill the rows that have no dedupe key;
     *   3. make dedupe_key NOT NULL; make transaction_id and dedupe_key
     *      binary-collated (exact, case-sensitive comparison);
     *   4. add KEY click_transaction and UNIQUE uniq_click_dedupe, then drop
     *      the old UNIQUE (click_id, transaction_id) — a reversal carries the
     *      transaction id of the row it reverses, so the id cannot stay
     *      unique per click — and add KEY reverses_conv_id;
     *   5. add 202_aff_campaigns.payout_mode.
     *
     * Every probe is tri-state: a SHOW that fails stops the step (false, so
     * the version stays and the next run retries) rather than reading as
     * "missing" and emitting ALTERs against a table it could not see
     * (CLAUDE.md #1, #11).
     */
    function _upgrade_conversion_ledger(): bool
    {
        $columns = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_conversion_logs`', 'Field', 'Null');
        if ($columns === null) {
            _upgrade_note('could not read the columns of 202_conversion_logs; the ledger step will retry.');
            return false;
        }

        foreach (_upgrade_conversion_ledger_columns() as [$column, $ddl]) {
            if (array_key_exists($column, $columns)) {
                continue;
            }
            if (_upgrade_query('ALTER TABLE `202_conversion_logs` ADD COLUMN ' . $ddl) === false) {
                _upgrade_note('failed to add 202_conversion_logs.' . $column . '; the ledger step will retry.');
                return false;
            }
            $columns[$column] = 'YES';
        }

        // A dedupe_key that is already NOT NULL holds a key on every row, so
        // the backfill (rows with none) has nothing to touch: a later step
        // that reconciles this table again (1.9.79's match_method) is spared
        // a walk of every row.
        $backfilled = ($columns['dedupe_key'] ?? 'YES') === 'NO';

        // Backfill in primary-key ranges. One statement over the whole table
        // holds a row lock on every row it has passed until it commits, so a
        // write to an old conversion (a delete, a payout change) waited for
        // the whole scan: 47.5 s at 1M rows on MySQL 8, against a 50 s
        // innodb_lock_wait_timeout. A range of 50,000 commits in about a
        // second. Each range touches only rows with no key yet, so a re-run
        // resumes; the final pass takes rows written past the range read.
        if (!$backfilled) {
            $bounds = _upgrade_query('SELECT MIN(`conv_id`) AS lo, MAX(`conv_id`) AS hi FROM `202_conversion_logs`');
            $range = $bounds instanceof \mysqli_result ? $bounds->fetch_assoc() : null;
            if (!is_array($range)) {
                _upgrade_note('could not read the conv_id range of 202_conversion_logs;'
                    . ' the ledger step will retry.');
                return false;
            }
            $bounds->free();
            $hi = (int) ($range['hi'] ?? 0);
            $chunk = 50000;
            for ($from = (int) ($range['lo'] ?? 0); $range['lo'] !== null && $from <= $hi; $from += $chunk) {
                $to = min($hi, $from + $chunk - 1);
                $range_sql = _upgrade_conversion_ledger_backfill_sql() . ' AND `conv_id` BETWEEN ' . $from . ' AND ' . $to;
                if (_upgrade_query($range_sql) === false) {
                    _upgrade_note('failed to backfill the conversion ledger columns;'
                        . ' the ledger step will retry.');
                    return false;
                }
            }
            if (_upgrade_query(_upgrade_conversion_ledger_backfill_sql() . ' AND `conv_id` > ' . $hi) === false) {
                _upgrade_note('failed to backfill the conversion ledger columns; the ledger step will retry.');
                return false;
            }
        }

        if (($columns['dedupe_key'] ?? 'YES') === 'YES') {
            if (_upgrade_query('ALTER TABLE `202_conversion_logs` MODIFY `dedupe_key` varchar(320) COLLATE utf8mb4_bin NOT NULL') === false) {
                _upgrade_note('failed to make 202_conversion_logs.dedupe_key NOT NULL; the ledger step will retry.');
                return false;
            }
        }

        // The ledger's keys compare byte for byte (ConversionTables):
        // under the table's case-insensitive collation, tx:A-1 and tx:a-1
        // on one click were one key, so the second sale was answered as a
        // duplicate of the first, and a reversal naming one transaction id
        // could net the other. transaction_id is the column every
        // pre-ledger table already has; dedupe_key is binary from the ADD
        // above, and is checked too so a table from any earlier run of this
        // step converges. Making a column binary only makes more values
        // distinct, so no existing unique key can fail on it.
        $collations = _upgrade_conversion_ledger_probe('SHOW FULL COLUMNS FROM `202_conversion_logs`', 'Field', 'Collation');
        if ($collations === null) {
            _upgrade_note('could not read the collations of 202_conversion_logs; the ledger step will retry.');
            return false;
        }
        foreach ([
            'transaction_id' => '`transaction_id` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL',
            'dedupe_key' => '`dedupe_key` varchar(320) COLLATE utf8mb4_bin NOT NULL',
        ] as $column => $ddl) {
            if (($collations[$column] ?? '') === 'utf8mb4_bin') {
                continue;
            }
            if (_upgrade_query('ALTER TABLE `202_conversion_logs` MODIFY ' . $ddl) === false) {
                _upgrade_note('failed to make 202_conversion_logs.' . $column . ' compare exactly; the ledger step will retry.');
                return false;
            }
        }

        $indexes = _upgrade_conversion_ledger_probe('SHOW INDEX FROM `202_conversion_logs`', 'Key_name', 'Key_name');
        if ($indexes === null) {
            _upgrade_note('could not read the indexes of 202_conversion_logs; the ledger step will retry.');
            return false;
        }
        $indexSteps = [
            ['click_transaction', true, 'ALTER TABLE `202_conversion_logs` ADD KEY `click_transaction` (`click_id`,`transaction_id`)'],
            ['uniq_click_dedupe', true, 'ALTER TABLE `202_conversion_logs` ADD UNIQUE KEY `uniq_click_dedupe` (`click_id`,`dedupe_key`)'],
            ['uniq_click_transaction', false, 'ALTER TABLE `202_conversion_logs` DROP INDEX `uniq_click_transaction`'],
            // Every counted amount looks up the reversals naming a
            // conversion (ConversionTables says why the key exists).
            ['reverses_conv_id', true, 'ALTER TABLE `202_conversion_logs` ADD KEY `reverses_conv_id` (`reverses_conv_id`)'],
        ];
        foreach ($indexSteps as [$name, $wanted, $ddl]) {
            if (array_key_exists($name, $indexes) === $wanted) {
                continue;
            }
            if (_upgrade_query($ddl) === false) {
                _upgrade_note('failed to ' . ($wanted ? 'add' : 'drop') . ' index ' . $name
                    . ' on 202_conversion_logs; the ledger step will retry.');
                return false;
            }
        }

        $campaignColumns = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_aff_campaigns`', 'Field', 'Null');
        if ($campaignColumns === null) {
            _upgrade_note('could not read the columns of 202_aff_campaigns; the ledger step will retry.');
            return false;
        }
        // The campaign settings the measurement rewrite adds, in the order
        // CampaignTables declares them: how a click's conversions roll up,
        // whether the campaign's clicks carry identity signals, and the
        // Android app its store links install.
        $campaignAdds = [
            ['payout_mode', "ALTER TABLE `202_aff_campaigns` ADD COLUMN `payout_mode` enum('replace','accumulate') NOT NULL DEFAULT 'replace'"],
            ['identity_signals', "ALTER TABLE `202_aff_campaigns` ADD COLUMN `identity_signals` tinyint(1) NOT NULL DEFAULT '1'"],
            ['app_registration_id', "ALTER TABLE `202_aff_campaigns` ADD COLUMN `app_registration_id` int(10) unsigned DEFAULT NULL"],
        ];
        foreach ($campaignAdds as [$column, $ddl]) {
            if (!array_key_exists($column, $campaignColumns) && _upgrade_query($ddl) === false) {
                _upgrade_note('failed to add 202_aff_campaigns.' . $column . '; the ledger step will retry.');
                return false;
            }
        }
        // The install intake finds a click's campaign link by it, and a
        // registration delete unlinks by it.
        $campaignIndexes = _upgrade_conversion_ledger_probe('SHOW INDEX FROM `202_aff_campaigns`', 'Key_name', 'Column_name');
        if ($campaignIndexes === null) {
            _upgrade_note('could not read the indexes of 202_aff_campaigns; the ledger step will retry.');
            return false;
        }
        if (!array_key_exists('app_registration_id', $campaignIndexes)
            && _upgrade_query('ALTER TABLE `202_aff_campaigns` ADD KEY `app_registration_id` (`app_registration_id`)') === false) {
            _upgrade_note('failed to index 202_aff_campaigns.app_registration_id; the ledger step will retry.');
            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_conversion_idempotency')) {
    /**
     * The 1.9.61 step's conversion idempotency: (click_id, transaction_id)
     * unique, so a retried or replayed postback cannot record a conversion
     * twice. Returns whether the UNIQUE key is in place; the rung advances
     * its version only then.
     *
     * Byte for byte. The column was utf8mb4_general_ci, under which Tx-1 and
     * TX-1 on one click are "the same id": the de-duplication below nulled
     * the transaction id of every case variant but the first, and the key
     * would have refused them. They are different orders from the network —
     * measured on a 1.9.55 database of 1M conversions, 8,249 of 12,500
     * case-variant rows lost their transaction id to this step, and the
     * ledger step that follows, which makes the column binary anyway
     * (ConversionTables: an id a network chose compares exactly), came too
     * late to save them. So the column is made utf8mb4_bin first (the
     * ledger step then finds it done), and the de-duplication only merges
     * ids that are the same bytes. Each part is probed or idempotent, so a
     * re-run resumes, and a failed part stops the step (false) rather than
     * letting a later part run on a table it assumed was converted.
     *
     * Every row is kept: a duplicate loses its transaction id, not its row.
     */
    function _upgrade_conversion_idempotency(): bool
    {
        $collations = _upgrade_conversion_ledger_probe(
            'SHOW FULL COLUMNS FROM `202_conversion_logs`',
            'Field',
            'Collation'
        );
        if ($collations === null || !array_key_exists('transaction_id', $collations)) {
            _upgrade_note('could not read 202_conversion_logs.transaction_id;'
                . ' the 1.9.61 step will retry.');
            return false;
        }
        $exact = 'ALTER TABLE `202_conversion_logs` MODIFY `transaction_id` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL';
        if ($collations['transaction_id'] !== 'utf8mb4_bin' && _upgrade_query($exact) === false) {
            _upgrade_note('failed to make 202_conversion_logs.transaction_id compare exactly;'
                . ' the 1.9.61 step will retry.');
            return false;
        }

        // Empty transaction ids must be stored as NULL, not '', otherwise the
        // UNIQUE key below would reject a click legitimately converting more
        // than once when no network order id is supplied (NULLs do not collide).
        $blank = "UPDATE 202_conversion_logs SET transaction_id = NULL WHERE transaction_id = ''";
        if (_upgrade_query($blank) === false) {
            _upgrade_note('failed to clear blank transaction ids; the 1.9.61 step will retry.');
            return false;
        }

        // Neutralise any pre-existing duplicate (click_id, transaction_id)
        // by nulling the transaction id on all but the earliest of each
        // group — the same bytes only (the COLLATEs say so even where the
        // column already does).
        $dedupe = "UPDATE 202_conversion_logs AS c
                JOIN (
                    SELECT MIN(conv_id) AS keep_id, click_id, transaction_id COLLATE utf8mb4_bin AS tx
                    FROM 202_conversion_logs
                    WHERE transaction_id IS NOT NULL
                    GROUP BY click_id, transaction_id COLLATE utf8mb4_bin
                    HAVING COUNT(*) > 1
                ) AS d
                  ON c.click_id = d.click_id
                 AND c.transaction_id COLLATE utf8mb4_bin = d.tx
                SET c.transaction_id = NULL
                WHERE c.conv_id <> d.keep_id";
        if (_upgrade_query($dedupe) === false) {
            _upgrade_note('failed to clear duplicate transaction ids; the 1.9.61 step will retry.');
            return false;
        }

        // Add the UNIQUE backstop only if it is not already present.
        $result = _upgrade_query("SHOW INDEX FROM `202_conversion_logs` WHERE Key_name = 'uniq_click_transaction'");
        if (!($result instanceof mysqli_result)) {
            return false;
        }
        if ($result->num_rows > 0) {
            return true;
        }
        _upgrade_query(
            'ALTER TABLE `202_conversion_logs` ADD UNIQUE KEY `uniq_click_transaction` (`click_id`,`transaction_id`)'
        );

        // Re-check: only treat the key as present if the ALTER actually
        // succeeded (e.g. it can fail if de-duplication above did not run).
        $result = _upgrade_query("SHOW INDEX FROM `202_conversion_logs` WHERE Key_name = 'uniq_click_transaction'");
        $present = $result instanceof mysqli_result && $result->num_rows > 0;
        if ($present) {
            // The new composite unique key covers the click_id lookup as a
            // leftmost prefix, so drop the now-redundant standalone index.
            $result = _upgrade_query("SHOW INDEX FROM `202_conversion_logs` WHERE Key_name = 'click_id'");
            if ($result instanceof mysqli_result && $result->num_rows > 0) {
                _upgrade_query('ALTER TABLE `202_conversion_logs` DROP INDEX `click_id`');
            }
        }

        return $present;
    }
}

if (!function_exists('_upgrade_conversion_ledger_probe')) {
    /**
     * Run a SHOW statement and map one column of its rows to another, or
     * return null when the statement failed. Null is never "no rows".
     *
     * @return array<string, string>|null
     */
    function _upgrade_conversion_ledger_probe(string $sql, string $keyColumn, string $valueColumn): ?array
    {
        $result = _upgrade_query($sql);
        if (!($result instanceof \mysqli_result)) {
            return null;
        }
        $map = [];
        while (($row = $result->fetch_assoc()) !== null) {
            if (!is_array($row) || !isset($row[$keyColumn])) {
                $result->free();
                return null;
            }
            $map[(string) $row[$keyColumn]] = (string) ($row[$valueColumn] ?? '');
        }
        $result->free();

        return $map;
    }
}

if (!function_exists('_upgrade_fill_click_ad_ids')) {
    /**
     * 202_clicks_ad_ids for the clicks already here (Prosper202\Click\
     * AdClickIdIndex): a row for each ad click id of each click visited in
     * the last 30 days, which is as far back as a postback is matched by one
     * (ClickByAdClickId::LOOKBACK).
     *
     * The clicks are found by their visit times. No key serves those alone,
     * so the table is read once, for the runs of AdClickIdIndex::
     * BACKFILL_BATCH click ids that hold a click visited in the window, and
     * one statement fills each run: the work grows with the clicks, and an
     * old click visited again costs one statement, not a walk of every click
     * after it. Each statement holds the rows it reads for a moment, and the
     * click path keeps writing between them; clicks recorded once the table
     * exists write their own rows. A click whose transaction began before
     * the table did wrote none, and may have committed after its ids were
     * read, so the ids from the last batch below the highest click at the
     * start are read again at the end. INSERT IGNORE: a re-run writes
     * nothing twice. False on any failure.
     */
    function _upgrade_fill_click_ad_ids(): bool
    {
        $column = static function (string $sql): ?array {
            $result = _upgrade_query($sql);
            if (!($result instanceof \mysqli_result)) {
                return null;
            }
            $values = array_column($result->fetch_all(MYSQLI_NUM), 0);
            $result->free();

            return $values;
        };
        $since = time() - \Prosper202\Click\ClickByAdClickId::LOOKBACK;
        $batch = \Prosper202\Click\AdClickIdIndex::BACKFILL_BATCH;
        $fill = static function (int $from) use ($column, $since, $batch): bool {
            $runs = $column('SELECT DISTINCT click_id DIV ' . $batch . ' AS run FROM `202_clicks`'
                . ' WHERE click_time >= ' . $since . ' AND click_id >= ' . $from . ' ORDER BY run');
            if ($runs === null) {
                return false;
            }
            foreach ($runs as $run) {
                $first = (int) $run * $batch;
                $sql = \Prosper202\Click\AdClickIdIndex::backfillSql($first, $first + $batch - 1, $since);
                if (_upgrade_query($sql) === false) {
                    return false;
                }
            }

            return true;
        };
        $top = $column('SELECT MAX(click_id) FROM `202_clicks`');
        if ($top === null) {
            return false;
        }
        if (!isset($top[0])) {
            return true; // no click at all
        }

        return $fill(0) && $fill(max(0, (int) $top[0] - $batch + 1));
    }
}

if (!function_exists('_upgrade_withhold_unconsented_analytics')) {
    /**
     * Before 1.9.80 analytics was recorded with no consent check. Before the
     * reconcile gives those rows a tier and consent version that would read
     * as consented, every unsent event becomes 'withheld' and the attribute
     * snapshot is marked withheld: kept, and never delivered, since only
     * what is recorded after its owner opted in leaves. The enum value and
     * column are added here in the installer's words so the reconcile finds
     * them. Keyed on the columns the reconcile adds, so a rerun marks nothing
     * recorded since. False on any failure.
     */
    function _upgrade_withhold_unconsented_analytics(): bool
    {
        foreach ([
            '202_messaging_events' => ['tier', [
                "ALTER TABLE `202_messaging_events` MODIFY COLUMN `delivery_status`
                    enum('pending','sent','failed','withheld') NOT NULL DEFAULT 'pending'",
                "UPDATE `202_messaging_events` SET delivery_status = 'withheld'
                    WHERE delivery_status <> 'sent'",
            ]],
            '202_messaging_attributes' => ['consent_version', [
                "ALTER TABLE `202_messaging_attributes` ADD COLUMN `withheld` tinyint(1) NOT NULL DEFAULT '0' AFTER `updated_at`",
                'UPDATE `202_messaging_attributes` SET withheld = 1, dirty = 0',
            ]],
        ] as $table => [$marker, $statements]) {
            $exists = _upgrade_query("SHOW TABLES LIKE '$table'");
            if (!($exists instanceof \mysqli_result)) {
                return false;
            }
            $found = $exists->num_rows > 0;
            $exists->free();
            if (!$found) {
                continue;
            }
            $columns = _upgrade_conversion_ledger_probe("SHOW COLUMNS FROM `$table`", 'Field', 'Type');
            if ($columns === null) {
                return false;
            }
            if (isset($columns[$marker])) {
                continue;
            }
            // A run stopped between the two: the columns are there, the marking is not.
            if ($table === '202_messaging_attributes' && isset($columns['withheld'])) {
                $statements = [$statements[1]];
            }
            foreach ($statements as $sql) {
                if (_upgrade_query($sql) === false) {
                    return false;
                }
            }
        }

        return true;
    }
}

if (!function_exists('_upgrade_repeat_visit_backfill_mark')) {
    /** RepeatVisitBackfill's marker; none on an install with no filter reason recorded. */
    function _upgrade_repeat_visit_backfill_mark(): bool
    {
        $newest = _upgrade_query(\Prosper202\Click\RepeatVisitBackfill::NEWEST_REASON_SQL);
        $row = $newest instanceof \mysqli_result ? $newest->fetch_assoc() : null;
        if (!is_array($row) || !array_key_exists('newest', $row)) {
            return false;
        }
        $id = $row['newest'];
        if ($id === null) {
            return true;
        }

        return preg_match('/\A[1-9]\d*\z/', (string) $id) === 1
            && _upgrade_query(\Prosper202\Click\RepeatVisitBackfill::markSql((int) $id)) !== false;
    }
}

if (!function_exists('_upgrade_reclick_backfill_mark')) {
    /**
     * ReClickBackfill's marker: the newest click, read by a statement of its
     * own (a plain read, which locks nothing), then the marker written with
     * it. Read inside an INSERT ... SELECT, 202_clicks would be read under
     * shared locks, the gap after the newest click among them, where every
     * new click goes.
     */
    function _upgrade_reclick_backfill_mark(): bool
    {
        $newest = _upgrade_query(\Prosper202\Click\ReClickBackfill::NEWEST_CLICK_SQL);
        if (!$newest instanceof \mysqli_result) {
            return false;
        }
        $row = $newest->fetch_assoc();
        $id = is_array($row) ? ($row['newest'] ?? null) : null;
        if (!is_int($id) && !(is_string($id) && preg_match('/\A\d+\z/', $id) === 1)) {
            return false;
        }

        return _upgrade_query(\Prosper202\Click\ReClickBackfill::markSql((int) $id)) !== false;
    }
}

if (!function_exists('_upgrade_postback_auth_table')) {
    /**
     * 202_postback_auth (Prosper202\Conversion\PostbackAuth), made with a
     * row for every account already here, mode `off`: no row reads as
     * `token` (an account made from 1.9.80 on), and an account whose
     * networks call its postbacks without a token must not lose them at the
     * upgrade. Built under another name and renamed into place, so the table
     * exists only with its rows: a run that stopped half way left no table,
     * and the next run starts again. A table already there is left to the
     * reconciler, with every row and choice in it; this runs on whichever
     * step first meets the table (the 1.9.75 step reconciles every
     * conversion table, on an install older than 1.9.76). A database with
     * no 202_users has no account to keep converting, and gets the table
     * without rows.
     */
    function _upgrade_postback_auth_table(\Prosper202\Database\Schema\SchemaDefinition $definition): bool
    {
        $table = _upgrade_query("SHOW TABLES LIKE '202\\_postback\\_auth'");
        if (!$table instanceof \mysqli_result) {
            _upgrade_note('could not read whether 202_postback_auth exists; it will be made on the next run.');
            return false;
        }
        $exists = $table->num_rows > 0;
        $table->free();
        if ($exists) {
            return true;
        }
        $users = _upgrade_query("SHOW TABLES LIKE '202\\_users'");
        if (!$users instanceof \mysqli_result) {
            _upgrade_note('could not read whether 202_users exists; 202_postback_auth will be made on the next run.');
            return false;
        }
        $hasAccounts = $users->num_rows > 0;
        $users->free();
        $steps = [
            'DROP TABLE IF EXISTS `202_postback_auth_building`',
            str_replace('`202_postback_auth`', '`202_postback_auth_building`', $definition->createStatement),
        ];
        if ($hasAccounts) {
            $steps[] = 'INSERT INTO `202_postback_auth_building` (user_id, auth_mode, updated_at)'
                . " SELECT u.user_id, 'off', UNIX_TIMESTAMP() FROM `202_users` AS u";
        }
        $steps[] = 'RENAME TABLE `202_postback_auth_building` TO `202_postback_auth`';
        foreach ($steps as $sql) {
            if (_upgrade_query($sql) === false) {
                _upgrade_note('failed to make 202_postback_auth with a row for each account; the next run retries.');
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('_upgrade_postback_coverage_has_cap_column')) {
    /** Whether the schema can record capped inbound receipts. */
    function _upgrade_postback_coverage_has_cap_column(): bool
    {
        $columns = _upgrade_conversion_ledger_probe('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS'
            . " WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '202_inbound_log_prune' AND COLUMN_NAME = 'capped_through'",
            'COLUMN_NAME', 'COLUMN_NAME');

        return isset($columns['capped_through']);
    }

    /** The 1.9.80 seed has neither a schedule nor any credential history. */
    function _upgrade_postback_undated_seed_condition(): string
    {
        return 'token_required_from IS NULL AND token_sealed IS NULL AND token_created_at IS NULL'
            . ' AND previous_token_sealed IS NULL AND previous_token_expires_at IS NULL'
            . ' AND secret_sealed IS NULL AND secret_created_at IS NULL'
            . ' AND previous_secret_sealed IS NULL AND previous_secret_expires_at IS NULL';
    }

    /** Detect an older 1.9.81 schema or an interrupted coverage repair. */
    function _upgrade_postback_coverage_needs_repair(): bool
    {
        if (!_upgrade_postback_coverage_has_cap_column()) {
            return true;
        }
        $result = _upgrade_query("SELECT 1 FROM `202_postback_auth` WHERE auth_mode = 'off' AND mode_chosen_at IS NULL"
            . ' AND ((token_required_from IS NOT NULL AND switch_evidence_from IS NULL)'
            . ' OR (' . _upgrade_postback_undated_seed_condition() . ')) LIMIT 1');
        if (!$result instanceof \mysqli_result) {
            return true;
        }
        $pending = $result->num_rows !== 0;
        $result->free();

        return $pending;
    }
}

if (!function_exists('_upgrade_schedule_postback_token')) {
    /**
     * For the 1.9.81 rung: 202_postback_auth given token_required_from,
     * mode_chosen_at and switch_checked_at, then each account still holding
     * its untouched `off` seed is due to require the token
     * PostbackAuthStore::SWITCH_DAYS from now (held while its postbacks still
     * come without it). Home and Account › API integrations announce the date, and
     * choosing Not required before or after it keeps the account at off. A
     * date already set is never moved, so a re-run of the rung changes
     * nothing; an account that chose a mode in between is left alone.
     */
    function _upgrade_schedule_postback_token(?int $now = null): bool
    {
        $columns = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_postback_auth`', 'Field', 'Null');
        if ($columns === null) {
            _upgrade_note('could not read the columns of 202_postback_auth; the 1.9.81 upgrade will retry.');
            return false;
        }
        // Where the installer puts them (ConversionTables::postbackAuth()).
        foreach ([
            'token_required_from' => '`token_required_from` int(10) unsigned DEFAULT NULL AFTER `auth_mode`',
            'mode_chosen_at' => '`mode_chosen_at` int(10) unsigned DEFAULT NULL AFTER `token_required_from`',
            'switch_checked_at' => '`switch_checked_at` int(10) unsigned DEFAULT NULL AFTER `mode_chosen_at`',
            'switch_evidence_from' => '`switch_evidence_from` int(10) unsigned DEFAULT NULL AFTER `switch_checked_at`',
        ] as $column => $sql) {
            if (!array_key_exists($column, $columns) && _upgrade_query('ALTER TABLE `202_postback_auth` ADD COLUMN ' . $sql) === false) {
                _upgrade_note('could not add 202_postback_auth.' . $column . '; the 1.9.81 upgrade will retry.');
                return false;
            }
        }
        if (!_upgrade_postback_coverage_has_cap_column()
            && _upgrade_query('UPDATE `202_postback_auth` SET switch_evidence_from = NULL'
                . " WHERE auth_mode = 'off' AND mode_chosen_at IS NULL AND token_required_from IS NOT NULL") === false) {
            _upgrade_note('could not restart inbound log coverage; the 1.9.81 upgrade will retry.');
            return false;
        }
        $pruneTable = \Prosper202\Database\Tables\ConversionTables::inboundLogPrune();
        if (_upgrade_query($pruneTable->createStatement) === false) {
            _upgrade_note('could not create the inbound log prune coverage table; the 1.9.81 upgrade will retry.');
            return false;
        }
        if (!_upgrade_postback_coverage_has_cap_column() && _upgrade_query('ALTER TABLE `202_inbound_log_prune`'
            . ' ADD COLUMN `capped_through` int(10) unsigned DEFAULT NULL AFTER `removed_through`') === false) {
            _upgrade_note('could not add inbound log cap coverage; the 1.9.81 upgrade will retry.');
            return false;
        }
        $evidenceFrom = $now ?? time();
        // A previously scheduled switch needs a full window of tracked retention.
        // Preserve its date and any coverage recorded by an earlier run.
        if (_upgrade_query('UPDATE `202_postback_auth` SET switch_evidence_from = ' . $evidenceFrom
            . " WHERE auth_mode = 'off' AND mode_chosen_at IS NULL AND token_required_from IS NOT NULL"
            . ' AND switch_evidence_from IS NULL') === false) {
            _upgrade_note('could not date inbound log prune coverage; the 1.9.81 upgrade will retry.');
            return false;
        }
        $from = $evidenceFrom + \Prosper202\Conversion\PostbackAuth\PostbackAuthStore::SWITCH_DAYS * 86400;
        // The 1.9.80 upgrade only seeded the mode and timestamp. Its setter
        // stored both credentials in the same transaction as a mode choice.
        // A row with any credential history may represent an explicit off,
        // even if the owner only opened a page that issues postback URLs.
        if (_upgrade_query('UPDATE `202_postback_auth` SET token_required_from = ' . (int) $from
            . ', switch_evidence_from = ' . $evidenceFrom
            . " WHERE auth_mode = 'off' AND mode_chosen_at IS NULL AND "
            . _upgrade_postback_undated_seed_condition()) === false) {
            _upgrade_note('could not set the date accounts left with postback authentication off start requiring'
                . ' the token; the 1.9.81 upgrade will retry.');
            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_same_ip_fallback')) {
    /**
     * 202_users_pref.user_pref_same_ip_fallback (Prosper202\Conversion\
     * SameIpFallback): whether a pixel that names no click may credit the
     * account's latest click from the visitor's address. Its DEFAULT, off, is
     * an account made from 1.9.79 on; every account already here converted
     * that way, so the column arrives on for each, in the one statement that
     * adds it, and then takes the installer's DEFAULT.
     *
     * Run before the reconciler meets the table, which would add the column
     * with that DEFAULT, off for everyone: on whichever step reconciles it
     * first (the 1.9.76 step, on an install older than 1.9.77). Probed first,
     * so a re-run after a failure finishes what is left and a column already
     * there keeps every value it holds.
     */
    function _upgrade_same_ip_fallback(): bool
    {
        $table = _upgrade_query("SHOW TABLES LIKE '202\\_users\\_pref'");
        if (!$table instanceof \mysqli_result) {
            _upgrade_note('could not read whether 202_users_pref exists; the same-IP fallback'
                . ' setting will be added on the next run.');
            return false;
        }
        $exists = $table->num_rows > 0;
        $table->free();
        if (!$exists) {
            // Made below from the installer's definition, with no account in it.
            return true;
        }
        $defaults = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_users_pref`', 'Field', 'Default');
        if ($defaults === null) {
            _upgrade_note('could not read the columns of 202_users_pref; the same-IP fallback'
                . ' setting will be added on the next run.');
            return false;
        }
        if (!array_key_exists('user_pref_same_ip_fallback', $defaults)) {
            // The installer's column (UserTables::usersPref()), DEFAULT on.
            $add = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_same_ip_fallback` tinyint(1) NOT NULL DEFAULT '1'"
                . ' AFTER `user_pref_dynamic_bid`';
            if (_upgrade_query($add) === false) {
                _upgrade_note('failed to add 202_users_pref.user_pref_same_ip_fallback; it will be'
                    . ' added on the next run.');
                return false;
            }
            $defaults['user_pref_same_ip_fallback'] = '1';
        }
        if ($defaults['user_pref_same_ip_fallback'] !== '0') {
            $off = "ALTER TABLE `202_users_pref` ALTER COLUMN `user_pref_same_ip_fallback` SET DEFAULT '0'";
            if (_upgrade_query($off) === false) {
                _upgrade_note('failed to make the same-IP fallback off for new accounts'
                    . ' (202_users_pref.user_pref_same_ip_fallback); the next run retries.');
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('_upgrade_consent_banner')) {
    /**
     * 202_users_pref.user_pref_consent_banner (Prosper202\Consent\
     * BannerSettings): whether the landing page script shows its built-in
     * consent banner. Its DEFAULT, on, is an account made from 1.9.81 on;
     * an account already here has pages whose look must not change with an
     * upgrade (it may run a consent tool of its own), so the column arrives
     * off for each, in the one statement that adds it, and then takes the
     * installer's DEFAULT, as _upgrade_same_ip_fallback() does. Probed
     * first, so a re-run keeps every value the column holds.
     */
    function _upgrade_consent_banner(): bool
    {
        $table = _upgrade_query("SHOW TABLES LIKE '202\\_users\\_pref'");
        if (!$table instanceof \mysqli_result) {
            _upgrade_note('could not read whether 202_users_pref exists; the consent banner'
                . ' setting will be added on the next run.');
            return false;
        }
        $exists = $table->num_rows > 0;
        $table->free();
        if (!$exists) {
            return true;
        }
        $defaults = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_users_pref`', 'Field', 'Default');
        if ($defaults === null) {
            _upgrade_note('could not read the columns of 202_users_pref; the consent banner'
                . ' setting will be added on the next run.');
            return false;
        }
        if (!array_key_exists('user_pref_consent_banner', $defaults)) {
            $add = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_consent_banner` tinyint(1) NOT NULL DEFAULT '0'"
                . ' AFTER `user_pref_privacy`';
            if (_upgrade_query($add) === false) {
                _upgrade_note('failed to add 202_users_pref.user_pref_consent_banner; it will be'
                    . ' added on the next run.');
                return false;
            }
            $defaults['user_pref_consent_banner'] = '0';
        }
        if ($defaults['user_pref_consent_banner'] !== '1') {
            $on = "ALTER TABLE `202_users_pref` ALTER COLUMN `user_pref_consent_banner` SET DEFAULT '1'";
            if (_upgrade_query($on) === false) {
                _upgrade_note('failed to make the consent banner on for new accounts'
                    . ' (202_users_pref.user_pref_consent_banner); the next run retries.');
                return false;
            }
        }

        return true;
    }
}

if (!function_exists('_upgrade_privacy_switches')) {
    /**
     * The privacy setting's purpose switches (Prosper202\Http\PrivacySwitches),
     * each given what the single setting read as. Only an empty switch is
     * filled, so a re-run keeps a choice made since.
     */
    function _upgrade_privacy_switches(): bool
    {
        $columns = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_users_pref`', 'Field', 'Default');
        if ($columns === null) {
            _upgrade_note('could not read the columns of 202_users_pref; the privacy switches will be added on the next run.');
            return false;
        }
        $add = [];
        $after = 'user_pref_privacy';
        foreach (\Prosper202\Http\PrivacyPurpose::columns() as $column) {
            if (!array_key_exists($column, $columns)) {
                $add[] = "ADD COLUMN `$column` varchar(8) DEFAULT NULL AFTER `$after`";
            }
            $after = $column;
        }
        if ($add !== [] && _upgrade_query('ALTER TABLE `202_users_pref` ' . implode(', ', $add)) === false) {
            _upgrade_note('failed to add the privacy switches to 202_users_pref; they will be added on the next run.');
            return false;
        }
        $single = \Prosper202\Http\PrivacySwitches::singleSettingSql();
        if (_upgrade_query("UPDATE `202_users_pref` SET
                `user_pref_privacy_masking` = CASE WHEN `user_pref_privacy_masking` IS NULL THEN $single ELSE `user_pref_privacy_masking` END,
                `user_pref_privacy_cookies` = CASE WHEN `user_pref_privacy_cookies` IS NULL THEN $single ELSE `user_pref_privacy_cookies` END,
                `user_pref_privacy_consent` = CASE WHEN `user_pref_privacy_consent` IS NULL THEN $single ELSE `user_pref_privacy_consent` END
            WHERE `user_pref_privacy_masking` IS NULL OR `user_pref_privacy_cookies` IS NULL
                OR `user_pref_privacy_consent` IS NULL") === false) {
            _upgrade_note('could not copy the privacy setting into its three switches; the next run retries.'
                . ' Until then each switch follows the single setting.');
            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_end_readable_sign_in_keys')) {
    /**
     * End the remembered browsers and password reset links whose key is
     * stored as it is: from 1.9.84 the rows hold a hash (RememberMeKeys,
     * PasswordResetLink). Hashing them in place would keep a key in an older
     * copy of the database working. A hashed reset key looks like a readable
     * one, so a rerun ends those too. Answers false when either write failed.
     */
    function _upgrade_end_readable_sign_in_keys(): bool
    {
        $ended = true;
        if (_upgrade_query('DELETE FROM 202_auth_keys WHERE CHAR_LENGTH(auth_key) < 64') === false) {
            _upgrade_note('could not end the remembered browsers whose keys are stored readable; the next run retries.');
            $ended = false;
        }
        if (_upgrade_query('UPDATE 202_users SET user_pass_key = NULL, user_pass_time = 0 WHERE user_pass_key IS NOT NULL') === false) {
            _upgrade_note('could not end the password reset links whose keys are stored readable; the next run retries.');
            $ended = false;
        }

        return $ended;
    }
}

if (!function_exists('_upgrade_1956_baseline')) {
    /**
     * The schema the free 1.9.55 -> 1.9.56 step brings: user_data_feedback and
     * a 202_users.user_pass wide enough for hash_user_pass(). Idempotent, so
     * the 1.9.56 step runs it too: a paid 1.9.56 install never ran the free one.
     */
    function _upgrade_1956_baseline(): bool
    {
        $ok = true;
        if (_upgrade_query(\Prosper202\Database\Tables\CoreTables::userDataFeedback()->createStatement) === false) {
            $ok = false;
            _upgrade_note('failed to create user_data_feedback');
        }

        // A failed probe is not "already wide" (error pattern #11). Only a
        // (var)char narrower than 255 is widened; anything wider is left alone.
        $check = _upgrade_query("SHOW COLUMNS FROM `202_users` LIKE 'user_pass'");
        $column = $check instanceof mysqli_result ? $check->fetch_assoc() : null;
        if (!is_array($column)) {
            $ok = false;
            _upgrade_note('could not read 202_users.user_pass');
        } elseif (preg_match('/^(?:var)?char\((\d+)\)/i', (string) $column['Type'], $width) === 1
            && (int) $width[1] < 255
            && _upgrade_query("ALTER TABLE `202_users` MODIFY `user_pass` varchar(255) NOT NULL") === false) {
            $ok = false;
            _upgrade_note('failed to widen 202_users.user_pass');
        }

        return $ok;
    }
}

if (!function_exists('_upgrade_offer_exposure_pool')) {
    /** The additive reconciler cannot make existing exposure keys case-sensitive. */
    function _upgrade_offer_exposure_pool(): bool
    {
        $probe = _upgrade_query("SHOW FULL COLUMNS FROM `202_offer_exposures` LIKE 'pool'");
        $pool = $probe instanceof \mysqli_result ? $probe->fetch_assoc() : null;
        if (!is_array($pool)) {
            return false;
        }
        if ($pool['Collation'] === 'utf8mb4_bin') {
            return true;
        }
        // Never narrow a customized key or remove a custom default.
        if ($pool['Type'] !== 'varchar(40)' || $pool['Null'] !== 'NO' || $pool['Default'] !== null) {
            _upgrade_note('The custom 202_offer_exposures.pool column needs utf8mb4_bin before retrying.');
            return false;
        }

        return _upgrade_query('ALTER TABLE `202_offer_exposures`
            MODIFY `pool` varchar(40) COLLATE utf8mb4_bin NOT NULL') !== false;
    }
}

if (!function_exists('_upgrade_ppc_variable_network_width')) {
    /**
     * 202_ppc_network_variables.ppc_network_id as wide as the source id it
     * names, written as TrackingTables declares it; run by
     * _upgrade_measurement_tables() whenever a step reconciles the table.
     * Signed, it stores a source past 8388607 as 8388607 under the empty
     * sql_mode. Widening keeps every source id; only a negative one, which
     * names no source, becomes 0. A failed read is not "already wide"
     * (CLAUDE.md #11).
     */
    function _upgrade_ppc_variable_network_width(): bool
    {
        $read = _upgrade_query("SHOW COLUMNS FROM `202_ppc_network_variables` LIKE 'ppc_network_id'");
        $column = $read instanceof mysqli_result ? $read->fetch_assoc() : null;
        if (!is_array($column)) {
            _upgrade_note('could not read 202_ppc_network_variables.ppc_network_id; the step will retry.');

            return false;
        }
        if (preg_match('/^mediumint(?:\(\d+\))?\s+unsigned\b/i', (string) ($column['Type'] ?? '')) === 1) {
            return true;
        }

        $ddl = \Prosper202\Database\SchemaReconciler::requiredColumns(
            \Prosper202\Database\Tables\TrackingTables::ppcNetworkVariables()
        )['ppc_network_id'];
        if (_upgrade_query('ALTER TABLE `202_ppc_network_variables` MODIFY COLUMN ' . $ddl) === false) {
            _upgrade_note('failed to widen 202_ppc_network_variables.ppc_network_id; the step will retry.');

            return false;
        }

        return true;
    }
}

if (!function_exists('_upgrade_measurement_tables')) {
    /**
     * Create the measurement tables — the app registry and the Apple
     * signal source's tables, the conversion ledger's additions and the
     * identity graph — from the installer's own definitions, and converge
     * any that already exist to them.
     *
     * The only database this step meets is one at 1.9.55 or older (no
     * release carried an intermediate shape of these tables), so for them
     * CREATE TABLE IF NOT EXISTS does the work. The reconciler is still
     * run after it because the same definitions cover tables that DO exist
     * on such a database — 202_conversion_logs and 202_aff_campaigns — and
     * the columns this release adds to those arrive through it. See
     * 202-config/Database/SchemaReconciler.php for what it will and will
     * not change. Logs only what it could not do: upgrade-equals-install
     * reads every "Prosper202 upgrade" line as a step that did not converge.
     *
     * $retirements are the step's removals: each a `DROP TABLE IF EXISTS`
     * of a table the installer no longer declares, written out in the step
     * so every scan of the ladder reads the table names. The reconciler
     * never emits a destructive statement, so a table the code stopped
     * using stays on every upgraded database unless a step drops it, and
     * then the upgraded database is not the installed one. They run after
     * the definitions converge, and one that fails (or is not that
     * statement) fails the step like a failed CREATE: the version stays,
     * and the next run drops what is left.
     *
     * $defaults are the columns whose DEFAULT the step changes, by table:
     * the reconciler leaves a column that is there with the default it was
     * added with, so each named one is set to the DEFAULT its definition
     * declares (SchemaReconciler::defaultStatement()), which rewrites no row.
     * The table must be one of $definitions; anything that cannot be set
     * fails the step.
     *
     * $hashApiKeys is set by the 1.9.80 step only: once 202_api_keys has
     * converged, the keys still stored whole are hashed
     * (_upgrade_hash_api_keys()), and one left whole fails the step. The
     * released 1.9.78 step reconciles the same table and does not hash.
     *
     * @param  array<int, \Prosper202\Database\Schema\SchemaDefinition> $definitions
     * @param  list<string> $retirements
     * @param  array<string, list<string>> $defaults table => its columns
     * @return bool True when every table exists and matches its definition,
     *         every named default is set, every marker is written and every
     *         retired table is gone. False leaves the version where it is,
     *         so the next run retries the whole step.
     */
    function _upgrade_measurement_tables(
        array $definitions,
        array $retirements = [],
        array $defaults = [],
        bool $hashApiKeys = false
    ): bool
    {
        $reconciler = new \Prosper202\Database\SchemaReconciler(
            static function (string $sql) {
                return _upgrade_query($sql);
            }
        );

        // The conversion ledger's existing table has to be converted in a
        // fixed order before the reconciler compares it with its definition
        // (see _upgrade_conversion_ledger()); a failure there leaves the
        // version where it is, like every other failure in this step.
        foreach ($definitions as $definition) {
            if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::CONVERSION_LOGS) {
                if (!_upgrade_conversion_ledger()) {
                    return false;
                }
                // Each row's currency: the columns, then the rows already
                // there, before the reconcile adds the key over them
                // (_upgrade_ledger_currency_backfill() says why in that order).
                if (!_upgrade_ledger_currency_backfill()) {
                    return false;
                }
                break;
            }
        }

        // The same-IP fallback setting arrives on for the accounts already
        // there, before the reconciler would add it off for them
        // (_upgrade_same_ip_fallback()).
        foreach ($definitions as $definition) {
            if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::USERS_PREF) {
                if (!_upgrade_same_ip_fallback()) {
                    return false;
                }
                break;
            }
        }

        // The consent banner arrives off for the accounts already there,
        // before the reconciler would add it on for them
        // (_upgrade_consent_banner()).
        foreach ($definitions as $definition) {
            if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::USERS_PREF) {
                if (!_upgrade_consent_banner()) {
                    return false;
                }
                break;
            }
        }

        // Postback authentication's table arrives with a row for each account
        // already there, before the reconciler would make it empty
        // (_upgrade_postback_auth_table()).
        foreach ($definitions as $definition) {
            if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::POSTBACK_AUTH) {
                if (!_upgrade_postback_auth_table($definition)) {
                    return false;
                }
                break;
            }
        }

        // The analytics queued before 1.9.80 had no consent check: withheld
        // before the reconcile gives it a tier and consent version.
        $messagingEvents = false;
        foreach ($definitions as $definition) {
            if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::MESSAGING_EVENTS) {
                if (!_upgrade_withhold_unconsented_analytics()) {
                    _upgrade_note('the analytics queued before consent could not be withheld');
                    return false;
                }
                $messagingEvents = true;
                break;
            }
        }

        $ok = true;
        foreach ($definitions as $definition) {
            if (_upgrade_query($definition->createStatement) === false) {
                $ok = false;
                _upgrade_note('failed to create ' . $definition->tableName);
                continue;
            }
            if (!$reconciler->reconcile($definition)) {
                $ok = false;
                continue;
            }
            if ($hashApiKeys
                && $definition->tableName === \Prosper202\Database\Schema\TableRegistry::API_KEYS
                && !_upgrade_hash_api_keys()) {
                $ok = false;
            }
            if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::OFFER_EXPOSURES
                && !_upgrade_offer_exposure_pool()) {
                $ok = false;
            }
            // The reconciler retypes no column; a custom variable's source id
            // is widened to the source's own type here, once the table exists.
            if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::PPC_NETWORK_VARIABLES
                && !_upgrade_ppc_variable_network_width()) {
                $ok = false;
            }
        }

        // Sign-ins and new accounts carry the tier they are recorded with since.
        if ($ok && $messagingEvents && _upgrade_query("UPDATE `202_messaging_events` SET tier = 'essential'
                WHERE event_name IN ('login', 'account_created') AND tier <> 'essential'") === false) {
            $ok = false;
            _upgrade_note('the essential events could not be marked');
        }

        if ($ok) {
            foreach ($defaults as $table => $columns) {
                $owner = null;
                foreach ($definitions as $definition) {
                    if ($definition->tableName === $table) {
                        $owner = $definition;
                        break;
                    }
                }
                foreach ($columns as $column) {
                    $statement = null;
                    $why = $owner === null ? ' (the step converges no such table)' : '';
                    if ($owner !== null) {
                        try {
                            $statement = \Prosper202\Database\SchemaReconciler::defaultStatement($owner, $column);
                        } catch (\RuntimeException $e) {
                            $why = ' (' . $e->getMessage() . ')';
                        }
                    }
                    if ($statement === null || _upgrade_query($statement) === false) {
                        $ok = false;
                        _upgrade_note('failed to set the default of ' . $table . '.' . $column . $why);
                    }
                }
            }
        }

        // The Android install-token key (plan §5.1), minted by the same
        // idempotent statement the installer runs, once its table exists.
        // An existing key is never replaced: links already in circulation
        // keep verifying. The install's id beside it, the same way: it names
        // the API state directory (Prosper202\Database\InstallId).
        if ($ok) {
            foreach ($definitions as $definition) {
                if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::DEPLOYMENT_SECRETS) {
                    if (_upgrade_query(\Api\V3\Apps\Android\InstallTokenKey::mintStatement()) === false) {
                        $ok = false;
                        _upgrade_note('failed to mint the Android install-token key');
                    }
                    if (_upgrade_query(\Prosper202\Database\InstallId::mintStatement()) === false) {
                        $ok = false;
                        _upgrade_note('failed to mint the install id');
                    }
                    break;
                }
            }
        }

        // The conversions recorded before the ledger, for multi-touch
        // attribution (Prosper202\Attribution\ConversionBackfill): only the
        // marker here — the newest click at this upgrade — so a table of any
        // size costs this request one indexed MAX(). The attribution worker
        // walks the clicks up to it in bounded chunks, every minute, from
        // 202-cronjobs/index.php. INSERT IGNORE: a re-run of this step after a
        // partial failure keeps the walk where it is rather than restarting
        // it.
        if ($ok) {
            foreach ($definitions as $definition) {
                if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::ATTRIBUTION_BACKFILL) {
                    if (_upgrade_query(\Prosper202\Attribution\ConversionBackfill::MARK_SQL) === false) {
                        $ok = false;
                        _upgrade_note('failed to mark the pre-upgrade conversions'
                            . ' for the attribution backfill');
                    }
                    break;
                }
            }
        }

        // The repeat visits recorded before 1.9.82 (Prosper202\Click\RepeatVisitBackfill), the same way.
        if ($ok) {
            foreach ($definitions as $definition) {
                if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::REPEAT_VISIT_BACKFILL) {
                    if (!_upgrade_repeat_visit_backfill_mark()) {
                        $ok = false;
                        _upgrade_note('failed to mark the repeat visits recorded before 1.9.82 for their backfill');
                    }
                    break;
                }
            }
        }

        // The clicks re-clicked before 1.9.79 (Prosper202\Click\ReClickBackfill),
        // the same way: the marker here, the walk from the cron.
        if ($ok) {
            foreach ($definitions as $definition) {
                if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::RECLICK_BACKFILL) {
                    if (!_upgrade_reclick_backfill_mark()) {
                        $ok = false;
                        _upgrade_note('failed to mark the clicks re-clicked before 1.9.79'
                            . ' for their backfill');
                    }
                    break;
                }
            }
        }

        // The ad click ids of the clicks a postback can still be matched to.
        if ($ok) {
            foreach ($definitions as $definition) {
                if ($definition->tableName === \Prosper202\Database\Schema\TableRegistry::CLICKS_AD_IDS) {
                    if (!_upgrade_fill_click_ad_ids()) {
                        $ok = false;
                        _upgrade_note('failed to record which clicks carry each ad click id');
                    }
                    break;
                }
            }
        }

        if ($ok) {
            foreach ($retirements as $retirement) {
                if (preg_match('/^DROP TABLE IF EXISTS `202_[a-z0-9_]+`(?:, `202_[a-z0-9_]+`)*$/', $retirement) !== 1) {
                    $ok = false;
                    _upgrade_note('refused a retirement that is not a DROP TABLE IF EXISTS of 202_ tables');
                    continue;
                }
                if (_upgrade_query($retirement) === false) {
                    $ok = false;
                    _upgrade_note('failed to remove a retired table: ' . $retirement);
                }
            }
        }

        foreach ($reconciler->getUnreconciled() as $note) {
            _upgrade_note('measurement schema difference left in place: ' . $note);
        }
        foreach ($reconciler->getErrors() as $error) {
            _upgrade_note('measurement schema reconciliation failed: ' . $error);
        }

        return $ok;
    }
}

class PROSPER202
{

    public static function prosper202_version()
    {
        $database = DB::getInstance();
        $db = $database->getConnection();

        // select the mysql version
        $version_sql = "SELECT version FROM 202_version";
        $version_result = $db->query($version_sql);

        if ($version_result === false) {
            // No such table (1146): an older 1.0.0-1.0.2 release. Any other
            // failure names no version, and read as 1.0.2 it would send the
            // ladder up from there.
            if ($db->errno === 1146) {
                return '1.0.2';
            }
            throw new \Prosper202\Database\Exceptions\QueryException(
                'MySQL query failed: ' . $db->error . ' [errno ' . $db->errno . ']'
            );
        }

        $version_row = $version_result->fetch_assoc();
        if ($version_row === false) {
            throw new \Prosper202\Database\Exceptions\QueryException('MySQL fetch failed: ' . $version_sql);
        }
        $prosper202_version = $version_row['version'] ?? null;

        // if there is no mysql version, this is an older 1.0.0-1.0.2 release, just return version 1.0.0 for simplicitly sake
        if (! $prosper202_version) {
            $prosper202_version = '1.0.2';
        }

        return $prosper202_version;
    }

    public static function php_version()
    {
        global $version;
        $php_version = $version;
        return $php_version;
    }

    // Add a static method for static calls
    public static function php_version_static()
    {
        global $version;
        return $version;
    }
}

class UPGRADE
{
    /**
     * Whether the last upgrade_databases() call found another upgrade of this
     * database already running, and so ran nothing. The pages read it to say
     * so instead of reporting a failure.
     */
    public static bool $lastRunBusy = false;

    /** Where the last ladder ended. A step taken again leaves the stored version alone, so that cannot say. */
    private static string $climbedTo = '';

    /** The first failures name the cause and the last say where the upgrade stopped, so both ends are kept. */
    private const int FIRST_FAILURES_KEPT = 20;
    private const int LAST_FAILURES_KEPT = 6;

    /** @var list<string> */
    private static array $firstFailures = [];
    /** @var list<string> */
    private static array $lastFailures = [];
    private static int $failuresDropped = 0;

    /** One thing the running upgrade could not do, in words a signed-out visitor may read (_upgrade_note()). */
    public static function noteFailure(string $shown): void
    {
        if (count(self::$firstFailures) < self::FIRST_FAILURES_KEPT) {
            self::$firstFailures[] = $shown;

            return;
        }
        self::$lastFailures[] = $shown;
        if (count(self::$lastFailures) > self::LAST_FAILURES_KEPT) {
            array_shift(self::$lastFailures);
            self::$failuresDropped++;
        }
    }

    /** Each upgrade_databases() starts with none. */
    public static function forgetFailures(): void
    {
        self::$firstFailures = [];
        self::$lastFailures = [];
        self::$failuresDropped = 0;
    }

    /**
     * What the last upgrade_databases() could not do, in order, for the page
     * to show when it answers false; the log has every line.
     *
     * @return list<string>
     */
    public static function failures(): array
    {
        $between = self::$failuresDropped === 0
            ? []
            : ['(' . self::$failuresDropped . ' more here, in the server\'s PHP error log)'];

        return [...self::$firstFailures, ...$between, ...self::$lastFailures];
    }

    /**
     * The upgrade, one at a time per database, reporting success only when the
     * stored version reached the code's. Every entry point calls this
     * (202-config/upgrade.php, the two 1-click pages, and the in-app updater
     * in functions.php).
     *
     * Serialized with a MySQL named lock on this database: the upgrade page
     * renders only when the ladder returns, so behind a proxy's read timeout
     * the operator sees a 504 while the request carries on, and a second POST
     * ran a second ladder alongside the first — racing its ALTERs — and
     * printed Success! at 1.9.75. A second caller now runs nothing
     * ($lastRunBusy). The lock belongs to the connection, so it is released if
     * the process dies.
     *
     * "Success" is the ladder reaching the code's version, not the ladder
     * returning: it returns true when a rung holds its version for the next
     * run to retry, which read as a finished upgrade.
     *
     * The client giving up must not stop the ladder between a rung's DDL and
     * its version write (every caller used to set this itself, or not at
     * all), so it is set here.
     */
    public static function upgrade_databases($time_from)
    {
        self::$lastRunBusy = false;
        self::forgetFailures();
        ignore_user_abort(true);
        set_time_limit(0);

        $lockName = "CONCAT('prosper202_upgrade:', SHA1(DATABASE()))";
        $got = _upgrade_query('SELECT GET_LOCK(' . $lockName . ', 0) AS got');
        $row = $got instanceof mysqli_result ? $got->fetch_assoc() : null;
        if (!is_array($row) || $row['got'] === null) {
            _upgrade_note('could not take the upgrade lock; nothing was run.');

            return false;
        }
        if ((int) $row['got'] !== 1) {
            self::$lastRunBusy = true;
            _upgrade_note('another upgrade of this database is running; nothing was run.');

            return false;
        }

        try {
            return self::underTheLock($time_from, $lockName);
        } catch (\Prosper202\Database\Exceptions\QueryException | \mysqli_sql_exception $e) {
            // A read the upgrade cannot do without failed (the connection
            // was lost): the caller gets false and the note, not the throw.
            $tagged = preg_match('/\[errno (\d+)\]/', $e->getMessage(), $m) === 1;
            $errno = $tagged ? (int) $m[1] : (int) $e->getCode();
            _upgrade_note('the upgrade stopped on a failed read of the database [errno ' . $errno . ']: '
                . p202FailedQueryMessage($errno, $e->getMessage()));

            return false;
        }
    }

    /** The ladder and what follows it, with the upgrade lock held; it releases the lock. */
    private static function underTheLock($time_from, string $lockName): bool
    {
        // The ladder's own rewrites are not anyone's changes, and until it is done
        // there may be no audit log: the upgrade is one line, once it is whole.
        $connection = DB::getInstance()->getConnection();
        $audited = $connection instanceof \Prosper202\Audit\AuditedMysqli ? $connection : null;
        $was = (string) PROSPER202::prosper202_version();
        $resume = $audited?->pause();
        try {
            $before = (string) PROSPER202::prosper202_version();
            $code = (string) PROSPER202::php_version();
            // A newer database's version is set back by the ladder; nothing here repairs it.
            $newer = version_compare($before, $code, '>');
            self::$climbedTo = '';
            $laddered = self::ladder($time_from);
            if ($laddered === true && $before === $code && self::$climbedTo !== $code) {
                _upgrade_note('the ' . $code . ' step did not finish (see the messages above). The database keeps version '
                    . $code . ', and its missing changes are made on the next run.');
                $laddered = false;
            }
            if ($laddered === true && !$newer && PROSPER202::prosper202_version() === '1.9.84'
                && PROSPER202::php_version() === '1.9.84') {
                $laddered = \Prosper202\PaymentNotification\Shopify\SettlementSchema::repair(
                    DB::getInstance()->getConnection()
                );
                if ($laddered) {
                    $laddered = \Prosper202\Notifications\NotificationSchema::repair(DB::getInstance()->getConnection());
                }
                if ($laddered) {
                    $laddered = \Prosper202\Conversion\Ledger\IngestionTime::repair(DB::getInstance()->getConnection());
                }
                if ($laddered) {
                    $laddered = \Prosper202\Attribution\RollupCurrencySchema::repair(DB::getInstance()->getConnection());
                }
                if ($laddered) {
                    $laddered = \Prosper202\PaymentNotification\ProviderReceiptSchema::repair(DB::getInstance()->getConnection());
                }
                if ($laddered) {
                    $laddered = \Prosper202\Conversion\PostbackAuth\SavedPostbackSchema::repair(DB::getInstance()->getConnection());
                }
                if ($laddered && _upgrade_postback_coverage_needs_repair()) {
                    $laddered = _upgrade_schedule_postback_token();
                }
                if ($laddered) {
                    $laddered = _upgrade_record_step();
                }
            }
        } finally {
            _upgrade_query('SELECT RELEASE_LOCK(' . $lockName . ')');
            if ($resume !== null) {
                $resume();
            }
        }
        if ($laddered !== true) {
            return false;
        }
        // The version this ladder climbs to is the version of the code that
        // is running it: PROSPER202::php_version(), loaded with this class.
        // Not the files on disk — a 1-click upgrade swaps them mid-request,
        // after this class was loaded, so the ladder that just ran is the old
        // one, and the next request's upgrade check runs the new one.
        $stored = (string) PROSPER202::prosper202_version();
        $code = (string) PROSPER202::php_version();
        if ($stored !== $code) {
            _upgrade_note('the ladder stopped at ' . $stored . ' (the code is ' . $code
                . '); see the messages above. Run the upgrade again.');

            return false;
        }
        if ($was !== $stored) {
            $audited?->recordUpgrade($was, $stored);
        }

        return true;
    }

    /** The rungs, in order (the historical body of upgrade_databases()). */
    private static function ladder($time_from)
    {
        global $dbname;

        ini_set('max_execution_time', 60 * 20);
        ini_set('max_input_time', 60 * 20);

        //Try to disable mysql strict mode
        $sql = "SET session sql_mode= ''";
        $result = _upgrade_query($sql);

        $partition_start = time();
        $partition_end = strtotime('+3 years', $partition_start);
        $p_count = 0;

        // get the old version using static methods
        $prosper202_version = PROSPER202::prosper202_version();
        $php_version = PROSPER202::php_version();
        // Stamped by an earlier build of this version: its step runs again.
        if (\Prosper202\Database\PrereleaseRepair::needed(DB::getInstance()->getConnection(), (string) $prosper202_version)) {
            $prosper202_version = \Prosper202\Database\PrereleaseRepair::REPLAY_FROM;
        }

        // if the mysql is 1.0.2, upgrade to 1.0.3
        if ($prosper202_version == '1.0.2') {

            // create the new mysql version table
            $sql = "CREATE TABLE IF NOT EXISTS `202_version` (
					  `version` varchar(50) NOT NULL
					) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // drop the old table
            $sql = "DROP TABLE `202_sort_landings`";
            $result = _upgrade_query($sql);

            // create the new landing page sorting table
            $sql = "CREATE TABLE IF NOT EXISTS `202_sort_landing_pages` (
				  `sort_landing_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
				  `user_id` mediumint(8) unsigned NOT NULL,
				  `landing_page_id` mediumint(8) unsigned NOT NULL,
				  `sort_landing_page_clicks` mediumint(8) unsigned NOT NULL,
				  `sort_landing_page_click_throughs` mediumint(8) unsigned NOT NULL,
				  `sort_landing_page_ctr` decimal(10,2) NOT NULL,
				  `sort_landing_page_leads` mediumint(8) unsigned NOT NULL,
				  `sort_landing_page_su_ratio` decimal(10,2) NOT NULL,
				  `sort_landing_page_payout` decimal(6,2) NOT NULL,
				  `sort_landing_page_epc` decimal(10,2) NOT NULL,
				  `sort_landing_page_avg_cpc` decimal(5,2) NOT NULL,
				  `sort_landing_page_income` decimal(10,2) NOT NULL,
				  `sort_landing_page_cost` decimal(10,2) NOT NULL,
				  `sort_landing_page_net` decimal(10,2) NOT NULL,
				  `sort_landing_page_roi` decimal(10,2) NOT NULL,
				  PRIMARY KEY (`sort_landing_id`),
				  KEY `user_id` (`user_id`),
				  KEY `landing_page_id` (`landing_page_id`),
				  KEY `sort_landing_page_clicks` (`sort_landing_page_clicks`),
				  KEY `sort_landing_page_click_throughs` (`sort_landing_page_click_throughs`),
				  KEY `sort_landing_page_ctr` (`sort_landing_page_ctr`),
				  KEY `sort_landing_page_leads` (`sort_landing_page_leads`),
				  KEY `sort_landing_page_su_ratio` (`sort_landing_page_su_ratio`),
				  KEY `sort_landing_page_payout` (`sort_landing_page_payout`),
				  KEY `sort_landing_page_epc` (`sort_landing_page_epc`),
				  KEY `sort_landing_page_avg_cpc` (`sort_landing_page_avg_cpc`),
				  KEY `sort_landing_page_income` (`sort_landing_page_income`),
				  KEY `sort_landing_page_cost` (`sort_landing_page_cost`),
				  KEY `sort_landing_page_net` (`sort_landing_page_net`),
				  KEY `sort_landing_page_roi` (`sort_landing_page_roi`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // this is now up to 1.0.3
            $sql = "INSERT INTO 202_version SET version='1.0.3'";
            $result = _upgrade_query($sql);

            // now set the new mysql version
            $prosper202_version = '1.0.3';
        }

        // upgrade from 1.0.3 to 1.0.4
        if ($prosper202_version == '1.0.3') {
            $sql = "UPDATE 202_version SET version='1.0.4'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.0.4';
        }

        // upgrade from 1.0.4 to 1.0.5
        if ($prosper202_version == '1.0.4') {
            $sql = "UPDATE 202_version SET version='1.0.5'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.0.5';
        }

        // upgrade from 1.0.5 to 1.0.6
        if ($prosper202_version == '1.0.5') {
            $sql = "UPDATE 202_version SET version='1.0.6'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.0.6';
        }

        // upgrade from 1.0.6 to 1.1.0 - here we had some database modifications to make it scale better.
        if ($prosper202_version == '1.0.6') {

            // this is upgrading things to BIGINT
            $result = _upgrade_query("ALTER TABLE `202_clicks` 			CHANGE `click_id` `click_id` BIGINT UNSIGNED NOT NULL");
            $result = _upgrade_query("ALTER TABLE `202_clicks_advance` 	CHANGE `click_id` `click_id` BIGINT UNSIGNED NOT NULL , 
																			CHANGE `keyword_id` `keyword_id` BIGINT UNSIGNED NOT NULL ,
																			CHANGE `ip_id` `ip_id` BIGINT UNSIGNED NOT NULL");
            $result = _upgrade_query(" ALTER TABLE `202_clicks_counter` 	CHANGE `click_id` `click_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT  ");
            $result = _upgrade_query(" ALTER TABLE `202_clicks_record` 	CHANGE `click_id` `click_id` BIGINT UNSIGNED NOT NULL  ");
            $result = _upgrade_query(" ALTER TABLE `202_clicks_site` 		CHANGE `click_id` `click_id` BIGINT UNSIGNED NOT NULL ,
																			CHANGE `click_referer_site_url_id` `click_referer_site_url_id` BIGINT UNSIGNED NOT NULL ,
																			CHANGE `click_landing_site_url_id` `click_landing_site_url_id` BIGINT UNSIGNED NOT NULL ,
																			CHANGE `click_outbound_site_url_id` `click_outbound_site_url_id` BIGINT UNSIGNED NOT NULL ,
																			CHANGE `click_cloaking_site_url_id` `click_cloaking_site_url_id` BIGINT UNSIGNED NOT NULL ,
																			CHANGE `click_redirect_site_url_id` `click_redirect_site_url_id` BIGINT UNSIGNED NOT NULL ");
            $result = _upgrade_query(" ALTER TABLE `202_clicks_spy` 		CHANGE `click_id` `click_id` BIGINT UNSIGNED NOT NULL  ");
            $result = _upgrade_query(" ALTER TABLE `202_ips` 			CHANGE `ip_id` `ip_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT  ");
            $result = _upgrade_query(" ALTER TABLE `202_keywords` 		CHANGE `keyword_id` `keyword_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT  ");
            $result = _upgrade_query(" ALTER TABLE `202_last_ips` 		CHANGE `ip_id` `ip_id` BIGINT NOT NULL  ");
            $result = _upgrade_query(" ALTER TABLE `202_mysql_errors` 	CHANGE `ip_id` `ip_id` BIGINT UNSIGNED NOT NULL ,
																			CHANGE `site_id` `site_id` BIGINT UNSIGNED NOT NULL ");
            $result = _upgrade_query(" ALTER TABLE `202_site_domains` 	CHANGE `site_domain_id` `site_domain_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT  ");
            $result = _upgrade_query(" ALTER TABLE `202_site_urls` 		CHANGE `site_url_id` `site_url_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT ,
																			CHANGE `site_domain_id` `site_domain_id` BIGINT UNSIGNED NOT NULL ");
            $result = _upgrade_query(" ALTER TABLE `202_sort_ips` CHANGE `ip_id` `ip_id` BIGINT UNSIGNED NOT NULL  ");
            $result = _upgrade_query(" ALTER TABLE `202_sort_keywords` CHANGE `keyword_id` `keyword_id` BIGINT UNSIGNED NOT NULL  ");
            $result = _upgrade_query(" ALTER TABLE `202_sort_referers` CHANGE `referer_id` `referer_id` BIGINT UNSIGNED NOT NULL  ");
            $result = _upgrade_query(" ALTER TABLE `202_users` CHANGE `user_last_login_ip_id` `user_last_login_ip_id` BIGINT UNSIGNED NOT NULL  ");

            // mysql version set to 1.1.0 now
            $sql = "UPDATE 202_version SET version='1.1.0'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.1.0';
        }

        // upgrade from 1.1.0 to 1.1.1
        if ($prosper202_version == '1.1.0') {
            $sql = "UPDATE 202_version SET version='1.1.1'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.1.1';
        }

        // upgrade from 1.1.1 to 1.1.2
        if ($prosper202_version == '1.1.1') {
            $sql = "UPDATE 202_version SET version='1.1.2'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.1.2';
        }

        // upgrade from 1.1.2 to 1.2.0
        if ($prosper202_version == '1.1.2') {

            $result = _upgrade_query("	 CREATE TABLE IF NOT EXISTS `202_rotations` (
										  `aff_campaign_id` mediumint(8) unsigned NOT NULL,
										  `rotation_num` tinyint(4) NOT NULL,
										  PRIMARY KEY (`aff_campaign_id`)
										) ENGINE=MEMORY DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

            $result = _upgrade_query("	INSERT INTO 202_browsers SET browser_id = '9', browser_name = 'Chrome'");
            $result = _upgrade_query("	INSERT INTO 202_browsers SET browser_id = '10', browser_name = 'Mobile'");
            $result = _upgrade_query("	INSERT INTO 202_browsers SET browser_id = '11', browser_name = 'Console'");
            $result = _upgrade_query(" 	ALTER TABLE  `202_clicks` CHANGE  `click_cpc`  `click_cpc` DECIMAL( 7, 5 ) NOT NULL ");
            $result = _upgrade_query(" 	ALTER TABLE  `202_trackers` CHANGE  `click_cpc`  `click_cpc` DECIMAL( 7, 5 ) NOT NULL ");

            $result = _upgrade_query(" 	ALTER TABLE  `202_users_pref` ADD  `user_cpc_or_cpv` CHAR( 3 ) NOT NULL DEFAULT  'cpc' AFTER  `user_pref_chart` ; ");
            $result = _upgrade_query(" 	ALTER TABLE  `202_users_pref` ADD  `user_keyword_searched_or_bidded` VARCHAR( 255 ) NOT NULL DEFAULT  'searched' AFTER  `user_cpc_or_cpv` ; ");

            $result = _upgrade_query(" 	ALTER TABLE  `202_aff_campaigns` ADD  `aff_campaign_url_2` TEXT NOT NULL AFTER  `aff_campaign_url` ,
										ADD  `aff_campaign_url_3` TEXT NOT NULL AFTER  `aff_campaign_url_2` ,
										ADD  `aff_campaign_url_4` TEXT NOT NULL AFTER  `aff_campaign_url_3` ,
										ADD  `aff_campaign_url_5` TEXT NOT NULL AFTER  `aff_campaign_url_4` ;");

            $result = _upgrade_query(" 	ALTER TABLE  `202_aff_campaigns` CHANGE  `aff_campaign_url`  `aff_campaign_url` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL");

            $result = _upgrade_query(" 	ALTER TABLE  `202_aff_campaigns` ADD  `aff_campaign_rotate` TINYINT( 1 ) NOT NULL DEFAULT  '0' AFTER  `aff_campaign_time` ;");

            $result = _upgrade_query(" 	ALTER TABLE`202_sort_breakdowns` CHANGE `sort_breakdown_avg_cpc` `sort_breakdown_avg_cpc` DECIMAL( 7, 5 ) NOT NULL ,
										CHANGE `sort_breakdown_cost` `sort_breakdown_cost` DECIMAL( 13, 5 ) NOT NULL ,
										CHANGE `sort_breakdown_net` `sort_breakdown_net` DECIMAL( 13, 5 ) NOT NULL;");

            $result = _upgrade_query(" 	ALTER TABLE`202_sort_ips` CHANGE `sort_ip_avg_cpc` `sort_ip_avg_cpc` DECIMAL( 7, 5 ) NOT NULL ,
										CHANGE `sort_ip_cost` `sort_ip_cost` DECIMAL( 13, 5 ) NOT NULL ,
										CHANGE `sort_ip_net` `sort_ip_net` DECIMAL( 13, 5 ) NOT NULL;");

            $result = _upgrade_query(" 	ALTER TABLE`202_sort_keywords` CHANGE `sort_keyword_avg_cpc` `sort_keyword_avg_cpc` DECIMAL( 7, 5 ) NOT NULL ,
										CHANGE `sort_keyword_cost` `sort_keyword_cost` DECIMAL( 13, 5 ) NOT NULL ,
										CHANGE `sort_keyword_net` `sort_keyword_net` DECIMAL( 13, 5 ) NOT NULL;");

            $result = _upgrade_query("   ALTER TABLE`202_sort_landing_pages` CHANGE `sort_landing_page_avg_cpc` `sort_landing_page_avg_cpc` DECIMAL( 7, 5 ) NOT NULL ,
										CHANGE `sort_landing_page_cost` `sort_landing_page_cost` DECIMAL( 13, 5 ) NOT NULL ,
										CHANGE `sort_landing_page_net` `sort_landing_page_net` DECIMAL( 13, 5 ) NOT NULL;");

            $result = _upgrade_query(" 	ALTER TABLE`202_sort_referers` CHANGE `sort_referer_avg_cpc` `sort_referer_avg_cpc` DECIMAL( 7, 5 ) NOT NULL ,
										CHANGE `sort_referer_cost` `sort_referer_cost` DECIMAL( 13, 5 ) NOT NULL ,
										CHANGE `sort_referer_net` `sort_referer_net` DECIMAL( 13, 5 ) NOT NULL;");

            $result = _upgrade_query(" 	ALTER TABLE`202_sort_text_ads` CHANGE `sort_text_ad_avg_cpc` `sort_text_ad_avg_cpc` DECIMAL( 7, 5 ) NOT NULL ,
										CHANGE `sort_text_ad_cost` `sort_text_ad_cost` DECIMAL( 13, 5 ) NOT NULL ,
										CHANGE `sort_text_ad_net` `sort_text_ad_net` DECIMAL( 13, 5 ) NOT NULL; ");

            $sql = "UPDATE 202_version SET version='1.2.0'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.2.0';
        }

        // upgrade from 1.2.0 to 1,2,1
        if ($prosper202_version == '1.2.0') {
            $sql = "UPDATE 202_version SET version='1.2.1'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.2.1';
        }

        // upgrade from 1.2.1 to 1.3.0
        if ($prosper202_version == '1.2.1') {

            $result = _upgrade_query(" 	ALTER TABLE  `202_users` ADD  `user_api_key` VARCHAR( 255 ) NOT NULL AFTER  `user_pass_time` ; ");
            $result = _upgrade_query(" 	ALTER TABLE  `202_users` ADD  `user_stats202_app_key` VARCHAR( 255 ) NOT NULL AFTER  `user_api_key` ; ");
            $sql = "UPDATE 202_version SET version='1.3.0'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.3.0';
        }

        // upgrade from 1.3.0 to 1.3.1
        if ($prosper202_version == '1.3.0') {

            $result = _upgrade_query(" 	ALTER TABLE  `202_clicks_spy` ENGINE = InnoDB ");
            $result = _upgrade_query(" 	ALTER TABLE  `202_last_ips` ENGINE = InnoDB ");

            $sql = "UPDATE 202_version SET version='1.3.1'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.3.1';
        }

        // upgrade from 1.3.1 to 1.3.2
        if ($prosper202_version == '1.3.1') {

            $result = _upgrade_query(" 	ALTER TABLE  `202_clicks_spy` ENGINE = InnoDB ");
            $result = _upgrade_query(" 	ALTER TABLE  `202_last_ips` ENGINE = InnoDB ");

            $sql = "UPDATE 202_version SET version='1.3.2'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.3.2';
        }

        // upgrade from 1.3.2 to 1.4
        if ($prosper202_version == '1.3.2') {

            $result = _upgrade_query("	ALTER TABLE 202_users_pref ADD COLUMN `user_tracking_domain` varchar(255) NOT NULL DEFAULT '';");
            $result = _upgrade_query("	ALTER TABLE 202_users_pref ADD COLUMN `user_pref_group_1` tinyint(3);");
            $result = _upgrade_query("	ALTER TABLE 202_users_pref ADD COLUMN `user_pref_group_2` tinyint(3);");
            $result = _upgrade_query("	ALTER TABLE 202_users_pref ADD COLUMN `user_pref_group_3` tinyint(3);");
            $result = _upgrade_query("	ALTER TABLE 202_users_pref ADD COLUMN `user_pref_group_4` tinyint(3);");

            $result = _upgrade_query("	UPDATE 202_aff_campaigns SET aff_campaign_url=CONCAT(aff_campaign_url,'[[subid]]') ");

            $result = _upgrade_query(" 	CREATE TABLE `202_clicks_tracking` (
										  `click_id` bigint(20) unsigned NOT NULL,
										  `c1` varchar(255) NOT NULL DEFAULT '',
										  `c2` varchar(255) NOT NULL DEFAULT '',
										  `c3` varchar(255) NOT NULL DEFAULT '',
										  `c4` varchar(255) NOT NULL DEFAULT '',
										  PRIMARY KEY (`click_id`)
										) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

            $sql = "UPDATE 202_version SET version='1.4'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.4';
        }

        // upgrade from 1.4 to 1.4.1
        if ($prosper202_version == '1.4') {
            $result = _upgrade_query(" 	CREATE TABLE `202_tracking_c1` (
										  `c1_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
										  `c1` varchar(50) NOT NULL,
										  PRIMARY KEY (`c1_id`),
										  UNIQUE KEY `c1` (`c1`(191))
										) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

            $result = _upgrade_query(" 	CREATE TABLE `202_tracking_c2` (
										  `c2_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
										  `c2` varchar(50) NOT NULL,
										  PRIMARY KEY (`c2_id`),
										  UNIQUE KEY `c2` (`c2`(191))
										) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

            $result = _upgrade_query(" 	CREATE TABLE `202_tracking_c3` (
										  `c3_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
										  `c3` varchar(50) NOT NULL,
										  PRIMARY KEY (`c3_id`),
										  UNIQUE KEY `c3` (`c3`(191))
										) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

            $result = _upgrade_query(" 	CREATE TABLE `202_tracking_c4` (
										  `c4_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
										  `c4` varchar(50) NOT NULL,
										  PRIMARY KEY (`c4_id`),
										  UNIQUE KEY `c4` (`c4`(191))
										) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");
            $sql = "UPDATE 202_version SET version='1.4.1'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.4.1';
        }

        // upgrade from 1.4.1 to 1.4.2
        if ($prosper202_version == '1.4.1') {
            $result = _upgrade_query(" 	 DROP TABLE `202_clicks_tracking`; ");

            $result = _upgrade_query(" 	 CREATE TABLE `202_clicks_tracking` (
										  `click_id` bigint(20) unsigned NOT NULL,
										  `c1_id` bigint(20) NOT NULL,
										  `c2_id` bigint(20) NOT NULL,
										  `c3_id` bigint(20) NOT NULL,
										  `c4_id` bigint(20) NOT NULL,
										  PRIMARY KEY (`click_id`)
										) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

            $sql = "UPDATE 202_version SET version='1.4.2'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.4.2';
        }

        // upgrade from 1.4.2 to 1.4.3
        if ($prosper202_version == '1.4.2') {

            $result = _upgrade_query(" 	ALTER TABLE  `202_clicks_spy` ENGINE = InnoDB ");
            $result = _upgrade_query(" 	ALTER TABLE  `202_last_ips` ENGINE = InnoDB ");

            $sql = "UPDATE 202_version SET version='1.4.3'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.4.3';
        }

        // upgrade from 1.4.3 to 1.5
        if ($prosper202_version == '1.4.3') {

            $sql = "UPDATE 202_version SET version='1.5'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.5';
        }

        // upgrade from 1.5 to 1.5.1
        if ($prosper202_version == '1.5') {

            $sql = "UPDATE 202_version SET version='1.5.1'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.5.1';
        }

        // upgrade from 1.5.1 to 1.6
        if ($prosper202_version == '1.5.1') {

            $result = _upgrade_query("CREATE TABLE IF NOT EXISTS `202_alerts` (
			  `prosper_alert_id` int(11) NOT NULL,
			  `prosper_alert_seen` tinyint(1) NOT NULL,
			  UNIQUE KEY `prosper_alert_id` (`prosper_alert_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

            $result = _upgrade_query("CREATE TABLE IF NOT EXISTS `202_offers` (
				  `user_id` mediumint(8) unsigned NOT NULL,
				  `offer_id` mediumint(10) unsigned NOT NULL,
				  `offer_seen` tinyint(1) NOT NULL DEFAULT '1',
				  UNIQUE KEY `user_id` (`user_id`,`offer_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;");

            $result = _upgrade_query("ALTER TABLE  `202_cronjobs` ENGINE = InnoDB;");

            $sql = "UPDATE 202_version SET version='1.6'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.6';
        }

        // upgrade from 1.6 beta to 1.6.1 stable
        if ($prosper202_version == '1.6') {

            $sql = "UPDATE 202_version SET version='1.6.1'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.6.1';
        }

        // upgrade from 1.6.1 to 1.6.2 beta
        if ($prosper202_version == '1.6.1') {

            $sql = "UPDATE 202_version SET version='1.6.2'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.6.2';
        }

        // upgrade from 1.6.2 to 1.7 beta
        if ($prosper202_version == '1.6.2') {

            $sql = "UPDATE 202_version SET version='1.7'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.7';

            $sql = "CREATE TABLE IF NOT EXISTS `202_pixel_types` (
  			  `pixel_type_id` TINYINT UNSIGNED NOT NULL AUTO_INCREMENT ,
  		  	  `pixel_type` VARCHAR(45) NULL ,
  			  PRIMARY KEY (`pixel_type_id`) ,
  		      UNIQUE INDEX `pixel_type_UNIQUE` (`pixel_type` ASC) 
  			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_ppc_account_pixels` (
 			  `pixel_id` mediumint(8) unsigned NOT NULL auto_increment,
  			  `pixel_code` text NOT NULL,
  			  `pixel_type_id` mediumint(8) unsigned NOT NULL,
  			  `ppc_account_id` mediumint(8) unsigned NOT NULL,
  			  PRIMARY KEY  (`pixel_id`)
 			  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_clicks_total` (
			  `click_count` int(20) unsigned NOT NULL default '0',
 			  PRIMARY KEY  (`click_count`)
			  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "INSERT IGNORE INTO `202_pixel_types` (`pixel_type`) VALUES 
			  ('Image'),
			  ('Iframe'),
			  ('Javascript'),
			  ('Postback')";
            $result = _upgrade_query($sql);

            $sql = "INSERT IGNORE INTO `202_platforms` (`platform_name`) VALUES 
			  ('Mobile'),
			  ('Tablet');";
            $result = _upgrade_query($sql);

            $sql = "INSERT IGNORE INTO `202_clicks_total` (`click_count`) VALUES
		(0);";
            $result = _upgrade_query($sql);
        }

        // upgrade from 1.7 beta to 1.7.1 beta
        if ($prosper202_version == '1.7') {

            $sql = "UPDATE 202_version SET version='1.7.1'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.7.1';
            $sql = "CREATE TABLE IF NOT EXISTS `202_sort_keywords_lpctr` (
  			  `sort_keyword_id` int(10) unsigned NOT NULL auto_increment,
  			  `user_id` mediumint(8) unsigned NOT NULL,
  			  `keyword_id` bigint(20) unsigned NOT NULL,
 			  `sort_keyword_clicks` mediumint(8) unsigned NOT NULL,
 			  `sort_keyword_click_throughs` mediumint(8) unsigned NOT NULL,
		      `sort_keyword_ctr` decimal(10,2) NOT NULL,  
 		      `sort_keyword_leads` mediumint(8) unsigned NOT NULL,
			  `sort_keyword_su_ratio` decimal(10,2) NOT NULL,
			  `sort_keyword_payout` decimal(6,2) NOT NULL,
			  `sort_keyword_epc` decimal(10,2) NOT NULL,
			  `sort_keyword_avg_cpc` decimal(7,5) NOT NULL,
			  `sort_keyword_income` decimal(10,2) NOT NULL,
			  `sort_keyword_cost` decimal(13,5) NOT NULL,
			  `sort_keyword_net` decimal(13,5) NOT NULL,
  			  `sort_keyword_roi` decimal(10,2) NOT NULL,
			  PRIMARY KEY  (`sort_keyword_id`),
			  KEY `user_id` (`user_id`),
			  KEY `keyword_id` (`keyword_id`),
			  KEY `sort_keyword_clicks` (`sort_keyword_clicks`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sort_text_ads_lpctr` (
  `sort_text_ad_id` int(10) unsigned NOT NULL auto_increment,
  `user_id` mediumint(8) unsigned NOT NULL,
  `text_ad_id` mediumint(8) unsigned NOT NULL,
  `sort_text_ad_clicks` mediumint(8) unsigned NOT NULL,
  `sort_text_ad_click_throughs` mediumint(8) unsigned NOT NULL,
  `sort_text_ad_ctr` decimal(10,2) NOT NULL,  
  `sort_text_ad_leads` mediumint(8) unsigned NOT NULL,
  `sort_text_ad_su_ratio` decimal(10,2) NOT NULL,
  `sort_text_ad_payout` decimal(6,2) NOT NULL,
  `sort_text_ad_epc` decimal(10,2) NOT NULL,
  `sort_text_ad_avg_cpc` decimal(7,5) NOT NULL,
  `sort_text_ad_income` decimal(10,2) NOT NULL,
  `sort_text_ad_cost` decimal(13,5) NOT NULL,
  `sort_text_ad_net` decimal(13,5) NOT NULL,
  `sort_text_ad_roi` decimal(10,2) NOT NULL,
  PRIMARY KEY  (`sort_text_ad_id`),
  KEY `user_id` (`user_id`),
  KEY `keyword_id` (`text_ad_id`),
  KEY `sort_keyword_clicks` (`sort_text_ad_clicks`),
  KEY `sort_keyword_leads` (`sort_text_ad_leads`),
  KEY `sort_keyword_signup_ratio` (`sort_text_ad_su_ratio`),
  KEY `sort_keyword_payout` (`sort_text_ad_payout`),
  KEY `sort_keyword_epc` (`sort_text_ad_epc`),
  KEY `sort_keyword_cpc` (`sort_text_ad_avg_cpc`),
  KEY `sort_keyword_income` (`sort_text_ad_income`),
  KEY `sort_keyword_cost` (`sort_text_ad_cost`),
  KEY `sort_keyword_net` (`sort_text_ad_net`),
  KEY `sort_keyword_roi` (`sort_text_ad_roi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sort_referers_lpctr` (
  `sort_referer_id` int(10) unsigned NOT NULL auto_increment,
  `user_id` mediumint(8) unsigned NOT NULL,
  `referer_id` bigint(20) unsigned NOT NULL,
  `sort_referer_clicks` mediumint(8) unsigned NOT NULL,
  `sort_referer_click_throughs` mediumint(8) unsigned NOT NULL,
  `sort_referer_ctr` decimal(10,2) NOT NULL,
  `sort_referer_leads` mediumint(8) unsigned NOT NULL,
  `sort_referer_su_ratio` decimal(10,2) NOT NULL,
  `sort_referer_payout` decimal(6,2) NOT NULL,
  `sort_referer_epc` decimal(10,2) NOT NULL,
  `sort_referer_avg_cpc` decimal(7,5) NOT NULL,
  `sort_referer_income` decimal(10,2) NOT NULL,
  `sort_referer_cost` decimal(13,5) NOT NULL,
  `sort_referer_net` decimal(13,5) NOT NULL,
  `sort_referer_roi` decimal(10,2) NOT NULL,
  PRIMARY KEY  (`sort_referer_id`),
  KEY `user_id` (`user_id`),
  KEY `keyword_id` (`referer_id`),
  KEY `sort_keyword_clicks` (`sort_referer_clicks`),
  KEY `sort_keyword_leads` (`sort_referer_leads`),
  KEY `sort_keyword_signup_ratio` (`sort_referer_su_ratio`),
  KEY `sort_keyword_payout` (`sort_referer_payout`),
  KEY `sort_keyword_epc` (`sort_referer_epc`),
  KEY `sort_keyword_cpc` (`sort_referer_avg_cpc`),
  KEY `sort_keyword_income` (`sort_referer_income`),
  KEY `sort_keyword_cost` (`sort_referer_cost`),
  KEY `sort_keyword_net` (`sort_referer_net`),
  KEY `sort_keyword_roi` (`sort_referer_roi`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_tracking_c1` CHANGE COLUMN `c1` `c1` VARCHAR(350) NOT NULL  ;";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_tracking_c2` CHANGE COLUMN `c2` `c2` VARCHAR(350) NOT NULL  ;";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_tracking_c3` CHANGE COLUMN `c3` `c3` VARCHAR(350) NOT NULL  ;";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_tracking_c4` CHANGE COLUMN `c4` `c4` VARCHAR(350) NOT NULL  ;";
            $result = _upgrade_query($sql);
        }

        // upgrade from 1.7.1 to 1.7.2 beta
        if ($prosper202_version == '1.7.1') {

            $sql = "UPDATE 202_version SET version='1.7.2'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.7.2';
        }

        // upgrade from 1.7.2 to 1.7.3
        if ($prosper202_version == '1.7.2') {

            $sql = "UPDATE 202_version SET version='1.7.3'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.7.3';
            $sql = "ALTER TABLE `202_users` MODIFY COLUMN `user_timezone` VARCHAR(50) NOT NULL default 'Pacific/Pitcairn';";
            $result = _upgrade_query($sql);
            $sql = "UPDATE `202_users` SET user_timezone='Pacific/Pitcairn' WHERE user_id=1";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_sort_breakdowns`" . " ADD `sort_breakdown_click_throughs` mediumint(8) unsigned NOT NULL AFTER `sort_breakdown_clicks`," . " ADD `sort_breakdown_ctr` decimal(10,2) NOT NULL AFTER `sort_breakdown_click_throughs`," . " ADD KEY `sort_breakdown_click_throughs` (`sort_breakdown_click_throughs`)," . " ADD KEY `sort_breakdown_ctr` (`sort_breakdown_ctr`)";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_clicks_spy` ADD INDEX (`click_id`)";
            $result = _upgrade_query($sql);
            $sql = "INSERT INTO `202_pixel_types` (`pixel_type`) VALUES ('Raw')";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `cache_time` VARCHAR(4) NOT NULL default '0';";
            $result = _upgrade_query($sql);
        }

        // upgrade from 1.7.3 to 1.7.4
        if ($prosper202_version == '1.7.3') {

            $sql = "UPDATE 202_version SET version='1.7.4'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.7.4';
            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `cb_key` VARCHAR(250) NOT NULL;";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `cb_verified` tinyint(1) NOT NULL default '0';";
            $result = _upgrade_query($sql);
        }

        // upgrade from 1.7.4 to 1.7.5
        if ($prosper202_version == '1.7.4') {

            $sql = "UPDATE 202_version SET version='1.7.5'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.7.5';
        }

        // upgrade from 1.7.5 to 1.7.6
        if ($prosper202_version == '1.7.5') {

            $sql = "UPDATE 202_version SET version='1.7.6'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.7.6';
            $sql = "ALTER TABLE `202_users` ADD COLUMN `clickserver_api_key` VARCHAR(250) NOT NULL;";
            $result = _upgrade_query($sql);
        }

        // upgrade from 1.7.6 to 1.8.0
        if ($prosper202_version == '1.7.6') {

            $sql = "UPDATE 202_version SET version='1.8.0'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.0';
        }

        // upgrade from 1.8.0 to 1.8.1
        if ($prosper202_version == '1.8.0') {

            $sql = "UPDATE 202_version SET version='1.8.1'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.1';
        }

        // upgrade from 1.8.1 to 1.8.2
        if ($prosper202_version == '1.8.1') {

            $sql = "UPDATE 202_version SET version='1.8.2'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.2';
        }

        // upgrade from 1.8.2 to 1.8.2.1
        if ($prosper202_version == '1.8.2') {

            $sql = "DROP TABLE IF EXISTS 202_locations";
            $result = _upgrade_query($sql);
            $sql = "DROP TABLE IF EXISTS 202_locations_country";
            $result = _upgrade_query($sql);
            $sql = "DROP TABLE IF EXISTS 202_locations_city";
            $result = _upgrade_query($sql);
            $sql = "DROP TABLE IF EXISTS 202_locations_block";
            $result = _upgrade_query($sql);
            $sql = "DROP TABLE IF EXISTS 202_locations_coordinates";
            $result = _upgrade_query($sql);
            $sql = "DROP TABLE IF EXISTS 202_locations_region";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_clicks_advance` ADD COLUMN `country_id` bigint(20) unsigned NOT NULL;";
            $result = _upgrade_query($sql);
            $sql = "ALTER TABLE `202_clicks_advance` ADD COLUMN `city_id` bigint(20) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_locations_city` (
				  `city_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				  `main_country_id` mediumint(8) unsigned NOT NULL,
				  `city_name` varchar(50) NOT NULL DEFAULT '',
				  PRIMARY KEY (`city_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_locations_country` (
				  `country_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				  `country_code` varchar(3) NOT NULL DEFAULT '',
				  `country_name` varchar(50) NOT NULL DEFAULT '',
				  PRIMARY KEY (`country_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_sort_cities` (
			  `sort_city_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` mediumint(8) unsigned NOT NULL,
			  `city_id` bigint(20) unsigned NOT NULL,
			  `country_id` bigint(20) unsigned NOT NULL,
			  `sort_city_clicks` mediumint(8) unsigned NOT NULL,
			  `sort_city_leads` mediumint(8) unsigned NOT NULL,
			  `sort_city_su_ratio` decimal(10,2) NOT NULL,
			  `sort_city_payout` decimal(6,2) NOT NULL,
			  `sort_city_epc` decimal(10,2) NOT NULL,
			  `sort_city_avg_cpc` decimal(7,5) NOT NULL,
			  `sort_city_income` decimal(10,2) NOT NULL,
			  `sort_city_cost` decimal(13,5) NOT NULL,
			  `sort_city_net` decimal(13,5) NOT NULL,
			  `sort_city_roi` decimal(10,2) NOT NULL,
			  PRIMARY KEY (`sort_city_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_sort_countries` (
				  `sort_country_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
				  `user_id` mediumint(8) unsigned NOT NULL,
				  `country_id` bigint(20) unsigned NOT NULL,
				  `sort_country_clicks` mediumint(8) unsigned NOT NULL,
				  `sort_country_leads` mediumint(8) unsigned NOT NULL,
				  `sort_country_su_ratio` decimal(10,2) NOT NULL,
				  `sort_country_payout` decimal(6,2) NOT NULL,
				  `sort_country_epc` decimal(10,2) NOT NULL,
				  `sort_country_avg_cpc` decimal(7,5) NOT NULL,
				  `sort_country_income` decimal(10,2) NOT NULL,
				  `sort_country_cost` decimal(13,5) NOT NULL,
				  `sort_country_net` decimal(13,5) NOT NULL,
				  `sort_country_roi` decimal(10,2) NOT NULL,
				  PRIMARY KEY (`sort_country_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_locations_isp` (
				  `isp_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				  `isp_name` varchar(50) NOT NULL DEFAULT '',
				  PRIMARY KEY (`isp_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_sort_isps` (
				  `sort_isp_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
				  `user_id` mediumint(8) unsigned NOT NULL,
				  `isp_id` bigint(20) unsigned NOT NULL,
				  `sort_isp_clicks` mediumint(8) unsigned NOT NULL,
				  `sort_isp_leads` mediumint(8) unsigned NOT NULL,
				  `sort_isp_su_ratio` decimal(10,2) NOT NULL,
				  `sort_isp_payout` decimal(6,2) NOT NULL,
				  `sort_isp_epc` decimal(10,2) NOT NULL,
				  `sort_isp_avg_cpc` decimal(7,5) NOT NULL,
				  `sort_isp_income` decimal(10,2) NOT NULL,
				  `sort_isp_cost` decimal(13,5) NOT NULL,
				  `sort_isp_net` decimal(13,5) NOT NULL,
				  `sort_isp_roi` decimal(10,2) NOT NULL,
				  PRIMARY KEY (`sort_isp_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_clicks_advance` ADD COLUMN `isp_id` bigint(20) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `maxmind_isp` tinyint(1) NOT NULL default '0';";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_isp_id` tinyint(3) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_device_id` tinyint(3) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_browser_id` tinyint(3) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_platform_id` tinyint(3) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_api_keys` (
				  `user_id` mediumint(8) unsigned NOT NULL,
				  `api_key` varchar(250) NOT NULL DEFAULT '',
				  `created_at` int(10) NOT NULL
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "TRUNCATE TABLE 202_browsers;";
            $result = _upgrade_query($sql);

            $sql = "TRUNCATE TABLE 202_platforms;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_device_types` (
			  `type_id` tinyint(1) unsigned NOT NULL,
			  `type_name` varchar(50) NOT NULL,
			  PRIMARY KEY (`type_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_device_types` (`type_id`, `type_name`)
				VALUES
					(1, 'Desktop'),
					(2, 'Mobile'),
					(3, 'Tablet'),
					(4, 'Bot');";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_device_models` (
			  `device_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			  `device_name` varchar(50) NOT NULL,
			  `device_type` tinyint(1) NOT NULL,
			  PRIMARY KEY (`device_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_clicks_advance` ADD COLUMN `device_id` bigint(20) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_clicks` ADD COLUMN `click_bot` tinyint(1) NOT NULL default '0';";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_clicks_spy` ADD COLUMN `click_bot` tinyint(1) NOT NULL default '0';";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_sort_devices` (
			  `sort_device_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` mediumint(8) unsigned NOT NULL,
			  `device_id` bigint(20) unsigned NOT NULL,
			  `sort_device_clicks` mediumint(8) unsigned NOT NULL,
			  `sort_device_leads` mediumint(8) unsigned NOT NULL,
			  `sort_device_su_ratio` decimal(10,2) NOT NULL,
			  `sort_device_payout` decimal(6,2) NOT NULL,
			  `sort_device_epc` decimal(10,2) NOT NULL,
			  `sort_device_avg_cpc` decimal(7,5) NOT NULL,
			  `sort_device_income` decimal(10,2) NOT NULL,
			  `sort_device_cost` decimal(13,5) NOT NULL,
			  `sort_device_net` decimal(13,5) NOT NULL,
			  `sort_device_roi` decimal(10,2) NOT NULL,
			  PRIMARY KEY (`sort_device_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sort_browsers` (
			  `sort_browser_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` mediumint(8) unsigned NOT NULL,
			  `browser_id` bigint(20) unsigned NOT NULL,
			  `sort_browser_clicks` mediumint(8) unsigned NOT NULL,
			  `sort_browser_leads` mediumint(8) unsigned NOT NULL,
			  `sort_browser_su_ratio` decimal(10,2) NOT NULL,
			  `sort_browser_payout` decimal(6,2) NOT NULL,
			  `sort_browser_epc` decimal(10,2) NOT NULL,
			  `sort_browser_avg_cpc` decimal(7,5) NOT NULL,
			  `sort_browser_income` decimal(10,2) NOT NULL,
			  `sort_browser_cost` decimal(13,5) NOT NULL,
			  `sort_browser_net` decimal(13,5) NOT NULL,
			  `sort_browser_roi` decimal(10,2) NOT NULL,
			  PRIMARY KEY (`sort_browser_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sort_platforms` (
			  `sort_platform_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` mediumint(8) unsigned NOT NULL,
			  `platform_id` bigint(20) unsigned NOT NULL,
			  `sort_platform_clicks` mediumint(8) unsigned NOT NULL,
			  `sort_platform_leads` mediumint(8) unsigned NOT NULL,
			  `sort_platform_su_ratio` decimal(10,2) NOT NULL,
			  `sort_platform_payout` decimal(6,2) NOT NULL,
			  `sort_platform_epc` decimal(10,2) NOT NULL,
			  `sort_platform_avg_cpc` decimal(7,5) NOT NULL,
			  `sort_platform_income` decimal(10,2) NOT NULL,
			  `sort_platform_cost` decimal(13,5) NOT NULL,
			  `sort_platform_net` decimal(13,5) NOT NULL,
			  `sort_platform_roi` decimal(10,2) NOT NULL,
			  PRIMARY KEY (`sort_platform_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users` ADD COLUMN `install_hash` varchar(255) NOT NULL,
										  ADD COLUMN `user_hash` varchar(255) NOT NULL,
										  ADD COLUMN `modal_status` int(1) NOT NULL,
										  ADD COLUMN `vip_perks_status` int(1) NOT NULL;";
            $result = _upgrade_query($sql);

            $hash = md5(uniqid((string)random_int(0, mt_getrandmax()), TRUE));
            // $user_hash = intercomHash($hash); // Removed intercomHash call
            $user_hash = ''; // Default empty value

            $sql = "UPDATE 202_users SET install_hash='" . $hash . "', user_hash='" . $user_hash . "' WHERE user_id='1'";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.8.2.1'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.2.1';
        }

        // upgrade from 1.8.2.1 to 1.8.2.2
        if ($prosper202_version == '1.8.2.1') {

            $sql = "ALTER TABLE `202_clicks_advance` ADD COLUMN `region_id` bigint(20) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_locations_region` (
				  `region_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				  `main_country_id` mediumint(8) unsigned NOT NULL,
				  `region_name` varchar(50) NOT NULL,
				  PRIMARY KEY (`region_id`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sort_regions` (
			  `sort_regions_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` mediumint(8) unsigned NOT NULL,
			  `region_id` bigint(20) unsigned NOT NULL,
			  `country_id` bigint(20) unsigned NOT NULL,
			  `sort_region_clicks` mediumint(8) unsigned NOT NULL,
			  `sort_region_leads` mediumint(8) unsigned NOT NULL,
			  `sort_region_su_ratio` decimal(10,2) NOT NULL,
			  `sort_region_payout` decimal(6,2) NOT NULL,
			  `sort_region_epc` decimal(10,2) NOT NULL,
			  `sort_region_avg_cpc` decimal(7,5) NOT NULL,
			  `sort_region_income` decimal(10,2) NOT NULL,
			  `sort_region_cost` decimal(13,5) NOT NULL,
			  `sort_region_net` decimal(13,5) NOT NULL,
			  `sort_region_roi` decimal(10,2) NOT NULL,
			  PRIMARY KEY (`sort_regions_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_region_id` tinyint(3) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.8.2.2'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.2.2';
        }

        // upgrade from 1.8.2.2 to 1.8.3
        if ($prosper202_version == '1.8.2.2') {

            $sql = "CREATE TABLE IF NOT EXISTS `202_rotators` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` int(11) NOT NULL,
			  `tracker_id` int(11) NOT NULL,
			  `name` varchar(255) NOT NULL DEFAULT '',
			  `default_url` text NOT NULL,
			  `redirect_url` text NOT NULL,
			  `redirect_campaign` int(11) DEFAULT NULL,
  			  `default_campaign` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_rotator_rules` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `rotator_id` int(11) NOT NULL,
			  `type` varchar(50) NOT NULL DEFAULT '',
			  `statement` varchar(50) NOT NULL DEFAULT '',
			  `value` text NOT NULL,
			  PRIMARY KEY (`id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_rotator_clicks` (
			  `click_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` mediumint(8) unsigned NOT NULL,
			  `rotator_id` mediumint(8) unsigned NOT NULL,
			  `click_time` int(10) unsigned NOT NULL,
			  `redirects` int(1) unsigned NOT NULL,
			  `defaults` int(1) unsigned NOT NULL,
			  PRIMARY KEY (`click_id`),
			  KEY `rotator_id` (`rotator_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sort_rotators` (
			  `sort_rotator_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` mediumint(8) unsigned NOT NULL,
			  `campaign_id` mediumint(8) unsigned NOT NULL,
			  `rotator_id` mediumint(8) unsigned NOT NULL,
			  `sort_rotator_clicks` mediumint(8) unsigned NOT NULL,
			  `sort_rotator_leads` mediumint(8) unsigned NOT NULL,
			  `sort_rotator_su_ratio` decimal(10,2) NOT NULL,
			  `sort_rotator_payout` decimal(6,2) NOT NULL,
			  `sort_rotator_epc` decimal(10,2) NOT NULL,
			  `sort_rotator_avg_cpc` decimal(7,5) NOT NULL,
			  `sort_rotator_income` decimal(10,2) NOT NULL,
			  `sort_rotator_cost` decimal(13,5) NOT NULL,
			  `sort_rotator_net` decimal(13,5) NOT NULL,
			  `sort_rotator_roi` decimal(10,2) NOT NULL,
			  `type` varchar(50) NOT NULL DEFAULT '',
			  PRIMARY KEY (`sort_rotator_id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_clicks` ADD COLUMN `rotator_id` mediumint(0) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "DROP TABLE IF EXISTS 202_sort_browsers, 202_sort_cities, 202_sort_countries, 202_sort_devices, 202_sort_ips, 202_sort_isps, 202_sort_keywords, 202_sort_keywords_lpctr, 202_sort_landing_pages, 202_sort_platforms, 202_sort_referers, 202_sort_referers_lpctr, 202_sort_regions, 202_sort_text_ads, 202_sort_text_ads_lpctr;";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.8.3'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.3';
        }

        // upgrade from 1.8.3 to 1.8.3.1
        if ($prosper202_version == '1.8.3') {
            $sql = "UPDATE 202_version SET version='1.8.3.1'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.3.1';
        }

        // upgrade from 1.8.3.1 to 1.8.3.2
        if ($prosper202_version == '1.8.3.1') {
            $sql = "UPDATE 202_version SET version='1.8.3.2'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.3.2';
        }

        // upgrade from 1.8.3.2 to 1.8.3.3
        if ($prosper202_version == '1.8.3.2') {
            $sql = "UPDATE 202_version SET version='1.8.3.3'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.3.3';
        }

        // upgrade from 1.8.3.3 to 1.8.4
        if ($prosper202_version == '1.8.3.3') {

            $sql = "ALTER TABLE `202_clicks` MODIFY `rotator_id` int(10) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_clicks` ADD COLUMN `rule_id` int(10) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_trackers` ADD COLUMN `rotator_id` int(11) unsigned NOT NULL;";
            $result = _upgrade_query($sql);

            $sql = "DROP TABLE IF EXISTS 202_sort_rotators, 202_rotator_rules, 202_rotator_clicks, 202_rotators;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_rotators` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `user_id` int(11) NOT NULL,
			  `name` varchar(255) NOT NULL DEFAULT '',
			  `default_url` text,
			  `default_campaign` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_rotator_rules` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `rotator_id` int(11) NOT NULL,
			  `rule_name` varchar(255) NOT NULL DEFAULT '',
			  `status` int(11) DEFAULT NULL,
			  `redirect_url` text,
			  `redirect_campaign` int(11) DEFAULT NULL,
			  PRIMARY KEY (`id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_rotator_rules_criteria` (
			  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
			  `rotator_id` int(11) NOT NULL,
			  `rule_id` int(11) NOT NULL,
			  `type` varchar(50) NOT NULL DEFAULT '',
			  `statement` varchar(50) NOT NULL DEFAULT '',
			  `value` text NOT NULL,
			  PRIMARY KEY (`id`)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "SELECT  CONCAT('ALTER TABLE ', table_name, ' ENGINE=InnoDB;') AS sql_statements
			FROM    information_schema.tables AS tb
			WHERE   table_schema = '" . $dbname . "'
			AND     `ENGINE` = 'MyISAM'
			AND     `TABLE_TYPE` = 'BASE TABLE'
			ORDER BY table_name DESC;";
            $result = _upgrade_query($sql);

            while ($row = $result->fetch_assoc()) {
                _upgrade_query($row['sql_statements']);
            }

            $sql = "UPDATE 202_version SET version='1.8.4'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.4';
        }

        // upgrade from 1.8.4 to 1.8.5
        if ($prosper202_version == '1.8.4') {
            $sql = "UPDATE 202_version SET version='1.8.5'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.5';
        }

        // upgrade from 1.8.5 to 1.8.6
        if ($prosper202_version == '1.8.5') {
            $sql = "UPDATE 202_version SET version='1.8.6'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.6';
        }

        // upgrade from 1.8.6 to 1.8.7
        if ($prosper202_version == '1.8.6') {
            $sql = "UPDATE 202_version SET version='1.8.7'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.7';
        }

        // upgrade from 1.8.7 to 1.8.8
        if ($prosper202_version == '1.8.7') {
            $sql = "UPDATE 202_version SET version='1.8.8'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.8';
        }

        // upgrade from 1.8.8 to 1.8.9
        if ($prosper202_version == '1.8.8') {
            $sql = "UPDATE 202_version SET version='1.8.9'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.9';
        }

        // upgrade from 1.8.9 to 1.8.10
        if ($prosper202_version == '1.8.9') {
            $sql = "UPDATE 202_version SET version='1.8.10'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.10';
        }

        //upgrade from 1.8.10 to 1.8.11
        if ($prosper202_version == '1.8.10') {
            $sql = "UPDATE 202_version SET version='1.8.11'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.8.11';
        }

        // upgrade from 1.8.11/12/13/14/15/16 to 1.9.0
        if ($prosper202_version == '1.8.11' || $prosper202_version == '1.8.12' || $prosper202_version == '1.8.13' || $prosper202_version == '1.8.14' || $prosper202_version == '1.8.15' || $prosper202_version == '1.8.16') {
            $sql = "CREATE TABLE IF NOT EXISTS `202_dirty_hours` (
          `id` int(11) NOT NULL AUTO_INCREMENT,
          `ppc_account_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
          `aff_campaign_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
          `user_id` mediumint(8) unsigned NOT NULL,
          `click_time_from` int(10) unsigned NOT NULL,
          `click_time_to` int(10) unsigned NOT NULL,
          `deleted` bit(1) NOT NULL DEFAULT b'0',
          `processed` bit(1) NOT NULL DEFAULT b'0',
          PRIMARY KEY (`ppc_account_id`,`aff_campaign_id`,`user_id`,`click_time_from`,`click_time_to`),
          UNIQUE KEY `id` (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";


            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_users ENGINE = InnoDB";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_dataengine` (
              `user_id` mediumint(8) unsigned NOT NULL,
              `click_id` bigint(20) unsigned NOT NULL,
              `click_time` int(10) NOT NULL DEFAULT '0',
              `ppc_network_id` mediumint(8) unsigned DEFAULT '0',
              `ppc_account_id` mediumint(8) unsigned NOT NULL,
              `aff_network_id` mediumint(8) unsigned DEFAULT '0',
              `aff_campaign_id` mediumint(8) unsigned DEFAULT '0',
              `landing_page_id` mediumint(8) unsigned NOT NULL,
              `keyword_id` bigint(20) unsigned DEFAULT '0',
              `utm_medium_id` bigint(20) unsigned DEFAULT '0',
              `utm_source_id` bigint(20) unsigned DEFAULT '0',
              `utm_campaign_id` bigint(20) unsigned DEFAULT '0',
              `utm_term_id` bigint(20) unsigned DEFAULT '0',
              `utm_content_id` bigint(20) unsigned DEFAULT '0',
              `text_ad_id` mediumint(8) unsigned DEFAULT '0',
              `click_referer_site_url_id` bigint(20) unsigned DEFAULT NULL,
              `country_id` bigint(20) unsigned DEFAULT '0',
              `region_id` bigint(20) unsigned DEFAULT '0',
              `city_id` bigint(20) unsigned DEFAULT '0',
              `isp_id` bigint(20) unsigned DEFAULT '0',
              `browser_id` bigint(20) unsigned DEFAULT '0',
              `device_id` bigint(20) unsigned DEFAULT '0',
              `platform_id` bigint(20) unsigned DEFAULT '0',
              `ip_id` bigint(20) unsigned DEFAULT NULL,
              `c1_id` bigint(20) unsigned DEFAULT '0',
              `c2_id` bigint(20) unsigned DEFAULT '0',
              `c3_id` bigint(20) unsigned DEFAULT '0',
              `c4_id` bigint(20) unsigned DEFAULT '0',
              `variable_set_id` varchar(255) CHARACTER SET utf8mb4 DEFAULT '0',
              `rotator_id` bigint(20) unsigned DEFAULT '0',
              `rule_id` bigint(20) unsigned DEFAULT '0',
              `rule_redirect_id` bigint(20) unsigned DEFAULT '0',
              `click_lead` tinyint(1) NOT NULL DEFAULT '0',
              `click_filtered` tinyint(1) NOT NULL DEFAULT '0',
              `click_bot` tinyint(1) NOT NULL DEFAULT '0',
              `click_alp` tinyint(1) NOT NULL DEFAULT '0',
              `clicks` bigint(21) NOT NULL DEFAULT '0',
              `click_out` decimal(25,0) DEFAULT NULL,
              `leads` decimal(25,0) DEFAULT NULL,
              `payout` decimal(8,2) NOT NULL,
              `income` decimal(35,5) DEFAULT NULL,
              `cost` decimal(29,5) DEFAULT NULL,
              PRIMARY KEY (`click_id`,`click_time`),
              KEY `user_id` (`user_id`,`click_time`),
              KEY `dataenginejob` (`click_time`,`ppc_network_id`,`aff_network_id`,`keyword_id`,`click_referer_site_url_id`,`country_id`,`region_id`,`city_id`,`browser_id`,`device_id`,`platform_id`,`ip_id`,`c1_id`,`c2_id`,`c3_id`,`c4_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            if (\Prosper202\Database\Schema\PartitionStrategy::isSupported(DB::getInstance()->getConnection())) {
                $partition_time = $partition_start;
                $sql = "/*!50100 ALTER TABLE `202_dataengine` PARTITION BY RANGE (click_time) (";
                for ($i = 0; $partition_time <= $partition_end; $i++) {
                    if ($i > 0) {
                        $partition_time = strtotime('+1 week', $partition_time);
                    }
                    $sql .= "PARTITION p" . $i . " VALUES LESS THAN (" . $partition_time . ") ENGINE = InnoDB,";
                    $p_count = $i;
                }
                $p_count += 1;
                $sql .= "PARTITION p" . $p_count . " VALUES LESS THAN MAXVALUE ENGINE = InnoDB) */;";
                $result = _upgrade_query($sql);
            }

            $sql = "CREATE TABLE IF NOT EXISTS `202_google` (
          `click_id` bigint(20) unsigned NOT NULL,
          `gclid` varchar(150) NOT NULL,
          `utm_source_id` bigint(20) unsigned NOT NULL,
          `utm_medium_id` bigint(20) unsigned NOT NULL,
          `utm_campaign_id` bigint(20) unsigned NOT NULL,
          `utm_term_id` bigint(20) unsigned NOT NULL,
          `utm_content_id` bigint(20) unsigned NOT NULL,
          PRIMARY KEY (`click_id`,`gclid`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_utm_campaign` (
  `utm_campaign_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `utm_campaign` varchar(350) NOT NULL DEFAULT '',
  PRIMARY KEY (`utm_campaign_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_utm_content` (
  `utm_content_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `utm_content` varchar(350) NOT NULL DEFAULT '',
  PRIMARY KEY (`utm_content_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_utm_medium` (
  `utm_medium_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `utm_medium` varchar(350) NOT NULL DEFAULT '',
  PRIMARY KEY (`utm_medium_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_utm_source` (
  `utm_source_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `utm_source` varchar(350) NOT NULL DEFAULT '',
  PRIMARY KEY (`utm_source_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_utm_term` (
  `utm_term_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `utm_term` varchar(350) NOT NULL DEFAULT '',
  PRIMARY KEY (`utm_term_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_referer_data` varchar(10) NOT NULL DEFAULT 'browser';";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.0'; ";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.0';
        }

        // upgrade from 1.9.0 to 1.9.1
        if ($prosper202_version == '1.9.0') {

            $sql = "ALTER TABLE `202_rotator_rules` ADD COLUMN `redirect_lp` int(11) DEFAULT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_rotator_rules` ADD COLUMN `auto_monetizer` tinyint(1) DEFAULT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_rotators` ADD COLUMN `default_lp` int(11) DEFAULT NULL;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_rotators` ADD COLUMN `auto_monetizer` tinyint(1) DEFAULT NULL;";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.1'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.1';
        }

        // upgrade from 1.9.0 to 1.9.1
        if ($prosper202_version == '1.9.1') {

            $sql = "UPDATE 202_version SET version='1.9.2'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.2';
        }

        // upgrade from 1.9.2 to 1.9.3
        if ($prosper202_version == '1.9.2') {

            $sql = "ALTER TABLE `202_trackers` ADD COLUMN `click_cpa` decimal(7,5) DEFAULT NULL;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_cpa_trackers` (
              `click_id` bigint(20) unsigned NOT NULL,
              `tracker_id_public` int(11) unsigned NOT NULL,
              KEY `tracker_id` (`tracker_id_public`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE  IF NOT EXISTS `202_conversion_logs` (
              `conv_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `click_id` bigint(20) unsigned NOT NULL,
              `campaign_id` mediumint(8) unsigned NOT NULL,
              `user_id` mediumint(8) unsigned NOT NULL,
              `click_time` int(10) NOT NULL,
              `conv_time` int(10) NOT NULL,
              `time_difference` text NOT NULL,
              `ip` varchar(15) NOT NULL DEFAULT '',
              `pixel_type` int(11) unsigned NOT NULL,
              `user_agent` text NOT NULL,
              PRIMARY KEY (`conv_id`),
              KEY `click_id` (`click_id`),
              KEY `user_id` (`user_id`),
              KEY `campaign_id` (`campaign_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE  IF NOT EXISTS `202_dataengine_job` (
              `time_from` int(10) unsigned NOT NULL DEFAULT '0',
              `time_to` int(10) unsigned NOT NULL DEFAULT '0',
              `processing` tinyint(1) NOT NULL DEFAULT '0',
              `processed` tinyint(1) NOT NULL DEFAULT '0'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "TRUNCATE TABLE 202_dataengine";
            $result = _upgrade_query($sql);

            $de = new DataEngine();
            // DataEngine has two declarations: the full class (class-dataengine.php, loaded
            // here) and a class_exists()-guarded slim stub (static endpoints). PHPStan resolves
            // the symbol to the slim stub, so it flags this guard as always-false; at runtime in
            // the upgrade path the full class is loaded and exposes setRowsForOldClickUpgrade().
            // @phpstan-ignore function.impossibleType
            if (method_exists($de, 'setRowsForOldClickUpgrade')) {
                $de->setRowsForOldClickUpgrade($time_from);
            }

            $sql = "UPDATE 202_version SET version='1.9.3'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.3';
        }

        // upgrade from 1.9.3 to 1.9.4
        if ($prosper202_version == '1.9.3') {

            $sql = "DROP TABLE 202_charts";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_charts` (
              `user_id` mediumint(8) unsigned NOT NULL,
              `data` text NOT NULL,
              `chart_time_range` varchar(255) NOT NULL DEFAULT '',
              KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_charts` (`user_id`, `data`, `chart_time_range`)
                   VALUES
                   (1, 'a:3:{i:0;a:2:{s:11:\"campaign_id\";s:1:\"0\";s:10:\"value_type\";s:6:\"clicks\";}i:1;a:2:{s:11:\"campaign_id\";s:1:\"0\";s:10:\"value_type\";s:9:\"click_out\";}i:2;a:2:{s:11:\"campaign_id\";s:1:\"0\";s:10:\"value_type\";s:5:\"leads\";}}', 'days');";
            $result = _upgrade_query($sql);


            $sql = "ALTER TABLE `202_users` 
            ADD COLUMN `user_fname` varchar(50) DEFAULT NULL,
            ADD COLUMN `user_lname` varchar(50) DEFAULT NULL,
            ADD COLUMN `user_active` int(1) NOT NULL DEFAULT '1',
            ADD COLUMN `user_deleted` int(1) NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.4'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.4';
        }

        // upgrade from 1.9.4 to 1.9.5
        if ($prosper202_version == '1.9.4') {

            $sql = "ALTER TABLE 202_users ENGINE = INNODB";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_users_pref 
                    ADD COLUMN `user_pref_cloak_referer` varchar(11) DEFAULT 'origin',
                    ADD COLUMN `user_slack_incoming_webhook` text NOT NULL";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_permissions` (
              `permission_id` int(11) NOT NULL AUTO_INCREMENT,
              `permission_description` varchar(50) NOT NULL,
              PRIMARY KEY (`permission_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_permissions` (`permission_id`, `permission_description`)
                    VALUES
                        (1, 'add_users'),
                        (2, 'add_edit_delete_admin'),
                        (3, 'remove_traffic_source'),
                        (4, 'remove_traffic_source_account'),
                        (5, 'remove_campaign_category'),
                        (6, 'remove_campaign'),
                        (7, 'remove_landing_page'),
                        (8, 'remove_text_ad'),
                        (9, 'remove_rotator'),
                        (10, 'remove_rotator_criteria'),
                        (11, 'remove_rotator_rule'),
                        (12, 'access_to_campaign_data'),
                        (13, 'delete_individual_subids'),
                        (14, 'access_to_setup_section'),
                        (15, 'access_to_update_section'),
                        (16, 'access_to_personal_settings'),
                        (17, 'access_to_vip_perks'),
                        (18, 'access_to_clickservers'),
                        (19, 'access_to_api_integrations'),
                        (20, 'access_to_settings'),
                        (21, 'remove_tracker');";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_roles` (
              `role_id` int(11) NOT NULL AUTO_INCREMENT,
              `role_name` varchar(50) NOT NULL,
              PRIMARY KEY (`role_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_roles` (`role_id`, `role_name`)
                    VALUES
                        (1, 'Super user'),
                        (2, 'Admin'),
                        (3, 'Campaign manager'),
                        (4, 'Campaign optimizer'),
                        (5, 'Campaign viewer');";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_role_permission` (
              `role_id` int(11) NOT NULL,
              `permission_id` int(11) NOT NULL,
              KEY `role_id` (`role_id`),
              KEY `permission_id` (`permission_id`),
              CONSTRAINT `202_role_permission_ibfk_1` FOREIGN KEY (`role_id`) REFERENCES `202_roles` (`role_id`),
              CONSTRAINT `202_role_permission_ibfk_2` FOREIGN KEY (`permission_id`) REFERENCES `202_permissions` (`permission_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_role_permission` (`role_id`, `permission_id`)
                    VALUES
                        (1, 1),
                        (1, 2),
                        (1, 3),
                        (1, 4),
                        (1, 5),
                        (1, 6),
                        (1, 7),
                        (1, 8),
                        (1, 9),
                        (1, 10),
                        (1, 11),
                        (1, 12),
                        (1, 13),
                        (1, 14),
                        (1, 15),
                        (1, 16),
                        (1, 17),
                        (1, 18),
                        (1, 19),
                        (1, 20),
                        (1, 21),
                        (2, 1),
                        (2, 3),
                        (2, 4),
                        (2, 5),
                        (2, 6),
                        (2, 7),
                        (2, 8),
                        (2, 9),
                        (2, 10),
                        (2, 11),
                        (2, 12),
                        (2, 13),
                        (2, 14),
                        (2, 15),
                        (2, 16),
                        (2, 17),
                        (2, 18),
                        (2, 19),
                        (2, 20),
                        (2, 21),
                        (3, 12),
                        (3, 14),
                        (3, 15),
                        (4, 12);";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_user_role` (
              `user_id` mediumint(8) unsigned NOT NULL,
              `role_id` int(11) NOT NULL,
              KEY `user_id` (`user_id`),
              KEY `role_id` (`role_id`),
              CONSTRAINT `202_user_role_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `202_users` (`user_id`),
              CONSTRAINT `202_user_role_ibfk_2` FOREIGN KEY (`role_id`) REFERENCES `202_roles` (`role_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_user_role` (`user_id`, `role_id`) VALUES (1, 1);";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_rotators MODIFY `auto_monetizer` char(4) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_rotator_rules MODIFY `auto_monetizer` char(4) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_trackers MODIFY `click_cpc` decimal(7,5) DEFAULT NULL";
            $result = _upgrade_query($sql);


            $sql = "CREATE TABLE IF NOT EXISTS `202_custom_variables` (
              `custom_variable_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `ppc_variable_id` bigint(20) unsigned NOT NULL,
              `variable` varchar(350) NOT NULL DEFAULT '',
              PRIMARY KEY (`custom_variable_id`),
              KEY `variable` (`variable`(191)),
              KEY `ppc_variable_id` (`ppc_variable_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_clicks_variable` (
              `click_id` bigint(20) unsigned NOT NULL,
              `variable_set_id` bigint(20) unsigned NOT NULL,
              KEY `custom_variable_id` (`variable_set_id`),
              KEY `click_id` (`click_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_ppc_network_variables` (
              `ppc_variable_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `ppc_network_id` mediumint(8) NOT NULL,
              `name` varchar(255) NOT NULL DEFAULT '',
              `parameter` varchar(255) NOT NULL DEFAULT '',
              `placeholder` varchar(255) NOT NULL DEFAULT '',
              `deleted` tinyint(1) NOT NULL DEFAULT '0',
              PRIMARY KEY (`ppc_variable_id`),
              KEY `ppc_network_id` (`ppc_network_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_variable_sets` (
              `variable_set_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `variables` varchar(255) NOT NULL DEFAULT '',
              KEY `custom_variable_id` (`variables`),
              KEY `click_id` (`variable_set_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_dirty_hours 
                    ADD COLUMN `ppc_network_id` mediumint(8) unsigned DEFAULT '0',
                    ADD COLUMN `aff_network_id` mediumint(8) unsigned DEFAULT '0',
                    ADD COLUMN `landing_page_id` mediumint(8) unsigned NOT NULL,
                    ADD COLUMN `keyword_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `utm_medium_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `utm_source_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `utm_campaign_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `utm_term_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `utm_content_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `text_ad_id` mediumint(8) unsigned DEFAULT '0',
                    ADD COLUMN `click_referer_site_url_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `country_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `region_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `city_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `isp_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `browser_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `device_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `platform_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `ip_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `c1_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `c2_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `c3_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `c4_id` bigint(20) unsigned DEFAULT '0',
                    ADD COLUMN `variable_set_id` varchar(255) DEFAULT '0',
                    ADD COLUMN `click_filtered` tinyint(1) NOT NULL DEFAULT '0',
                    ADD COLUMN `click_bot` tinyint(1) NOT NULL DEFAULT '0',
                    ADD COLUMN `click_alp` tinyint(1) NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_cronjob_logs` (
                      `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                      `last_execution_time` int(10) unsigned NOT NULL,
                      PRIMARY KEY (`id`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // $sql = "ALTER TABLE 202_dataengine ADD COLUMN `variable_set_id` varchar(255) DEFAULT '0'";
            //$result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.5'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.5';
        }

        if ($prosper202_version == '1.9.5') {

            $sql = "CREATE TABLE `202_clicks_rotator` (
                  `click_id` bigint(20) unsigned NOT NULL,
                  `rotator_id` bigint(20) unsigned NOT NULL,
                  `rule_id` bigint(20) unsigned NOT NULL,
                  `rule_redirect_id` bigint(20) unsigned NOT NULL,
                  PRIMARY KEY (`click_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_dataengine_new` (
                `user_id` mediumint(8) unsigned NOT NULL,
                `click_id` bigint(20) unsigned NOT NULL,
                `click_time` int(10) NOT NULL DEFAULT '0',
                `ppc_network_id` mediumint(8) unsigned DEFAULT '0',
                `ppc_account_id` mediumint(8) unsigned NOT NULL,
                `aff_network_id` mediumint(8) unsigned DEFAULT '0',
                `aff_campaign_id` mediumint(8) unsigned DEFAULT '0',
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `keyword_id` bigint(20) unsigned DEFAULT '0',
                `utm_medium_id` bigint(20) unsigned DEFAULT '0',
                `utm_source_id` bigint(20) unsigned DEFAULT '0',
                `utm_campaign_id` bigint(20) unsigned DEFAULT '0',
                `utm_term_id` bigint(20) unsigned DEFAULT '0',
                `utm_content_id` bigint(20) unsigned DEFAULT '0',
                `text_ad_id` mediumint(8) unsigned DEFAULT '0',
                `click_referer_site_url_id` bigint(20) unsigned DEFAULT NULL,
                `country_id` bigint(20) unsigned DEFAULT '0',
                `region_id` bigint(20) unsigned DEFAULT '0',
                `city_id` bigint(20) unsigned DEFAULT '0',
                `isp_id` bigint(20) unsigned DEFAULT '0',
                `browser_id` bigint(20) unsigned DEFAULT '0',
                `device_id` bigint(20) unsigned DEFAULT '0',
                `platform_id` bigint(20) unsigned DEFAULT '0',
                `ip_id` bigint(20) unsigned DEFAULT NULL,
                `c1_id` bigint(20) unsigned DEFAULT '0',
                `c2_id` bigint(20) unsigned DEFAULT '0',
                `c3_id` bigint(20) unsigned DEFAULT '0',
                `c4_id` bigint(20) unsigned DEFAULT '0',
                `variable_set_id` varchar(255) CHARACTER SET utf8mb4 DEFAULT '0',
                `rotator_id` bigint(20) unsigned DEFAULT '0',
                `rule_id` bigint(20) unsigned DEFAULT '0',
                `rule_redirect_id` bigint(20) unsigned DEFAULT '0',
                `click_lead` tinyint(1) NOT NULL DEFAULT '0',
                `click_filtered` tinyint(1) NOT NULL DEFAULT '0',
                `click_bot` tinyint(1) NOT NULL DEFAULT '0',
                `click_alp` tinyint(1) NOT NULL DEFAULT '0',
                `clicks` bigint(21) NOT NULL DEFAULT '0',
                `click_out` decimal(25,0) DEFAULT NULL,
                `leads` decimal(25,0) DEFAULT NULL,
                `payout` decimal(8,2) NOT NULL,
                `income` decimal(35,5) DEFAULT NULL,
                `cost` decimal(29,5) DEFAULT NULL,
                PRIMARY KEY (`click_id`,`click_time`),
                KEY `user_id` (`user_id`,`click_time`),
                KEY `dataenginejob` (`click_time`,`ppc_network_id`,`aff_network_id`,`keyword_id`,`click_referer_site_url_id`,`country_id`,`region_id`,`city_id`,`browser_id`,`device_id`,`platform_id`,`ip_id`,`c1_id`,`c2_id`,`c3_id`,`c4_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            if (\Prosper202\Database\Schema\PartitionStrategy::isSupported(DB::getInstance()->getConnection())) {
                $partition_time = $partition_start;
                $sql = "/*!50100 ALTER TABLE `202_dataengine_new` PARTITION BY RANGE (click_time) (";
                for ($i = 0; $partition_time <= $partition_end; $i++) {
                    if ($i > 0) {
                        $partition_time = strtotime('+1 week', $partition_time);
                    }
                    $sql .= "PARTITION p" . $i . " VALUES LESS THAN (" . $partition_time . ") ENGINE = InnoDB,";
                    $p_count = $i;
                }
                $p_count += 1;
                $sql .= "PARTITION p" . $p_count . " VALUES LESS THAN MAXVALUE ENGINE = InnoDB) */;";
                $result = _upgrade_query($sql);
            }

            $time_to = time();
            $time_from = $time_to - 604800;
            $snippet = "AND 2c.user_id = 1";

            $sql = "RENAME TABLE 202_dataengine TO 202_dataengine_old";
            $result = _upgrade_query($sql);

            $sql = "RENAME TABLE 202_dataengine_new TO 202_dataengine";
            $result = _upgrade_query($sql);

            // The rebuild below reads 202_click_latest_visits (LatestVisit),
            // which the 1.9.79 step converges: an install upgrading from
            // before 1.9.5 reaches this first, and without it the rebuild
            // failed here on every run. Empty, it reads every visit as
            // latest, as the rebuild did when this step was written.
            $sql = \Prosper202\Database\Tables\ClickTables::clickLatestVisits()->createStatement;
            if (_upgrade_query($sql) === false) {
                _upgrade_note('failed to create 202_click_latest_visits, which the 1.9.5 rebuild below reads');
            }

            $de = new DataEngine();
            // PHPStan resolves DataEngine to the slim stub (see note above); the full class
            // loaded here exposes getSummary(), which runs the dataengine rebuild for its side
            // effects — the returned debug string is intentionally discarded.
            // @phpstan-ignore function.alreadyNarrowedType
            if (method_exists($de, 'getSummary')) {
                // @phpstan-ignore method.resultUnused
                $de->getSummary($time_from, $time_to, $snippet, 1, true, false);
            }

            $sql = "CREATE TABLE `202_rotator_rules_redirects` (
                  `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                  `rule_id` int(11) NOT NULL,
                  `redirect_url` text,
                  `redirect_campaign` int(11) DEFAULT NULL,
                  `redirect_lp` int(11) DEFAULT NULL,
                  `auto_monetizer` char(4) DEFAULT NULL,
                  `weight` char(3) DEFAULT '0',
                  `name` text NOT NULL,
                  PRIMARY KEY (`id`)
                ) ENGINE=InnoDB";
            $result = _upgrade_query($sql);

            $sql = "SELECT * FROM 202_rotator_rules";
            $result = _upgrade_query($sql);
            if ($result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    $redirect_name = '';
                    if ($row['redirect_url'] != null) {
                        $redirect_name = "URL: <a href=" . $row['redirect_url'] . ">link</a>";
                    } else if ($row['redirect_campaign'] != null) {
                        // The name is stored on the redirect, so it is read only
                        // from the rule's own account (CLAUDE.md #27): a rule
                        // could name another account's campaign or page, whose
                        // name this copied into a redirect every report shows.
                        $redirect_type_sql = "SELECT ac.aff_campaign_name FROM 202_aff_campaigns AS ac INNER JOIN 202_rotators AS ro ON (ro.id = '" . (int) $row['rotator_id'] . "' AND ro.user_id = ac.user_id) WHERE ac.aff_campaign_id = '" . (int) $row['redirect_campaign'] . "'";
                        $redirect_type_result = _upgrade_query($redirect_type_sql);
                        $redirect_type_row = $redirect_type_result->fetch_assoc();
                        $redirect_name = "Campaign: " . ($redirect_type_row['aff_campaign_name'] ?? '');
                    } else if ($row['redirect_lp'] != null) {
                        $redirect_type_sql = "SELECT lp.landing_page_nickname FROM 202_landing_pages AS lp INNER JOIN 202_rotators AS ro ON (ro.id = '" . (int) $row['rotator_id'] . "' AND ro.user_id = lp.user_id) WHERE lp.landing_page_id = '" . (int) $row['redirect_lp'] . "'";
                        $redirect_type_result = _upgrade_query($redirect_type_sql);
                        $redirect_type_row = $redirect_type_result->fetch_assoc();
                        $redirect_name = "Landing page: " . ($redirect_type_row['landing_page_nickname'] ?? '');
                    } else if ($row['auto_monetizer'] != null) {
                        $redirect_name = "Auto Monetizer";
                    }

                    $insert_redirect_sql = "INSERT INTO 202_rotator_rules_redirects
                                            SET 
                                            rule_id = '" . $row['id'] . "',";

                    if ($row['redirect_url'] != null) {
                        $insert_redirect_sql .= "redirect_url = '" . $row['redirect_url'] . "',";
                    }

                    if ($row['redirect_campaign'] != null) {
                        $insert_redirect_sql .= "redirect_campaign = '" . $row['redirect_campaign'] . "',";
                    }

                    if ($row['redirect_lp'] != null) {
                        $insert_redirect_sql .= "redirect_lp = '" . $row['redirect_lp'] . "',";
                    }

                    if ($row['auto_monetizer'] != null) {
                        $insert_redirect_sql .= "auto_monetizer = '" . $row['auto_monetizer'] . "',";
                    }

                    $insert_redirect_sql .= "name = '" . $redirect_name . "'";

                    $insert_redirect_result = _upgrade_query($insert_redirect_sql);
                }
            }

            $sql = "ALTER TABLE 202_rotator_rules DROP redirect_url, DROP redirect_campaign, DROP redirect_lp, DROP auto_monetizer, ADD COLUMN `splittest` tinyint(1) NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_users_pref ADD COLUMN `auto_cron` tinyint(1) NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $autocron = false;

            $sql = "SELECT * FROM 202_cronjob_logs";
            $result = _upgrade_query($sql);
            if ($result->num_rows > 0) {
                $row = $result->fetch_assoc();

                $last_five_minutes = time() - 300;

                if ($row['last_execution_time'] < $last_five_minutes) {
                    $autocron = true;
                }
            } else {
                $autocron = true;
            }

            if ($autocron) {
                $cron = callAutoCron('register');

                if (is_array($cron) && ($cron['status'] ?? null) === 'success') {
                    $sql = "UPDATE 202_users_pref SET auto_cron = '1' WHERE user_id = '1'";
                    $result = _upgrade_query($sql);
                }
            }


            $sql = "UPDATE 202_version SET version='1.9.6'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.6';
        }

        if ($prosper202_version == '1.9.6') {

            $sql = "ALTER TABLE 202_users_pref ADD COLUMN `user_daily_email` char(2) NOT NULL DEFAULT '07'";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_keywords CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.7'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.7';
        }

        if ($prosper202_version == '1.9.7') {

            $sql = "UPDATE 202_version SET version='1.9.8'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.8';
        }

        if ($prosper202_version == '1.9.8') {

            $sql = "UPDATE 202_version SET version='1.9.9'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.9';
        }

        if ($prosper202_version == '1.9.9') {

            $sql = "UPDATE 202_version SET version='1.9.10'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.10';
        }

        if ($prosper202_version == '1.9.10') {

            $sql = "UPDATE 202_version SET version='1.9.11'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.11';
        }

        if ($prosper202_version == '1.9.11') {
            $sql = "ALTER TABLE 202_rotators ADD COLUMN `public_id` int(11) NOT NULL";
            $result = _upgrade_query($sql);

            $sql = "SELECT id FROM 202_rotators";
            $result = _upgrade_query($sql);
            if ($result->num_rows > 0) {
                while ($row = $result->fetch_assoc()) {
                    _upgrade_query("UPDATE 202_rotators SET public_id = '" . random_int(1, 9) . $row['id'] . random_int(1, 9) . "' WHERE id = '" . $row['id'] . "'");
                }
            }

            $sql = "UPDATE 202_version SET version='1.9.12'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.12';
        }

        if ($prosper202_version == '1.9.12') {

            $sql = "UPDATE 202_version SET version='1.9.13'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.13';
        }

        if ($prosper202_version == '1.9.13') {

            $sql = "UPDATE 202_version SET version='1.9.14'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.14';
        }

        if ($prosper202_version == '1.9.14') {

            $sql = "UPDATE 202_version SET version='1.9.15'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.15';
        }

        if ($prosper202_version == '1.9.15') {

            $sql = "UPDATE 202_version SET version='1.9.16'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.16';
        }

        if ($prosper202_version == '1.9.16') {

            $sql = "UPDATE 202_version SET version='1.9.17'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.17';
        }

        if ($prosper202_version == '1.9.17') {
            $sql = "CREATE TABLE IF NOT EXISTS `202_dni_networks` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` mediumint(8) unsigned NOT NULL,
              `networkId` varchar(255) NOT NULL DEFAULT '',
              `apiKey` varchar(255) NOT NULL,
              `affiliateId` int(11) unsigned DEFAULT NULL,
              `name` varchar(255) NOT NULL DEFAULT '',
              `type` varchar(255) NOT NULL DEFAULT '',
              `time` int(10) unsigned NOT NULL,
              `processed` smallint(1) NOT NULL DEFAULT '0',
              PRIMARY KEY (`id`),
              KEY `networkId` (`networkId`(191))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_aff_networks ADD COLUMN `dni_network_id` mediumint(8) DEFAULT NULL, ADD INDEX `dni_network_id` (`dni_network_id`)";
            $result = _upgrade_query($sql);


            $sql = "UPDATE 202_version SET version='1.9.18'";
            $result = _upgrade_query($sql);
            $prosper202_version = '1.9.18';
        }

        if ($prosper202_version == '1.9.18') {

            $sql = "
				CREATE TABLE `202_auth_keys` (
				  `user_id` mediumint(8) NOT NULL,
				  `auth_key` varchar(64) NOT NULL,
				  `expires` int(11) NOT NULL,
				  KEY `202_auth_keys_user_id_auth_key` (`user_id`,`auth_key`),
				  KEY `202_auth_keys_expires` (`expires`)
				) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users` ADD COLUMN `secret_key` CHAR(48) NULL  AFTER `user_deleted`";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.19'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.19';
        }

        if ($prosper202_version == '1.9.19') {

            $sql = "ALTER TABLE `202_dni_networks` ADD COLUMN `shortDescription` varchar(255) NOT NULL, ADD COLUMN `favIcon` varchar(255) NOT NULL";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.20'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.20';
        }

        if ($prosper202_version == '1.9.20') {

            $sql = "UPDATE 202_version SET version='1.9.21'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.21';
        }

        if ($prosper202_version == '1.9.21') {

            $sql = "DROP INDEX ppc_network_id ON 202_ppc_network_variables";
            $result = _upgrade_query($sql);

            $sql = "CREATE INDEX ppc_network_id ON 202_ppc_network_variables (ppc_network_id,deleted)";
            $result = _upgrade_query($sql);

            //make gclid longer for everyone currently on pro
            $sql = "ALTER TABLE 202_google MODIFY gclid VARCHAR(150)";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_dynamic_bid` tinyint(1) NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.22'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.22';
        }

        if ($prosper202_version == '1.9.22') {

            $sql = "UPDATE 202_version SET version='1.9.23'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.23';
        }

        if ($prosper202_version == '1.9.23') {

            $sql = "UPDATE 202_version SET version='1.9.24'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.24';
        }

        if ($prosper202_version == '1.9.24') {

            $sql = "UPDATE 202_version SET version='1.9.25'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.25';
        }

        if ($prosper202_version == '1.9.25') {

            $sql = "UPDATE 202_version SET version='1.9.26'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.26';
        }

        if ($prosper202_version == '1.9.26') {

            $sql = "UPDATE 202_version SET version='1.9.27'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.27';
        }

        if ($prosper202_version == '1.9.27') {

            $sql = "ALTER TABLE 202_users DROP `leave_behind_page_url`";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_users DROP `user_mods`";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_users ADD COLUMN  `user_mods_lb` tinyint(1) unsigned NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.28'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.28';
        }

        if ($prosper202_version == '1.9.28') {

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_subid` bigint(20) unsigned DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.29'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.29';
        }

        if ($prosper202_version == '1.9.29' || $prosper202_version == '1.9.30' || $prosper202_version == '1.9.30a' || $prosper202_version == '1.9.30b') {

            $sql = "ALTER TABLE `202_conversion_logs` ADD COLUMN `transaction_id` varchar(255) DEFAULT NULL, ADD COLUMN `click_payout` decimal(11,5) NOT NULL, ADD COLUMN `deleted` tinyint(4) NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_auto_database_optimization_days` int(11) unsigned DEFAULT '0', ADD COLUMN `zaxaa_api_signature` varchar(250) DEFAULT NULL, ADD COLUMN `jvzoo_ipn_secret_key` varchar(250) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_account_currency` char(3) NOT NULL DEFAULT 'USD'";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_variable_sets2` (`variable_set_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,`variables` varchar(255) NOT NULL DEFAULT '',PRIMARY KEY (`variable_set_id`,`variables`(191)),KEY `custom_variable_id` (`variables`(191)),KEY `click_id` (`variable_set_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_aff_campaigns` ADD COLUMN `aff_campaign_currency` char(3) NOT NULL DEFAULT 'USD', ADD COLUMN `aff_campaign_foreign_payout` decimal(8,2) NOT NULL";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_users` ADD COLUMN `p202_customer_api_key` char(60) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.30b'";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_filters` (
            `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
            `filter_name` enum('Clicks','Click Throughs','LP CTR','Leads','S/U','Payout','EPC','CPC','eCPA','Income','Cost','Net','ROI') DEFAULT NULL,
            `filter_condition` enum('>','<','=','>=','<=','!=') DEFAULT NULL,
            `filter_value` decimal(20,5) DEFAULT NULL,
            PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.30b';

            //Move data from variable_sets into variable_sets2
            $sql = "SELECT * from 202_variable_sets";

            $result = _upgrade_query($sql);

            $i = 0;
            $row = '';

            while ($sql_row = $result->fetch_assoc()) {
                $vars = (explode(',', (string) $sql_row['variables']));

                foreach ($vars as $var) {
                    $row .= "(" . $sql_row['variable_set_id'] . "," . $var . "),";
                }


                if (($i % 600) == 0) {
                    $row = "insert ignore into `202_variable_sets2` (`variable_set_id`, `variables`) values " . rtrim($row, ',') . ";";
                    _upgrade_query($row);

                    $i = 0;
                    $row = '';
                }
                $i++;
            }
            //add the last bit of data if there's any left
            if ($row) {
                $row = "insert ignore into `202_variable_sets2` (`variable_set_id`, `variables`) values " . rtrim($row, ',') . ";";
                _upgrade_query($row);
            }
        }

        if ($prosper202_version == '1.9.30' || $prosper202_version == '1.9.30a' || $prosper202_version == '1.9.30b') {

            $sql = "UPDATE 202_version SET version='1.9.31'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.31';
        }

        if ($prosper202_version == '1.9.31') {
            $sql = "CREATE TABLE `202_ad_network_feeds` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` mediumint(8) NOT NULL,
              `creative_group` varchar(255) NOT NULL DEFAULT '',
              `story_url` text NOT NULL,
              `feed_name` char(12) NOT NULL DEFAULT '',
              PRIMARY KEY (`id`),
              KEY `user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ad_network_ads` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `ad` text NOT NULL,
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ad_network_titles` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `title` char(100) NOT NULL DEFAULT '',
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.32'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.32';
        }

        if ($prosper202_version == '1.9.32') {

            $sql = "UPDATE 202_version SET version='1.9.33'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.33';
        }

        if ($prosper202_version == '1.9.33') {
            $sql = "CREATE TABLE `202_ad_feed_contentad_tokens` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `utm_campaign` varchar(350) DEFAULT NULL,
              `utm_source` varchar(350) DEFAULT NULL,
              `utm_medium` varchar(350) DEFAULT NULL,
              `utm_content` varchar(350) DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ad_feed_outbrain_tokens` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `utm_campaign` varchar(350) DEFAULT NULL,
              `utm_source` varchar(350) DEFAULT NULL,
              `utm_medium` varchar(350) DEFAULT NULL,
              `utm_content` varchar(350) DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ad_feed_taboola_tokens` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `utm_campaign` varchar(350) DEFAULT NULL,
              `utm_source` varchar(350) DEFAULT NULL,
              `utm_medium` varchar(350) DEFAULT NULL,
              `utm_content` varchar(350) DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ad_feed_custom_tokens` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `network` varchar(255) NOT NULL,
              `custom_token` varchar(350) NOT NULL DEFAULT '',
              `value` varchar(350) NOT NULL DEFAULT '',
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_ad_feed_contentad_tokens` ADD COLUMN `utm_term` varchar(350) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_ad_feed_taboola_tokens` ADD COLUMN `utm_term` varchar(350) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_ad_feed_outbrain_tokens` ADD COLUMN `utm_term` varchar(350) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.34'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.34';
        }

        if ($prosper202_version == '1.9.34') {

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `revcontent_user_id` varchar(250) DEFAULT NULL, ADD COLUMN `revcontent_user_secret` varchar(250) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ad_feed_revcontent_tokens` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `utm_campaign` varchar(350) DEFAULT NULL,
              `utm_source` varchar(350) DEFAULT NULL,
              `utm_medium` varchar(350) DEFAULT NULL,
              `utm_content` varchar(350) DEFAULT NULL,
              `utm_term` varchar(350) DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_ad_network_feeds` ADD COLUMN `revcontent_boost_id` text";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.35'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.35';
        }

        if ($prosper202_version == '1.9.35') {
            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `facebook_ads_linked` int(1) NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_ad_network_feeds` ADD COLUMN `facebook_ad_set_id` int(11) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ad_feed_facebook_tokens` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `utm_campaign` varchar(350) DEFAULT NULL,
              `utm_source` varchar(350) DEFAULT NULL,
              `utm_medium` varchar(350) DEFAULT NULL,
              `utm_content` varchar(350) DEFAULT NULL,
              `utm_term` varchar(350) DEFAULT NULL,
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ad_network_bodies` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `feed_id` int(11) NOT NULL,
              `body_text` char(90) NOT NULL DEFAULT '',
              PRIMARY KEY (`id`),
              KEY `feed_id` (`feed_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.36'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.36';
        }

        if ($prosper202_version == '1.9.36') {

            $sql = "UPDATE 202_version SET version='1.9.37'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.37';
        }

        if ($prosper202_version == '1.9.37') {

            $sql = "UPDATE 202_version SET version='1.9.38'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.38';
        }

        if ($prosper202_version == '1.9.38') {

            $sql = "ALTER TABLE `202_users_pref` ADD COLUMN `user_pref_ad_settings` varchar(11) NOT NULL DEFAULT 'show_all'";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_users_pref SET maxmind_isp='0'";
            $result = _upgrade_query($sql);


            $sql = "UPDATE 202_version SET version='1.9.39'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.39';
        }

        if ($prosper202_version == '1.9.39') {

            $sql = "ALTER TABLE 202_landing_pages ADD COLUMN leave_behind_page_url varchar(255) NOT NULL DEFAULT ''";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.40'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.40';
        }

        if ($prosper202_version == '1.9.40') {

            $sql = "ALTER TABLE 202_ppc_accounts ADD COLUMN `ppc_account_default` tinyint(1) unsigned NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_ppc_accounts ADD INDEX (`ppc_account_default`)";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.41'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.41';
        }

        if ($prosper202_version == '1.9.41') {

            $sql = "INSERT INTO 202_users_pref(user_id) SELECT user_id from `202_users` where `user_id` not in (select user_id from 202_users_pref)";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.42'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.42';
        }

        if ($prosper202_version == '1.9.42') {


            $sql = "UPDATE 202_version SET version='1.9.43'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.43';
        }

        if ($prosper202_version == '1.9.43') {


            $sql = "UPDATE 202_version SET version='1.9.44'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.44';
        }

        if ($prosper202_version == '1.9.44') {


            $sql = "UPDATE 202_version SET version='1.9.45'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.45';
        }

        if ($prosper202_version == '1.9.45') {

            //This is a fix for 1.9.44 not setting this up for new installs
            $sql = "ALTER TABLE 202_ppc_accounts ADD COLUMN `ppc_account_default` tinyint(1) unsigned NOT NULL DEFAULT '0'";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_ppc_accounts ADD INDEX (`ppc_account_default`)";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.46'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.46';
        }

        if ($prosper202_version == '1.9.46') {


            $sql = "UPDATE 202_version SET version='1.9.47'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.47';
        }

        if ($prosper202_version == '1.9.47') {

            $sql = "ALTER TABLE 202_users ADD COLUMN `user_public_publisher_id` varchar(10) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_users ADD INDEX (`user_public_publisher_id`)";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_roles` (`role_id`, `role_name`) VALUES (6, 'Publisher')";
            $result = _upgrade_query($sql);

            // Add publisher Ids to all existing users
            createPublisherIds();

            $sql = "UPDATE 202_version SET version='1.9.48'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.48';
        }

        if ($prosper202_version == '1.9.48') {

            $sql = "UPDATE 202_version SET version='1.9.49'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.49';
        }

        if ($prosper202_version == '1.9.49') {

            $sql = "ALTER TABLE 202_users ADD COLUMN `user_dash_email` varchar(100) NOT NULL";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.50'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.50';
        }

        if ($prosper202_version == '1.9.50') {

            $sql = "ALTER TABLE 202_cpa_trackers ADD PRIMARY KEY (`click_id`)";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_users_pref ADD COLUMN `user_delete_data_clickid` int(10) unsigned DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE 202_users_pref ADD COLUMN `user_pref_privacy` varchar(100) NOT NULL DEFAULT 'disabled'";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_locations_city` ADD INDEX   `city_name` (`city_name`,`main_country_id`)";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_bing` (
            `click_id` bigint(20) unsigned NOT NULL,
            `msclkid` varchar(150) NOT NULL,
            `utm_source_id` bigint(20) unsigned NOT NULL,
            `utm_medium_id` bigint(20) unsigned NOT NULL,
            `utm_campaign_id` bigint(20) unsigned NOT NULL,
            `utm_term_id` bigint(20) unsigned NOT NULL,
            `utm_content_id` bigint(20) unsigned NOT NULL,
            PRIMARY KEY (`click_id`,`msclkid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";

            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE `202_ips_v6` (
            `ip_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `ip_address` varbinary(16) NOT NULL DEFAULT '',
            `location_id` mediumint(8) unsigned NOT NULL,
            PRIMARY KEY (`ip_id`),
            KEY `ip_address` (`ip_address`),
            KEY `location_id` (`location_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";

            $result = _upgrade_query($sql);

            //set collations and char set

            $sql = "ALTER TABLE `202_ips` CHANGE `ip_address` `ip_address` VARCHAR(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.51'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.51';
        }

        if ($prosper202_version == '1.9.51') {


            //set collations and char set

            $sql = "ALTER TABLE `202_ips` CHANGE `ip_address` `ip_address` VARCHAR(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL";
            $result = _upgrade_query($sql);

            // for the varchar(191) fix
            $sql = "CREATE TABLE  IF NOT EXISTS `202_variable_sets2` (`variable_set_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,`variables` varchar(255) NOT NULL DEFAULT '',PRIMARY KEY (`variable_set_id`,`variables`(191)),KEY `custom_variable_id` (`variables`(191)),KEY `click_id` (`variable_set_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;";
            $result = _upgrade_query($sql);

            //Move data from variable_sets into variable_sets2
            $sql = "SELECT * from 202_variable_sets";

            $result = _upgrade_query($sql);

            $i = 0;
            $row = '';

            while ($sql_row = $result->fetch_assoc()) {
                $vars = (explode(',', (string) $sql_row['variables']));

                foreach ($vars as $var) {
                    $row .= "(" . $sql_row['variable_set_id'] . "," . $var . "),";
                }


                if (($i % 600) == 0) {
                    $row = "insert ignore into `202_variable_sets2` (`variable_set_id`, `variables`) values " . rtrim($row, ',') . ";";
                    _upgrade_query($row);

                    $i = 0;
                    $row = '';
                }
                $i++;
            }
            //add the last bit of data if there's any left
            if ($row) {
                $row = "insert ignore into `202_variable_sets2` (`variable_set_id`, `variables`) values " . rtrim($row, ',') . ";";
                _upgrade_query($row);
            }

            //add fbclid table
            $sql = "CREATE TABLE IF NOT EXISTS `202_facebook` (
            `click_id` bigint(20) unsigned NOT NULL,
            `fbclid` varchar(150) NOT NULL,
            `utm_source_id` bigint(20) unsigned NOT NULL,
            `utm_medium_id` bigint(20) unsigned NOT NULL,
            `utm_campaign_id` bigint(20) unsigned NOT NULL,
            `utm_term_id` bigint(20) unsigned NOT NULL,
            `utm_content_id` bigint(20) unsigned NOT NULL,
            PRIMARY KEY (`click_id`,`fbclid`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci ;";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_ppc_account_pixels` ADD INDEX  `ppc_account_id` (`ppc_account_id`)";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.52'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.52';
        }


        if ($prosper202_version == '1.9.52') {

            $sql = "ALTER TABLE 202_users_pref ADD COLUMN `ipqs_api_key` varchar(250) DEFAULT NULL";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.53'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.53';
        }

        if ($prosper202_version == '1.9.53') {
            $sql = "CREATE TABLE IF NOT EXISTS `202_bot202_facebook_pixel_assistant` (
                `b202_fbpa_id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
                `landing_page_id` mediumint(8) unsigned NOT NULL,
                `b202_fbpa_status` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `b202_fbpa_dynamic_epv` tinyint(1) unsigned NOT NULL DEFAULT '0',
                `b202_fbpa_content_name` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
                `b202_fbpa_content_type` tinyint(3) unsigned NOT NULL DEFAULT '0',
                `b202_fbpa_outbound_clicks` tinyint(1) unsigned NOT NULL DEFAULT '0',
                PRIMARY KEY (`b202_fbpa_id`),
                UNIQUE KEY `landing_page_id` (`landing_page_id`)
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_bot202_facebook_pixel_content_type` (
                `content_type_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `content_type` varchar(50) COLLATE utf8mb4_bin DEFAULT NULL,
                `content_type_description` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
                PRIMARY KEY (`content_type_id`),
                KEY `content_type_id` (`content_type_id`,`content_type_description`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_bot202_facebook_pixel_click_events` (
                `event_type_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `event_type` varchar(50) COLLATE utf8mb4_bin DEFAULT NULL,
                `event_type_description` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
                PRIMARY KEY (`event_type_id`),
                KEY `event_type_id` (`event_type_id`,`event_type_description`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;";
            $result = _upgrade_query($sql);


            $sql = "INSERT IGNORE INTO `202_pixel_types` (`pixel_type`) VALUES
				('Bot202 Facebook Pixel Assistant');";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.54'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.54';
        }

        if ($prosper202_version == '1.9.54') {

            $sql = "DROP TABLE IF EXISTS `202_bot202_facebook_pixel_click_events`";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_bot202_facebook_pixel_click_events` (
                `event_type_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `event_type` varchar(50) COLLATE utf8mb4_bin DEFAULT NULL,
                `event_type_description` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
                PRIMARY KEY (`event_type_id`),
                KEY `event_type_id` (`event_type_id`,`event_type_description`)
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_bot202_facebook_pixel_click_events` (`event_type_id`, `event_type`, `event_type_description`)
                    VALUES
                    (1,X'56696577436F6E74656E74',X'547261636B2041733A205669657720436F6E74656E74'),
                    (2,X'416464546F43617274',X'547261636B2041733A2041646420546F2043617274');";
            $result = _upgrade_query($sql);

            $sql = "DROP TABLE IF EXISTS `202_bot202_facebook_pixel_content_type`;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_bot202_facebook_pixel_content_type` (
                `content_type_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `content_type` varchar(50) COLLATE utf8mb4_bin DEFAULT NULL,
                `content_type_description` varchar(100) COLLATE utf8mb4_bin DEFAULT NULL,
                PRIMARY KEY (`content_type_id`),
                KEY `content_type_id` (`content_type_id`,`content_type_description`)
              ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;";
            $result = _upgrade_query($sql);

            $sql = "INSERT INTO `202_bot202_facebook_pixel_content_type` (`content_type_id`, `content_type`, `content_type_description`)
            VALUES
                (1,X'70726F64756374',X'65436F6D6D657263652050726F6475637420466F722053616C65'),
                (2,X'666C69676874',X'4169726C696E6520466C6967687473'),
                (3,X'686F74656C',X'486F74656C20526F6F6D7320262047656E6572616C204163636F6D6D6F646174696F6E73'),
                (4,X'64657374696E6174696F6E',X'54726176656C2044657374696E6174696F6E'),
                (5,X'76656869636C65',X'4E6577202620557365642056656869636C6573'),
                (6,X'686F6D655F6C697374696E67',X'5265616C2045737461746520262052656E74616C2050726F7065727479');";
            $result = _upgrade_query($sql);

            $sql = "ALTER TABLE `202_aff_campaigns` ADD INDEX  `aff_campaign_id` (`aff_campaign_id`,`aff_campaign_name`)";
            $result = _upgrade_query($sql);

            if ($_POST['lp_ssl'] == 1 || !isset($_POST['lp_ssl'])) {

                //upgrade to ssl if user requests it or if no option is set
                $sql = "UPDATE 202_landing_pages set landing_page_url = REPLACE(landing_page_url,'http://','https://')";
                $result = _upgrade_query($sql);
            }

            $sql = "UPDATE 202_version SET version='1.9.55'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.55';
        }

        if ($prosper202_version == '1.9.55') {

            // Create dashboard content cache table
            $sql = "CREATE TABLE IF NOT EXISTS `202_dashboard_content` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `content_type` enum('alerts','tweets','posts','meetups','sponsors') NOT NULL,
              `external_id` varchar(100) DEFAULT NULL,
              `title` varchar(500) DEFAULT NULL,
              `description` text,
              `link` varchar(500) DEFAULT NULL,
              `image_url` varchar(500) DEFAULT NULL,
              `published_at` timestamp NULL DEFAULT NULL,
              `data` json DEFAULT NULL,
              `last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              `is_active` tinyint(1) NOT NULL DEFAULT '1',
              PRIMARY KEY (`id`),
              KEY `content_type_active_published` (`content_type`,`is_active`,`published_at`),
              UNIQUE KEY `unique_content` (`content_type`,`external_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // Create dashboard sync tracking table
            $sql = "CREATE TABLE IF NOT EXISTS `202_dashboard_sync` (
              `content_type` varchar(50) NOT NULL,
              `last_sync` timestamp NULL DEFAULT NULL,
              `last_success` timestamp NULL DEFAULT NULL,
              `error_count` int(11) NOT NULL DEFAULT '0',
              `last_error` text,
              PRIMARY KEY (`content_type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // Two differences between a 1.9.55 database and a fresh install
            // that nothing else in the ladder closed, found by
            // tests/live/upgrade-equals-install.sh from the real 1.9.55
            // release, added here in place (_upgrade_1956_baseline()).
            // user_data_feedback arrived in the installer during the 1.9.56
            // line and no rung ever created it. 1.9.55 stored a 32-character
            // salted MD5 in char(32); hash_user_pass() writes 60 or more, and
            // only the login path widened the column, so until an account
            // logged in, a password set any other way (a reset, the API, the
            // CLI) did not fit. Widening is not lossy.
            $rung_ok = _upgrade_1956_baseline();

            if ($rung_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.56'") !== false) {
                    $prosper202_version = '1.9.56';
                } else {
                    _upgrade_note('failed to persist version 1.9.56; leaving version at 1.9.55 so the next run retries.');
                }
            } else {
                _upgrade_note('the 1.9.56 step is incomplete; leaving version at 1.9.55 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.56') {

            // Multi-touch attribution (measurement-rewrite plan §6.4): every
            // MTA table from the installer's own definitions, the two
            // attribution permissions, the campaigns' per-campaign model
            // override, and one default last-touch model for every account —
            // the statement the installer and user creation run too
            // (DefaultModel). No install has ever run this rung (none exists
            // above 1.9.55), so it was rewritten in place rather than
            // repaired; the 1.9.57 and 1.9.58 rungs keep only their version
            // advance. The version moves only when every step succeeded, so a
            // partial failure re-enters this block on the next run.
            //
            // A paid install also stores 1.9.56 but never ran the free
            // 1.9.55 -> 1.9.56 step, so its schema comes first (a no-op after it).
            $mta_ok = _upgrade_1956_baseline();
            foreach (\Prosper202\Database\Tables\AttributionTables::getDefinitions() as $mta_definition) {
                if (_upgrade_query($mta_definition->createStatement) === false) {
                    $mta_ok = false;
                }
            }

            if (_upgrade_query("INSERT IGNORE INTO `202_permissions` (`permission_id`, `permission_description`) VALUES
                    (22, 'view_attribution_reports'),
                    (23, 'manage_attribution_models')") === false) {
                $mta_ok = false;
            }
            if (_upgrade_query("INSERT IGNORE INTO `202_role_permission` (`role_id`, `permission_id`) VALUES
                    (1, 22), (1, 23), (2, 22), (2, 23), (3, 22)") === false) {
                $mta_ok = false;
            }

            // The per-campaign model override. A failed probe is not "the
            // column is missing" (error pattern #11): it fails the rung.
            $check = _upgrade_query("SHOW COLUMNS FROM `202_aff_campaigns` LIKE 'attribution_model_id'");
            if (!($check instanceof mysqli_result)) {
                $mta_ok = false;
            } elseif ($check->num_rows === 0 && _upgrade_query(
                // Where CampaignTables puts it, so the upgraded table is the
                // installed one column for column.
                "ALTER TABLE `202_aff_campaigns` ADD COLUMN `attribution_model_id` int(11) DEFAULT NULL AFTER `aff_campaign_foreign_payout`"
            ) === false) {
                $mta_ok = false;
            }
            $check = _upgrade_query("SHOW INDEX FROM `202_aff_campaigns` WHERE Key_name = 'idx_attribution_model'");
            if (!($check instanceof mysqli_result)) {
                $mta_ok = false;
            } elseif ($check->num_rows === 0 && _upgrade_query(
                "ALTER TABLE `202_aff_campaigns` ADD INDEX `idx_attribution_model` (`attribution_model_id`)"
            ) === false) {
                $mta_ok = false;
            }

            // One default model per account, then prove it: an account left
            // without one would have no credits and empty reports.
            if ($mta_ok && _upgrade_query(\Prosper202\Attribution\DefaultModel::SEED_ALL_SQL) === false) {
                $mta_ok = false;
            }
            if ($mta_ok) {
                $check = _upgrade_query(\Prosper202\Attribution\DefaultModel::MISSING_SQL);
                $missing = $check instanceof mysqli_result ? $check->fetch_assoc() : null;
                if (!is_array($missing) || (int) $missing['missing'] !== 0) {
                    _upgrade_note(''
                        . (is_array($missing) ? (int) $missing['missing'] . ' account(s) still have no' : 'could not check whether every account has a')
                        . ' default attribution model.');
                    $mta_ok = false;
                }
            }

            if ($mta_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.57'") !== false) {
                    $prosper202_version = '1.9.57';
                } else {
                    _upgrade_note('created the attribution schema but failed to persist version 1.9.57; leaving version at 1.9.56 so the next run retries.');
                }
            } else {
                _upgrade_note('attribution schema incomplete; leaving version at 1.9.56 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.57') {

            // Its multi-touch settings DDL went with the settings table (plan
            // §6.4): the outbox made the toggle it served unnecessary.
            if (_upgrade_query("UPDATE 202_version SET version='1.9.58'") !== false) {
                $prosper202_version = '1.9.58';
            }
        }

        if ($prosper202_version == '1.9.58') {

            // Its second, conflicting 202_attribution_exports DDL is gone; the
            // 1.9.56 rung creates the one definition (plan §6.4).
            if (_upgrade_query("UPDATE 202_version SET version='1.9.59'") !== false) {
                $prosper202_version = '1.9.59';
            }
        }

        if ($prosper202_version == '1.9.59') {

            $sql = "CREATE TABLE IF NOT EXISTS `202_sync_jobs` (
              `sync_job_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `job_uuid` char(32) NOT NULL,
              `actor_user_id` mediumint(8) unsigned NOT NULL,
              `source_label` varchar(255) NOT NULL,
              `target_label` varchar(255) NOT NULL,
              `source_url` varchar(500) NOT NULL,
              `target_url` varchar(500) NOT NULL,
              `entity` varchar(64) NOT NULL,
              `status` varchar(32) NOT NULL DEFAULT 'queued',
              `attempts` int(10) unsigned NOT NULL DEFAULT '0',
              `max_attempts` int(10) unsigned NOT NULL DEFAULT '3',
              `idempotency_key` varchar(128) DEFAULT NULL,
              `request_hash` char(40) DEFAULT NULL,
              `request_payload` mediumtext DEFAULT NULL,
              `result_payload` mediumtext DEFAULT NULL,
              `error_message` text DEFAULT NULL,
              `created_at` int(10) unsigned NOT NULL,
              `updated_at` int(10) unsigned NOT NULL,
              `next_run_at` int(10) unsigned DEFAULT NULL,
              `started_at` int(10) unsigned DEFAULT NULL,
              `completed_at` int(10) unsigned DEFAULT NULL,
              PRIMARY KEY (`sync_job_id`),
              UNIQUE KEY `job_uuid` (`job_uuid`),
              KEY `status_next_run` (`status`,`next_run_at`),
              KEY `created_at` (`created_at`),
              KEY `source_target` (`source_label`,`target_label`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sync_job_events` (
              `event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `sync_job_id` bigint(20) unsigned NOT NULL,
              `event_uuid` char(16) NOT NULL,
              `level` varchar(16) NOT NULL,
              `message` text NOT NULL,
              `event_data` mediumtext DEFAULT NULL,
              `created_at` int(10) unsigned NOT NULL,
              PRIMARY KEY (`event_id`),
              KEY `job_created` (`sync_job_id`,`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sync_job_items` (
              `item_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `sync_job_id` bigint(20) unsigned NOT NULL,
              `entity` varchar(64) NOT NULL,
              `natural_key` varchar(1024) NOT NULL,
              `action` varchar(32) NOT NULL,
              `status` varchar(32) NOT NULL,
              `source_id` varchar(64) DEFAULT NULL,
              `target_id` varchar(64) DEFAULT NULL,
              `source_checksum` char(40) DEFAULT NULL,
              `target_checksum` char(40) DEFAULT NULL,
              `error_message` text DEFAULT NULL,
              `created_at` int(10) unsigned NOT NULL,
              PRIMARY KEY (`item_id`),
              KEY `job_entity_status` (`sync_job_id`,`entity`,`status`),
              KEY `job_action` (`sync_job_id`,`action`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_change_log` (
              `change_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `entity` varchar(64) NOT NULL,
              `entity_id` varchar(64) NOT NULL,
              `operation` enum('create','update','delete') NOT NULL,
              `natural_key_digest` char(40) NOT NULL,
              `actor_user_id` mediumint(8) unsigned NOT NULL,
              `changed_at` int(10) unsigned NOT NULL,
              `payload` mediumtext DEFAULT NULL,
              PRIMARY KEY (`change_id`),
              KEY `entity_changed` (`entity`,`changed_at`),
              KEY `digest_lookup` (`natural_key_digest`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_deleted_log` (
              `deleted_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `entity` varchar(64) NOT NULL,
              `entity_id` varchar(64) NOT NULL,
              `natural_key_digest` char(40) NOT NULL,
              `actor_user_id` mediumint(8) unsigned NOT NULL,
              `deleted_at` int(10) unsigned NOT NULL,
              `payload` mediumtext DEFAULT NULL,
              PRIMARY KEY (`deleted_id`),
              KEY `entity_deleted` (`entity`,`deleted_at`),
              KEY `digest_lookup` (`natural_key_digest`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "CREATE TABLE IF NOT EXISTS `202_sync_audit` (
              `audit_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `job_uuid` char(32) NOT NULL,
              `actor_user_id` mediumint(8) unsigned NOT NULL,
              `source_label` varchar(255) NOT NULL,
              `target_label` varchar(255) NOT NULL,
              `entity` varchar(64) NOT NULL,
              `status` varchar(32) NOT NULL,
              `options_json` mediumtext DEFAULT NULL,
              `result_summary_json` mediumtext DEFAULT NULL,
              `created_at` int(10) unsigned NOT NULL,
              `completed_at` int(10) unsigned DEFAULT NULL,
              PRIMARY KEY (`audit_id`),
              UNIQUE KEY `job_uuid` (`job_uuid`),
              KEY `actor_created` (`actor_user_id`,`created_at`),
              KEY `source_target_status` (`source_label`,`target_label`,`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            $sql = "SHOW COLUMNS FROM `202_api_keys` LIKE 'scope'";
            $result = _upgrade_query($sql);
            if (!($result && mysqli_num_rows($result) > 0)) {
                $sql = "ALTER TABLE `202_api_keys` ADD COLUMN `scope` text DEFAULT NULL AFTER `api_key`";
                // The version advances below whatever this returns, so a
                // failure here leaves the install at 1.9.60 without the
                // column. The 1.9.75 step repairs that; say so here rather
                // than failing in silence (error pattern #1).
                if (_upgrade_query($sql) === false) {
                    _upgrade_note(
                        'could not add 202_api_keys.scope during the 1.9.60 step; '
                        . 'the 1.9.75 step will retry it.'
                    );
                }
            }

            // Composite indexes for AUTH::is_rate_limited()'s per-login throttle
            // query (login_success = 0 AND <key> = ? AND login_time >= ?). Added
            // only if missing so re-running the upgrade is safe; the per-username
            // path was previously unindexed and forced a full scan of the log.
            foreach ([
                'throttle_user' => 'ADD INDEX `throttle_user` (`user_name`(64), `login_success`, `login_time`)',
                'throttle_ip' => 'ADD INDEX `throttle_ip` (`ip_address`(45), `login_success`, `login_time`)',
            ] as $indexName => $addClause) {
                $idxResult = _upgrade_query("SHOW INDEX FROM `202_users_log` WHERE Key_name = '" . $indexName . "'");
                if (!($idxResult && mysqli_num_rows($idxResult) > 0)) {
                    _upgrade_query("ALTER TABLE `202_users_log` " . $addClause);
                }
            }

            $sql = "UPDATE 202_version SET version='1.9.60'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.60';
        }

        // upgrade from 1.9.60 to 1.9.61 - enforce conversion idempotency at the DB
        // level so retried/replayed postbacks can never double-count a conversion.
        if ($prosper202_version == '1.9.60') {

            // Conversion idempotency at the database: exact transaction ids,
            // no blank ones, no exact duplicates, and the UNIQUE backstop
            // (_upgrade_conversion_idempotency() says how, and why the
            // comparison is byte for byte).
            $uniqueKeyPresent = _upgrade_conversion_idempotency();

            // Add a composite index for the "last click for this ip/user within N
            // days" lookback the off/postback redirects run on every conversion.
            // The existing (user_id, click_lead) key can't serve the click_time
            // range, forcing a scan that adds latency to the hot path.
            $sql = "SHOW INDEX FROM `202_clicks` WHERE Key_name = 'user_click_time'";
            $result = _upgrade_query($sql);
            if (!($result && mysqli_num_rows($result) > 0)) {
                $sql = "ALTER TABLE `202_clicks` ADD KEY `user_click_time` (`user_id`,`click_time`)";
                _upgrade_query($sql);
            }

            // Only advance the schema version once the UNIQUE integrity backstop is
            // actually in place. If it could not be created (e.g. a failed
            // de-duplication left colliding rows), leave the version at 1.9.60 so
            // this block re-runs next upgrade instead of silently skipping the key.
            // The UPDATE/ALTER statements above are all idempotent on re-run.
            if ($uniqueKeyPresent) {
                $sql = "UPDATE 202_version SET version='1.9.61'";
                $result = _upgrade_query($sql);

                $prosper202_version = '1.9.61';
            }
        }

        if ($prosper202_version == '1.9.61') {

            // Intercom-style messaging system. This replaces the old dashboard
            // content/alerts sync (202_dashboard_content, 202_dashboard_sync,
            // 202_alerts), which is removed below.

            // Conversation threads (one per broadcast/conversation, per user).
            $sql = "CREATE TABLE IF NOT EXISTS `202_messaging_conversations` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` mediumint(8) unsigned NOT NULL,
              `external_id` varchar(100) NOT NULL,
              `type` enum('conversation','broadcast') NOT NULL DEFAULT 'conversation',
              `subject` varchar(255) DEFAULT NULL,
              `status` enum('open','closed') NOT NULL DEFAULT 'open',
              `last_message_at` timestamp NULL DEFAULT NULL,
              `last_message_preview` varchar(255) DEFAULT NULL,
              `local_only` tinyint(1) NOT NULL DEFAULT '0',
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `user_external` (`user_id`,`external_id`),
              KEY `user_recent` (`user_id`,`last_message_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // Individual messages within a conversation.
            $sql = "CREATE TABLE IF NOT EXISTS `202_messaging_messages` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `conversation_id` int(11) unsigned NOT NULL,
              `external_id` varchar(100) DEFAULT NULL,
              `client_token` varchar(64) DEFAULT NULL,
              `direction` enum('inbound','outbound') NOT NULL,
              `author` enum('team','system','user') NOT NULL DEFAULT 'team',
              `body` mediumtext NOT NULL,
              `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `read_at` timestamp NULL DEFAULT NULL,
              `receipt_sent` tinyint(1) NOT NULL DEFAULT '0',
              `delivery_status` enum('pending','sent','delivered','failed') NOT NULL DEFAULT 'delivered',
              `sync_attempts` int(11) NOT NULL DEFAULT '0',
              PRIMARY KEY (`id`),
              UNIQUE KEY `conv_external` (`conversation_id`,`external_id`),
              KEY `conv_created` (`conversation_id`,`created_at`),
              KEY `conv_token` (`conversation_id`,`client_token`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // Per-user sync state (throttle timestamps + opaque pull cursor).
            $sql = "CREATE TABLE IF NOT EXISTS `202_messaging_sync` (
              `user_id` mediumint(8) unsigned NOT NULL,
              `last_sync` timestamp NULL DEFAULT NULL,
              `last_success` timestamp NULL DEFAULT NULL,
              `sync_cursor` varchar(100) DEFAULT NULL,
              `error_count` int(11) NOT NULL DEFAULT '0',
              `last_error` text,
              PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // Queued behavioural events for segmentation (flushed to central).
            $sql = "CREATE TABLE IF NOT EXISTS `202_messaging_events` (
              `id` int(11) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` mediumint(8) unsigned NOT NULL,
              `event_name` varchar(255) NOT NULL,
              `metadata` json DEFAULT NULL,
              `occurred_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `client_token` varchar(64) NOT NULL,
              `delivery_status` enum('pending','sent','failed') NOT NULL DEFAULT 'pending',
              `sync_attempts` int(11) NOT NULL DEFAULT '0',
              PRIMARY KEY (`id`),
              KEY `user_pending` (`user_id`,`delivery_status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // Latest custom-attribute snapshot per user for segmentation.
            $sql = "CREATE TABLE IF NOT EXISTS `202_messaging_attributes` (
              `user_id` mediumint(8) unsigned NOT NULL,
              `data` json DEFAULT NULL,
              `dirty` tinyint(1) NOT NULL DEFAULT '0',
              `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;";
            $result = _upgrade_query($sql);

            // Retire the old dashboard content/alerts sync tables.
            $sql = "DROP TABLE IF EXISTS `202_dashboard_content`, `202_dashboard_sync`, `202_alerts`";
            $result = _upgrade_query($sql);

            $sql = "UPDATE 202_version SET version='1.9.62'";
            $result = _upgrade_query($sql);

            $prosper202_version = '1.9.62';
        }

        // 1.9.62 -> 1.9.63: schema repairs that must also reach installs ALREADY
        // on 1.9.62. The 1.9.61->1.9.62 block above was already consumed by master
        // deployments, and upgrade_databases() isn't even called once the DB version
        // equals the code version — so a stranded 1.9.62 install would never run a
        // fix placed in that block. Giving these their own version block guarantees
        // every install converges. All steps are idempotent.
        if ($prosper202_version == '1.9.62') {

            // 202_user_role had no UNIQUE key, so the install-time
            // "INSERT IGNORE ... (user_id, role_id)" couldn't actually dedupe and a
            // re-entrant/concurrent install could leave duplicate role grants. Dedupe
            // any existing duplicates and add the UNIQUE key so the grant is truly
            // idempotent. Guarded against re-runs and written to never empty the table.
            $uniqueExists = false;
            $idx = _upgrade_query("SHOW INDEX FROM `202_user_role` WHERE Key_name = 'uniq_user_role'");
            if ($idx instanceof mysqli_result) {
                $uniqueExists = $idx->num_rows > 0;
            }
            if (!$uniqueExists) {
                // Temporary surrogate key lets us delete all-but-one of each dup group
                // without ever emptying the table.
                $tmpExists = false;
                $col = _upgrade_query("SHOW COLUMNS FROM `202_user_role` LIKE '_dedup_id'");
                if ($col instanceof mysqli_result) {
                    $tmpExists = $col->num_rows > 0;
                }
                if (!$tmpExists) {
                    $result = _upgrade_query("ALTER TABLE `202_user_role` ADD COLUMN `_dedup_id` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY");
                }
                $result = _upgrade_query("DELETE r1 FROM `202_user_role` r1 JOIN `202_user_role` r2 ON r1.user_id = r2.user_id AND r1.role_id = r2.role_id AND r1._dedup_id > r2._dedup_id");
                $result = _upgrade_query("ALTER TABLE `202_user_role` DROP COLUMN `_dedup_id`");
                $result = _upgrade_query("ALTER TABLE `202_user_role` ADD UNIQUE KEY `uniq_user_role` (`user_id`,`role_id`)");
            }

            // 202_conversion_logs.ip was varchar(15) — too small for IPv6 (and for a
            // forwarded address). Widen to 45 (IPv6 max) so a real client IP isn't
            // truncated. Non-lossy widening; safe to re-run.
            $result = _upgrade_query("ALTER TABLE `202_conversion_logs` MODIFY `ip` varchar(45) NOT NULL DEFAULT ''");

            // Only advance the recorded version once the integrity-critical UNIQUE key
            // is actually present. _upgrade_query() returns false (without dying) on a
            // non-transient failure, so a failed dedupe/ADD-UNIQUE must not silently
            // mark the install as 1.9.63 — leave the version so the next upgrade run
            // re-enters this (idempotent) block and retries instead of stranding the
            // table with duplicate role grants and no unique key.
            $uniqueNow = false;
            $verify = _upgrade_query("SHOW INDEX FROM `202_user_role` WHERE Key_name = 'uniq_user_role'");
            if ($verify instanceof mysqli_result) {
                $uniqueNow = $verify->num_rows > 0;
            }

            // With the UNIQUE key in place, the `user_id` index MySQL made
            // for the foreign key before it is redundant (uniq_user_role
            // leads with user_id and serves the constraint), and the
            // installer's table (UserTables::userRole) does not have it.
            // Found by tests/live/upgrade-equals-install.sh. A failed probe
            // leaves the version where it is, like the key above.
            $redundantGone = false;
            if ($uniqueNow) {
                $redundant = _upgrade_query("SHOW INDEX FROM `202_user_role` WHERE Key_name = 'user_id'");
                if ($redundant instanceof mysqli_result) {
                    $redundantGone = $redundant->num_rows === 0
                        || _upgrade_query("ALTER TABLE `202_user_role` DROP INDEX `user_id`") !== false;
                }
            }
            if ($uniqueNow && $redundantGone) {
                $sql = "UPDATE 202_version SET version='1.9.63'";
                $result = _upgrade_query($sql);
                $prosper202_version = '1.9.63';
            } else {
                _upgrade_note('202_user_role.uniq_user_role was not created, or its redundant user_id index not dropped; leaving version at 1.9.62 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.63') {

            // 202_forecast_events ships in the fresh-install schema
            // (MiscTables::forecastEvents) but was never added to this upgrade
            // chain, so installs upgraded to 1.9.63 are missing it and the V3
            // /forecast-events endpoints return 500. Create it here (IF NOT
            // EXISTS, matching the fresh-install DDL verbatim) so existing
            // installs converge. Fresh installs create the table empty, so no
            // seed data is added here.
            $sql = "CREATE TABLE IF NOT EXISTS `202_forecast_events` (
                `event_id` int(11) unsigned NOT NULL AUTO_INCREMENT,
                `user_id` mediumint(8) unsigned NOT NULL,
                `event_name` varchar(255) NOT NULL,
                `event_date` date NOT NULL,
                `end_date` date DEFAULT NULL,
                `recurrence` enum('none','monthly','yearly','custom') NOT NULL DEFAULT 'none',
                `impact_type` enum('boost','suppress','neutral') NOT NULL DEFAULT 'neutral',
                `expected_impact_pct` decimal(8,2) DEFAULT NULL,
                `lead_days` int(11) NOT NULL DEFAULT 0,
                `lag_days` int(11) NOT NULL DEFAULT 0,
                `tags` varchar(500) DEFAULT NULL,
                `notes` varchar(500) DEFAULT NULL,
                `created_at` int(11) NOT NULL,
                `updated_at` int(11) NOT NULL,
                PRIMARY KEY (`event_id`),
                KEY `user_date` (`user_id`, `event_date`),
                KEY `user_name` (`user_id`, `event_name`(191)),
                KEY `user_recurrence` (`user_id`, `recurrence`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Calendar events for forecast adjustment (holidays, promos, anomalies)'";
            $result = _upgrade_query($sql);

            if ($result !== false) {
                // Only advance the in-memory version if the row actually persisted,
                // so a failed UPDATE doesn't desync runtime/DB version; the next run
                // re-enters this block (CREATE is IF NOT EXISTS) and retries.
                if (_upgrade_query("UPDATE 202_version SET version='1.9.64'") !== false) {
                    $prosper202_version = '1.9.64';
                } else {
                    _upgrade_note('created 202_forecast_events but failed to persist version 1.9.64; leaving version at 1.9.63 so the next run retries.');
                }
            } else {
                _upgrade_note('failed to create 202_forecast_events; leaving version at 1.9.63 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.64') {

            // LTV feature: customer identity/CRM, alias resolution, custom
            // fields, unified revenue ledger, products/line items,
            // subscriptions, integrations and webhooks. Table DDL comes from
            // LtvTables::getDefinitions() — the same definitions the fresh
            // installer uses — so this block cannot drift from it. Everything
            // here is idempotent (CREATE IF NOT EXISTS; ALTERs guarded by
            // SHOW COLUMNS/INDEX), so a partial failure safely retries on the
            // next run.
            $ltv_ok = true;

            foreach (\Prosper202\Database\Tables\LtvTables::getDefinitions() as $ltv_definition) {
                if (_upgrade_query($ltv_definition->createStatement) === false) {
                    $ltv_ok = false;
                    _upgrade_note('failed to create ' . $ltv_definition->tableName);
                }
            }

            // Nullable ADD COLUMN with no backfill runs as ALGORITHM=INSTANT on
            // MySQL 8.0; the index additions build INPLACE (online).
            $ltv_alters = [
                ['202_conversion_logs', 'customer_id', 'column',
                    "ALTER TABLE `202_conversion_logs` ADD COLUMN `customer_id` bigint(20) unsigned DEFAULT NULL"],
                ['202_conversion_logs', 'customer_id', 'index',
                    "ALTER TABLE `202_conversion_logs` ADD KEY `customer_id` (`customer_id`)"],
                ['202_clicks_tracking', 'customer_id', 'column',
                    "ALTER TABLE `202_clicks_tracking` ADD COLUMN `customer_id` bigint(20) unsigned DEFAULT NULL"],
                ['202_clicks_tracking', 'customer_id', 'index',
                    "ALTER TABLE `202_clicks_tracking` ADD KEY `customer_id` (`customer_id`)"],
                ['202_users_pref', 'user_ltv_customer_cparam', 'column',
                    "ALTER TABLE `202_users_pref` ADD COLUMN `user_ltv_customer_cparam` tinyint(1) unsigned NOT NULL DEFAULT '0'"],
            ];
            foreach ($ltv_alters as [$ltv_table, $ltv_name, $ltv_kind, $ltv_sql]) {
                $check_sql = $ltv_kind === 'index'
                    ? "SHOW INDEX FROM `{$ltv_table}` WHERE Key_name = '{$ltv_name}'"
                    : "SHOW COLUMNS FROM `{$ltv_table}` LIKE '{$ltv_name}'";
                $check = _upgrade_query($check_sql);
                $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
                if (!$exists && _upgrade_query($ltv_sql) === false) {
                    $ltv_ok = false;
                    _upgrade_note("failed LTV alter on {$ltv_table} ({$ltv_kind} {$ltv_name})");
                }
            }

            if ($ltv_ok) {
                // Only advance the version once every DDL statement succeeded,
                // so a partial failure re-enters this block on the next run.
                if (_upgrade_query("UPDATE 202_version SET version='1.9.65'") !== false) {
                    $prosper202_version = '1.9.65';
                } else {
                    _upgrade_note('LTV schema created but failed to persist version 1.9.65; leaving version at 1.9.64 so the next run retries.');
                }
            } else {
                _upgrade_note('LTV schema incomplete; leaving version at 1.9.64 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.65') {

            // Landing-page personalization: token table (DDL shared with the
            // fresh installer via LtvTables) + per-user field-allowlist pref.
            // Idempotent, same retry semantics as the 1.9.64 LTV block.
            $p13n_ok = true;

            $p13n_definition = \Prosper202\Database\Tables\LtvTables::personalizationTokens();
            if (_upgrade_query($p13n_definition->createStatement) === false) {
                $p13n_ok = false;
                _upgrade_note('failed to create ' . $p13n_definition->tableName);
            }

            $check = _upgrade_query("SHOW COLUMNS FROM `202_users_pref` LIKE 'user_ltv_personalization_fields'");
            $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
            if (!$exists && _upgrade_query(
                "ALTER TABLE `202_users_pref` ADD COLUMN `user_ltv_personalization_fields` varchar(500) NOT NULL DEFAULT ''"
            ) === false) {
                $p13n_ok = false;
                _upgrade_note('failed to add 202_users_pref.user_ltv_personalization_fields');
            }

            if ($p13n_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.66'") !== false) {
                    $prosper202_version = '1.9.66';
                } else {
                    _upgrade_note('personalization schema created but failed to persist version 1.9.66; leaving version at 1.9.65 so the next run retries.');
                }
            } else {
                _upgrade_note('personalization schema incomplete; leaving version at 1.9.65 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.66') {

            // Next-offer recommendations: transition-count table, rebuilt from
            // the revenue ledger by ltv_maintenance. Idempotent create.
            $transitions_definition = \Prosper202\Database\Tables\LtvTables::offerTransitions();
            if (_upgrade_query($transitions_definition->createStatement) !== false) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.67'") !== false) {
                    $prosper202_version = '1.9.67';
                } else {
                    _upgrade_note('created 202_offer_transitions but failed to persist version 1.9.67; leaving version at 1.9.66 so the next run retries.');
                }
            } else {
                _upgrade_note('failed to create 202_offer_transitions; leaving version at 1.9.66 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.67') {

            // Manually instrumented ABM/engagement events. Idempotent create.
            $events_definition = \Prosper202\Database\Tables\LtvTables::engagementEvents();
            if (_upgrade_query($events_definition->createStatement) !== false) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.68'") !== false) {
                    $prosper202_version = '1.9.68';
                } else {
                    _upgrade_note('created 202_engagement_events but failed to persist version 1.9.68; leaving version at 1.9.67 so the next run retries.');
                }
            } else {
                _upgrade_note('failed to create 202_engagement_events; leaving version at 1.9.67 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.68') {

            // Engagement depth metrics (time on page, scroll depth, video
            // progress): events gain an optional numeric value. Guarded ALTER.
            $check = _upgrade_query("SHOW COLUMNS FROM `202_engagement_events` LIKE 'event_value'");
            $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
            $value_ok = $exists || _upgrade_query(
                "ALTER TABLE `202_engagement_events` ADD COLUMN `event_value` decimal(12,3) DEFAULT NULL AFTER `click_id`"
            ) !== false;

            if ($value_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.69'") !== false) {
                    $prosper202_version = '1.9.69';
                } else {
                    _upgrade_note('added event_value but failed to persist version 1.9.69; leaving version at 1.9.68 so the next run retries.');
                }
            } else {
                _upgrade_note('failed to add 202_engagement_events.event_value; leaving version at 1.9.68 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.69') {

            // Company (ABM account) entity + customer attachment + tunable
            // engagement-score weights. Every step is idempotent so a partial
            // failure retries cleanly on the next run.
            $companies_definition = \Prosper202\Database\Tables\LtvTables::companies();
            $companies_ok = _upgrade_query($companies_definition->createStatement) !== false;

            $check = _upgrade_query("SHOW COLUMNS FROM `202_customers` LIKE 'company_id'");
            $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
            $company_col_ok = $exists || _upgrade_query(
                "ALTER TABLE `202_customers` ADD COLUMN `company_id` bigint(20) unsigned DEFAULT NULL AFTER `company`, ADD KEY `user_company` (`user_id`,`company_id`)"
            ) !== false;

            $check = _upgrade_query("SHOW COLUMNS FROM `202_users_pref` LIKE 'user_ltv_score_weights'");
            $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
            $weights_ok = $exists || _upgrade_query(
                "ALTER TABLE `202_users_pref` ADD COLUMN `user_ltv_score_weights` varchar(100) NOT NULL DEFAULT ''"
            ) !== false;

            if ($companies_ok && $company_col_ok && $weights_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.70'") !== false) {
                    $prosper202_version = '1.9.70';
                } else {
                    _upgrade_note('company schema created but failed to persist version 1.9.70; leaving version at 1.9.69 so the next run retries.');
                }
            } else {
                _upgrade_note('company/score-weight schema incomplete; leaving version at 1.9.69 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.70') {

            // Next-offer v2 statistics: installs that created
            // 202_offer_transitions at 1.9.67 predate the adjacent_count /
            // from_customers / last_seen_at columns (the shared CREATE TABLE
            // IF NOT EXISTS is a no-op on the existing table). Guarded ALTERs,
            // matching the LtvTables definition; the ltv_maintenance rebuild
            // repopulates the values on its next run.
            $stats_ok = true;
            foreach ([
                ['adjacent_count', "ADD COLUMN `adjacent_count` int(10) unsigned NOT NULL DEFAULT '0' AFTER `transition_count`"],
                ['from_customers', "ADD COLUMN `from_customers` int(10) unsigned NOT NULL DEFAULT '0' AFTER `adjacent_count`"],
                ['last_seen_at', "ADD COLUMN `last_seen_at` int(10) unsigned NOT NULL DEFAULT '0' AFTER `from_customers`"],
            ] as [$stats_column, $stats_alter]) {
                $check = _upgrade_query("SHOW COLUMNS FROM `202_offer_transitions` LIKE '" . $stats_column . "'");
                $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
                if (!$exists && _upgrade_query('ALTER TABLE `202_offer_transitions` ' . $stats_alter) === false) {
                    $stats_ok = false;
                    break;
                }
            }

            if ($stats_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.71'") !== false) {
                    $prosper202_version = '1.9.71';
                } else {
                    _upgrade_note('added offer-transition stats columns but failed to persist version 1.9.71; leaving version at 1.9.70 so the next run retries.');
                }
            } else {
                _upgrade_note('failed to add 202_offer_transitions stats columns; leaving version at 1.9.70 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.71') {

            // Recommendation decision log (impressions + outcomes per
            // customer/campaign — feeds the fatigue rule and future
            // adaptive/MVT policies) + the per-account fatigue tuning pref.
            $recs_definition = \Prosper202\Database\Tables\LtvTables::offerRecommendations();
            $recs_ok = _upgrade_query($recs_definition->createStatement) !== false;

            $check = _upgrade_query("SHOW COLUMNS FROM `202_users_pref` LIKE 'user_ltv_rec_fatigue'");
            $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
            $fatigue_ok = $exists || _upgrade_query(
                "ALTER TABLE `202_users_pref` ADD COLUMN `user_ltv_rec_fatigue` varchar(20) NOT NULL DEFAULT ''"
            ) !== false;

            if ($recs_ok && $fatigue_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.72'") !== false) {
                    $prosper202_version = '1.9.72';
                } else {
                    _upgrade_note('created offer-recommendation log but failed to persist version 1.9.72; leaving version at 1.9.71 so the next run retries.');
                }
            } else {
                _upgrade_note('offer-recommendation log/pref incomplete; leaving version at 1.9.71 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.72') {

            // Landing Page Optimizer bridge pairing state: the
            // paired site key, pairing status, and the signed remote bridge
            // config pulled by 202-cronjobs/bridge_config.php. Guarded
            // ALTERs so a partial failure retries cleanly on the next run.
            $lpo_ok = true;
            foreach ([
                ['lpo_site_key', "ADD COLUMN `lpo_site_key` varchar(64) NOT NULL DEFAULT ''"],
                ['lpo_status', "ADD COLUMN `lpo_status` varchar(16) NOT NULL DEFAULT ''"],
                ['lpo_bridge_config', "ADD COLUMN `lpo_bridge_config` text DEFAULT NULL"],
            ] as [$lpo_column, $lpo_alter]) {
                $check = _upgrade_query("SHOW COLUMNS FROM `202_users_pref` LIKE '" . $lpo_column . "'");
                $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
                if (!$exists && _upgrade_query('ALTER TABLE `202_users_pref` ' . $lpo_alter) === false) {
                    $lpo_ok = false;
                    break;
                }
            }

            if ($lpo_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.73'") !== false) {
                    $prosper202_version = '1.9.73';
                } else {
                    _upgrade_note('added Landing Page Optimizer bridge columns but failed to persist version 1.9.73; leaving version at 1.9.72 so the next run retries.');
                }
            } else {
                _upgrade_note('failed to add 202_users_pref Landing Page Optimizer bridge columns; leaving version at 1.9.72 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.73') {

            // Landing Page Optimizer t202ctx keyword privacy pref
            // (p202-edge-sync §8): default on ('1'); '0' omits keyword text
            // from the signed context tokens minted in rtr.php. Guarded
            // ALTER so a partial failure retries cleanly on the next run.
            $check = _upgrade_query("SHOW COLUMNS FROM `202_users_pref` LIKE 'lpo_ctx_kw'");
            $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
            $ctx_kw_ok = $exists || _upgrade_query(
                "ALTER TABLE `202_users_pref` ADD COLUMN `lpo_ctx_kw` tinyint(1) NOT NULL DEFAULT '1'"
            ) !== false;

            if ($ctx_kw_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.74'") !== false) {
                    $prosper202_version = '1.9.74';
                } else {
                    _upgrade_note('added lpo_ctx_kw pref but failed to persist version 1.9.74; leaving version at 1.9.73 so the next run retries.');
                }
            } else {
                _upgrade_note('failed to add 202_users_pref lpo_ctx_kw column; leaving version at 1.9.73 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.74') {

            // API key scopes (agent least-privilege): the v3 API enforces
            // read/write scopes per route family and key creation accepts a
            // scope. Fresh installs get the column from UserTables::apiKeys(),
            // and the 1.9.60 step adds it for older ones — so this looks
            // redundant, and a review flagged it as a no-op.
            //
            // It is not. The 1.9.60 step now logs a failed ALTER but still
            // advances the version regardless of it, so an install whose
            // ALTER failed (permissions, lock timeout, disk) sits at 1.9.60+
            // with no scope column. This guarded repeat is the only thing
            // that repairs that install, and the v3 API's whole scope
            // enforcement depends on the column existing. Keep it until
            // 1.9.60 gates its own version bump.
            $check = _upgrade_query("SHOW COLUMNS FROM `202_api_keys` LIKE 'scope'");
            $exists = ($check instanceof mysqli_result) && $check->num_rows > 0;
            $scope_ok = $exists || _upgrade_query(
                "ALTER TABLE `202_api_keys` ADD COLUMN `scope` text DEFAULT NULL AFTER `api_key`"
            ) !== false;

            if ($scope_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.75'") !== false) {
                    $prosper202_version = '1.9.75';
                } else {
                    _upgrade_note('added 202_api_keys scope column but failed to persist version 1.9.75; leaving version at 1.9.74 so the next run retries.');
                }
            } else {
                _upgrade_note('failed to add 202_api_keys scope column; leaving version at 1.9.74 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.75') {

            // App measurement: the registry both platforms share and the
            // Apple signal source's postbacks and SKAN encodings; the
            // conversion ledger — the provenance and dedupe columns on
            // 202_conversion_logs, its MTA outbox and upload batches, and the
            // campaigns' payout mode; the identity graph; and the goals
            // engine (definitions, campaign payouts, events, progress and
            // outcomes); the Android installs, the notification outbox, and
            // the install-token key with the table that holds it. The DDL is the
            // installer's own definitions, so this block cannot drift from
            // them. As 1.9.76 shipped it: 202_users_pref's new column is the
            // next step's.
            //
            // Gated on 1.9.75 rather than 1.9.76: a block gated on the code
            // version is unreachable from upgrade.php (upgrade_needed() is
            // `stored != code`). UpgradeLadderTest refuses such a block.
            $measurement_ok = _upgrade_measurement_tables(array_merge(
                \Prosper202\Database\Tables\AppTables::getDefinitions(),
                \Prosper202\Database\Tables\ConversionTables::getDefinitions(),
                \Prosper202\Database\Tables\IdentityTables::getDefinitions(),
                \Prosper202\Database\Tables\GoalTables::getDefinitions(),
                \Prosper202\Database\Tables\SecretTables::getDefinitions()
            ));

            if ($measurement_ok) {
                // Advance the version only once every DDL statement
                // succeeded, so a partial failure re-enters this block on the
                // next run.
                if (_upgrade_query("UPDATE 202_version SET version='1.9.76'") !== false) {
                    $prosper202_version = '1.9.76';
                } else {
                    _upgrade_note('created the measurement tables but failed to persist version 1.9.76; leaving version at 1.9.75 so the next run retries.');
                }
            } else {
                _upgrade_note('measurement schema incomplete; leaving version at 1.9.75 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.76') {

            // 202_users_pref gains user_delete_data_before, the scheduled
            // click deletion's time, which replaced an id marker (see
            // Prosper202\Click\ClickRetention). The column was first put in
            // the 1.9.75 step, after v1.9.76 had been tagged: an install
            // already on 1.9.76 never runs that step, so it never got the
            // column, and the cron job's click deletions, the Settings page's
            // retention form and GET /system/retention all failed on it. The
            // reconciler adds it where the installer declares it, and does
            // nothing where it is already there.
            //
            // The in-app chat's message cache goes with it: the install no
            // longer stores or syncs chat (the browser talks to the chat
            // service with a pass, 202-account/ajax/chat-pass.php), so
            // 202_messaging_conversations and 202_messaging_messages are no
            // longer the installer's. The analytics tables beside them stay.
            //
            // Gated on 1.9.76 rather than 1.9.77, for the reason above.
            $prefs_ok = _upgrade_measurement_tables(
                [\Prosper202\Database\Tables\UserTables::usersPref()],
                ['DROP TABLE IF EXISTS `202_messaging_messages`, `202_messaging_conversations`']
            );

            if ($prefs_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.77'") !== false) {
                    $prosper202_version = '1.9.77';
                } else {
                    _upgrade_note('reconciled 202_users_pref and removed the chat tables but failed to persist version 1.9.77; leaving version at 1.9.76 so the next run retries.');
                }
            } else {
                _upgrade_note('202_users_pref could not be reconciled or the chat tables removed; leaving version at 1.9.76 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.77') {

            // 202_api_keys gains label: the name a key is shown with in
            // Account › API keys. A key an AI app's connection mints is
            // labelled with the app (Api\V3\Support\AiConnect).
            // A schema change for 1.9.78 belongs in this block, reconciled
            // before the version is written.
            $api_keys_ok = _upgrade_measurement_tables([\Prosper202\Database\Tables\UserTables::apiKeys()]);

            if ($api_keys_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.78'") !== false) {
                    $prosper202_version = '1.9.78';
                } else {
                    _upgrade_note('failed to persist version 1.9.78; '
                        . 'leaving version at 1.9.77 so the next run retries.');
                }
            } else {
                _upgrade_note('202_api_keys could not be reconciled; '
                    . 'leaving version at 1.9.77 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.78') {

            // A re-clicked click counts once, at its latest visit, which
            // 202_click_latest_visits records (Prosper202\Click\LatestVisit).
            // The clicks re-clicked before 1.9.79 have no record, and rows
            // written by an older rule: the step marks the newest click, and
            // the cron walks the clicks up to it (Prosper202\Click\ReClickBackfill).
            //
            // An account created from 1.9.79 on starts with privacy 'eu'
            // (Enabled for European Traffic): 202_users_pref's privacy column
            // takes the installer's DEFAULT, and every account already there
            // keeps its own value.
            //
            // A schema change for 1.9.79 belongs in this block, reconciled
            // before the version is written.
            //
            // 202_rotator_rules gains position, the order a redirector's
            // rules are tried in (Prosper202\Rotator\RuleOrder); every rule
            // holds 0 until its rule set is saved, which keeps the id order.
            // How each conversion's click was found (Conversion\Ledger\
            // MatchMethod): 202_conversion_logs.match_method, and the same on
            // 202_goal_events for the outcomes an event reaches. Every row
            // already there takes the default, 'unknown'.
            // The same-IP fallback becomes an account's setting
            // (202_users_pref.user_pref_same_ip_fallback): on for every
            // account already here, off for an account made from now on
            // (_upgrade_same_ip_fallback()).
            $step_ok = _upgrade_measurement_tables([
                \Prosper202\Database\Tables\ClickTables::clickLatestVisits(),
                \Prosper202\Database\Tables\ClickTables::reClickBackfill(),
                // 202_google gains gbraid, wbraid, ttclid, msclkid and fbclid
                // (Prosper202\Click\ClickRecord).
                \Prosper202\Database\Tables\TrackingTables::google(),
                // 202_users_pref gains paykickstart_ipn_secret_keys, the keys
                // PayKickstart's product IPN is verified with (PayKickstartKeys).
                \Prosper202\Database\Tables\UserTables::usersPref(),
                \Prosper202\Database\Tables\RotatorTables::rotatorRules(),
                \Prosper202\Database\Tables\ConversionTables::conversionLogs(),
                \Prosper202\Database\Tables\GoalTables::goalEvents(),
                // The GeoIP database refresh's credentials and last run (Prosper202\GeoIp).
                \Prosper202\Database\Tables\SecretTables::geoipRefresh(),
                // The offline conversion files' fetch URLs and conversion
                // names (Prosper202\OfflineConversion).
                \Prosper202\Database\Tables\ConversionTables::offlineConversionFeeds(),
                \Prosper202\Database\Tables\ConversionTables::offlineConversionNames(),
                // The pending-click settler's queue: settle_failures, settle_next_at and settle_due.
                \Prosper202\Database\Tables\AppTables::appInstalls(),
                // Mints the install's id there, which names the API state directory.
                \Prosper202\Database\Tables\SecretTables::deploymentSecrets(),
                // The attribution worker's queue of identity merges: the requeue_* columns and requeue_due.
                \Prosper202\Database\Tables\IdentityTables::identityMerges(),
                // 202_users gains user_session_generation, which a new
                // password, a switch-off or a removal counts up so that
                // connect.php ends the user's other sessions
                // (Prosper202\User\SessionGeneration). 0 for everyone, which
                // a session from before the upgrade, holding none, reads as.
                \Prosper202\Database\Tables\UserTables::users(),
                // The last licence answer per key, which the grace period reads
                // while Tracking202 cannot be reached (ShellAccessCache::validWithinGrace()).
                \Prosper202\Database\Tables\SecretTables::licenceAnswers(),
                // The click filter's settings and address list per account,
                // and why each filtered click is filtered
                // (Prosper202\Click\Filter). No row is the defaults, which
                // filter as before.
                \Prosper202\Database\Tables\UserTables::clickFilterSettings(),
                \Prosper202\Database\Tables\UserTables::clickFilterEntries(),
                \Prosper202\Database\Tables\ClickTables::clicksFilterReason(),
            ], [], ['202_users_pref' => ['user_pref_privacy']]);

            // The licence answers this install cached on disk before 1.9.79,
            // copied into 202_licence_answers so the grace period has them.
            if ($step_ok) {
                _upgrade_seed_licence_answers();
            }

            if ($step_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.79'") !== false) {
                    $prosper202_version = '1.9.79';
                } else {
                    _upgrade_note('failed to persist version 1.9.79; '
                        . 'leaving version at 1.9.78 so the next run retries.');
                }
            } else {
                _upgrade_note('a table of the 1.9.79 step could not be reconciled (the list above),'
                    . ' the new accounts\' privacy default set or the re-click backfill marked; leaving version'
                    . ' at 1.9.78 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.79') {

            // Product-analytics consent: 202_users_pref's consent flags, the
            // EU/UK location and the consent versions (in usersPref()),
            // 202_messaging_events' tier (existing rows take 'analytics'), its
            // user/event/time key and the consent version each row and the
            // attribute snapshot were captured under.
            // A schema change for 1.9.80 belongs in this block, reconciled
            // before the version is written.
            // What was queued before consent existed is kept and never goes out
            // (_upgrade_withhold_unconsented_analytics(), run by the reconcile).
            //
            // Postback authentication (Prosper202\Conversion\PostbackAuth):
            // 202_postback_auth, made with a row for every account already
            // here that leaves the requirement off, so the postbacks and
            // pixels its networks call now keep converting
            // (_upgrade_postback_auth_table()).
            //
            // A paid 1.9.56 install that already reached 1.9.79 passed the
            // 1.9.56 step before it carried the paid baseline, so the baseline
            // runs here too (a no-op on a free install or one already fixed).
            // Each runs, so one failure does not skip another, and the
            // version moves only when all succeeded.
            $baseline_ok = _upgrade_1956_baseline();
            // Paid 1.9.56's pending PurLink clicks, carried into 202_purlink_exit_order (which it makes first).
            $carried_ok = _upgrade_purlink_carryover();
            // The campaigns whose postback amounts are converted from now on,
            // for Personal settings to list; in this step alone, so a later
            // one never lists again what the owner has answered.
            $campaigns_ok = _upgrade_campaign_currency_notice();
            // Where each account's currency history begins (202_currency_changes).
            $history_ok = _upgrade_currency_history_start();
            $before_ok = $baseline_ok && $carried_ok && $campaigns_ok && $history_ok;
            $step_ok = _upgrade_measurement_tables([
                // 202_users_pref gains jvzoo_roleless_role, how the 1.9.56 JVZoo URL is read (JVZooRole),
                // the consent columns (ConsentPolicy; the messaging tables carry them),
                // and user_pref_click_id_params, the postback parameters an
                // account's networks send an ad click id back in (ClickIdParameters).
                \Prosper202\Database\Tables\UserTables::usersPref(),
                \Prosper202\Database\Tables\CoreTables::messagingEvents(),
                \Prosper202\Database\Tables\CoreTables::messagingAttributes(),
                // The inbound postback and notification log (Prosper202\InboundLog).
                \Prosper202\Database\Tables\ConversionTables::inboundLog(),
                // Payment notifications held for their currency (HeldNotifications).
                \Prosper202\Database\Tables\ConversionTables::heldPaymentNotifications(),
                \Prosper202\Database\Tables\ConversionTables::shopifyPendingRefunds(),
                \Prosper202\Database\Tables\ConversionTables::shopifyRefundTransactions(),
                // The publisher a publisher link's click is credited to
                // (Prosper202\Click\PublisherCredit).
                \Prosper202\Database\Tables\ClickTables::clicksPublisher(),
                \Prosper202\Database\Tables\ConversionTables::postbackAuth(),
                // The ad platforms conversions are sent to, and their delivery
                // log (Prosper202\Destinations).
                \Prosper202\Database\Tables\ConversionTables::destinations(),
                \Prosper202\Database\Tables\ConversionTables::destinationDeliveries(),
                // The ad platform accounts reached through their own API
                // (Prosper202\AdPlatforms\AdConnectionStore).
                \Prosper202\Database\Tables\ConversionTables::adConnections(),
                // IPQualityScore scoring (Prosper202\Fraud\IpqsScoring): each
                // account's cached address scores and how far it has walked.
                \Prosper202\Database\Tables\UserTables::ipqsScores(),
                \Prosper202\Database\Tables\UserTables::ipqsProgress(),
                // Each API key as its SHA-256 and prefix, and an AI connection's
                // key with its watcher token (Prosper202\User\ApiKeyStore); the
                // keys already there are hashed (the last argument, this step only).
                // Also each key's last use (last_used_at, last_used_api,
                // last_used_client) and a replaced key's ending (ends_at). The
                // two text columns name utf8mb4: a table made before 1.9.55
                // has the server's default charset, and a client's name is
                // any text.
                \Prosper202\Database\Tables\UserTables::apiKeys(),
                // The money-loss alerts' settings per account (no row is on;
                // a row with enabled 0 is off), and the incident each was last
                // sent for (Prosper202\Alerts).
                \Prosper202\Database\Tables\UserTables::alertSettings(),
                \Prosper202\Database\Tables\UserTables::alertState(),
                // The alerts each account was raised, shown on Home and the
                // settings card (MysqlAlertStore).
                \Prosper202\Database\Tables\UserTables::alertLog(),
                // Each change of an account's currency from now on (CurrencyChange::record()).
                \Prosper202\Database\Tables\UserTables::currencyChanges(),
                // The rates a postback's amount on a campaign paid in another
                // currency is converted with (Ledger\ExchangeRateCache). Before
                // the ledger's columns: a writer that finds those reads this.
                \Prosper202\Database\Tables\ConversionTables::exchangeRates(),
                // 202_conversion_logs gains user_conv_time, the alerts' read of
                // an account's last week of conversions, and the currency each
                // row's amount is in with what a postback stated (RowCurrency);
                // the rows already there take the currency that can be known
                // (_upgrade_ledger_currency_backfill(), run by the reconcile),
                // and consent_withheld, 1 on a row whose request withheld
                // consent (Ledger\ConsentWithheld); every row already there is 0,
                // with a key on superseded_by, which the refusal's reading asks
                // of every row an export reads.
                \Prosper202\Database\Tables\ConversionTables::conversionLogs(),
                // PurLinks: click-out ordering, deferred pixels fired, per-offer goal subjects.
                \Prosper202\Database\Tables\ClickTables::purLinkExitOrder(),
                \Prosper202\Database\Tables\ClickTables::purLinkPixelFires(),
                \Prosper202\Database\Tables\GoalTables::purLinkGoalSubjects(),
                // 202_goal_events gains consent_withheld, its request's refusal,
                // which every ledger row its outcomes write carries
                // (Ledger\ConsentWithheld); every event already there is 0.
                \Prosper202\Database\Tables\GoalTables::goalEvents(),
                // Goals shared across campaigns: 202_goals gains
                // every_campaign_since, an account goal that counts on every
                // campaign, and 202_campaign_goals payable, 0 on a row that
                // counts a goal on a campaign without paying for it. Every
                // goal and row already there is unchanged (NULL, and 1).
                \Prosper202\Database\Tables\GoalTables::goals(),
                \Prosper202\Database\Tables\GoalTables::campaignGoals(),
                // The Bot202 Facebook Pixel Assistant's lookup rows, as a fresh
                // install seeds them (DataSeeder); a paid install's are kept.
                \Prosper202\Database\Tables\MiscTables::bot202FacebookPixelContentType(),
                \Prosper202\Database\Tables\MiscTables::bot202FacebookPixelClickEvents(),
                // 202_attribution_models gains recompute_failures,
                // recompute_retry_at and recompute_error: a model whose
                // recompute fails waits its turn while the rest of the
                // attribution worker's run carries on (AttributionWorker::
                // fanOutModelRecomputes()). Every model already there is at 0.
                \Prosper202\Database\Tables\AttributionTables::attributionModels(),
                // The schedules still fetching paid 1.9.56's retired Google Ads
                // feed (Prosper202\OfflineConversion\LegacyGoogleFeedFetches).
                \Prosper202\Database\Tables\ConversionTables::legacyGoogleFeedFetches(),
                // What each landing page's last code check found
                // (Prosper202\Setup\LandingPageCheckStore).
                \Prosper202\Database\Tables\CampaignTables::landingPageChecks(),
                // Which clicks carry an ad click id, which a global postback
                // with no SubID finds its click by (Prosper202\Click\AdClickIdIndex),
                // filled for the clicks of the last 30 days
                // (_upgrade_fill_click_ad_ids()).
                \Prosper202\Database\Tables\ClickTables::clicksAdIds(),
                // The clicks a request withheld consent for
                // (Prosper202\Identity\ConsentRefusal).
                \Prosper202\Database\Tables\ClickTables::clickConsentRefusals(),
                // 202_google gains oppref, OpenAI's click id (ClickRecord), filled
                // into the lookup above with the other ids.
                \Prosper202\Database\Tables\TrackingTables::google(),
                // 202_ppc_network_variables gains copied_from_ppc_variable_id:
                // the variable a traffic source's copy took each of its own
                // from (TrafficSourceOwners::split()), which names the values
                // recorded before the copy. Null on every variable already there.
                \Prosper202\Database\Tables\TrackingTables::ppcNetworkVariables(),
                // What each ad platform billed per ad per hour, which the
                // reports read as cost where present (Prosper202\Spend).
                \Prosper202\Database\Tables\MiscTables::spendLedger(),
                // 202_ppc_networks gains ppc_network_platform: 'chatgpt_ads' on
                // the source Setup › Traffic Sources' "Add ChatGPT Ads" makes
                // (Prosper202\Setup\ChatGptAdsSource), '' on every other.
                \Prosper202\Database\Tables\CampaignTables::ppcNetworks(),
                // Each ad connection's spend sync: on or off, and its last run.
                \Prosper202\Database\Tables\MiscTables::adSpendSync(),
                // The conversions an ad platform reports per ad per day.
                \Prosper202\Database\Tables\MiscTables::adPlatformConversions(),
            ], [], [], true) && $before_ok;
            if ($step_ok) {
                _upgrade_seed_bot202_facebook_pixel_lookups();
                _upgrade_complete_landing_page_urls();
            }
            if ($step_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.80'") !== false) {
                    $prosper202_version = '1.9.80';
                } else {
                    _upgrade_note('failed to persist version 1.9.80; leaving version at 1.9.79 so the next run retries.');
                }
            } else {
                _upgrade_note('a table of the 1.9.80 step or the paid 1.9.56 baseline could not be reconciled (the list above),'
                    . ' an API key hashed, the paid PurLink clicks carried over, or the campaigns paid in another currency marked;'
                    . ' leaving version at 1.9.79 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.80') {

            // A schema change for 1.9.81 belongs in this block, reconciled
            // before the version is written. A database an earlier 1.9.81
            // build stamped takes the block again, so everything in it is safe
            // to repeat; name a data step in PrereleaseRepair::DATA_STEPS.
            //
            // The Shopify refund tables, which a database upgraded by an
            // early 1.9.80 build can lack (Prosper202\PaymentNotification\
            // Shopify\SettlementSchema), reconciled on the way up.
            // A revenue upload's undo log (undone_at, undone_rows).
            //
            // The publishers each account's links may credit, granted as
            // they could be credited before (_upgrade_publisher_grants()).
            //
            // The re-click backfill's stopped_at, when a stop began, which
            // Settings and the cron output show (Prosper202\Click\ReClickBackfill).
            //
            // The ChatGPT Ads pixel on a landing page: the page's switch, the
            // browser reference a click's page sends (Prosper202\Click\
            // OpenAiBrowserRef), and the ChatGPT Ads Pixel type at id 7.
            $pixel_type_ok = _upgrade_openai_pixel_type();
            // The Shopify webhook secret moves into the sealed integration
            // secrets store (0H6C), which this makes, and its plaintext column goes.
            $secrets_ok = _upgrade_shopify_secret_into_store();
            $grants_ok = _upgrade_publisher_grants();
            $ledger_columns = _upgrade_conversion_ledger_probe('SHOW COLUMNS FROM `202_conversion_logs`', 'Field', 'Null');
            $explicit_zero_ok = $ledger_columns !== null && (array_key_exists('explicit_zero_payout', $ledger_columns)
                || _upgrade_query("ALTER TABLE `202_conversion_logs` ADD COLUMN `explicit_zero_payout`"
                    . " tinyint(1) unsigned NOT NULL DEFAULT '0' AFTER `consent_withheld`") !== false);
            if (!$explicit_zero_ok) {
                _upgrade_note('could not add explicit zero payout provenance; the 1.9.81 upgrade will retry.');
            }
            $reversal_cap_ok = $explicit_zero_ok && (array_key_exists('reversal_cap', $ledger_columns)
                || _upgrade_query("ALTER TABLE `202_conversion_logs` ADD COLUMN `reversal_cap`"
                    . ' decimal(11,5) DEFAULT NULL AFTER `explicit_zero_payout`') !== false);
            $reversal_requested_ok = $reversal_cap_ok && (array_key_exists('reversal_requested', $ledger_columns)
                || _upgrade_query("ALTER TABLE `202_conversion_logs` ADD COLUMN `reversal_requested`"
                    . ' decimal(11,5) DEFAULT NULL AFTER `reversal_cap`') !== false);
            if (!$reversal_cap_ok || !$reversal_requested_ok) {
                _upgrade_note('could not add partial refund amount provenance; the 1.9.81 upgrade will retry.');
            }
            $ingestion_time_ok = $reversal_requested_ok
                && \Prosper202\Conversion\Ledger\IngestionTime::repair(DB::getInstance()->getConnection());
            $paid_confirmation_ok = $ingestion_time_ok && (array_key_exists('maxx_paid_confirmed', $ledger_columns)
                || _upgrade_query("ALTER TABLE `202_conversion_logs` ADD COLUMN `maxx_paid_confirmed`"
                    . " tinyint(1) unsigned NOT NULL DEFAULT '0' AFTER `ingested_at`") !== false);
            if (!$paid_confirmation_ok) {
                _upgrade_note('could not add Maxx payment confirmation state. The 1.9.81 upgrade will retry.');
            }
            $ledger_indexes = _upgrade_conversion_ledger_probe('SHOW INDEX FROM `202_conversion_logs`', 'Key_name', 'Key_name');
            $receipt_index_ok = $ledger_indexes !== null && (isset($ledger_indexes['provider_receipt'])
                || _upgrade_query('ALTER TABLE `202_conversion_logs` ADD KEY `provider_receipt` (`user_id`,`source`,`transaction_id`)') !== false);
            if (!$receipt_index_ok) {
                _upgrade_note('could not index historical provider receipts. The 1.9.81 upgrade will retry.');
            }
            $hide_login_ok = _upgrade_retire_hide_login();
            // Accounts still at postback authentication off start requiring the
            // token SWITCH_DAYS from now, announced on Home (_upgrade_schedule_postback_token()).
            $switch_ok = _upgrade_schedule_postback_token();
            // Saved postbacks, each with its own mode, and which one a request in
            // the Inbound Log named (PB8S).
            $saved_postbacks_ok = \Prosper202\Conversion\PostbackAuth\SavedPostbackSchema::repair(DB::getInstance()->getConnection());
            $moved_ok = $saved_postbacks_ok && $pixel_type_ok && $secrets_ok && $grants_ok && $explicit_zero_ok
                && $reversal_cap_ok && $reversal_requested_ok && $ingestion_time_ok && $hide_login_ok && $paid_confirmation_ok && $receipt_index_ok && $switch_ok;
            $step_ok = _upgrade_measurement_tables([
                // Which build's step last finished here (Prosper202\Database\PrereleaseRepair).
                \Prosper202\Database\Tables\CoreTables::schemaRepairs(),
                \Prosper202\Database\Tables\ConversionTables::googleAdsGeoReceipts(),
                \Prosper202\Database\Tables\ConversionTables::providerReceiptClaims(),
                \Prosper202\Database\Tables\ConversionTables::providerPaymentAliases(),
                \Prosper202\Database\Tables\ConversionTables::heldPaymentNotifications(),
                \Prosper202\Database\Tables\ConversionTables::notificationPending(),
                \Prosper202\Database\Tables\ConversionTables::notificationAckCounters(),
                \Prosper202\Database\Tables\ConversionTables::shopifyPendingRefunds(),
                \Prosper202\Database\Tables\ConversionTables::shopifyRefundTransactions(),
                \Prosper202\Database\Tables\ConversionTables::conversionUploads(),
                \Prosper202\Database\Tables\UserTables::publisherGrants(),
                // An AI connection's key gains the address it was approved at
                // (connect_install), NULL on the keys already there.
                \Prosper202\Database\Tables\UserTables::apiKeys(),
                // 202_ppc_network_variables.ppc_network_id unsigned, as wide
                // as the source id it names (_upgrade_ppc_variable_network_width()).
                \Prosper202\Database\Tables\TrackingTables::ppcNetworkVariables(),
                // A rotated LTV webhook secret signs alongside the new one
                // until it expires (previous_secret, previous_secret_expires_at).
                \Prosper202\Database\Tables\LtvTables::ltvWebhooks(),
                // Preserve the previous billing state of a scheduled cancellation.
                \Prosper202\Database\Tables\LtvTables::subscriptions(),
                // The payback model fitted from each account's customers
                // (Prosper202\Ltv\Payback\Learning\PaybackLearningStore).
                \Prosper202\Database\Tables\LtvTables::paybackLearning(),
                \Prosper202\Database\Tables\LtvTables::offerPools(),
                \Prosper202\Database\Tables\LtvTables::offerExposures(),
                \Prosper202\Database\Tables\ClickTables::reClickBackfill(),
                // The egress proxy set on Account › Settings (Prosper202\Http\EgressProxyStore).
                \Prosper202\Database\Tables\SecretTables::egressProxy(),
                // Whether a paid install hides the sign-in page's ad (Prosper202\User\SignInPageAd).
                \Prosper202\Database\Tables\SecretTables::signInPage(),
                // Slack notices waiting to be sent (Prosper202\Notifications\SlackNoticeQueue).
                \Prosper202\Database\Tables\MiscTables::slackNotices(),
                // The address lists AI assistants' operators publish, which a
                // click naming an assistant is checked against (Prosper202\Click\AssistantClaim).
                // Empty until the hourly cron job fetches them.
                \Prosper202\Database\Tables\MiscTables::assistantRanges(),
                // When each landing page last had a click, which the landing
                // page list reads (Prosper202\Click\LandingPageLastSeen).
                // Pages start with none: no old click is scanned for one.
                \Prosper202\Database\Tables\CampaignTables::landingPageLastSeen(),
                // Each landing page's split test, whose variant the page's
                // script writes into the click's C4 (Prosper202\Setup\
                // LandingPageSplitTest).
                \Prosper202\Database\Tables\CampaignTables::landingPageSplitTests(),
                // What each landing page asks and says to visitors from an AI
                // ad (Prosper202\Setup\LandingPageAiStep).
                \Prosper202\Database\Tables\CampaignTables::landingPageAiSteps(),
                \Prosper202\Database\Tables\ClickTables::clickOpenAiRefs(),
                // The request headers bot checks read (Prosper202\Click\RequestHeaderFlags).
                \Prosper202\Database\Tables\ClickTables::clickRequestFlags(),
                \Prosper202\Database\Tables\MiscTables::landingPageOpenAiPixel(),
                // The sealed integration secrets store and its record of changes (0H6C).
                \Prosper202\Database\Tables\SecretTables::integrationSecrets(),
                \Prosper202\Database\Tables\SecretTables::integrationSecretEvents(),
                // Each campaign's unit economics, which the target bids are
                // worked out from (Prosper202\Bids\CampaignEconomics).
                \Prosper202\Database\Tables\CampaignTables::campaignEconomics(),
                // Consent: the banner's settings, off for the accounts already
                // here (_upgrade_consent_banner()), and the record of each
                // visitor's choice with the wording it was made under
                // (Prosper202\Consent). usersPref() also brings the gross margin
                // Analyze › Payback saves, NULL until an account saves one.
                \Prosper202\Database\Tables\UserTables::usersPref(),
                \Prosper202\Database\Tables\ClickTables::consentRecords(),
                \Prosper202\Database\Tables\ClickTables::consentNotices(),
                // The spend guard on AI agents and its decisions (Prosper202\AgentGuard\GuardStore).
                \Prosper202\Database\Tables\MiscTables::agentGuard(),
                \Prosper202\Database\Tables\MiscTables::agentGuardLog(),
                // Review plans: saved checks of chosen reports, run on a schedule.
                \Prosper202\Database\Tables\MiscTables::reviewPlans(),
                \Prosper202\Database\Tables\MiscTables::reviewPlanChecks(),
                \Prosper202\Database\Tables\MiscTables::reviewPlanRuns(),
                // Shared benchmarks: every tool off until the account switches
                // it on (no switch row is off), and the record of what is sent.
                \Prosper202\Database\Tables\BenchmarkTables::benchmarkSettings(),
                \Prosper202\Database\Tables\BenchmarkTables::benchmarkTools(),
                \Prosper202\Database\Tables\BenchmarkTables::benchmarkSends(),
                \Prosper202\Database\Tables\BenchmarkTables::benchmarkReads(),
                \Prosper202\Database\Tables\BenchmarkTables::benchmarkSourceKinds(),
                // What each account's own history taught its fatigue report.
                \Prosper202\Database\Tables\MiscTables::fatigueLearning(),
                // Values learned from each account's own data in place of
                // expert defaults, and each change of them (Prosper202\Learning).
                \Prosper202\Database\Tables\MiscTables::learnedSettings(),
                \Prosper202\Database\Tables\MiscTables::learnedSettingHistory(),
                // 1.9.80's shared goals (every_campaign_since, payable), which the
                // 1.9.80 step also makes: here for a database an early 1.9.80 build stamped.
                \Prosper202\Database\Tables\GoalTables::goals(),
                \Prosper202\Database\Tables\GoalTables::campaignGoals(),
            ]) && $moved_ok;
            if ($step_ok) {
                // Redirector criterion values the API stored untrimmed before
                // 1.9.79, stored as the writers store them now.
                _upgrade_trim_rotator_criteria();
            }
            if ($step_ok) {
                // Taken again on a database stored at a later version, it leaves that one.
                if (_upgrade_query("UPDATE 202_version SET version='1.9.81' WHERE version='1.9.80'") !== false) {
                    $prosper202_version = '1.9.81';
                } else {
                    _upgrade_note('failed to persist version 1.9.81; leaving version at 1.9.80 so the next run retries.');
                }
            } else {
                _upgrade_note('a table of the 1.9.81 step could not be reconciled (the list above), the ChatGPT Ads'
                    . ' Pixel type seeded, the Shopify webhook secret moved into the secrets store, the publishers'
                    . ' each account could credit not granted, the saved postbacks made, or the postback token switch not dated;'
                    . ' leaving version at 1.9.80 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.81') {
            $dropped_ok = _upgrade_drop_revcontent_credentials();
            $partitions_ok = _upgrade_edge_partitions();
            // Before the tables below, which would number it from 1.
            $outbox_ok = \Prosper202\Delivery\OutboxSchema::repair(DB::getInstance()->getConnection());
            // Reconcile all 1.9.82 tables before advancing the stored version.
            // Everything here is safe to repeat, as in the 1.9.81 step.
            $step_ok = _upgrade_measurement_tables([
                // The database backups: their settings and their record.
                \Prosper202\Database\Tables\SecretTables::backupSettings(),
                \Prosper202\Database\Tables\SecretTables::backupRuns(),
                // The company-linking probe's index (user_company_string), so an
                // account with nothing to link does not read every customer.
                \Prosper202\Database\Tables\LtvTables::customers(),
                // Ledger lookup and reconciliation receipts.
                \Prosper202\Database\Tables\LtvTables::revenueEvents(),
                \Prosper202\Database\Tables\LtvTables::revenueReceipts(),
                // Notices of changes waiting for approval.
                \Prosper202\Database\Tables\UserTables::proposalNotices(),
                // References filled on events recorded without them (RevenueReferenceRepair).
                \Prosper202\Database\Tables\LtvTables::revenueReferenceRepairs(),
                \Prosper202\Database\Tables\LtvTables::offerTests(),
                // The AI agent a click came from (Prosper202\Click\ClickAgent).
                // Starts empty: no old click names one.
                \Prosper202\Database\Tables\ClickTables::clickAgents(),
                \Prosper202\Database\Tables\LtvTables::offerDecisions(),
                // The hosting survey's answer, not answered on an upgraded install (Prosper202\HostSurvey).
                \Prosper202\Database\Tables\SecretTables::hostSurvey(),
                \Prosper202\Database\Tables\LtvTables::offerExposures(),
                // Where the outcomes of a repeat visit count in the real-only
                // reports, and the cron job's walk over the ones already there.
                \Prosper202\Database\Tables\ClickTables::repeatVisitOutcomes(),
                \Prosper202\Database\Tables\ClickTables::repeatVisitSuperseded(),
                \Prosper202\Database\Tables\ClickTables::repeatVisitBackfill(),
                // What each account's tracking checks found.
                \Prosper202\Database\Tables\MiscTables::setupChecks(),
                // What each API key read, wrote and proposed, by area.
                \Prosper202\Database\Tables\UserTables::apiKeyActivity(),
                // What is kept of a revoked key for 30 days.
                \Prosper202\Database\Tables\UserTables::apiKeyRevocations(),
                // What proved each conversion's report (confirmed_by,
                // Ledger\ConfirmedBy); every row already there is '', not recorded.
                \Prosper202\Database\Tables\ConversionTables::conversionLogs(),
                // When a rule's split was last set, and an account's rules, their criteria and destinations by index.
                \Prosper202\Database\Tables\RotatorTables::rotators(),
                \Prosper202\Database\Tables\RotatorTables::rotatorRules(),
                \Prosper202\Database\Tables\RotatorTables::rotatorRulesCriteria(),
                \Prosper202\Database\Tables\RotatorTables::rotatorRulesRedirects(),
                \Prosper202\Database\Tables\GoalTables::goalEvents(),
                \Prosper202\Database\Tables\EdgeTables::edgeKeys(),
                \Prosper202\Database\Tables\EdgeTables::edgeClicks(),
                \Prosper202\Database\Tables\EdgeTables::edgeState(),
                \Prosper202\Database\Tables\EdgeTables::edgeRefusals(),
                \Prosper202\Database\Tables\EdgeTables::edgeDeliveries(),
                \Prosper202\Database\Tables\EdgeTables::edgeConfig(),
                \Prosper202\Database\Tables\EdgeTables::edgeConfigChanges(),
                // late_from: the clicks an edge sent late, for fraud scoring.
                \Prosper202\Database\Tables\UserTables::ipqsProgress(),
                // The report rollup's sum for each currency; its place in the
                // key is RollupCurrencySchema::repair()'s, after the ladder.
                \Prosper202\Database\Tables\AttributionTables::attributionRollup(),
                \Prosper202\Database\Tables\AttributionTables::attributionRollupState(),
                // Its user_currency key, with 202_revenue_events' above, tells an
                // account with one currency from one with more (LtvCurrencies).
                \Prosper202\Database\Tables\LtvTables::subscriptions(),
                // Added to the 1.9.81 step after some installs had passed it.
                \Prosper202\Database\Tables\ConversionTables::googleAdsGeoReceipts(),
                // device_name, on the keys apps sign in for (AppSignIn).
                \Prosper202\Database\Tables\UserTables::apiKeys(),
                // The delivery queue, how its receivers answer, and the indexes the older queues are read by.
                \Prosper202\Database\Tables\MiscTables::outbox(),
                \Prosper202\Database\Tables\MiscTables::deliveryReceivers(),
                \Prosper202\Database\Tables\ConversionTables::destinationDeliveries(),
                \Prosper202\Database\Tables\ConversionTables::notificationPending(),
            ]) && $dropped_ok && $partitions_ok && $outbox_ok;
            if ($step_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.82' WHERE version='1.9.81'") !== false) {
                    $prosper202_version = '1.9.82';
                } else {
                    _upgrade_note('failed to persist version 1.9.82; leaving version at 1.9.81 so the next run retries.');
                }
            } else {
                _upgrade_note('a table of the 1.9.82 step could not be reconciled or split for edge clicks, or a dropped column is still there'
                    . ' (the list above); leaving version at 1.9.81 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.82') {
            // Reconcile all 1.9.83 tables before advancing the stored version.
            // Everything here is safe to repeat, as in the 1.9.81 step.
            $switches_ok = _upgrade_privacy_switches();
            $step_ok = _upgrade_measurement_tables([
                // The signed licence this install holds, and the withdrawn
                // ones (Prosper202\License\Entitlement). Empty until a licence
                // is taken: the licence answers above go on deciding.
                \Prosper202\Database\Tables\SecretTables::licenceEntitlement(),
                \Prosper202\Database\Tables\SecretTables::licenceRevocations(),
                // Extensions, and the keys and webhooks that belong to one.
                ...\Prosper202\Database\Tables\ExtensionTables::getDefinitions(),
                \Prosper202\Database\Tables\UserTables::apiKeys(),
                \Prosper202\Database\Tables\LtvTables::ltvWebhooks(),
                // The append-only audit log (Prosper202\Audit).
                ...array_values(\Prosper202\Database\Tables\AuditLogTables::getDefinitions()),
                // Postbacks answered before they are recorded.
                \Prosper202\Database\Tables\ConversionTables::postbackQueue(),
                // Sales of visitors who refused, counted without them (Conversion\RefusedSales).
                \Prosper202\Database\Tables\ConversionTables::refusedSales(),
                // The privacy setting split by purpose, the consent cookies' reading (NULL, so it
                // follows the consent tools switch) and the visitor cookie's lifetime (PrivacyRules). Also the
                // switch for postbacks answered at once.
                \Prosper202\Database\Tables\UserTables::usersPref(),
                // The hashing key's rotation (IdentityKeys::rotateDue()).
                \Prosper202\Database\Tables\IdentityTables::identityKeys(),
                // A withdrawn visitor's signals are marked, and recent refusals found by time (VisitorWithdrawal).
                \Prosper202\Database\Tables\IdentityTables::identitySignals(),
                \Prosper202\Database\Tables\ClickTables::clickConsentRefusals(),
                // The consent captured at the click, and as its conversions carry it (ConsentState).
                \Prosper202\Database\Tables\ClickTables::clickConsentStates(),
                // Each account's retention windows (their columns are in usersPref()): AccountRetention.
                \Prosper202\Database\Tables\ClickTables::ipRetention(),
                \Prosper202\Database\Tables\IdentityTables::clicksVisitor(),
                \Prosper202\Database\Tables\ConversionTables::conversionLogs(),
                // Requests to export or delete one person's data (PrivacyRequests).
                \Prosper202\Database\Tables\IdentityTables::privacyRequests(),
                // Referral signing keys and the signed event ledger (Prosper202\Referral).
                ...\Prosper202\Database\Tables\ReferralTables::getDefinitions(),
                \Prosper202\Database\Tables\MiscTables::agentJournal(),
                // What the agent limits' kill switch pauses (AgentGuard\TouchedStore), and that it has some to list.
                \Prosper202\Database\Tables\MiscTables::agentGuard(),
                \Prosper202\Database\Tables\MiscTables::agentGuardPauses(),
                // What the Facebook Pixel Assistant's outbound clicks are worth (Click\FacebookPixelValues).
                \Prosper202\Database\Tables\MiscTables::bot202FacebookPixelValues(),
            ]) && $switches_ok;
            if ($step_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.83' WHERE version='1.9.82'") !== false) {
                    $prosper202_version = '1.9.83';
                } else {
                    _upgrade_note('failed to persist version 1.9.83; leaving version at 1.9.82 so the next run retries.');
                }
            } else {
                _upgrade_note('a change of the 1.9.83 step could not be made (the list above);'
                    . ' leaving version at 1.9.82 so the next run retries.');
            }
        }

        if ($prosper202_version == '1.9.83') {
            // Reconcile all 1.9.84 tables before advancing the stored version.
            // Everything here is safe to repeat, as in the 1.9.81 step.
            $readable_ok = _upgrade_end_readable_sign_in_keys();
            $step_ok = _upgrade_measurement_tables([
                // Two-factor sign-in (Prosper202\User\TwoFactor): off for every user until they set it up.
                ...\Prosper202\Database\Tables\TwoFactorTables::getDefinitions(),
            ]) && $readable_ok;
            if ($step_ok) {
                if (_upgrade_query("UPDATE 202_version SET version='1.9.84'") !== false) {
                    $prosper202_version = '1.9.84';
                } else {
                    _upgrade_note('failed to persist version 1.9.84; leaving version at 1.9.83 so the next run retries.');
                }
            } else {
                _upgrade_note('a change of the 1.9.84 step could not be made (the list above);'
                    . ' leaving version at 1.9.83 so the next run retries.');
            }
        }

        //This will enable p202 to downgrade to this version if installed over a newer version
        if (version_compare((string) $prosper202_version, '1.9.84', '>')) {

            $prosper202_version = '1.9.84';
            $sql = "UPDATE 202_version SET version='" . $prosper202_version . "'";
            $result = _upgrade_query($sql);
        }
        self::$climbedTo = (string) $prosper202_version;

        return true;
    }
}
