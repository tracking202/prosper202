<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/**
 * A review plan from a few answers: which checks to run, how often, why,
 * and the point at which to act on what each finds.
 *
 * plan() weighs every check in PlanCatalog::ORDER the way the reference
 * engine does (its answers are tests/Report/ReviewPlan/plan-cases.json, held
 * to this by PlanBuilderParityTest), then keeps the ones this install can do
 * ($available). What a check is called and does here is PlanCatalog's.
 *
 * Answers, already read by the caller (PlanSuggestion::answers() reads a request):
 *
 *  - type: ecom, saas, lead, app or agent (TYPES);
 *  - mode: cpa (target is a cost per conversion) or roas (a return on ad
 *    spend, as a multiple: 3 is 300%);
 *  - target: the target, or null for none yet (the action points are then
 *    written as multiples of it, and a plan cannot be saved);
 *  - budget: the monthly ad budget, above 0;
 *  - aov: the average order value, or null (a roas plan estimates its
 *    monthly sales with it when sales is not given);
 *  - sales: the conversions a month, or null to estimate them from the
 *    budget and target as the reference engine does;
 *  - channels: the ad platforms bought on (CHANNELS keys), and
 *    other_channels the count of other traffic sources;
 *  - problems: PROBLEMS keys;
 *  - currency: a three-letter code, for the amounts in the text;
 *  - year: the calendar's year.
 */
final class PlanBuilder
{
    public const TYPES = [
        'ecom' => ['label' => 'Online store', 'unit' => 'sale', 'sub' => false],
        'saas' => ['label' => 'SaaS', 'unit' => 'customer', 'sub' => true],
        'lead' => ['label' => 'Lead gen', 'unit' => 'lead', 'sub' => false],
        'app' => ['label' => 'App', 'unit' => 'subscriber', 'sub' => true],
        'agent' => ['label' => 'AI agent builder', 'unit' => 'customer', 'sub' => true],
    ];

    public const CHANNELS = [
        'google' => 'Google Ads', 'meta' => 'Meta', 'tiktok' => 'TikTok',
        'microsoft' => 'Microsoft Ads', 'linkedin' => 'LinkedIn',
    ];

    public const PROBLEMS = [
        'waste' => 'Spend on searches, placements or ads that never sell',
        'fatigue' => 'Ads wear out and cost per sale creeps up',
        'claims' => 'Platforms report more sales than we really get',
        'channel' => 'We don\'t know which channel really drives sales',
        'tests' => 'Tests drag on or end without a clear winner',
        'bids' => 'We\'re not sure how much we can pay per click',
        'tracking' => 'Tracking links or conversion tracking break',
        'pacing' => 'We miss the monthly budget, over or under',
        'bots' => 'Junk or bot clicks',
        'retention' => 'Customers leave too soon, or payback takes too long',
        'reporting' => 'Reports for clients or bosses take too long',
        'scale' => 'We don\'t know where to put more budget',
        'price' => 'We\'re not sure our price is right',
        'agent' => 'An AI agent will be spending ad money',
    ];

    /** The checks each problem moves up the ranking. */
    private const BOOST = [
        'waste' => ['wasted_spend', 'account_audit'],
        'fatigue' => ['ad_fatigue'],
        'claims' => ['platform_claims', 'server_side_conversions', 'late_sales'],
        'channel' => ['channel_mix', 'platform_claims', 'budget_moves'],
        'tests' => ['test_sizing', 'split_tests'],
        'bids' => ['breakeven_bids'],
        'tracking' => ['tracking_links', 'server_side_conversions'],
        'pacing' => ['pacing'],
        'bots' => ['bot_clicks', 'wasted_spend'],
        'retention' => ['cohort_retention', 'payback'],
        'reporting' => ['client_reports', 'weekly_review'],
        'scale' => ['budget_moves', 'countries', 'breakeven_bids'],
        'price' => ['price_tests'],
        'agent' => ['agent_spend_caps', 'weekly_review'],
    ];

    public const GROUPS = [
        'setup' => ['label' => 'First, once', 'help' => 'One-time setup. Do these before anything else, because every later number depends on them.'],
        'weekly' => ['label' => 'Every week', 'help' => 'Monday, before you change any budget or bid.'],
        'monthly' => ['label' => 'Every month', 'help' => 'On the first Monday of the month.'],
        'quarterly' => ['label' => 'Every quarter', 'help' => 'Four times a year, spread across the year in the calendar.'],
        'half' => ['label' => 'Twice a year', 'help' => 'In March and September.'],
        'launch' => ['label' => 'Each time you launch', 'help' => 'Before a new ad, link or test goes live, and while a test runs.'],
    ];

    private const EVERY = [
        'weekly' => 'every week', 'monthly' => 'every month', 'quarterly' => 'every quarter',
        'half' => 'twice a year', 'launch' => 'at every launch',
    ];

    private const WHEN = [
        'split_tests' => 'while a test runs', 'tracking_links' => 'for every new link',
        'test_sizing' => 'before every test', 'ad_copy_limits' => 'before every new ad',
    ];

    /** Measurement before money: the order setup work has to happen in. */
    private const SETUP_ORDER = [
        'agent_spend_caps', 'tracking_links', 'server_side_conversions', 'platform_claims',
        'late_sales', 'breakeven_bids', 'account_audit',
    ];

    /**
     * Conversions per version a two-version test needs to see a 20%
     * relative lift (80% power, 5% two-sided) at a low base rate:
     * (1.959964 + 0.841621)^2 * 2.2 / 0.04.
     */
    public const TEST_CONV = 431;

    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
        'August', 'September', 'October', 'November', 'December'];

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $answers see the class note
     * @param list<string> $available the checks this install can do (PlanCatalog::available())
     * @return array<string, mixed>
     * @throws PlanInputException when the budget is missing or not believable
     */
    public static function plan(array $answers, array $available): array
    {
        $type = $answers['type'];
        $T = self::TYPES[$type];
        $unit = $T['unit'];
        $mode = $answers['mode'];
        $B = $answers['budget'];
        $cur = $answers['currency'];
        $channels = $answers['channels'];
        $probs = $answers['problems'];
        $aov = $answers['aov'];
        $money = static fn (float $x): string => Money::format($x, $cur);
        $problems = [];

        if (!($B > 0)) {
            throw new PlanInputException('budget', 'Enter your monthly ad budget as a number above 0, for example 12000.');
        }
        if ($B > 1e9) {
            throw new PlanInputException('budget', 'That budget is over a billion a month. Check for an extra zero.');
        }
        $target = $answers['target'];
        if ($target !== null && $mode === 'roas' && $target > 100) {
            $problems[] = 'A ROAS over 100 looks like a percentage, so it was read as one: enter it as a multiple, for example 3 for 300%.';
            $target = $target / 100;
        }
        if ($target === null && $problems === []) {
            $problems[] = 'Add a target to turn the action points into exact numbers.';
        }
        if ($channels === [] && $answers['other_channels'] === 0) {
            $problems[] = 'Pick the ad platforms you buy on. Until you do, the plan leaves out the checks that depend on them.';
        }
        $has = static fn (string $c): bool => in_array($c, $channels, true);
        $P = static fn (string $p): bool => in_array($p, $probs, true);
        $search = $has('google') || $has('microsoft');
        $social = $has('meta') || $has('tiktok') || $has('linkedin');
        $nCh = count($channels) + $answers['other_channels'];

        $sales = $answers['sales'];
        if ($sales === null && $target !== null && $mode === 'cpa') {
            $sales = $B / $target;
        } elseif ($sales === null && $target !== null && $mode === 'roas' && $aov !== null && $aov > 0) {
            $sales = $B * $target / $aov;
        }
        $fx = static fn (float $x): string => number_format(round($x * 10) / 10, $x >= 10 ? 0 : 1, '.', '');
        $tgtText = $target === null
            ? 'your target ' . ($mode === 'roas' ? 'ROAS' : 'cost per ' . $unit)
            : ($mode === 'roas' ? 'a ' . $fx($target) . ' ROAS' : $money($target) . ' per ' . $unit);
        $worse = static fn (float $m): string => $target === null
            ? ($mode === 'roas' ? 'ROAS under your target divided by ' . $m : 'cost per ' . $unit . ' over ' . $m . '× your target')
            : ($mode === 'roas' ? 'ROAS under ' . $fx($target / $m) : 'cost per ' . $unit . ' over ' . $money($target * $m));
        $better = static fn (float $m): string => $target === null
            ? ($mode === 'roas' ? 'ROAS over ' . $fx(1 / $m) . '× your target' : 'cost per ' . $unit . ' under ' . $m . '× your target')
            : ($mode === 'roas' ? 'ROAS over ' . $fx($target / $m) : 'cost per ' . $unit . ' under ' . $money($target * $m));
        $testWeeks = $sales !== null && $sales > 0 ? 2 * self::TEST_CONV / ($sales * 12 / 52) : null;
        $int = static fn (float $x): string => number_format(round($x));

        $items = [];
        $skipped = [];
        $add = static function (string $key, array $o) use (&$items): void {
            $items[] = ['key' => $key] + $o + ['setup' => false];
        };
        $skip = static function (string $key, string $why) use (&$skipped): void {
            $skipped[] = ['key' => $key, 'why' => $why];
        };

        $add('wasted_spend', ['every' => $B >= 10000 ? 'weekly' : 'monthly', 'base' => 7,
            'why' => ($search ? 'Search terms and placements' : 'Placements and ads') . ' that spend without selling are the quickest money back. At ' . $money($B) . ' a month, every 5% you stop wasting is ' . $money($B * 0.05) . ' a month.',
            'act' => 'Cut what it flags the same day. Run it again two weeks later to check the cuts held and nothing good went with them.']);

        $testsOk = $sales === null || $testWeeks === null || $testWeeks <= 8;
        if ($P('tests') || $T['sub'] || $type === 'ecom') {
            if ($testsOk) {
                $add('test_sizing', ['every' => 'launch', 'base' => 4,
                    'why' => $testWeeks !== null
                        ? 'At about ' . $int($sales) . ' ' . $unit . 's a month, a test of two versions needs about ' . max(1, (int) round($testWeeks)) . ' week' . ((int) round($testWeeks) === 1 ? '' : 's') . ' to see a 20% lift in ' . $unit . 's.'
                        : 'Know how long a test needs before you spend on it.',
                    'act' => 'Don\'t start a test that needs more than six weeks. Test a bigger change, or measure an earlier step like clicks to sign-up.']);
                $add('split_tests', ['every' => 'launch', 'base' => 4,
                    'why' => 'Most tests that look won after a few days aren\'t. Check before you roll anything out.',
                    'act' => 'Roll out a version only when its chance to beat the original is 95% or more. If the split check fails, fix the split and restart; don\'t read the result.']);
            } else {
                $add('test_sizing', ['every' => 'launch', 'base' => 3,
                    'why' => 'At about ' . $int($sales) . ' ' . $unit . 's a month, a two-version test needs about ' . $int($testWeeks) . ' weeks to see a 20% lift in ' . $unit . 's. Plan around that before you test.',
                    'act' => 'Test only big changes, or measure an earlier step with more volume, like clicks to sign-up. Skip tests that need more than six weeks.']);
                $skip('split_tests', 'At about ' . $int($sales) . ' ' . $unit . 's a month, a test of two versions takes about ' . $int($testWeeks) . ' weeks to read on ' . $unit . 's. Size a test you can finish first, then use this while it runs.');
            }
        } else {
            $skip('split_tests', 'Add it when you start running A/B tests, after sizing the test so it can finish.');
            $skip('test_sizing', 'Add it when you start running A/B tests.');
        }

        $add('breakeven_bids', ['setup' => true, 'every' => 'quarterly', 'base' => 8,
            'why' => 'Every other action point in this plan hangs on what a ' . $unit . ' is worth. Set the ceiling once, then check it each quarter.',
            'act' => 'If your average cost per click is above the bid it gives, lower bids or fix the conversion rate before you add budget.']);

        if ($T['sub'] || $type === 'lead') {
            $add('late_sales', ['setup' => true, 'every' => 'weekly', 'base' => 6,
                'why' => ($type === 'lead' ? 'Leads get qualified or turn into deals' : 'Trials and sign-ups turn paid') . ' days or weeks after the click, so last week always looks worse than it is.',
                'act' => 'Don\'t pause or scale on days younger than the 80% point it gives you. Judge on days past the 90% point.']);
        } else {
            $add('late_sales', ['setup' => true, 'every' => $P('claims') ? 'monthly' : null, 'base' => 4,
                'why' => 'Even online orders trickle in for a few days. Learn your judging window once, so you don\'t cut a campaign on a slow-reporting day.',
                'act' => 'Don\'t pause or scale on days younger than the 80% point it gives you.']);
        }

        $add('tracking_links', ['setup' => true, 'every' => 'launch', 'base' => 9,
            'why' => 'A link that drops the click ID turns a paid click into direct traffic. Every other check here reads the wrong numbers until links are clean.',
            'act' => 'Fix any link that drops the campaign or click ID the same day. Check every new link before it goes live.']);

        if ($social || $P('fatigue')) {
            $add('ad_fatigue', ['every' => ($social && $B >= 5000) || $P('fatigue') ? 'weekly' : 'monthly', 'base' => $social ? 6 : 3,
                'why' => ($social ? 'Social ads wear out as the same people see them again.' : 'Ads wear out as the same people see them again.') . ' Cost per ' . $unit . ' creeps up long before anyone notices.',
                'act' => 'Replace an ad when its click rate is down 20% or more from its best week, or before its '
                    . ($mode === 'roas'
                        ? 'ROAS is projected to drop under ' . ($target === null ? 'your target' : $fx($target))
                        : 'cost per ' . $unit . ' is projected to pass ' . ($target === null ? 'your target' : $money($target))) . '.']);
        } else {
            $skip('ad_fatigue', 'Your platforms are search only, where ads wear out slowly. Add it if you start on Meta, TikTok or LinkedIn.');
        }

        if ($B >= 3000 && ($nCh >= 2 || $P('scale') || $B >= 10000)) {
            $add('budget_moves', ['every' => $B >= 50000 ? 'weekly' : 'monthly', 'base' => 6,
                'why' => 'At ' . $money($B) . ' a month, moving even 10% of it, ' . $money($B * 0.1) . ', from your weakest campaigns to your strongest is often worth more than any new idea.',
                'act' => 'Move budget from campaigns past your cut point to campaigns well inside your target. Move at most 20% of a campaign\'s budget a week, so it doesn\'t restart learning.']);
        } else {
            $skip('budget_moves', 'At ' . $money($B) . ' a month' . ($nCh < 2 ? ' on one platform' : '') . ', there\'s too little spread between campaigns to move budget on. Add it above ' . $money(3000) . ' a month with two or more campaigns.');
        }

        if ($nCh >= 2 || $P('claims') || $P('channel')) {
            $add('platform_claims', ['setup' => true, 'every' => 'monthly', 'base' => 5,
                'why' => $nCh >= 2
                    ? 'With ' . $nCh . ' traffic sources, each one claims sales the others also claim. Your targets need the real total, not the sum of their reports.'
                    : 'Platform-reported sales usually run above your own records. Know by how much before you set targets.',
                'act' => 'If a platform claims more than 1.3× the sales Prosper202 credits it with, divide its reported numbers by that ratio before you judge it against ' . $tgtText . '.']);
        } else {
            $skip('platform_claims', 'With one platform there\'s nothing to double count. Add it when you add a second, or if that platform\'s numbers don\'t match Prosper202\'s.');
        }

        if ($T['sub'] || $P('retention')) {
            $add('payback', ['every' => 'monthly', 'base' => $T['sub'] ? 7 : 3,
                'why' => 'For a subscription, what you can pay for a ' . $unit . ' depends on how long they stay. This keeps your target honest as churn moves.',
                'act' => 'Keep payback under 12 months and LTV:CAC at 3 or better. If either slips two months running, lower your target cost per ' . $unit . '.']);
        } else {
            $skip('payback', 'This is for subscriptions. Add it if you sell one.');
        }

        $add('ad_copy_limits', ['every' => 'launch', 'base' => 3,
            'why' => 'Ads that break a character limit or a policy word get cut off or rejected, usually at the worst time.',
            'act' => 'Fix every line over a limit and every risky word before upload.']);

        if ($sales === null || $sales >= 100) {
            $add('hours_of_day', ['every' => $B >= 30000 ? 'monthly' : 'quarterly', 'base' => 4,
                'why' => $sales !== null
                    ? 'At about ' . $int($sales) . ' ' . $unit . 's a month, a quarter of data is enough to see which hours lose money.'
                    : 'Some hours of the day cost far more per sale than others.',
                'act' => 'Bid down hours with ' . $worse(1.5) . ' across a full quarter. Leave hours with too little data alone.']);
        } else {
            $skip('hours_of_day', 'At about ' . $int($sales) . ' ' . $unit . 's a month, there are too few per hour to tell a bad hour from bad luck. Add it once you pass about 100 a month.');
        }

        if ($type !== 'lead' || $B >= 10000) {
            $add('countries', ['every' => 'quarterly', 'base' => 4,
                'why' => 'Some countries or regions run well under target with room to spend more.',
                'act' => 'Scale places with ' . $better(0.8) . ' that spend under their share. Pull back from places with ' . $worse(1.5) . '.']);
        } else {
            $skip('countries', 'Lead gen at this budget usually serves one area. Add it when you sell in more than one country or region.');
        }

        $add('pacing', ['every' => $B >= 10000 || $P('pacing') ? 'weekly' : 'monthly', 'base' => 4,
            'why' => 'Missing a ' . $money($B) . ' budget by 10% is ' . $money($B * 0.1) . ' either unspent or overspent.',
            'act' => 'If month-end spend is projected more than 10% off budget, reset daily budgets to the number it gives.']);

        $serverSide = array_values(array_filter(['google', 'meta', 'tiktok'], $has));
        if ($serverSide !== []) {
            $add('server_side_conversions', ['setup' => true, 'every' => 'quarterly', 'base' => 8,
                'why' => 'Browser-only tracking misses conversions to blocked cookies and privacy settings. Sending them server side to '
                    . implode(', ', array_map(static fn (string $c): string => self::CHANNELS[$c], $serverSide)) . ' gives their bidding the real numbers.',
                'act' => 'Once it\'s live, if a platform\'s reported conversions drift more than 10% from Prosper202\'s for a week, check the setup.']);
        } else {
            $skip('server_side_conversions', $channels !== []
                ? 'It sends conversions to Google, Meta and TikTok. None of your platforms is one of those.'
                : 'Pick your ad platforms first.');
        }

        if ($P('bots') || $type === 'lead' || $B >= 20000) {
            $add('bot_clicks', ['every' => 'monthly', 'base' => 3,
                'why' => $type === 'lead'
                    ? 'Lead forms draw junk and bot traffic, and every fake lead costs you twice: the click and the follow-up.'
                    : 'At ' . $money($B) . ' a month, even a small share of bot clicks adds up.',
                'act' => 'Ask for a refund on any placement or source with clear bot signs. Check each platform\'s deadline for invalid click requests and ask monthly so none lapse.']);
        } else {
            $skip('bot_clicks', 'Add it if you see clicks that never turn into anything, or spend climbs on placements no one visits.');
        }

        if ($P('reporting')) {
            $add('client_reports', ['every' => 'monthly', 'base' => 5,
                'why' => 'Writing the monthly report from scratch is hours you could spend on the account.',
                'act' => 'Send it on the first working day of each month.']);
        } else {
            $skip('client_reports', 'Add it if you report to a client or a boss each month.');
        }

        if ($P('reporting') || $P('agent') || $type === 'agent' || $B >= 10000) {
            $add('weekly_review', ['every' => 'weekly', 'base' => 5,
                'why' => 'A fixed weekly review run the same way each time catches problems a busy week misses.',
                'act' => 'Look at what it flags every Monday before you change budgets: cut from accounts past your cut point, add to those well inside your target.']);
        } else {
            $skip('weekly_review', 'Add it when you want every traffic source account checked against your target each week.');
        }

        if ($type === 'agent' || $P('agent')) {
            $add('agent_spend_caps', ['setup' => true, 'every' => 'quarterly', 'base' => 9,
                'why' => 'An agent can spend a month\'s budget in an hour if nothing stops it.',
                'act' => 'No agent spends without a daily cap, a kill switch and a person\'s approval above a set amount. Start the daily cap at ' . $money($B / 30.4) . ', your average day.']);
        } else {
            $skip('agent_spend_caps', 'Only for teams where an AI agent changes bids or budgets.');
        }

        if ($P('price') || ($T['sub'] && $type !== 'agent')) {
            $add('price_tests', ['every' => 'half', 'base' => 3,
                'why' => 'Price moves profit more than any bid change. Most teams never test it.',
                'act' => 'Change price only when the new price earns more revenue per visitor with a 90% chance or better.']);
        } else {
            $skip('price_tests', $type === 'lead'
                ? 'Lead gen usually has no price on the page to test. Add it if you sell something with a price.'
                : 'Add it when you\'re ready to test your price.');
        }

        if ($T['sub'] || $P('retention')) {
            $add('cohort_retention', ['every' => 'monthly', 'base' => $T['sub'] ? 6 : 4,
                'why' => 'If newer customers leave faster, your ads are bringing the wrong people, and the totals hide it.',
                'act' => 'If a new month\'s customers keep 5 points fewer at month three than your average, check what changed in that month\'s ads and traffic sources.']);
        } else {
            $skip('cohort_retention', $type === 'ecom'
                ? 'Add it if repeat orders matter to you; it works on repeat buyers too.'
                : 'This is for repeat or subscription customers.');
        }

        if ($nCh >= 2 && ($B >= 10000 || $P('channel'))) {
            $add('channel_mix', ['every' => 'quarterly', 'base' => 4,
                'why' => 'With ' . $nCh . ' traffic sources at ' . $money($B) . ' a month, this checks each one\'s lift from spend and sales alone, without trusting anyone\'s tracking.',
                'act' => 'Shift budget toward a source only when its lift per dollar is clearly higher in two runs in a row. It needs about a year of weekly data, so treat early runs as rough.']);
        } else {
            $skip('channel_mix', $nCh < 2
                ? 'It needs at least two traffic sources to compare.'
                : 'At ' . $money($B) . ' a month, the weekly swings are too small to estimate each source. Add it above ' . $money(10000) . ' a month, or when you need to know which source really works.');
        }

        $add('account_audit', ['setup' => true, 'every' => 'quarterly', 'base' => 6,
            'why' => 'Settings drift: an auto-applied recommendation here, a broad match there. A quarterly audit catches it.',
            'act' => 'Fix every failed high-impact check in the same quarter.']);

        $ord = array_flip(PlanCatalog::ORDER);
        foreach ($items as &$it) {
            $score = $it['base'];
            foreach ($probs as $p) {
                if (in_array($it['key'], self::BOOST[$p] ?? [], true)) {
                    $score += 4;
                }
            }
            $it['score'] = $score;
            $it['group'] = $it['setup'] ? 'setup' : $it['every'];
        }
        unset($it);
        usort($items, static fn (array $x, array $y): int => $y['score'] <=> $x['score'] ?: $ord[$x['key']] <=> $ord[$y['key']]);
        usort($skipped, static fn (array $x, array $y): int => $ord[$x['key']] <=> $ord[$y['key']]);

        // What this install does: the rest were weighed, so the ranking is
        // the reference's, and are left out.
        $here = static fn (array $i): bool => in_array($i['key'], $available, true);
        $items = array_values(array_filter($items, $here));
        $skipped = array_values(array_filter($skipped, $here));

        $groups = [];
        foreach (self::GROUPS as $id => $g) {
            $in = array_values(array_filter($items, static fn (array $i): bool => $i['group'] === $id));
            if ($in === []) {
                continue;
            }
            if ($id === 'setup') {
                usort($in, static fn (array $x, array $y): int => self::setupRank($x['key']) <=> self::setupRank($y['key']));
            }
            $groups[] = ['id' => $id, 'label' => $g['label'], 'help' => $g['help'], 'checks' => array_column($in, 'key')];
        }
        $setup = $groups !== [] && $groups[0]['id'] === 'setup' ? $groups[0]['checks'] : [];
        $start = array_slice($setup, 0, 2);
        foreach ($items as $i) {
            if (!$i['setup'] && ($i['every'] === 'weekly' || $i['every'] === 'monthly')) {
                $start[] = $i['key'];
                break;
            }
        }
        $byKey = [];
        foreach ($items as $i) {
            $byKey[$i['key']] = $i;
        }
        $ordered = [];
        foreach ($groups as $g) {
            foreach ($g['checks'] as $key) {
                $i = $byKey[$key];
                $ordered[] = [
                    'key' => $key,
                    'group' => $i['group'],
                    'setup' => $i['setup'],
                    'every' => $i['every'],
                    'cadence_text' => self::cadenceText($i),
                    'score' => $i['score'],
                    'why' => $i['why'],
                    'act' => $i['act'],
                ];
            }
        }
        $count = static fn (string $id): int => count(array_filter($items, static fn (array $i): bool => $i['every'] === $id));

        return [
            'type' => $type,
            'mode' => $mode,
            'target' => $target,
            'target_text' => $tgtText,
            'budget' => $B,
            'currency' => $cur,
            'unit' => $unit,
            'sales_per_month' => $sales,
            'test_weeks' => $testWeeks,
            'checks' => $ordered,
            'groups' => $groups,
            'start' => $start,
            'skipped' => $skipped,
            'problems' => $problems,
            'counts' => ['weekly' => $count('weekly'), 'monthly' => $count('monthly'), 'quarterly' => $count('quarterly')],
            'calendar' => self::calendar($items, $type, $answers['year']),
        ];
    }

    private static function setupRank(string $key): int
    {
        $at = array_search($key, self::SETUP_ORDER, true);

        return $at === false ? -1 : $at;
    }

    /** @param array<string, mixed> $i */
    private static function cadenceText(array $i): string
    {
        $every = $i['every'] === null ? null
            : ($i['every'] === 'launch' ? (self::WHEN[$i['key']] ?? self::EVERY['launch']) : self::EVERY[$i['every']]);
        if ($i['setup']) {
            return $every === null ? 'Once' : 'Once, then ' . $every;
        }

        return ucfirst((string) $every);
    }

    /** @return list<int> the days of the month that are Mondays */
    public static function mondays(int $year, int $month): array
    {
        $out = [];
        $days = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month + 1), new \DateTimeZone('UTC')))->format('t');
        for ($d = 1; $d <= $days; $d++) {
            $dow = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month + 1, $d), new \DateTimeZone('UTC')))->format('N');
            if ($dow === 1) {
                $out[] = $d;
            }
        }

        return $out;
    }

    /**
     * The year's review calendar: per month, its first Monday, the checks
     * that run that month (and what kind of run), and the weekly checks.
     * Quarterly checks that are not setup are spread over the quarter's
     * three months; setup checks run in January and then each quarter.
     *
     * @param list<array<string, mixed>> $items in ranking order
     * @return list<array<string, mixed>>
     */
    private static function calendar(array $items, string $type, int $year): array
    {
        $ord = array_flip(PlanCatalog::ORDER);
        $byOrder = static fn (array $x, array $y): int => $ord[$x['key']] <=> $ord[$y['key']];
        $quarterlyAlone = array_values(array_filter($items, static fn (array $i): bool => $i['every'] === 'quarterly' && !$i['setup']));
        usort($quarterlyAlone, $byOrder);
        $offset = [];
        foreach ($quarterlyAlone as $j => $i) {
            $offset[$i['key']] = $j % 3;
        }
        $weekly = array_values(array_filter($items, static fn (array $i): bool => $i['every'] === 'weekly'));
        usort($weekly, $byOrder);
        $weeklyKeys = array_column($weekly, 'key');
        $has = static fn (string $key): bool => in_array($key, array_column($items, 'key'), true);

        $rows = [];
        for ($m = 0; $m < 12; $m++) {
            $mondays = self::mondays($year, $m);
            $run = [];
            $notes = [];
            if ($m === 0) {
                foreach ($items as $i) {
                    if ($i['setup']) {
                        $run[] = ['key' => $i['key'], 'what' => 'set up'];
                    }
                }
            }
            foreach ($items as $i) {
                if ($i['setup'] && $m === 0) {
                    continue;
                }
                if ($i['every'] === 'monthly') {
                    $run[] = ['key' => $i['key'], 'what' => 'monthly'];
                } elseif ($i['every'] === 'quarterly') {
                    $off = $i['setup'] ? 0 : $offset[$i['key']];
                    if ($m % 3 === $off && !($i['setup'] && $m === 0)) {
                        $run[] = ['key' => $i['key'], 'what' => 'quarterly'];
                    }
                } elseif ($i['every'] === 'half' && ($m === 2 || $m === 8)) {
                    $run[] = ['key' => $i['key'], 'what' => 'twice a year'];
                }
            }
            if ($m === 6) {
                $notes[] = 'Rebuild this plan with six months of results.';
            }
            if ($m === 8 && $type === 'ecom') {
                $before = array_values(array_filter(['breakeven_bids', 'test_sizing', 'pacing'], $has));
                if ($before !== []) {
                    $notes[] = 'Before the holiday season: run ' . implode(', ', array_map(
                        static fn (string $k): string => PlanCatalog::KINDS[$k]['title'] ?? $k,
                        $before
                    )) . ' again so bids, tests and budgets are set before November.';
                }
            }
            if ($m === 11) {
                $notes[] = 'Rebuild this plan for next year.';
            }
            usort($run, $byOrder);
            $rows[] = [
                'month' => $m + 1,
                'name' => self::MONTHS[$m],
                'first_monday' => sprintf('%04d-%02d-%02d', $year, $m + 1, $mondays[0]),
                'mondays' => $mondays,
                'run' => $run,
                'weekly' => $weeklyKeys,
                'notes' => $notes,
            ];
        }

        return $rows;
    }
}
