<?php

declare(strict_types=1);

namespace Prosper202\Report\ClientReport;

/**
 * A client report (ClientReport::build()) as a standalone HTML document, to
 * send, print or save as PDF. It carries its own stylesheet, written over
 * elements and data attributes only, so it looks the same opened as a file or
 * framed by the Client Report page, and nothing in it reaches the app's own
 * styles. Every value is escaped.
 */
final class ClientReportHtml
{
    private const string STYLESHEET = <<<'CSS'
        body { margin: 24px; background: #ffffff; color: #1f2328;
          font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
        main { max-width: 760px; }
        h1 { font-size: 20px; font-weight: 600; margin: 0 0 4px; }
        h2 { font-size: 15px; font-weight: 600; margin: 24px 0 8px; }
        p, li { font-size: 14px; line-height: 1.55; margin: 0 0 8px; }
        p[data-role="sub"] { color: #59636e; }
        p[data-role="headline"] { font-size: 18px; line-height: 1.4; font-weight: 600; margin: 16px 0; }
        aside p { border-left: 3px solid #bf8700; padding: 4px 0 4px 10px; }
        table { border-collapse: collapse; width: 100%; }
        th, td { padding: 6px 10px; border-bottom: 1px solid #d1d9e0; font-size: 13px; text-align: right; }
        th:first-child, td:first-child { text-align: left; }
        thead th { font-weight: 600; }
        tbody th { font-weight: 400; }
        td[data-tone="before"], td[data-tone="neutral"], td[data-tone="more"] { color: #59636e; }
        td[data-tone="good"] { color: #1a7f37; }
        td[data-tone="bad"] { color: #cf222e; }
        ol { padding-left: 20px; margin: 0; }
        @media print { body { margin: 0; } }
        CSS;

    /**
     * @param array<string, mixed> $report
     * @param array{client?: string, prepared_by?: string} $people
     */
    public static function document(array $report, array $people = []): string
    {
        return "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . '<title>' . self::e(self::title($report, $people)) . "</title>\n"
            . "<style>\n" . self::STYLESHEET . "\n</style>\n"
            . "</head>\n<body>\n"
            . self::body($report, $people)
            . "\n</body>\n</html>\n";
    }

    /**
     * The report's markup, which document()'s stylesheet dresses.
     *
     * @param array<string, mixed> $report
     * @param array{client?: string, prepared_by?: string} $people
     */
    public static function body(array $report, array $people = []): string
    {
        $e = self::e(...);
        $by = trim((string) ($people['prepared_by'] ?? ''));
        $out = '<main>';
        $out .= '<h1>' . $e(self::title($report, $people)) . '</h1>';
        $sub = [];
        if ($report['compared'] && $report['previous_label'] !== null) {
            $sub[] = 'Compared with ' . $report['previous_label'] . '.';
        }
        if (($report['basis'] ?? '') !== '') {
            $sub[] = $report['basis'];
        }
        if ($by !== '') {
            $sub[] = 'Prepared by ' . $by . '.';
        }
        if ($sub !== []) {
            $out .= '<p data-role="sub">' . $e(implode(' ', $sub)) . '</p>';
        }
        $out .= '<p data-role="headline">' . $e($report['headline']) . '</p>';

        $out .= self::section('What happened', $report['what_happened']);
        $out .= self::section('Why', $report['why']);
        if ($report['worth_knowing'] !== []) {
            $out .= '<aside>' . self::section('Worth knowing', $report['worth_knowing']) . '</aside>';
        }

        $out .= '<h2>Key figures</h2><table><thead><tr>';
        $head = ['', $report['period_label']];
        if ($report['compared']) {
            array_push($head, (string) $report['previous_label'], 'Change');
        }
        foreach ($head as $h) {
            $out .= '<th scope="col">' . $e($h) . '</th>';
        }
        $out .= '</tr></thead><tbody>';
        foreach ($report['figures'] as $figure) {
            $out .= '<tr><th scope="row">' . $e($figure['label']) . '</th><td>' . $e($figure['value_text']) . '</td>';
            if ($report['compared']) {
                $tone = $figure['better'] === true ? 'good' : ($figure['better'] === false ? 'bad' : 'neutral');
                $doubt = $figure['could_be_chance'] ? ' (could be chance)' : '';
                $change = ($figure['change'] ?? '–') . (!empty($figure['not_final']) ? ' (not final)' : $doubt);
                $out .= '<td data-tone="before">' . $e((string) $figure['previous_text']) . '</td>'
                    . '<td data-tone="' . $tone . '">' . $e($change) . '</td>';
            }
            $out .= '</tr>';
        }
        $out .= '</tbody></table>';

        if (count($report['campaigns']) > 1) {
            $roas = $report['goal'] === 'roas';
            $out .= '<h2>By campaign</h2><table><thead><tr>';
            foreach (['Campaign', 'Spend', ucfirst(ClientReport::plural($report['conversion_word'])), $roas ? 'Return' : 'Cost per ' . $report['conversion_word']] as $h) {
                $out .= '<th scope="col">' . $e($h) . '</th>';
            }
            $out .= '</tr></thead><tbody>';
            $money = new ClientReportFormat((string) ($report['currency'] ?? 'USD'));
            foreach ($report['campaigns'] as $row) {
                $out .= '<tr><td>' . $e($row['name']) . '</td>'
                    . '<td>' . $e($money->money($row['total_cost'])) . '</td>'
                    . '<td>' . $e(ClientReportFormat::count($row['total_leads'])) . '</td>'
                    . '<td>' . $e($roas ? ClientReportFormat::times($row['roas']) : $money->money($row['cpa'])) . '</td></tr>';
            }
            if ($report['more_campaigns'] > 0) {
                $out .= '<tr><td colspan="4" data-tone="more">and ' . $e((string) $report['more_campaigns']) . ' more</td></tr>';
            }
            $out .= '</tbody></table>';
        }

        $out .= '<h2>What to do next</h2><ol>';
        foreach ($report['next_steps'] as $step) {
            $out .= '<li><strong>' . $e($step['title']) . '.</strong> ' . $e($step['why']) . '</li>';
        }

        return $out . '</ol></main>';
    }

    /** @param array<string, mixed> $report */
    public static function title(array $report, array $people = []): string
    {
        $client = trim((string) ($people['client'] ?? ''));

        return ($client !== '' ? $client . ': ' : '') . 'Ad performance report, ' . $report['period_label'];
    }

    /** @param list<string> $lines */
    private static function section(string $title, array $lines): string
    {
        if ($lines === []) {
            return '';
        }
        $out = '<h2>' . self::e($title) . '</h2>';
        foreach ($lines as $line) {
            $out .= '<p>' . self::e($line) . '</p>';
        }

        return $out;
    }

    private static function e(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
