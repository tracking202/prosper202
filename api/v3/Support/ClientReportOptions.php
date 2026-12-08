<?php

declare(strict_types=1);

namespace Api\V3\Support;

use Api\V3\Exception\ValidationException;
use Prosper202\Report\ClientReport\ClientReport;

/**
 * GET /reports/client's own parameters, read strictly: anything malformed is
 * a 422 naming the field, never dropped or defaulted (CLAUDE.md #4).
 *
 *  - goal: cpa or roas; absent, roas when revenue is over a fifth of spend.
 *  - target: in the goal's unit (money per conversion, or a multiple), so it
 *    needs goal.
 *  - client, prepared_by: names printed on the report, up to 100 characters.
 *  - conversion_word: what a conversion is called (leads, sales, trials).
 *  - html: also answer the report as a standalone HTML document.
 */
final class ClientReportOptions
{
    public const array PARAMS = ['goal', 'target', 'client', 'prepared_by', 'conversion_word', 'html'];

    public const int NAME_MAX = 100;
    public const int WORD_MAX = 40;

    /**
     * @param array<string, mixed> $params
     * @return array{goal: string, target: ?float, client: string, prepared_by: string, conversion_word: string, html: bool}
     */
    public static function read(array $params): array
    {
        $goal = self::text($params, 'goal');
        if ($goal !== '' && !in_array($goal, ClientReport::GOALS, true)) {
            throw new ValidationException('Invalid goal', ['goal' => 'One of ' . implode(', ', ClientReport::GOALS)
                . ': cpa judges cost per conversion, roas the return on ad spend']);
        }
        $target = null;
        $targetText = self::text($params, 'target');
        if ($targetText !== '') {
            if (preg_match('/^[0-9]{1,12}(\.[0-9]{1,6})?$/D', $targetText) !== 1 || (float) $targetText <= 0.0) {
                throw new ValidationException('Invalid target', ['target' => 'A number above 0, like 25 or 2.5, with no currency sign']);
            }
            if ($goal === '') {
                throw new ValidationException('target needs a goal', ['target' => 'Name the goal it is in too: goal=cpa for money per'
                    . ' conversion (target=25), goal=roas for a return on ad spend (target=2.5)']);
            }
            $target = (float) $targetText;
        }
        $word = self::text($params, 'conversion_word');
        if ($word !== '' && preg_match('/^\p{L}[\p{L}\' -]{0,' . (self::WORD_MAX - 1) . '}$/uD', $word) !== 1) {
            throw new ValidationException('Invalid conversion_word', ['conversion_word' => 'A word or two of letters, up to '
                . self::WORD_MAX . ' characters, like leads, sales or trials']);
        }

        return [
            'goal' => $goal,
            'target' => $target,
            'client' => self::name($params, 'client'),
            'prepared_by' => self::name($params, 'prepared_by'),
            'conversion_word' => $word,
            'html' => RequestFlag::param($params, 'html', false),
        ];
    }

    /** A name printed on the report: one line of up to NAME_MAX characters. */
    private static function name(array $params, string $field): string
    {
        $name = self::text($params, $field);
        if ($name !== '' && (preg_match('/^[^\p{C}]+$/uD', $name) !== 1 || mb_strlen($name, 'UTF-8') > self::NAME_MAX)) {
            throw new ValidationException('Invalid ' . $field, [$field => 'One line of up to ' . self::NAME_MAX
                . ' characters, without tabs or control characters']);
        }

        return $name;
    }

    /** A parameter as trimmed text; '' when absent. A list or object is refused. */
    private static function text(array $params, string $field): string
    {
        if (!array_key_exists($field, $params) || $params[$field] === null) {
            return '';
        }
        $value = $params[$field];
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw new ValidationException('Invalid ' . $field, [$field => 'Text, given once']);
        }

        return trim($value);
    }
}
