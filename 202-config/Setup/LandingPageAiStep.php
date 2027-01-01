<?php

declare(strict_types=1);

namespace Prosper202\Setup;

use JsonException;
use Prosper202\Database\Connection;
use Prosper202\Database\Schema\TableRegistry;
use UnexpectedValueException;

/**
 * What a landing page shows a visitor from an AI ad (ChatGPT Ads and the
 * like), kept in 202_landing_page_ai_steps, one row per page: up to three
 * short questions, each answer recorded in one of the click's C1-C4
 * (Prosper202\Click\AiStepAnswer), and the page's wording for each ad theme.
 * OpenAI reports no search terms, so the answers say what the visitor wants.
 *
 * The page's URL names a theme (THEME_PARAM, which an ad group's tracking
 * template sets); the wording is always the owner's, and a theme the owner
 * wrote nothing for leaves the page's own. Setup › Landing Pages saves it and
 * tracking202/static/landing.php shows it.
 *
 * @phpstan-type Question array{ask: string, answers: list<string>, variable: string}
 * @phpstan-type Wording array{theme: string, part: string, text: string}
 * @phpstan-type Step array{status: int, questions: list<Question>, thanks: string, themes: list<Wording>}
 */
final class LandingPageAiStep
{
    /** The URL parameter that names the ad group's theme. */
    public const THEME_PARAM = 'p202_theme';
    /** A theme, or the part of the page a wording is for. */
    private const KEY = '[a-z0-9_-]{1,40}';

    public const MAX_QUESTIONS = 3;
    public const MAX_ANSWERS = 6;
    public const MAX_WORDINGS = 40;
    public const QUESTION_MAX = 120;
    public const ANSWER_MAX = 60;
    public const WORDING_MAX = 200;
    public const VARIABLES = ['c1' => 'C1', 'c2' => 'C2', 'c3' => 'C3', 'c4' => 'C4'];
    private const THANKS = 'Thanks, that helps.';

    /**
     * utm_source values that name an AI assistant. ChatGPT also adds
     * utm_source=chatgpt.com to links in its ordinary answers, so the visit
     * is an ad's only with a paid utm_medium beside it (PAID_MEDIUM).
     */
    private const AI_SOURCES = [
        'chatgpt', 'chatgpt.com', 'openai', 'openai.com', 'copilot', 'copilot.microsoft.com', 'perplexity',
        'perplexity.ai', 'gemini', 'gemini.google.com', 'grok', 'grok.com',
    ];
    /** A JavaScript pattern too, matched without regard to case. */
    private const PAID_MEDIUM = \Prosper202\Click\ChatGptVisit::PAID_MEDIUM;

    /**
     * The crawler that reviews ChatGPT ads' landing pages
     * (https://developers.openai.com/api/docs/bots). It is shown what the
     * ad's visitors are, whichever URL it opens.
     */
    private const AD_REVIEWER = 'OAI-AdsBot';

    public function __construct(private readonly Connection $conn)
    {
    }

    /** @return Step what a page with no row has */
    public static function defaults(): array
    {
        return ['status' => 0, 'questions' => [], 'thanks' => self::THANKS, 'themes' => []];
    }

    /**
     * The step the landing page form posts: ai_step_status (0 or 1), for each
     * question n ai_step_question_n, ai_step_answers_n (one a line) and
     * ai_step_variable_n, then ai_step_thanks, and ai_step_themes, one
     * "theme: wording" or "theme.part: wording" a line. What cannot be kept
     * as sent is refused in $errors under its field, never cut or dropped.
     * $splitTest says a split test runs on the page: its variant is the
     * click's C4, so no question can use it.
     *
     * @param array<string, mixed> $post
     * @param array<string, string> $errors
     * @return Step
     */
    public static function fromForm(array $post, array &$errors, bool $splitTest = false): array
    {
        $step = self::defaults();
        $status = $post['ai_step_status'] ?? '0';
        if (in_array($status, ['1', 'on'], true)) {
            $step['status'] = 1;
        } elseif ($status !== '0' && $status !== '') {
            $errors['ai_step_status'] = 'Turn the step for AI ad visitors on or off.';
        }
        $used = [];
        for ($n = 1; $n <= self::MAX_QUESTIONS; $n++) {
            $question = self::questionFromForm($post, $n, $errors);
            if ($question === null) {
                continue;
            }
            $variable = $question['variable'];
            if (isset($used[$variable])) {
                $errors['ai_step_variable_' . $n] = 'Question ' . $used[$variable] . ' is recorded in '
                    . self::VARIABLES[$variable] . ' already. Choose another.';
            } elseif ($variable === 'c4' && $splitTest && $step['status'] === 1) {
                $errors['ai_step_variable_' . $n] = 'This page\'s split test records its variant in C4. Choose another.';
            }
            $used[$variable] = $n;
            $step['questions'][] = $question;
        }
        $step['thanks'] = self::text($post, 'ai_step_thanks', 'The thank-you line', self::QUESTION_MAX, $errors, self::THANKS);
        $step['themes'] = self::themesFromForm($post, $errors);
        if ($step['status'] === 1 && $step['questions'] === [] && $step['themes'] === []) {
            $errors['ai_step_question_1'] ??= 'Write a question, or wording for a theme, before turning this on.';
        }

        return $step;
    }

    /**
     * Question $n, or null when its question and answers are both empty.
     *
     * @param array<string, mixed> $post
     * @param array<string, string> $errors
     * @return Question|null
     */
    private static function questionFromForm(array $post, int $n, array &$errors): ?array
    {
        $ask = self::text($post, 'ai_step_question_' . $n, 'A question', self::QUESTION_MAX, $errors);
        $answers = [];
        $problems = [];
        $seen = [];
        foreach (self::lines($post, 'ai_step_answers_' . $n, $errors) as $at => $line) {
            $folded = mb_strtolower($line, 'UTF-8');
            if (mb_strlen($line, 'UTF-8') > self::ANSWER_MAX) {
                $problems[] = $at . ': an answer has at most ' . self::ANSWER_MAX . ' characters.';
            } elseif (isset($seen[$folded])) {
                $problems[] = $at . ' is listed twice.';
            }
            $seen[$folded] = true;
            $answers[] = $line;
        }
        if ($ask === '' && $answers === []) {
            return null;
        }
        if ($ask === '') {
            $errors['ai_step_question_' . $n] ??= 'Write the question these answers are for.';
        }
        if ($problems === [] && (count($answers) < 2 || count($answers) > self::MAX_ANSWERS)) {
            $problems[] = 'A question needs 2 to ' . self::MAX_ANSWERS . ' answers.';
        }
        if ($problems !== []) {
            $errors['ai_step_answers_' . $n] ??= implode(' ', $problems);
        }
        $variable = $post['ai_step_variable_' . $n] ?? 'c' . $n;
        if (!is_string($variable) || !isset(self::VARIABLES[$variable])) {
            $errors['ai_step_variable_' . $n] = 'Record the answer in C1, C2, C3 or C4.';
            $variable = 'c' . $n;
        }

        return ['ask' => $ask, 'answers' => $answers, 'variable' => $variable];
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, string> $errors
     * @return list<Wording>
     */
    private static function themesFromForm(array $post, array &$errors): array
    {
        $themes = [];
        $problems = [];
        $seen = [];
        foreach (self::lines($post, 'ai_step_themes', $errors) as $at => $line) {
            if (preg_match('/\A(' . self::KEY . ')(?:\.(' . self::KEY . '))?[ \t]*:[ \t]*(\S.*)\z/Du', $line, $m) !== 1) {
                $problems[] = $at . ' is not a theme, a colon and its wording. A theme is 1 to 40 lowercase letters,'
                    . ' digits, - or _, as the ad group names it.';
                continue;
            }
            if (mb_strlen($m[3], 'UTF-8') > self::WORDING_MAX) {
                $problems[] = $at . ': a wording has at most ' . self::WORDING_MAX . ' characters.';
                continue;
            }
            if (isset($seen[$m[1] . '.' . $m[2]])) {
                $problems[] = $at . ': this theme has a wording for that part already.';
                continue;
            }
            $seen[$m[1] . '.' . $m[2]] = true;
            $themes[] = ['theme' => $m[1], 'part' => $m[2], 'text' => $m[3]];
        }
        if ($problems === [] && count($themes) > self::MAX_WORDINGS) {
            $problems[] = 'A page has at most ' . self::MAX_WORDINGS . ' lines of wording.';
        }
        if ($problems !== []) {
            $errors['ai_step_themes'] ??= implode(' ', $problems);
        }

        return $themes;
    }

    /**
     * One line of text, trimmed; '' when it is absent or refused.
     *
     * @param array<string, mixed> $post
     * @param array<string, string> $errors
     */
    private static function text(
        array $post,
        string $field,
        string $what,
        int $max,
        array &$errors,
        string $absent = ''
    ): string {
        $value = $post[$field] ?? $absent;
        $value = is_string($value) ? trim($value) : null;
        if ($value === null || !self::isLine($value)) {
            $errors[$field] = $what . ' is one line of text.';

            return '';
        }
        if (mb_strlen($value, 'UTF-8') > $max) {
            $errors[$field] = $what . ' has at most ' . $max . ' characters.';
        }

        return $value;
    }

    /**
     * A field's lines, trimmed, without the empty ones, each under the words
     * an error names it by.
     *
     * @param array<string, mixed> $post
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    private static function lines(array $post, string $field, array &$errors): array
    {
        $text = $post[$field] ?? '';
        $lines = is_string($text) ? preg_split('/\r\n|\r|\n/', $text) : false;
        if ($lines === false) {
            $errors[$field] = 'Write this as text, one entry a line.';

            return [];
        }
        $found = [];
        foreach ($lines as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!self::isLine($line)) {
                $errors[$field] = 'Line ' . ($index + 1) . ' holds characters that are not text.';

                return [];
            }
            $found['Line ' . ($index + 1)] = $line;
        }

        return $found;
    }

    private static function isLine(string $value): bool
    {
        return preg_match('/\A[^\x00-\x1F\x7F]*\z/Du', $value) === 1;
    }

    /**
     * The step as the form shows it, by field.
     *
     * @param Step $step
     * @return array<string, string>
     */
    public static function formValues(array $step): array
    {
        $values = [
            'ai_step_status' => (string) $step['status'],
            'ai_step_thanks' => $step['thanks'],
            'ai_step_themes' => implode("\n", array_map(
                static fn (array $w): string => $w['theme'] . ($w['part'] === '' ? '' : '.' . $w['part']) . ': ' . $w['text'],
                $step['themes']
            )),
        ];
        for ($n = 1; $n <= self::MAX_QUESTIONS; $n++) {
            $question = $step['questions'][$n - 1] ?? null;
            $values['ai_step_question_' . $n] = $question['ask'] ?? '';
            $values['ai_step_answers_' . $n] = implode("\n", $question['answers'] ?? []);
            $values['ai_step_variable_' . $n] = $question['variable'] ?? '';
        }
        // A question left empty is offered a variable no other one uses.
        for ($n = 1; $n <= self::MAX_QUESTIONS; $n++) {
            if ($values['ai_step_variable_' . $n] === '') {
                $taken = array_map(static fn (int $i): string => $values['ai_step_variable_' . $i], range(1, self::MAX_QUESTIONS));
                $values['ai_step_variable_' . $n] = array_values(array_diff(array_keys(self::VARIABLES), $taken))[0];
            }
        }

        return $values;
    }

    /**
     * The page's step, when the page is the user's; null when it has none
     * (or is another account's). A stored row that does not read is an
     * UnexpectedValueException, not "no step".
     *
     * @return Step|null
     */
    public function load(int $userId, int $landingPageId): ?array
    {
        $stmt = $this->conn->prepareRead(
            'SELECT st.ai_step_status, st.ai_step_config
               FROM ' . TableRegistry::LANDING_PAGE_AI_STEPS . ' AS st
               JOIN 202_landing_pages AS lp ON lp.landing_page_id = st.landing_page_id AND lp.user_id = st.user_id
              WHERE st.landing_page_id = ? AND st.user_id = ?
              LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$landingPageId, $userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row === null ? null : self::fromRow($row);
    }

    /**
     * What the landing page script is given for a page by its public id
     * (lpip): the running step, and whether this request alone shows an AI ad
     * visitor ('known': the tracker it names is on the account's ChatGPT Ads
     * source, or it is OpenAI's ad reviewer). The script reads the rest from
     * the page's URL. Null when the page has no step on. A page without one
     * costs a single read by index.
     *
     * @param array<string, mixed> $server
     * @return array{known: bool, sources: list<string>, paidMedium: string, themeParam: string, questions: list<Question>, thanks: string, themes: list<Wording>}|null
     */
    public function forPage(int $publicId, ?int $trackerPublicId, array $server): ?array
    {
        if ($publicId < 1) {
            return null;
        }
        // The first page with the public id, as every click-path read of a page takes.
        // The table by its name, so the account-scope scan reads the join (AccountScopedJoinTest).
        $stmt = $this->conn->prepareRead(
            'SELECT lp.user_id, st.ai_step_status, st.ai_step_config
               FROM 202_landing_pages AS lp
               LEFT JOIN 202_landing_page_ai_steps AS st
                      ON st.landing_page_id = lp.landing_page_id AND st.user_id = lp.user_id
              WHERE lp.landing_page_id_public = ?
              ORDER BY lp.landing_page_id
              LIMIT 1'
        );
        $this->conn->bind($stmt, 'i', [$publicId]);
        $row = $this->conn->fetchOne($stmt);
        if ($row === null || $row['ai_step_status'] === null) {
            return null;
        }
        $step = self::fromRow($row);
        if ($step['status'] !== 1) {
            return null;
        }
        $agent = $server['HTTP_USER_AGENT'] ?? '';

        return [
            'known' => (is_string($agent) && stripos($agent, self::AD_REVIEWER) !== false)
                || $this->trackerIsOnChatGptAds((int) $row['user_id'], $trackerPublicId),
            'sources' => self::AI_SOURCES,
            'paidMedium' => self::PAID_MEDIUM,
            'themeParam' => self::THEME_PARAM,
            'questions' => $step['questions'],
            'thanks' => $step['thanks'],
            'themes' => $step['themes'],
        ];
    }

    private function trackerIsOnChatGptAds(int $userId, ?int $trackerPublicId): bool
    {
        if ($trackerPublicId === null || $trackerPublicId < 1) {
            return false;
        }
        $stmt = $this->conn->prepareRead(
            'SELECT ppc_account_id FROM 202_trackers WHERE tracker_id_public = ? AND user_id = ? ORDER BY tracker_id LIMIT 1'
        );
        $this->conn->bind($stmt, 'ii', [$trackerPublicId, $userId]);
        $row = $this->conn->fetchOne($stmt);

        return $row !== null
            && (new ChatGptAdsSource($this->conn))->isAccountOnSource($userId, (int) $row['ppc_account_id']);
    }

    /**
     * A stored row, read exactly: anything save() does not write names its column.
     *
     * @param array<string, mixed> $row
     * @return Step
     */
    public static function fromRow(array $row): array
    {
        $status = $row['ai_step_status'] ?? null;
        if (!in_array($status, [0, 1, '0', '1'], true)) {
            throw new UnexpectedValueException('The stored AI ad step\'s ai_step_status is not 0 or 1');
        }
        try {
            $config = json_decode((string) ($row['ai_step_config'] ?? ''), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedValueException('The stored AI ad step\'s ai_step_config is not JSON: ' . $e->getMessage(), 0, $e);
        }
        // The form's own rules, asked of the stored values.
        $errors = [];
        $step = null;
        if (
            is_array($config) && array_keys($config) === ['questions', 'thanks', 'themes']
            && self::isListOf($config['questions'], ['ask', 'answers', 'variable'], self::MAX_QUESTIONS)
            && self::isListOf($config['themes'], ['theme', 'part', 'text'], self::MAX_WORDINGS)
        ) {
            $step = ['status' => (int) $status] + $config;
            $step = self::fromForm(self::formValues($step), $errors);
        }
        if ($step === null || $errors !== [] || $step !== ['status' => (int) $status] + $config) {
            throw new UnexpectedValueException('The stored AI ad step\'s ai_step_config is not a step the form saves');
        }

        return $step;
    }

    /**
     * Whether $list is a list of at most $max records with exactly $keys,
     * each text, but a question's answers a list of texts.
     *
     * @param list<string> $keys
     */
    private static function isListOf(mixed $list, array $keys, int $max): bool
    {
        if (!is_array($list) || !array_is_list($list) || count($list) > $max) {
            return false;
        }
        foreach ($list as $record) {
            if (!is_array($record) || array_keys($record) !== $keys) {
                return false;
            }
            foreach ($record as $key => $value) {
                $texts = $key === 'answers' ? $value : [$value];
                if (!is_array($texts) || !array_is_list($texts) || array_filter($texts, 'is_string') !== $texts) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Store the page's step, for a page of the user's only: the row is
     * selected from 202_landing_pages under the user's id, so another
     * account's page id writes nothing. The defaults make no row, and empty
     * one that is there.
     *
     * @param Step $step
     */
    public function save(int $userId, int $landingPageId, array $step): void
    {
        try {
            $config = json_encode(
                ['questions' => $step['questions'], 'thanks' => $step['thanks'], 'themes' => $step['themes']],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException $e) {
            throw new UnexpectedValueException('The AI ad step could not be encoded', 0, $e);
        }
        $status = $step['status'] === 1 ? 1 : 0;
        if ($step === self::defaults()) {
            $stmt = $this->conn->prepareWrite(
                'UPDATE ' . TableRegistry::LANDING_PAGE_AI_STEPS . '
                    SET ai_step_status = 0, ai_step_config = ?
                  WHERE landing_page_id = ? AND user_id = ?'
            );
            $this->conn->bind($stmt, 'sii', [$config, $landingPageId, $userId]);
            $this->conn->executeUpdate($stmt);

            return;
        }
        $stmt = $this->conn->prepareWrite(
            'INSERT INTO ' . TableRegistry::LANDING_PAGE_AI_STEPS . '
                    (landing_page_id, user_id, ai_step_status, ai_step_config)
             SELECT lp.landing_page_id, lp.user_id, ?, ?
               FROM 202_landing_pages AS lp
              WHERE lp.landing_page_id = ? AND lp.user_id = ?
             ON DUPLICATE KEY UPDATE
                    user_id = VALUES(user_id),
                    ai_step_status = VALUES(ai_step_status),
                    ai_step_config = VALUES(ai_step_config)'
        );
        $this->conn->bind($stmt, 'isii', [$status, $config, $landingPageId, $userId]);
        $this->conn->executeUpdate($stmt);
    }
}
