<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

/** Help's "Is my tracking working?": TrackingHealth's answer, and a check's steps, as HTML. */
final class HealthPanel
{
    private const PILLS = [
        TrackingHealth::OK => ['p202-pill p202-pill--good', 'OK'],
        TrackingHealth::WAITING => ['p202-pill', 'Nothing yet'],
        TrackingHealth::WARNING => ['p202-pill p202-pill--warn', 'Look at this'],
        TrackingHealth::FAILED => ['p202-pill p202-pill--bad', 'Failed'],
        TrackingCheck::PASSED => ['p202-pill p202-pill--good', 'Passed'],
        TrackingCheck::SKIPPED => ['p202-pill', 'Not tried'],
    ];
    private const NAMES = [
        'click' => 'Clicks',
        'postback' => 'Postbacks and pixels',
        'conversion' => 'Conversions',
        'cron' => 'Cron job',
        'queue' => 'Conversions sent to traffic sources',
        'domain' => 'Tracking domain',
        'test' => 'Tracking check',
    ];
    private const STEP_NAMES = [
        'click' => 'Click the tracking link',
        'click_recorded' => 'Save the click',
        'postback' => 'Call the postback URL',
        'conversion' => 'Record the conversion',
    ];

    private function __construct()
    {
    }

    /** @param array<string, mixed> $health TrackingHealth::read() */
    public static function health(array $health): string
    {
        return self::rows($health['checks'], self::NAMES);
    }

    /** @param array<string, mixed> $check TrackingCheck::run() */
    public static function check(array $check): string
    {
        $passed = $check['status'] === TrackingCheck::PASSED;
        $problem = $check['domain_problem'] === null ? '' : p202_flash('warn', 'This server could not reach its own tracking domain '
            . $check['domain'] . ', so it checked itself directly. ' . $check['domain_problem']);

        return p202_flash($passed ? ($problem === '' ? 'ok' : 'warn') : 'bad', $passed
            ? ($problem === '' ? 'Your tracking works: the test click and its conversion were recorded.'
                : 'This install records clicks and conversions, but the test did not go through your tracking domain. Open one of your tracking links to check it.')
                . ' The test is kept out of your reports.'
            : 'The test stopped at "' . self::STEP_NAMES[$check['failed_step']] . '".')
            . $problem . self::rows($check['steps'], self::STEP_NAMES);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, string> $names
     */
    private static function rows(array $rows, array $names): string
    {
        $html = '';
        foreach ($rows as $row) {
            [$class, $label] = self::PILLS[$row['status']];
            $at = isset($row['at']) ? ' ' . date('M j, H:i', (int) $row['at']) : '';
            $html .= '<li class="list-group-item"><strong>' . self::e($names[$row['id']]) . '</strong> <span class="' . $class . '">' . $label . '</span>'
                . '<span class="d-block small text-secondary">' . self::e($row['message'] . $at) . '</span></li>';
        }

        return '<ul class="list-group mb-3">' . $html . '</ul>';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
