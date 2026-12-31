<?php

declare(strict_types=1);

namespace Prosper202\Brief;

use Prosper202\Notifications\SlackWebhook;
use Prosper202\Notifications\TelegramBot;
use Prosper202\Report\Waste\WasteFixes;

/**
 * A weekly brief (WeeklyBrief::read()) as an email, a Slack message, a
 * Telegram message, and plain text. All four say the same parts in the same
 * order; Telegram's leaves out whole parts, least needed first, when the
 * message would be longer than Telegram takes.
 *
 * @phpstan-type Line array{text: string, url: ?string, label: string}
 * @phpstan-type Part array{key: string, title: string, lines: list<Line>}
 */
final class BriefText
{
    public const PAGE = '202-account/weekly-brief.php';
    public const PLACE = 'Account › Weekly brief';

    /** The most characters of a campaign's, page's or version's name a brief says. */
    private const NAME_CHARS = 80;

    /** What Telegram's message goes without first. */
    private const DROPPED_FIRST = ['next', 'look', 'earned', 'lost', 'figures'];

    private const PARTS_NOT_READ = [
        'needs_a_look' => 'Not everything that may need a look could be read; Home lists it.',
        'split_tests' => 'Not every split test could be read; Setup shows each one.',
        'proposals' => 'The changes proposed for you could not be read; ' . self::PROPOSALS_PLACE . ' lists them.',
    ];
    private const PROPOSALS_PLACE = 'Account › Proposed changes';

    /**
     * @param array<string, mixed> $brief WeeklyBrief::read()'s answer
     * @param ?string $installUrl the install's address, ending in a slash; null when it is not known
     * @param ?\Closure(array<string, mixed>): ?string $approve the address that opens one proposed
     *        change; null, or null from it, is the page of all of them
     */
    public function __construct(
        private readonly array $brief,
        private readonly ?string $installUrl = null,
        private readonly ?\Closure $approve = null,
    ) {
    }

    /** A record's name on one line, no longer than a brief shows. */
    public static function name(string $name): string
    {
        $line = WasteFixes::oneLine($name);
        if ($line === '') {
            return '(no name)';
        }

        return mb_strlen($line, 'UTF-8') > self::NAME_CHARS
            ? mb_substr($line, 0, self::NAME_CHARS - 1, 'UTF-8') . '…'
            : $line;
    }

    public function title(): string
    {
        return 'Your week in Prosper202: ' . $this->brief['week']['label'];
    }

    public function plain(): string
    {
        $text = $this->title() . "\n\n" . $this->brief['headline'] . "\n";
        foreach ($this->parts() as $part) {
            $text .= "\n" . $part['title'] . "\n";
            foreach ($part['lines'] as $line) {
                $link = $line['url'] === null ? '' : "\n  " . $line['label'] . ': ' . $line['url'];
                $text .= '- ' . $line['text'] . $link . "\n";
            }
        }

        return $text;
    }

    public function email(): string
    {
        $page = $this->page();

        return $this->plain() . "\n"
            . ($page === null ? '' : 'Read it in Prosper202: ' . $page . "\n")
            . "A link only opens a page: you sign in to approve anything.\n"
            . self::optOut() . "\n";
    }

    /** The Slack body: a form field holding the JSON message. */
    public function slackBody(string $domain): string
    {
        $escape = SlackWebhook::escape(...);
        $text = '*' . $escape($this->title()) . "*\n" . $escape($this->brief['headline']) . "\n";
        foreach ($this->parts() as $part) {
            $text .= "\n*" . $escape($part['title']) . "*\n";
            foreach ($part['lines'] as $line) {
                $text .= '• ' . $escape($line['text'])
                    . ($line['url'] === null ? '' : ' <' . $escape($line['url']) . '|' . $escape($line['label']) . '>')
                    . "\n";
            }
        }
        $page = $this->page();

        return SlackWebhook::body([
            'text' => $text . "\n" . ($page === null ? '' : '<' . $escape($page) . '|Read it in Prosper202>' . "\n")
                . self::optOut(),
            'username' => $domain !== '' ? $domain : 'Prosper202',
        ]);
    }

    public function telegramText(string $domain): string
    {
        $parts = $this->parts();
        $dropped = self::DROPPED_FIRST;
        while (true) {
            $html = $this->telegramHtml($parts);
            $text = TelegramBot::text($html, $domain);
            // One too long comes back cut and without its markup.
            if (str_starts_with($text, $html) || $dropped === []) {
                return $text;
            }
            $key = array_shift($dropped);
            $parts = array_values(array_filter($parts, static fn (array $part): bool => $part['key'] !== $key));
        }
    }

    /** @param list<Part> $parts */
    private function telegramHtml(array $parts): string
    {
        $escape = SlackWebhook::escape(...);
        $html = '<b>' . $escape($this->title()) . "</b>\n" . $escape($this->brief['headline']) . "\n";
        foreach ($parts as $part) {
            $html .= "\n<b>" . $escape($part['title']) . "</b>\n";
            foreach ($part['lines'] as $line) {
                $html .= '• ' . $escape($line['text'])
                    . ($line['url'] === null ? '' : ' ' . TelegramBot::link($line['url'], $line['label'])) . "\n";
            }
        }
        $page = $this->page();

        return $html . "\n" . ($page === null ? '' : TelegramBot::link($page, 'Read it in Prosper202') . "\n")
            . self::optOut();
    }

    /** @return list<Part> the parts that have something to say */
    public function parts(): array
    {
        $brief = $this->brief;
        $soFar = $brief['sales_still_to_come'] ? ' so far' : '';
        $texts = static fn (array $rows): array => array_map(
            static fn (array $row): array => self::line($row['text']),
            $rows
        );
        $figures = array_map(self::figure(...), $brief['figures']);
        $parts = [
            ['key' => 'figures', 'title' => 'Cost and revenue', 'lines' => $figures],
            ['key' => 'earned', 'title' => 'Made the most' . $soFar, 'lines' => $texts($brief['earned_most'])],
            ['key' => 'lost', 'title' => 'Lost the most' . $soFar, 'lines' => $texts($brief['lost_most'])],
            ['key' => 'look', 'title' => 'Needs a look', 'lines' => $this->look()],
            ['key' => 'changes', 'title' => 'Waiting for your approval', 'lines' => $this->changes()],
            ['key' => 'next', 'title' => 'What to do next', 'lines' => array_map(
                static fn (array $step): array => self::line($step['title'] . '. ' . $step['why']),
                $brief['next_steps']
            )],
            ['key' => 'unread', 'title' => 'Left out of this brief', 'lines' => array_map(
                static fn (string $part): array => self::line(self::PARTS_NOT_READ[$part]),
                $brief['not_read']
            )],
        ];

        return array_values(array_filter($parts, static fn (array $part): bool => $part['lines'] !== []));
    }

    /** @return list<Line> */
    private function look(): array
    {
        $lines = array_map(
            fn (array $item): array => self::line(
                ($item['title'] === '' ? '' : rtrim($item['title'], '.') . ': ') . $item['text'],
                $item['page'] === null ? null : $this->url($item['page']),
                (string) $item['page_label']
            ),
            $this->brief['needs_a_look']
        );
        if ($this->brief['more_to_look_at'] > 0) {
            $more = 'And ' . $this->brief['more_to_look_at'] . ' more.';
            $lines[] = self::line($more, $this->url('202-account/'), 'Open Home');
        }

        return $lines;
    }

    /** @return list<Line> */
    private function changes(): array
    {
        $lines = [];
        foreach ($this->brief['changes'] as $change) {
            $url = $change['change_id'] === null || $this->approve === null ? null : ($this->approve)($change);
            $lines[] = self::line($change['text'], $url ?? $this->url($change['page']), 'Look and approve');
        }
        if ($this->brief['more_changes'] > 0) {
            $lines[] = self::line(
                'And ' . $this->brief['more_changes'] . ' more.',
                $this->url(WeeklyBrief::PROPOSED_PAGE),
                'Open ' . self::PROPOSALS_PLACE
            );
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $figure
     * @return Line
     */
    private static function figure(array $figure): array
    {
        $said = [];
        if ($figure['previous_text'] !== null) {
            $said[] = $figure['previous_text'] . ' the week before';
            if ($figure['change'] !== null) {
                $said[] = $figure['change'];
            }
            if ($figure['not_final'] && $figure['metric'] !== 'net') {
                $said[] = 'not final';
            } elseif ($figure['could_be_chance']) {
                $said[] = 'could be chance';
            }
        }

        return self::line($figure['label'] . ': ' . $figure['value_text']
            . ($said === [] ? '' : ' (' . implode(', ', $said) . ')'));
    }

    /** @return Line */
    private static function line(string $text, ?string $url = null, string $label = ''): array
    {
        return ['text' => $text, 'url' => $url, 'label' => $label];
    }

    private function page(): ?string
    {
        return $this->url(self::PAGE);
    }

    private function url(string $page): ?string
    {
        return $this->installUrl === null ? null : $this->installUrl . $page;
    }

    private static function optOut(): string
    {
        return 'To turn this brief off: ' . self::PLACE . '.';
    }
}
