<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/**
 * What a review plan can hold, and how Prosper202 does each.
 *
 * ORDER is every check the plan logic weighs (PlanBuilder), in its order:
 * ties in a plan's ranking and its calendar go by it. Some are not part of
 * Prosper202 (KINDS has no entry for them): the logic still decides them, so
 * a plan's ranking matches the reference engine's, and PlanBuilder leaves
 * them out of what it answers.
 *
 * A check is one of three kinds:
 *
 *  - rows: Prosper202 reads a report (a breakdown dimension, or the hours of
 *    the day) over a window and flags each row past an action point
 *    (ActionPoints);
 *  - pacing: this month's spend so far, projected to the month's end, beside
 *    the plan's monthly budget;
 *  - page: a report with its own page, which the person opens when the
 *    check is due; the run records that it is due. A page check is offered
 *    only where its page is in this install (available()).
 */
final class PlanCatalog
{
    /** Every check the plan logic weighs, in its order. */
    public const ORDER = [
        'wasted_spend', 'split_tests', 'breakeven_bids', 'late_sales', 'tracking_links',
        'ad_fatigue', 'budget_moves', 'platform_claims', 'test_sizing', 'payback',
        'ad_copy_limits', 'hours_of_day', 'countries', 'pacing', 'server_side_conversions',
        'bot_clicks', 'client_reports', 'weekly_review', 'agent_spend_caps', 'price_tests',
        'cohort_retention', 'channel_mix', 'account_audit',
    ];

    public const KIND_ROWS = 'rows';
    public const KIND_PACING = 'pacing';
    public const KIND_PAGE = 'page';

    /**
     * The checks Prosper202 does. A rows check names the report it reads
     * (`report`: a breakdown dimension, or hour_of_day) and which action
     * points it flags (`cut`, `scale`). A page check lists where it is done,
     * the first one whose `requires` is in this install winning: a path under
     * the install root, or a class name; null needs nothing. An entry names
     * only a page and command this tree has (HandedOutUrlsNameServedFilesTest):
     * a check whose page is not here yet has none, and is not offered.
     *
     * @var array<string, array<string, mixed>>
     */
    public const KINDS = [
        'wasted_spend' => [
            'kind' => self::KIND_ROWS, 'report' => 'keyword', 'cut' => true, 'scale' => false,
            'title' => 'Wasted spend by keyword',
            'tells' => 'Keywords that spent past your cut point without the sales to pay for it.',
            'where' => [
                ['page' => 'Analyze › Keywords', 'path' => 'tracking202/analyze/keywords.php', 'command' => 'p202 report breakdown --breakdown keyword', 'requires' => null],
            ],
        ],
        'split_tests' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Split test results',
            'tells' => 'The chance each version really wins, and whether the traffic split is broken.',
            'where' => [],
        ],
        'breakeven_bids' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Breakeven bids',
            'tells' => 'The most you can pay per click and still make money.',
            'where' => [
                ['page' => null, 'path' => null, 'command' => 'p202 report breakeven', 'requires' => null],
            ],
        ],
        'late_sales' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Sales still to come',
            'tells' => 'How many recent sales are still on the way, and how old a day must be before you judge it.',
            'where' => [],
        ],
        'tracking_links' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Tracking link check',
            'tells' => 'Links that drop the campaign or click ID, each one named.',
            'where' => [],
        ],
        'ad_fatigue' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Ad fatigue',
            'tells' => 'Which ads are wearing out, and when to have the next one live.',
            'where' => [
                [
                    'page' => 'Analyze › Ad Fatigue', 'path' => 'tracking202/analyze/ad_fatigue.php',
                    'command' => 'p202 report fatigue', 'requires' => null,
                ],
            ],
        ],
        'budget_moves' => [
            'kind' => self::KIND_ROWS, 'report' => 'campaign', 'cut' => true, 'scale' => true,
            'title' => 'Campaigns to move budget between',
            'tells' => 'Campaigns past your cut point to take budget from, and campaigns well inside your target to give it to.',
            'where' => [
                ['page' => 'Overview › Breakdown Analysis', 'path' => 'tracking202/overview/breakdown.php', 'command' => 'p202 report breakdown --breakdown campaign', 'requires' => null],
            ],
        ],
        'platform_claims' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Platform claims',
            'tells' => 'How much each ad platform claims beside the sales Prosper202 counted.',
            'where' => [],
        ],
        'test_sizing' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Test sizing',
            'tells' => 'The visitors, days and budget a test needs before it starts.',
            'where' => [],
        ],
        'payback' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Payback and LTV:CAC',
            'tells' => 'Cost to win a customer, months to earn it back, and LTV:CAC.',
            'where' => [],
        ],
        'hours_of_day' => [
            'kind' => self::KIND_ROWS, 'report' => 'hour_of_day', 'cut' => true, 'scale' => false,
            'title' => 'Hours of the day',
            'tells' => 'Hours of the day past your cut point over the window.',
            'where' => [
                ['page' => 'Overview › Day Parting', 'path' => 'tracking202/overview/day-parting.php', 'command' => 'p202 report daypart', 'requires' => null],
            ],
        ],
        'countries' => [
            'kind' => self::KIND_ROWS, 'report' => 'country', 'cut' => true, 'scale' => true,
            'title' => 'Countries',
            'tells' => 'Countries well inside your target with room to spend more, and countries past your cut point.',
            'where' => [
                ['page' => 'Analyze › Countries', 'path' => 'tracking202/analyze/countries.php', 'command' => 'p202 report breakdown --breakdown country', 'requires' => null],
            ],
        ],
        'pacing' => [
            'kind' => self::KIND_PACING,
            'title' => 'Month-end pacing',
            'tells' => 'Where this month\'s spend will land beside your monthly budget, and the daily budget that lands on it.',
            'where' => [
                ['page' => 'Overview › Campaign Overview', 'path' => 'tracking202/overview/index.php', 'command' => 'p202 report summary --period thismonth', 'requires' => null],
            ],
        ],
        'weekly_review' => [
            'kind' => self::KIND_ROWS, 'report' => 'ppc_account', 'cut' => true, 'scale' => true,
            'title' => 'Traffic source accounts',
            'tells' => 'Traffic source accounts past your cut point, and those well inside your target.',
            'where' => [
                ['page' => 'Overview › Breakdown Analysis', 'path' => 'tracking202/overview/breakdown.php', 'command' => 'p202 report breakdown --breakdown ppc_account', 'requires' => null],
            ],
        ],
        'cohort_retention' => [
            'kind' => self::KIND_PAGE,
            'title' => 'Customer cohorts',
            'tells' => 'What each month\'s new customers have brought in since, month by month.',
            'where' => [
                ['page' => 'Analyze › Customer LTV', 'path' => 'tracking202/analyze/ltv.php', 'command' => 'p202 ltv cohorts', 'requires' => null],
            ],
        ],
    ];

    private function __construct()
    {
    }

    /** Whether Prosper202 does this check at all (whatever this install holds). */
    public static function known(string $key): bool
    {
        return isset(self::KINDS[$key]);
    }

    /**
     * Where this install does the check: the first entry of its `where`
     * whose requirement is here, or null when none is (a page check whose
     * page this version lacks).
     *
     * @return array{page: ?string, path: ?string, command: string}|null
     */
    public static function where(string $key, string $installRoot): ?array
    {
        foreach (self::KINDS[$key]['where'] ?? [] as $where) {
            $requires = $where['requires'];
            $here = $requires === null
                || (str_contains($requires, '\\') ? class_exists($requires) : is_file($installRoot . '/' . $requires));
            if ($here) {
                return ['page' => $where['page'], 'path' => $where['path'], 'command' => $where['command']];
            }
        }

        return null;
    }

    /**
     * The checks this install can do: rows and pacing always, a page check
     * when its page is here.
     *
     * @return list<string>
     */
    public static function available(string $installRoot): array
    {
        return array_values(array_filter(
            self::ORDER,
            static fn (string $key): bool => self::known($key) && self::where($key, $installRoot) !== null
        ));
    }

    public static function kind(string $key): string
    {
        $kind = self::KINDS[$key]['kind'] ?? null;
        if (!is_string($kind)) {
            throw new \InvalidArgumentException('No review check named ' . $key);
        }

        return $kind;
    }
}
