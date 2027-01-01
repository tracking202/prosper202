<?php

declare(strict_types=1);

namespace Tests\Brief;

use PHPUnit\Framework\TestCase;
use Prosper202\Brief\BriefText;

final class BriefTextTest extends TestCase
{
    private const URL = 'https://track.example/p202/';

    /**
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function brief(array $with = []): array
    {
        $figure = static fn (string $metric, string $label, string $now, ?string $before, ?string $change): array => [
            'metric' => $metric, 'label' => $label, 'value_text' => $now, 'previous_text' => $before,
            'change' => $change, 'not_final' => false, 'could_be_chance' => false,
        ];

        return $with + [
            'week' => ['from' => '2026-11-30', 'to' => '2026-12-06', 'label' => 'Nov 30 to Dec 6, 2026'],
            'previous_week' => 'Nov 23 to 29, 2026',
            'headline' => 'Conversions up 20%, at $5.00 each.',
            'sales_still_to_come' => false,
            'figures' => [$figure('cost', 'Cost', '$50.00', '$40.00', '+25%'), $figure('net', 'Profit', '$10.00', null, null)],
            'earned_most' => [['text' => 'Search made $20.00: $10.00 spent, $30.00 earned, 3 conversions']],
            'lost_most' => [['text' => 'A <b>&</b> B lost $5.00: $5.00 spent, $0.00 earned, no conversions']],
            'needs_a_look' => [
                ['title' => '', 'text' => 'Two days recorded nothing.', 'page' => null, 'page_label' => null],
                ['title' => 'Search stopped converting.', 'text' => 'No sale for 9 hours.',
                    'page' => '202-account/account.php#alerts', 'page_label' => 'Open your alerts'],
            ],
            'more_to_look_at' => 2,
            'changes' => [
                ['kind' => 'split_test', 'text' => 'The split test on landing page Home has a winner.',
                    'page' => 'tracking202/setup/landing_pages.php?edit_landing_page_id=4&x=1', 'change_id' => null],
                ['kind' => 'proposal', 'text' => 'Proposed with one of your API keys: change campaign 4.',
                    'page' => '202-account/proposed-changes.php', 'change_id' => 'chg_a', 'expires_at' => 9],
            ],
            'more_changes' => 0,
            'next_steps' => [['id' => 'cut', 'title' => 'Cut Social', 'why' => 'It lost money.']],
            'not_read' => ['proposals'],
        ];
    }

    /** @return array{0: string, 1: string, 2: string} email, Slack, Telegram */
    private static function all(BriefText $text): array
    {
        parse_str($text->slackBody('track.example'), $form);
        $slack = json_decode($form['payload'], true, 8, JSON_THROW_ON_ERROR);

        return [$text->email(), $slack['text'], $text->telegramText('track.example')];
    }

    public function testEveryChannelSaysEveryPartInOneOrder(): void
    {
        $approve = static fn (array $change): string => self::URL . $change['page'] . '?link=signed-' . $change['change_id'];
        foreach (self::all(new BriefText(self::brief(), self::URL, $approve)) as $n => $said) {
            $from = 0;
            $lines = ['Your week in Prosper202: Nov 30 to Dec 6, 2026', 'Conversions up 20%', 'Cost and revenue',
                'Cost: $50.00 ($40.00 the week before, +25%)', 'Profit: $10.00', 'Made the most', 'Search made $20.00',
                'Lost the most', 'Needs a look', 'Two days recorded nothing.', 'And 2 more.', 'Waiting for your approval',
                'landing page Home has a winner.', 'change campaign 4.', 'What to do next', 'Cut Social. It lost money.',
                'Left out of this brief', 'could not be read', BriefText::PLACE];
            foreach ($lines as $line) {
                $at = strpos($said, $line, $from);
                self::assertNotFalse($at, "channel $n says '$line' in its place: $said");
                $from = $at;
            }
            self::assertStringContainsString('?link=signed-chg_a', $said);
            self::assertStringContainsString('landing_pages.php?edit_landing_page_id=4&', $said);
            self::assertStringContainsString('Search stopped converting: No sale for 9 hours.', $said);
        }
    }

    public function testANameIsNeverMarkup(): void
    {
        [$email, $slack, $telegram] = self::all(new BriefText(self::brief(), self::URL));
        self::assertStringContainsString('A <b>&</b> B lost', $email);
        self::assertStringContainsString('A &lt;b&gt;&amp;&lt;/b&gt; B lost', $slack);
        self::assertStringContainsString('A &lt;b&gt;&amp;&lt;/b&gt; B lost', $telegram);
    }

    public function testWithoutTheInstallsAddressNothingIsALink(): void
    {
        foreach (self::all(new BriefText(self::brief())) as $said) {
            self::assertDoesNotMatchRegularExpression('#https?://|<a |\|Look#', $said);
            self::assertStringContainsString('landing page Home has a winner.', $said);
        }
    }

    public function testWhileSalesAreStillToComeWinnersAndLosersAreSoFar(): void
    {
        $figure = ['metric' => 'conv', 'label' => 'Conversions', 'value_text' => '4 so far', 'previous_text' => '6',
            'change' => null, 'not_final' => true, 'could_be_chance' => true];
        $text = (new BriefText(self::brief(['sales_still_to_come' => true, 'figures' => [$figure]])))->plain();
        self::assertStringContainsString("Made the most so far\n", $text);
        self::assertStringContainsString("Lost the most so far\n", $text);
        self::assertStringContainsString('Conversions: 4 so far (6 the week before, not final)', $text);
    }

    public function testATelegramMessageTooLongLosesWholePartsAndKeepsTheApprovals(): void
    {
        $long = array_fill(0, 5, ['title' => 'Alert', 'text' => str_repeat('A long problem. ', 60), 'page' => null, 'page_label' => null]);
        $text = new BriefText(self::brief(['needs_a_look' => $long]), self::URL);
        $said = $text->telegramText('track.example');
        self::assertLessThanOrEqual(4096, mb_strlen($said, 'UTF-8'));
        self::assertStringContainsString('<b>Waiting for your approval</b>', $said);
        self::assertStringContainsString('<b>Cost and revenue</b>', $said);
        self::assertStringNotContainsString('Needs a look', $said);
        self::assertStringEndsWith('track.example', rtrim(strip_tags($said)));
        self::assertStringContainsString('Needs a look', $text->plain(), 'the others say it all');
    }

    public function testAPartWithNothingToSayIsNotNamed(): void
    {
        $empty = ['earned_most' => [], 'lost_most' => [], 'needs_a_look' => [], 'more_to_look_at' => 0, 'changes' => [],
            'next_steps' => [], 'not_read' => []];
        self::assertSame(['figures'], array_column((new BriefText(self::brief($empty)))->parts(), 'key'));
    }

    public function testANameIsOneLineOfAtMostEightyCharacters(): void
    {
        self::assertSame('Two lines', BriefText::name("Two\r\n\tlines"));
        self::assertSame('(no name)', BriefText::name(" \n"));
        $cut = BriefText::name(str_repeat('é', 200));
        self::assertSame([80, '…'], [mb_strlen($cut, 'UTF-8'), mb_substr($cut, -1, 1, 'UTF-8')]);
    }
}
