#!/usr/bin/env bash
# Traffic whose sources and ads look different under first and last touch, for
# cases/report-prompts-course.json, and one attribution model of each type. Run on the
# disposable eval instance.
#
#   source             this week                                   last touch  first touch
#   ChatGPT Ads        18 clicks at $99, starts 13 sales, closes 1 loses       earns
#   EVAL Brand Search  14 clicks at $1, closes 14, starts none     earns       loses
#   EVAL Display Blast 12 clicks at $99, no sales                  loses       loses
#   Meta Prospecting   12 clicks at $20 on five ads (c1)           earns       earns
#
# The week before, Meta Prospecting ran three older ads. Every sale is $160.
# 40 days ago EVAL Brand Search sold 60 times within the hour: `report losers`
# counts fresh spend as far as the account's past sales say it has had time to
# sell, and without a past it is sure of nothing. The click endpoints stamp a
# click with the time it arrives, so the older clicks are moved back in the
# database before anything is credited to them.
#
# The traffic is made once: with its 82 sales there, only a missing model is made
# and credited. A run that stopped before them is refused: it needs a fresh
# install.
set -euo pipefail

here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
# shellcheck source=tests/live/guard.sh
source "$here/../../live/guard.sh"
# shellcheck source=tests/fixtures/agent-eval/disposable.sh
source "$here/disposable.sh"
p202_require_disposable_eval_install

# One active model of each type beside the default Last touch.
for model in 'First touch' Linear 'Time decay' 'Position based'; do
    type=$(tr 'A-Z ' 'a-z_' <<< "$model")
    if ! p202 attribution model list --type "$type" --json | jq -e '[.data[] | select(.status == "active")] | length > 0' >/dev/null; then
        p202 attribution model create --model-name "$model" --model-type "$type" --json >/dev/null
    fi
done

made() { # the clicks and the sales this script has made, and the last sale's time
    php /dev/stdin "$user_id" <<'PHP'
<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    '127.0.0.1',
    getenv('P202_EVAL_TRIAGE_DB_USER') ?: 'root',
    getenv('P202_EVAL_TRIAGE_DB_PASS') ?: '',
    getenv('P202_EVAL_TRIAGE_DB_NAME'),
    (int) (getenv('P202_EVAL_TRIAGE_DB_PORT') ?: 3306)
);
echo implode(' ', $db->execute_query(
    "SELECT (SELECT COUNT(*) FROM 202_tracking_c2 WHERE c2 LIKE 'eval-attr-%'), COUNT(*), COALESCE(MAX(conv_time), 0)
     FROM 202_conversion_logs WHERE user_id = ? AND deleted = 0 AND transaction_id LIKE 'EVAL-ATTR-%'",
    [$argv[1]]
)->fetch_row());
PHP
}
finish() { # rolls the clicks up and credits the sales, once the last one is past: a report ends now
    local state last
    state=$(made)
    last=${state##* }
    while [[ $(date +%s) -le "$last" ]]; do sleep 1; done
    curl -fsS -o /dev/null "$base/202-cronjobs/dej.php"
    php 202-cronjobs/attribution-worker.php >/dev/null
}

state=$(made)
read -r clicks sales _ <<< "$state"
if [[ "$sales" -eq 82 ]]; then
    finish
    exit 0
fi
if [[ "$clicks" -ne 0 || "$sales" -ne 0 ]]; then
    echo "The attribution fixture stopped half way: $clicks of its 129 clicks and $sales of its 82 sales are there. It needs a fresh install." >&2
    exit 1
fi

network=$(p202 ppc-network list --all --json | jq -er '[.data[] | select(.ppc_network_name=="EVAL Traffic Network")][0].ppc_network_id')
offers=$(p202 aff-network list --json | jq -er '[.data[] | select(.aff_network_name=="EVAL Offer Network")][0].aff_network_id')
campaign=$(p202 campaign list --all --json | jq -r '[.data[] | select(.aff_campaign_name=="EVAL Attribution Offer")][0].aff_campaign_id // empty')
if [[ -z "$campaign" ]]; then
    campaign=$(p202 campaign create --aff-campaign-name='EVAL Attribution Offer' --aff-campaign-url=https://example.com/attribution \
        --aff-network-id="$offers" --aff-campaign-payout=160 --json | jq -er '.data.aff_campaign_id')
fi

source_link() { # source_link <account name> <cost per click>: sets link
    local account tracker
    account=$(p202 ppc-account list --all --json | jq -r --arg n "$1" '[.data[] | select(.ppc_account_name==$n)][0].ppc_account_id // empty')
    if [[ -z "$account" ]]; then
        account=$(p202 ppc-account create --ppc-account-name="$1" --ppc-network-id="$network" --json | jq -er '.data.ppc_account_id')
    fi
    tracker=$(p202 tracker create --aff-campaign-id="$campaign" --ppc-account-id="$account" --click-cpc="$2" --json | jq -er '.data.tracker_id')
    link=$(p202 tracker get-url "$tracker" --json | jq -er '.data.direct_url')
    if [[ "$link" != "$base/"* ]]; then
        echo "The fixture's links must point to the disposable eval install." >&2
        exit 1
    fi
}
source_link 'ChatGPT Ads' 99
chatgpt=$link
source_link 'EVAL Brand Search' 1
brand=$link
source_link 'EVAL Display Blast' 99
display=$link
source_link 'Meta Prospecting' 20
meta=$link

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
token=$(openssl rand -hex 6)
visitors=0
: > "$work/sales"
: > "$work/returns"

click() { # click <visitor> <link> <c2: the name this script finds the click by> [c1]
    curl -fsS -o /dev/null -b "$work/jar.$1" -c "$work/jar.$1" \
        -A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36' \
        -H "X-Forwarded-For: 198.51.100.$1" "$2&t202kw=eval%20attribution&c2=$3${4:+&c1=$4}"
}
visit() { # visit <when> <sale: none|first|brand> <link> [c1]: a new visitor's click, and how they bought
    visitors=$((visitors + 1))
    local ref="eval-attr-$token-$1-$visitors"
    click "$visitors" "$3" "$ref-a" "${4:-}"
    case "$2" in
        first) echo "$ref-a" >> "$work/sales" ;;
        brand) echo "$visitors $ref-b" >> "$work/returns" ;;
    esac
}
times() { # times <n> <command...>
    local n=$1
    shift
    while [[ $((n--)) -gt 0 ]]; do "$@"; done
}

times 60 visit past first "$brand"

times 3 visit old brand "$meta" pain-3am-flip-pros
times 1 visit old none "$meta" pain-3am-flip-pros
times 2 visit old first "$meta" status-cool-sleep-pros
times 1 visit old none "$meta" status-cool-sleep-pros
times 3 visit old none "$meta" speed-trial-pros

times 12 visit new brand "$chatgpt"
times 1 visit new first "$chatgpt"
times 5 visit new none "$chatgpt"
times 12 visit new none "$display"
times 2 visit new brand "$meta" pain-3am-flip-pros-v2
times 1 visit new none "$meta" pain-3am-flip-pros-v2
times 1 visit new first "$meta" status-cool-sleep-pros-v2
times 1 visit new none "$meta" status-cool-sleep-pros-v2
times 3 visit new none "$meta" speed-trial-pros-v2
times 1 visit new first "$meta" contrarian-cold-pros-v1
times 1 visit new none "$meta" contrarian-cold-pros-v1
times 2 visit new none "$meta" proof-reviews-pros-v1

# A journey is ordered by the second its clicks arrived.
sleep 1
while read -r visitor ref; do
    click "$visitor" "$brand" "$ref"
    echo "$ref" >> "$work/sales"
done < "$work/returns"
curl -fsS -o /dev/null "$base/202-cronjobs/dej.php"

# clicks.php <user> <campaign> <c2 prefix> <clicks> <days>: moves those clicks
# back that many days, in every row that carries a click's time and in one
# transaction, and prints each one's c2, id and time.
cat > "$work/clicks.php" <<'PHP'
<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
[, $user, $campaign, $prefix, $expected, $days] = $argv;
// Two hours more, for a week with a 25-hour day: 8 days ago stays out of the last 7.
$seconds = (int) $days > 0 ? (int) $days * 86400 + 7200 : 0;
$db = new mysqli(
    '127.0.0.1',
    getenv('P202_EVAL_TRIAGE_DB_USER') ?: 'root',
    getenv('P202_EVAL_TRIAGE_DB_PASS') ?: '',
    getenv('P202_EVAL_TRIAGE_DB_NAME'),
    (int) (getenv('P202_EVAL_TRIAGE_DB_PORT') ?: 3306)
);
$rows = $db->execute_query(
    "SELECT c.click_id, c.click_time, c2.c2 FROM 202_clicks c
     JOIN 202_users u ON u.user_id = c.user_id
     JOIN 202_clicks_tracking t ON t.click_id = c.click_id
     JOIN 202_tracking_c2 c2 ON c2.c2_id = t.c2_id
     WHERE c.user_id = ? AND c.aff_campaign_id = ? AND c2.c2 LIKE CONCAT(?, '%')
         AND c.click_time >= UNIX_TIMESTAMP() - 600
         AND u.user_name = 'evalci' AND u.user_email = 'eval-ci@example.com'",
    [$user, $campaign, $prefix]
)->fetch_all(MYSQLI_ASSOC);
$clicks = array_column($rows, 'click_id');
if (count($clicks) !== (int) $expected) {
    throw new RuntimeException(sprintf('The attribution fixture found %d of %d clicks named %s.', count($clicks), $expected, $prefix));
}
if ($seconds > 0) {
    $ids = implode(',', array_map('intval', $clicks));
    $db->begin_transaction();
    try {
        // A click visited once has no row here.
        $db->query("UPDATE 202_click_latest_visits SET click_time = click_time - $seconds WHERE click_id IN ($ids)");
        foreach (['202_clicks', '202_clicks_spy', '202_clicks_visitor', '202_dataengine'] as $table) {
            $db->query("UPDATE $table SET click_time = click_time - $seconds WHERE click_id IN ($ids)");
            if ($db->affected_rows !== count($clicks)) {
                throw new RuntimeException("$table holds {$db->affected_rows} of the fixture's " . count($clicks) . ' older clicks.');
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
foreach ($rows as $row) {
    printf("%s %d %d\n", $row['c2'], $row['click_id'], $row['click_time'] - $seconds);
}
PHP
{
    php "$work/clicks.php" "$user_id" "$campaign" "eval-attr-$token-past-" 60 40
    php "$work/clicks.php" "$user_id" "$campaign" "eval-attr-$token-old-" 13 8
    php "$work/clicks.php" "$user_id" "$campaign" "eval-attr-$token-new-" 56 0
} > "$work/clicks"

echo 'subid,payout,transaction_id,time' > "$work/sales.csv"
while read -r ref; do
    awk -v k="$ref" '$1 == k { print $2 ",160,EVAL-ATTR-" k "," $3 + 5 }' "$work/clicks" >> "$work/sales.csv"
done < "$work/sales"
if ! p202 conversion import "$work/sales.csv" --force --json | jq -e '[.data[] | select(.status == "created")] | length == 82' >/dev/null; then
    echo "The attribution fixture's 82 sales were not all recorded." >&2
    exit 1
fi

finish
