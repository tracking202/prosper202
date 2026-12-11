<?php

declare(strict_types=1);

namespace Prosper202\Report\ClientReport;

/**
 * A client report (ClientReport::build()) as plain text, to paste into an
 * email or a document: the title, the headline, what happened, why, what is
 * worth knowing, the key figures, the campaigns and the next steps.
 */
final class ClientReportText
{
    /**
     * @param array<string, mixed> $report
     * @param array{client?: string, prepared_by?: string} $people
     */
    public static function render(array $report, array $people = []): string
    {
        $client = trim((string) ($people['client'] ?? ''));
        $by = trim((string) ($people['prepared_by'] ?? ''));
        $lines = [($client !== '' ? $client . ': ' : '') . 'Ad performance report, ' . $report['period_label']];
        if ($report['compared'] && $report['previous_label'] !== null) {
            $lines[] = 'Compared with ' . $report['previous_label'] . '.';
        }
        if (($report['basis'] ?? '') !== '') {
            $lines[] = $report['basis'];
        }
        if ($by !== '') {
            $lines[] = 'Prepared by ' . $by . '.';
        }
        array_push($lines, '', $report['headline']);
        foreach (['what_happened' => 'What happened', 'why' => 'Why', 'worth_knowing' => 'Worth knowing'] as $key => $title) {
            if ($report[$key] !== []) {
                array_push($lines, '', $title, ...$report[$key]);
            }
        }
        array_push($lines, '', 'Key figures');
        foreach ($report['figures'] as $figure) {
            $line = $figure['label'] . ': ' . $figure['value_text'];
            if ($report['compared'] && $figure['previous_text'] !== null) {
                $line .= ' (' . $figure['previous_text'] . ' before, ' . ($figure['change'] ?? 'n/a')
                    . (!empty($figure['not_final'])
                        ? ', not final'
                        : ($figure['could_be_chance'] ? ', could be chance' : '')) . ')';
            }
            $lines[] = $line;
        }
        if (count($report['campaigns']) > 1) {
            $lines[] = '';
            $lines[] = 'By campaign';
            foreach ($report['campaigns'] as $row) {
                $lines[] = '- ' . $row['text'];
            }
            if ($report['more_campaigns'] > 0) {
                $lines[] = '- and ' . $report['more_campaigns'] . ' more';
            }
        }
        array_push($lines, '', 'What to do next');
        foreach ($report['next_steps'] as $i => $step) {
            $lines[] = ($i + 1) . '. ' . $step['title'] . '. ' . $step['why'];
        }

        return implode("\n", $lines) . "\n";
    }
}
