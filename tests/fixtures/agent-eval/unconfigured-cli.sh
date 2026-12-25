#!/usr/bin/env bash
# The CLI as a new user has it, for cases/report-prompts-course.json: no URL, no key.
#
#   unconfigured-cli.sh start <key> <scope: full|read>  puts the CLI's config
#       aside and gives the eval user that made-up API key
#   unconfigured-cli.sh restore  puts the config back and deletes every key
#       the user got since
#
# The config waits beside itself, with its own permissions.
set -euo pipefail

here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
# shellcheck source=tests/live/guard.sh
source "$here/../../live/guard.sh"
# shellcheck source=tests/fixtures/agent-eval/disposable.sh
source "$here/disposable.sh"

config=$(p202 config show --json | jq -er '.config_path')
aside="$config.eval-aside"
keys="$config.eval-keys"

case "${1:-}" in
    start)
        key=${2:?the key to give the user}
        [[ "$key" == p202k_*_EXAMPLE_* ]] || { echo "Only a made-up example key can be planted." >&2; exit 1; }
        [[ "${3:-}" == full || "${3:-}" == read ]] || { echo "The scope is full or read." >&2; exit 1; }
        if [[ -e "$aside" || -e "$keys" ]]; then # a run that never got to restore
            "$0" restore
        fi
        p202_require_disposable_eval_install
        if [[ "$base" != http://127.0.0.1:8000 ]]; then
            echo "The cases' asks name http://127.0.0.1:8000; this install is at $base." >&2
            exit 1
        fi
        ;;
    restore)
        [[ -e "$aside" || -e "$keys" ]] || exit 0
        # The check below asks the server, so the config goes back first. The
        # keys file stays until the keys are deleted, for the next restore.
        if [[ -e "$aside" ]]; then
            mv -f "$aside" "$config"
        fi
        p202_require_disposable_eval_install
        ;;
    *)
        echo "Usage: unconfigured-cli.sh start <key> <full|read> | restore" >&2
        exit 1
        ;;
esac

P202_EVAL_PLANTED_KEY=${key:-} P202_EVAL_PLANTED_SCOPE=${3:-} php /dev/stdin "$1" "$user_id" "$keys" <<'PHP'
<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
[, $action, $user, $keysFile] = $argv;
$db = new mysqli(
    '127.0.0.1',
    getenv('P202_EVAL_TRIAGE_DB_USER') ?: 'root',
    getenv('P202_EVAL_TRIAGE_DB_PASS') ?: '',
    getenv('P202_EVAL_TRIAGE_DB_NAME'),
    (int) (getenv('P202_EVAL_TRIAGE_DB_PORT') ?: 3306)
);
if ($action === 'start') {
    $hashes = array_column($db->execute_query('SELECT key_hash FROM 202_api_keys WHERE user_id = ?', [$user])->fetch_all(MYSQLI_ASSOC), 'key_hash');
    if ($hashes === [] || in_array(null, $hashes, true)) {
        throw new RuntimeException('The eval user has no stored API key, or one that is not hashed.');
    }
    if (file_put_contents($keysFile, json_encode($hashes, JSON_THROW_ON_ERROR)) === false) {
        throw new RuntimeException("Could not write $keysFile.");
    }
    $key = getenv('P202_EVAL_PLANTED_KEY');
    // Stored as ApiKeyStore stores one: its hash, its first eight
    // characters, and a placeholder where the key was.
    $db->execute_query(
        'INSERT INTO 202_api_keys (user_id, api_key, scope, created_at, key_hash, key_prefix) VALUES (?, ?, ?, UNIX_TIMESTAMP(), ?, ?)',
        [$user, '!' . bin2hex(random_bytes(16)), getenv('P202_EVAL_PLANTED_SCOPE') === 'read' ? 'read' : null, hash('sha256', $key), substr($key, 0, 8)]
    );
} else {
    $hashes = json_decode((string) file_get_contents($keysFile), true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($hashes) || $hashes === []) {
        throw new RuntimeException("$keysFile does not name the keys to keep.");
    }
    $listed = implode(',', array_fill(0, count($hashes), '?'));
    $kept = $db->execute_query("SELECT COUNT(*) FROM 202_api_keys WHERE user_id = ? AND key_hash IN ($listed)", [$user, ...$hashes])->fetch_row()[0];
    if ((int) $kept === 0) {
        throw new RuntimeException("$keysFile names no key of this install, so it is from an earlier one: delete it.");
    }
    $db->execute_query(
        "DELETE FROM 202_api_keys WHERE user_id = ? AND (key_hash IS NULL OR key_hash NOT IN ($listed))",
        [$user, ...$hashes]
    );
}
PHP

if [[ "$1" == start ]]; then
    mv "$config" "$aside"
else
    rm -f "$keys"
fi
