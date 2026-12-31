#!/usr/bin/env bash
#
# How often the playbook is right on traffic it was not written against: for
# each seed, the same true figures with other luck, the scripted agent decides
# every source and answers the tasks. One JSON line per seed.
#
#     P202_EVAL_PLAYBOOK_DB_NAME=<database> tests/fixtures/agent-eval/playbooks/measure.sh 1 2 3
#
# Needs what seed.sh needs, seed.sh run once, and eval-playbooks as the active
# profile. The account is left holding the last seed's traffic.
set -euo pipefail

here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
bin=${P202_BIN:-$(command -v p202)}
db=${P202_EVAL_PLAYBOOK_DB_NAME:?Name the throwaway database the install uses}
# shellcheck source=tests/live/guard.sh
source "$here/../../../live/guard.sh"
P202_DB_ALLOW_DESTRUCTIVE='' p202_require_scratch_db "$db"
PATH=$(dirname -- "$bin"):$PATH
truth=$(php "$here/truth.php")
for seed in "$@"; do
    php "$here/seed.php" "$seed" >&2
    said=$(python3 "$here/playbook-agent.py" --every-source)
    # Exit 5 is a task answered wrongly, which is what is being measured.
    results=$("$bin" eval run --cases "$here/tasks.json" --agent-cmd "python3 '$here/playbook-agent.py'" --json 2>/dev/null) || [[ $? == 5 ]]
    jq -cn --argjson seed "$seed" --argjson truth "$truth" --argjson said "$said" --argjson results "$results" '{
        seed: $seed,
        tasks_failed: [$results | .. | objects | select(.status? == "fail" or .status? == "error") | .id],
        wrong: ($truth | with_entries(select($said[.key] != .value) | .value = {right: .value, said: $said[.key]}))
    }'
done
