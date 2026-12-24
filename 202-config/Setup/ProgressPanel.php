<?php

declare(strict_types=1);

namespace Prosper202\Setup;

/** Home's "Get started": GET /setup/progress as HTML, whole, so the page can replace it with a later one. */
final class ProgressPanel
{
    private const PARTS = [
        'Create a campaign' => ['traffic_source', 'campaign'],
        'Put the link in your ad' => ['link', 'click'],
        'Tell Prosper202 about conversions' => ['conversion'],
    ];
    /** step => what to do, why */
    private const TODO = [
        'traffic_source' => ['Add a traffic source', 'where your clicks come from'],
        'campaign' => ['Create a campaign', 'the offer you promote'],
        'link' => ['Get your tracking link', 'the address to use in your ad'],
        'click' => ['Get a first click', 'open the link yourself, or wait for a visitor'],
        'conversion' => ['Send a test conversion', 'through the postback URL you give your network'],
    ];

    private const CONNECTOR = 'https://mcp.tracking202.com/mcp';
    private const ASK_CLAUDE = 'Set up my first campaign in Prosper202.';

    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $progress SetupProgressController::show()'s data
     * @param string $base the install's path, ending in a slash
     */
    public static function body(array $progress, string $base): string
    {
        $steps = array_column($progress['steps'], null, 'id');
        $html = '<div data-setup-progress="' . ($progress['complete'] ? 'complete' : 'open') . '">'
            . '<p class="small text-secondary mb-3">How tracking works: your link gives each click a SubID, your network sends the SubID back when that visitor buys,'
            . ' and your reports show which ads paid.</p>';
        if ($progress['complete']) {
            $html .= p202_flash('ok', $progress['activated']
                ? 'Your tracking is set up, and your first conversion is recorded.'
                : 'Your tracking is set up. Your first sale will show in your reports.');
        }
        foreach (array_keys(self::PARTS) as $i => $title) {
            $html .= '<h3 class="h6 mb-1">' . ($i + 1) . '. ' . self::e($title) . '</h3><ul class="list-unstyled ps-3 mb-3">';
            foreach (self::PARTS[$title] as $id) {
                $html .= self::step($steps[$id], $base);
            }
            if ($i === 1 && $steps['link']['url'] !== null && !$steps['click']['done']) {
                $html .= '<li class="d-flex align-items-start gap-2 mt-1"><code class="text-break">' . self::e($steps['link']['url']) . '</code>'
                    . '<button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="' . self::e($steps['link']['url']) . '">Copy</button></li>';
            }
            $html .= '</ul>';
        }
        if ($progress['next'] !== null && $progress['next'] !== 'click') {
            $html .= '<div class="p202-form-actions mb-3"><a class="btn btn-primary btn-sm" href="' . self::e($base . $steps[$progress['next']]['page']) . '">'
                . self::e(self::TODO[$progress['next']][0]) . '</a></div>';
        }

        if (!$steps['campaign']['done']) {
            $html .= '<p class="small mb-3">Or have Claude do it. Add the connector <code class="text-break">' . self::CONNECTOR . '</code> in Claude\'s settings, approve it here, then ask:'
                . ' <q>' . self::ASK_CLAUDE . '</q> <button type="button" class="btn btn-secondary btn-sm p202-copy" data-p202-copy="' . self::ASK_CLAUDE . '">Copy</button>'
                . ' <span class="text-secondary">Claude can only reach an install that is on the internet.</span></p>';
        }

        return $html . self::settings($progress['settings'], $base) . '</div>';
    }

    /** @param array<string, mixed> $step */
    private static function step(array $step, string $base): string
    {
        [$label, $why] = self::TODO[$step['id']];
        if (!$step['done']) {
            return '<li><i class="bi bi-circle text-secondary" aria-hidden="true"></i> <span class="visually-hidden">To do: </span><a href="' . self::e($base . $step['page']) . '">'
                . self::e($label) . '</a> <span class="text-secondary">' . self::e($why) . '</span></li>';
        }
        $said = match (true) {
            $step['id'] === 'click' => 'First click recorded',
            $step['id'] !== 'conversion' => $label,
            $step['from'] === SetupProgress::REAL => 'First conversion recorded',
            default => 'Test conversion recorded',
        };

        return '<li><i class="bi bi-check-circle-fill text-success" aria-hidden="true"></i> <span class="visually-hidden">Done: </span>' . self::e($said)
            . (is_string($step['name'] ?? null) && $step['name'] !== '' ? ' <span class="text-secondary">' . self::e($step['name']) . '</span>' : '') . '</li>';
    }

    /** @param array<string, mixed> $settings */
    private static function settings(array $settings, string $base): string
    {
        $host = (string) parse_url($settings['base_url'], PHP_URL_HOST);

        return '<p class="small text-secondary mb-0">Already set for you: links on ' . self::e($host) . ' over ' . strtoupper((string) parse_url($settings['base_url'], PHP_URL_SCHEME))
            . ($settings['timezone'] === null ? '' : ', time zone ' . self::e($settings['timezone']))
            . '. <a href="' . self::e($base . '202-account/account.php#profile') . '">Change</a>'
            . ($settings['https'] ? '' : '<br>Ad platforms expect HTTPS links: install a certificate, then save your tracking domain with https://.') . '</p>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
