#!/usr/bin/env bash
# Sourced by the fixtures that write to the database: refuses any install but
# the disposable eval one on loopback, and sets base and user_id.

p202_require_disposable_eval_install() {
    local db=${P202_EVAL_TRIAGE_DB_NAME:?Name the throwaway database the fixture writes to}
    # shellcheck source=tests/live/guard.sh
    source "$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)/../../live/guard.sh"
    if [[ ${GITHUB_ACTIONS:-} != true || "$db" != prosper202 ]]; then
        P202_DB_ALLOW_DESTRUCTIVE='' p202_require_scratch_db "$db"
    fi
    base=$(p202 config show --json | jq -er '.url')
    if [[ ! "$base" =~ ^http://127\.0\.0\.1:[0-9]+$ || "$base" != "${P202_EVAL_TRIAGE_BASE_URL:-}" ]]; then
        echo "This fixture requires a disposable eval install on loopback." >&2
        exit 1
    fi
    # shellcheck disable=SC2034 # read by the script that sources this
    if ! user_id=$(p202 whoami --json | jq -er '.data | select(.user_name == "evalci" and .user_email == "eval-ci@example.com").user_id'); then
        echo "Use the default eval installer account (evalci) for this fixture." >&2
        exit 1
    fi
}
