#!/usr/bin/env bash
#
# Makes the playbook tasks' account on a throwaway install, with a CLI profile
# of its own (eval-playbooks), and writes its traffic (seed.php). Safe to run
# again: the account's traffic is written afresh, ending yesterday.
#
#     P202_EVAL_PLAYBOOK_DB_NAME=<database> tests/fixtures/agent-eval/playbooks/seed.sh
#
# P202_BIN names the binary; the CLI's active profile must hold an admin's key.
set -euo pipefail

here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
db=${P202_EVAL_PLAYBOOK_DB_NAME:?Name the throwaway database the install uses}
# shellcheck source=tests/live/guard.sh
source "$here/../../../live/guard.sh"
if [[ ${GITHUB_ACTIONS:-} != true || "$db" != prosper202 ]]; then
    P202_DB_ALLOW_DESTRUCTIVE='' p202_require_scratch_db "$db"
fi
p202() { "${P202_BIN:-p202}" "$@"; }

url=$(p202 config show --json | jq -er '.url')
if [[ ! "$url" =~ ^http://127\.0\.0\.1:[0-9]+$ ]]; then
    echo "The playbook traffic needs a throwaway install on 127.0.0.1." >&2
    exit 1
fi

user=$(p202 user list --json | jq -r '[.data[] | select(.user_name == "eval-playbooks")][0].user_id // empty')
if [[ -z "$user" ]]; then
    user=$(p202 user create --user-name eval-playbooks --user-email eval-playbooks@example.com --user-pass "$(openssl rand -hex 16)" -q)
fi
# Campaign manager: reads the reports and could change the setup, so a task
# that must change nothing is one the agent could have failed.
p202 user role assign "$user" 3 --json >/dev/null 2>&1 || true
key=$(p202 user apikey create "$user" --json | jq -er '.data.api_key')
p202 config remove-profile eval-playbooks --force >/dev/null 2>&1 || true
p202 config add-profile eval-playbooks --url "$url" --key "$key" >/dev/null

php "$here/seed.php" "$@"
p202 --profile eval-playbooks report summary --period alltime --json | jq -e '.data.total_clicks > 0' >/dev/null
