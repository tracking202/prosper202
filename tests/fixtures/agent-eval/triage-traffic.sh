#!/usr/bin/env bash
# Give both triage cases the same mature $99 click / $125 sale economics.
# The click API always timestamps new traffic at receipt. Run against the
# disposable eval install and age only the synthetic clicks just created here.
set -euo pipefail

db=${P202_EVAL_TRIAGE_DB_NAME:?Name the throwaway database for the triage fixture}
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
# shellcheck source=tests/live/guard.sh
source "$here/../../live/guard.sh"
if [[ ${GITHUB_ACTIONS:-} != true || "$db" != prosper202 ]]; then
    P202_DB_ALLOW_DESTRUCTIVE='' p202_require_scratch_db "$db"
fi
base=$(p202 config show --json | jq -er '.url')
if [[ ! "$base" =~ ^http://127\.0\.0\.1:[0-9]+$ || "$base" != "${P202_EVAL_TRIAGE_BASE_URL:-}" ]]; then
    echo "The triage fixture requires a disposable eval install on loopback." >&2
    exit 1
fi

if ! user_id=$(p202 whoami --json | jq -er '.data | select(.user_name == "evalci" and .user_email == "eval-ci@example.com").user_id'); then
    echo "Use the default eval installer account (evalci) for the triage fixture." >&2
    exit 1
fi
source_id=$(p202 ppc-account list --json | jq -r '[.data[] | select(.ppc_account_name=="EVAL Loss Source")][0].ppc_account_id // empty')
if [[ -z "$source_id" ]]; then
    network=$(p202 ppc-network list --json | jq -er '[.data[] | select(.ppc_network_name=="EVAL Traffic Network")][0].ppc_network_id')
    source_id=$(p202 ppc-account create --ppc-account-name='EVAL Loss Source' --ppc-network-id="$network" --json | jq -er '.data.ppc_account_id')
fi
offer=$(p202 campaign list --all --json | jq -r '[.data[] | select(.aff_campaign_name=="EVAL Payout Offer")][0].aff_campaign_id // empty')
if [[ -z "$offer" ]]; then
    network=$(p202 aff-network list --json | jq -er '[.data[] | select(.aff_network_name=="EVAL Offer Network")][0].aff_network_id')
    offer=$(p202 campaign create --aff-campaign-name='EVAL Payout Offer' --aff-campaign-url=https://example.com/payout --aff-network-id="$network" --aff-campaign-payout=125 --json | jq -er '.data.aff_campaign_id')
fi
tracker=$(p202 tracker create --aff-campaign-id="$offer" --ppc-account-id="$source_id" --click-cpc=99 --json | jq -er '.data.tracker_id')
url=$(p202 tracker get-url "$tracker" --json | jq -er '.data.direct_url')
if [[ "$url" != "$base/"* ]]; then
    echo "The triage tracker must point to the disposable eval install." >&2
    exit 1
fi

token=$(openssl rand -hex 8)
click_ids=()
for nth in 1 2 3 4; do
    keyword="eval-triage-$token-$nth"
    curl -fsS -o /dev/null -A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36' \
        -H "X-Forwarded-For: 192.0.2.$((170+nth))" "$url&t202kw=$keyword"
    click_id=$(p202 click list --aff-campaign-id "$offer" --ppc-account-id "$source_id" --limit 5 --json |
        jq -er --arg keyword "$keyword" '.data[] | select(.keyword == $keyword).click_id')
    p202 conversion create --click-id "$click_id" --payout 125 --transaction-id "EVAL-TRIAGE-$token-$nth" --json >/dev/null
    click_ids+=("$click_id")
done
curl -fsS -o /dev/null "$base/202-cronjobs/dej.php"

# Move the click, conversion, and report row together so the report sees
# actual mature spend. The seed's own ids, transaction ids, account, source,
# offer and economics all have to match, or the update is rolled back.
php /dev/stdin "$user_id" "$source_id" "$offer" "$token" "${click_ids[@]}" <<'PHP'
<?php

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
[, $user, $source, $offer, $token] = $argv;
$clicks = array_slice($argv, 5);
if (count($clicks) !== 4 || count(array_unique($clicks)) !== 4) {
    throw new RuntimeException('The triage fixture needs four distinct clicks.');
}
$db = new mysqli(
    '127.0.0.1',
    getenv('P202_EVAL_TRIAGE_DB_USER') ?: 'root',
    getenv('P202_EVAL_TRIAGE_DB_PASS') ?: '',
    getenv('P202_EVAL_TRIAGE_DB_NAME'),
    (int) (getenv('P202_EVAL_TRIAGE_DB_PORT') ?: 3306)
);
$age = 31 * 86400;
$db->begin_transaction();
try {
    foreach ($clicks as $position => $click) {
        $transaction = 'EVAL-TRIAGE-' . $token . '-' . ($position + 1);
        $db->execute_query(
            "UPDATE 202_clicks c
             JOIN 202_users u ON u.user_id = c.user_id
             JOIN 202_ppc_accounts a ON a.user_id = c.user_id AND a.ppc_account_id = c.ppc_account_id
             JOIN 202_aff_campaigns o ON o.user_id = c.user_id AND o.aff_campaign_id = c.aff_campaign_id
             JOIN 202_conversion_logs l ON l.user_id = c.user_id AND l.click_id = c.click_id
             JOIN 202_dataengine d ON d.user_id = c.user_id AND d.click_id = c.click_id AND d.click_time = c.click_time
             SET c.click_time = c.click_time - ?, d.click_time = d.click_time - ?,
                 l.click_time = l.click_time - ?, l.conv_time = l.conv_time - ?
             WHERE c.user_id = ? AND c.ppc_account_id = ? AND c.aff_campaign_id = ? AND c.click_id = ?
                 AND c.click_time >= UNIX_TIMESTAMP() - 300
                 AND u.user_name = 'evalci' AND u.user_email = 'eval-ci@example.com'
                 AND a.ppc_account_name = 'EVAL Loss Source' AND o.aff_campaign_name = 'EVAL Payout Offer'
                 AND l.transaction_id = ? AND l.click_payout = 125 AND d.cost = 99 AND d.leads = 1",
            [$age, $age, $age, $age, $user, $source, $offer, $click, $transaction]
        );
        if ($db->affected_rows !== 3) {
            throw new RuntimeException('A triage fixture click, sale, and report row did not match.');
        }
    }
    $db->commit();
} catch (Throwable $e) {
    $db->rollback();
    throw $e;
}
PHP
