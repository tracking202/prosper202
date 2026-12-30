<?php

declare(strict_types=1);

namespace Tests\Setup;

use PHPUnit\Framework\TestCase;
use Prosper202\Click\AiStepAnswer;
use Prosper202\Setup\ChatGptAdsSource;
use Prosper202\Setup\LandingPageAiStep;
use UnexpectedValueException;

/** The AI ad step's form, stored row, script and answer fields; the database is LandingPageAiStepIntegrationTest's. */
final class LandingPageAiStepTest extends TestCase
{
    private const POST = [
        'ai_step_status' => '1',
        'ai_step_question_1' => ' What are you looking for? ',
        'ai_step_answers_1' => "A gift\r\n\r\n Something for <me> & \"you\" ",
        'ai_step_variable_1' => 'c2',
        'ai_step_question_2' => '',
        'ai_step_answers_2' => '',
        'ai_step_variable_2' => 'c1',
        'ai_step_thanks' => '',
        'ai_step_themes' => "gifts: Gifts: by Friday\ngifts.button:See them\nprice_low: Größe zählt",
    ];
    private const STEP = [
        'status' => 1,
        'questions' => [
            ['ask' => 'What are you looking for?', 'answers' => ['A gift', 'Something for <me> & "you"'], 'variable' => 'c2'],
        ],
        'thanks' => '',
        'themes' => [
            ['theme' => 'gifts', 'part' => '', 'text' => 'Gifts: by Friday'],
            ['theme' => 'gifts', 'part' => 'button', 'text' => 'See them'],
            ['theme' => 'price_low', 'part' => '', 'text' => 'Größe zählt'],
        ],
    ];

    /** @param array<string, mixed> $config */
    private static function row(array $config, mixed $status = '1'): array
    {
        return ['ai_step_status' => $status, 'ai_step_config' => json_encode($config, JSON_THROW_ON_ERROR)];
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        return array_diff_key(self::STEP, ['status' => 1]);
    }

    public function testTheFormsStepIsKeptAsTypedAndShownBackTheSame(): void
    {
        $errors = [];
        self::assertSame(self::STEP, LandingPageAiStep::fromForm(self::POST, $errors));
        self::assertSame([], $errors);
        $again = LandingPageAiStep::fromForm(LandingPageAiStep::formValues(self::STEP), $errors);
        self::assertSame([self::STEP, []], [$again, $errors]);
        self::assertSame(LandingPageAiStep::defaults(), LandingPageAiStep::fromForm([], $errors), 'a post without the fields');
        self::assertSame([], $errors);
        $values = LandingPageAiStep::formValues(self::STEP);
        self::assertSame(['c2', 'c1', 'c3'], [$values['ai_step_variable_1'], $values['ai_step_variable_2'], $values['ai_step_variable_3']]);
    }

    /** @dataProvider refused */
    public function testWhatCannotBeKeptIsRefusedUnderItsField(array $change, string $field, string $says, bool $split = false): void
    {
        $errors = [];
        LandingPageAiStep::fromForm($change + self::POST, $errors, $split);
        self::assertSame([$field], array_keys($errors), json_encode($errors, JSON_THROW_ON_ERROR));
        self::assertStringContainsString($says, $errors[$field]);
    }

    public static function refused(): iterable
    {
        yield 'a switch that is neither' => [['ai_step_status' => '2'], 'ai_step_status', 'on or off'];
        yield 'one answer' => [['ai_step_answers_1' => 'Only'], 'ai_step_answers_1', '2 to 6 answers'];
        yield 'seven answers' => [['ai_step_answers_1' => "a\nb\nc\nd\ne\nf\ng"], 'ai_step_answers_1', '2 to 6 answers'];
        yield 'a long answer' => [['ai_step_answers_1' => "a\n" . str_repeat('é', 61)], 'ai_step_answers_1', 'Line 2: an answer has at most 60'];
        yield 'an answer twice' => [['ai_step_answers_1' => "Gift\nother\ngift"], 'ai_step_answers_1', 'Line 3 is listed twice'];
        yield 'answers with no question' => [['ai_step_question_1' => ' '], 'ai_step_question_1', 'Write the question'];
        yield 'a question of two lines' => [['ai_step_question_1' => "a\nb"], 'ai_step_question_1', 'one line of text'];
        yield 'a list for a question' => [['ai_step_question_1' => ['a']], 'ai_step_question_1', 'one line of text'];
        yield 'a long question' => [['ai_step_question_1' => str_repeat('q', 121)], 'ai_step_question_1', 'at most 120'];
        yield 'no such variable' => [['ai_step_variable_1' => 'c5'], 'ai_step_variable_1', 'C1, C2, C3 or C4'];
        yield 'one variable twice' => [
            ['ai_step_question_2' => 'And?', 'ai_step_answers_2' => "x\ny", 'ai_step_variable_2' => 'c2'],
            'ai_step_variable_2', 'Question 1 is recorded in C2 already',
        ];
        yield 'the split test\'s C4' => [['ai_step_variable_1' => 'c4'], 'ai_step_variable_1', 'split test records', true];
        yield 'a theme in capitals' => [['ai_step_themes' => 'Gifts: x'], 'ai_step_themes', 'Line 1 is not a theme'];
        yield 'a theme of 41' => [['ai_step_themes' => str_repeat('a', 41) . ': x'], 'ai_step_themes', 'Line 1 is not a theme'];
        yield 'a theme with no wording' => [['ai_step_themes' => "a: x\nb:  "], 'ai_step_themes', 'Line 2 is not a theme'];
        yield 'a theme twice' => [['ai_step_themes' => "a: x\na: y"], 'ai_step_themes', 'Line 2: this theme has a wording'];
        yield 'a long wording' => [['ai_step_themes' => 'a: ' . str_repeat('x', 201)], 'ai_step_themes', 'at most 200'];
        yield 'too many wordings' => [
            ['ai_step_themes' => implode("\n", array_map(static fn (int $n): string => "t$n: x", range(1, 41)))],
            'ai_step_themes', 'at most 40 lines',
        ];
        yield 'text that is not UTF-8' => [['ai_step_themes' => "a: x\nb: \xFF"], 'ai_step_themes', 'Line 2 holds characters'];
        yield 'on with nothing to show' => [
            ['ai_step_question_1' => '', 'ai_step_answers_1' => '', 'ai_step_themes' => ''], 'ai_step_question_1', 'before turning this on',
        ];
    }

    public function testC4IsAQuestionsUnlessTheStepAndASplitTestAreBothOn(): void
    {
        $errors = [];
        LandingPageAiStep::fromForm(['ai_step_variable_1' => 'c4'] + self::POST, $errors);
        self::assertSame([], $errors);
        $step = LandingPageAiStep::fromForm(['ai_step_status' => '0', 'ai_step_variable_1' => 'c4'] + self::POST, $errors, true);
        self::assertSame([], $errors);
        self::assertSame('c4', $step['questions'][0]['variable']);
    }

    public function testAStoredRowIsReadExactly(): void
    {
        self::assertSame(self::STEP, LandingPageAiStep::fromRow(self::row(self::config())));
        $bad = [
            'a status of 2' => self::row(self::config(), '2'),
            'not JSON' => ['ai_step_status' => 1, 'ai_step_config' => '{"questions"'],
            'a key more' => self::row(self::config() + ['x' => 1]),
            'questions that are no list' => self::row(['questions' => 'x'] + self::config()),
            'an answer that is a number' => self::row(['questions' => [['ask' => 'a', 'answers' => ['x', 2], 'variable' => 'c1']]] + self::config()),
            'a variable of no click' => self::row(['questions' => [['ask' => 'a', 'answers' => ['x', 'y'], 'variable' => 'c9']]] + self::config()),
            'a fourth question' => self::row(['questions' => array_fill(0, 4, self::STEP['questions'][0])] + self::config()),
            'a wording that is a list' => self::row(['themes' => [['theme' => 'a', 'part' => '', 'text' => ['x']]]] + self::config()),
        ];
        foreach ($bad as $what => $row) {
            try {
                LandingPageAiStep::fromRow($row);
                self::fail($what . ' was read');
            } catch (UnexpectedValueException $e) {
                self::assertStringContainsString('ai_step_', $e->getMessage(), $what);
            }
        }
    }

    /** The URL parameter and theme an ad group's tracking template is written with are the ones the page reads. */
    public function testTheThemeIsTheAdGroupsOwn(): void
    {
        self::assertSame('p202_theme', LandingPageAiStep::THEME_PARAM);
        $longest = str_repeat('a', 38) . '_-';
        $writer = 'Prosper202\\AdPlatforms\\OpenAiAds\\OpenAiAdsCampaigns';
        if (class_exists($writer) && defined($writer . '::THEME_PARAM')) {
            self::assertSame(constant($writer . '::THEME_PARAM'), LandingPageAiStep::THEME_PARAM);
        }
        $errors = [];
        LandingPageAiStep::fromForm(['ai_step_themes' => $longest . ': x'] + self::POST, $errors);
        self::assertSame([], $errors);
        // The template the ChatGPT Ads source gives an ad reads as an AI ad's.
        parse_str(ChatGptAdsSource::TEMPLATE, $utm);
        self::assertSame(['chatgpt', 'paid'], [$utm['utm_source'], $utm['utm_medium']]);
    }

    public function testAnAnswersFieldsAreReadExactly(): void
    {
        $sent = ['proof' => 'p', 'variable' => 'c2', 'answer' => 'A gift'];
        self::assertSame($sent + ['consent' => []], AiStepAnswer::parse($sent));
        self::assertSame(['p202_consent' => ['1']], AiStepAnswer::parse($sent + ['p202_consent' => ['1']])['consent']);
        self::assertSame('fields a page does not send: c1, ?', AiStepAnswer::parse($sent + ['c1' => 'x', 'a b' => 'y']));
        self::assertSame('no proof', AiStepAnswer::parse(['proof' => ['p']] + $sent));
        self::assertSame('no answer', AiStepAnswer::parse(['answer' => ''] + $sent));
        self::assertSame('variable is not one of c1, c2, c3, c4', AiStepAnswer::parse(['variable' => 'keyword'] + $sent));
    }

    /** The shipped block of landing.php under node (ai-step-harness.js). */
    public function testThePageShowsAndAsksOnlyAnAiAdVisitor(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            self::assertFalse(getenv('CI') === 'true', 'node is not on PATH, so the script was not run');
            self::markTestSkipped('node is not on PATH');
        }
        $command = escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/ai-step-harness.js') . ' '
            . escapeshellarg(dirname(__DIR__, 2) . '/tracking202/static/landing.php') . ' 2>&1';
        exec($command, $lines, $status);
        self::assertSame(0, $status, implode("\n", $lines));
        self::assertSame('AI step harness passed', implode("\n", $lines));
    }
}
