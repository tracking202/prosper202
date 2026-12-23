<?php

declare(strict_types=1);

/**
 * What Setup › Landing Pages and Setup › Redirector show of a split test
 * beside its table: each version's profit per visitor, which one leads, the
 * visitors still needed, and the button that sends everyone to the winner
 * (split_test_winner.php).
 */

/** The message split_test_winner.php left for the page it returned to, once. */
function p202_split_winner_flash(): string
{
    $flash = $_SESSION['p202_split_winner_flash'] ?? null;
    unset($_SESSION['p202_split_winner_flash']);

    return is_array($flash) && is_string($flash[0] ?? null) && is_string($flash[1] ?? null)
        ? p202_flash($flash[0], $flash[1])
        : '';
}

/**
 * A version's profit per visitor as a table cell shows it.
 *
 * @param array<string, mixed> $version an entry of the split test's versions
 */
function p202_split_profit(array $version, ?string $currency): string
{
    $profit = $version['profit_per_visitor'];
    if ($version['visitors'] === 0) {
        return '–';
    }

    return $profit === null || $currency === null
        ? '<span class="text-body-secondary">not known</span>'
        : p202_setup_e(dollar_format((float) $profit, $currency, abs((float) $profit) < 0.1));
}

/**
 * The visitors the test still needs, as a sentence; '' once it is called,
 * when its split cannot be trusted, or for a role that sees no counts.
 *
 * @param array<string, mixed>|null $analysis
 */
function p202_split_needed(?array $analysis): string
{
    $more = $analysis['plan']['more_visitors'] ?? null;
    if ($more === null || $more < 1 || !in_array($analysis['verdict']['kind'], ['running', 'beats_control'], true)) {
        return '';
    }

    return 'About ' . number_format($more) . ' more ' . ($more === 1 ? 'visitor is' : 'visitors are')
        . ' needed to find a ' . rtrim(rtrim(number_format($analysis['plan']['mde'] * 100, 1), '0'), '.') . '% difference in conversion rate.';
}

/**
 * The lines above a split test's table: what the test found (or why it
 * cannot be read), who leads by profit per visitor, and the visitors needed.
 *
 * @param array<string, mixed> $data the split test's answer, as the role sees it
 */
function p202_split_lines(array $data): string
{
    $winner = $data['send_to_winner'];
    $lines = [$data['analysis'] !== null
        ? $data['analysis']['verdict']['summary']
        : ($winner['reason'] ?? implode(' ', $data['problems']))];
    if ($data['analysis'] !== null) {
        $lines[] = p202_split_needed($data['analysis']);
        $lines[] = $data['profit']['summary'];
        if (in_array($data['analysis']['verdict']['kind'], ['winner', 'control'], true)) {
            $lines[] = (string) ($winner['reason'] ?? '');
        }
    }

    return implode('', array_map(
        static fn (string $line): string => '<p class="mb-2">' . p202_setup_e($line) . '</p>',
        array_values(array_filter($lines, static fn (string $line): bool => $line !== ''))
    ));
}

/**
 * The button that sends everyone to the winner, with the weights it changes;
 * '' when there is no winner to send them to. It submits the form $formId
 * (p202_split_winner_form()), which may stand elsewhere on the page.
 *
 * @param array<string, mixed> $data
 */
function p202_split_winner_button(array $data, string $formId): string
{
    $offer = $data['send_to_winner'];
    if (($offer['available'] ?? false) !== true) {
        return '';
    }

    return '<div class="p202-toolbar mt-3 mb-2"><button type="submit" class="btn btn-secondary" form="' . p202_setup_e($formId) . '">'
        . 'Send everyone to ' . p202_setup_e($offer['winner']) . '</button></div>'
        . '<div class="form-text mb-3">' . p202_setup_e(p202_split_weights_sentence($offer)) . '</div>';
}

/** @param array<string, mixed> $offer an available send_to_winner */
function p202_split_weights_sentence(array $offer): string
{
    return 'The weights change: ' . implode(', ', array_map(
        static fn (array $w): string => $w['name'] . ' from ' . $w['from'] . ' to ' . $w['to'],
        array_filter($offer['weights'], static fn (array $w): bool => $w['from'] !== $w['to'])
    )) . '. Nothing is removed, so you can set them back.';
}

/**
 * The form p202_split_winner_button() submits: the winner and the split as
 * this page showed them, which the server compares with what it finds.
 *
 * @param array<string, mixed> $data
 * @param array<string, scalar> $fields which test it is
 */
function p202_split_winner_form(array $data, string $formId, string $action, string $token, array $fields): string
{
    $offer = $data['send_to_winner'];
    if (($offer['available'] ?? false) !== true) {
        return '';
    }
    $fields += ['winner' => $offer['winner_id'] ?? $offer['winner'], 'state' => $offer['state']];
    $inputs = '';
    foreach ($fields as $name => $value) {
        $inputs .= '<input type="hidden" name="' . p202_setup_e($name) . '" value="' . p202_setup_e((string) $value) . '">';
    }

    return '<form method="post" id="' . p202_setup_e($formId) . '" action="' . p202_setup_e($action) . '" data-p202-confirm="'
        . p202_setup_e('Send everyone to ' . $offer['winner'] . '? ' . p202_split_weights_sentence($offer)
            . ' Edits on this page you have not saved are lost.') . '">' . p202_setup_token_field($token) . $inputs . '</form>';
}
