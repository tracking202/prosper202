<?php

declare(strict_types=1);

namespace Prosper202\Report\ReviewPlan;

/**
 * A saved review plan as a body: its fields read strictly, every refusal
 * named by its field, nothing defaulted from a value that could not be
 * read (CLAUDE.md #4). The page and the API both read a plan through here.
 *
 * Numbers are JSON numbers; a numeric string is refused, as is a field a
 * check of that kind does not use (a lookback on a page check), so a body
 * says only what the plan does.
 */
final class PlanBody
{
    public const PLAN_KEYS = ['name', 'target_mode', 'target', 'monthly_budget', 'checks'];
    public const CHECK_KEYS = [
        'id', 'check', 'cadence', 'lookback_days', 'skip_recent_days', 'cut_multiple',
        'scale_multiple', 'min_cost', 'min_conversions', 'pace_tolerance_pct',
    ];
    /** Fields only a rows check reads. */
    private const ROWS_ONLY = ['lookback_days', 'skip_recent_days', 'cut_multiple', 'scale_multiple', 'min_cost', 'min_conversions'];

    private const MAX_AMOUNT = 1e9;

    private function __construct()
    {
    }

    /**
     * Errors in a plan's own fields and in each check's values, keyed as
     * the API names them (`checks.2.cadence`). Unknown keys are the
     * caller's to refuse (PayloadKeys), with these beside them.
     *
     * @param array<array-key, mixed> $body
     * @param list<string> $available PlanCatalog::available()
     * @param bool $creating ids are refused: a new plan's checks have none
     * @return array<string, string>
     */
    public static function errors(array $body, array $available, bool $creating): array
    {
        $errors = [];
        $name = $body['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 100) {
            $errors['name'] = 'is required: a name of 1 to 100 characters';
        }
        $mode = $body['target_mode'] ?? null;
        if ($mode !== 'cpa' && $mode !== 'roas') {
            $errors['target_mode'] = 'is required: cpa (the target is a cost per conversion) or roas (a return on ad spend, as a multiple)';
        }
        $target = $body['target'] ?? null;
        if (!self::isNumber($target) || !($target > 0) || $target > self::MAX_AMOUNT) {
            $errors['target'] = 'is required: a number above 0';
        } elseif ($mode === 'roas' && $target > 100) {
            $errors['target'] = 'is a ROAS as a multiple, 100 at most: 3 for 300%';
        } elseif (self::finerThan($target, 5)) {
            $errors['target'] = self::placesMessage(5);
        }
        $budget = $body['monthly_budget'] ?? null;
        if ($budget !== null && (!self::isNumber($budget) || !($budget > 0) || $budget > self::MAX_AMOUNT)) {
            $errors['monthly_budget'] = 'must be a number above 0, or null for none';
        } elseif ($budget !== null && self::finerThan($budget, 2)) {
            $errors['monthly_budget'] = self::placesMessage(2);
        }
        $checks = $body['checks'] ?? null;
        if (!is_array($checks) || !array_is_list($checks) || $checks === []) {
            $errors['checks'] = 'is required: a list of one or more checks';

            return $errors;
        }
        if (count($checks) > count(PlanCatalog::ORDER)) {
            $errors['checks'] = 'holds at most one entry per check (' . count(PlanCatalog::ORDER) . ')';
        }
        $seen = [];
        $ids = [];
        foreach ($checks as $i => $check) {
            if (!is_array($check) || ($check !== [] && array_is_list($check))) {
                continue; // PayloadKeys::listErrors() names it
            }
            $errors += self::checkErrors($check, "checks.$i", $available, $creating, $budget !== null);
            $key = $check['check'] ?? null;
            if (is_string($key)) {
                if (isset($seen[$key])) {
                    $errors["checks.$i.check"] = 'names ' . $key . ' again: a plan runs each check once';
                }
                $seen[$key] = true;
            }
            $id = $check['id'] ?? null;
            if (is_int($id)) {
                if (isset($ids[$id])) {
                    $errors["checks.$i.id"] = 'names check ' . $id . ' again';
                }
                $ids[$id] = true;
            }
        }

        return $errors;
    }

    /**
     * The body as stored values, once errors() found none.
     *
     * @param array<array-key, mixed> $body
     * @return array{name: string, target_mode: string, target: float, monthly_budget: ?float,
     *     checks: list<array<string, mixed>>}
     */
    public static function read(array $body): array
    {
        $checks = [];
        foreach ($body['checks'] as $position => $check) {
            $checks[] = [
                'id' => $check['id'] ?? null,
                'check' => $check['check'],
                'cadence' => $check['cadence'],
                'position' => $position,
                'lookback_days' => $check['lookback_days'] ?? null,
                'skip_recent_days' => $check['skip_recent_days'] ?? null,
                'cut_multiple' => self::floatOrNull($check['cut_multiple'] ?? null),
                'scale_multiple' => self::floatOrNull($check['scale_multiple'] ?? null),
                'min_cost' => self::floatOrNull($check['min_cost'] ?? null),
                'min_conversions' => $check['min_conversions'] ?? null,
                'pace_tolerance_pct' => self::floatOrNull($check['pace_tolerance_pct'] ?? null),
            ];
        }

        return [
            'name' => trim($body['name']),
            'target_mode' => $body['target_mode'],
            'target' => (float) $body['target'],
            'monthly_budget' => self::floatOrNull($body['monthly_budget'] ?? null),
            'checks' => $checks,
        ];
    }

    /**
     * @param array<array-key, mixed> $check
     * @param list<string> $available
     * @return array<string, string>
     */
    private static function checkErrors(array $check, string $at, array $available, bool $creating, bool $hasBudget): array
    {
        $errors = [];
        if (array_key_exists('id', $check) && $check['id'] !== null) {
            if ($creating) {
                $errors["$at.id"] = 'is assigned by the server: leave it out of a new plan';
            } elseif (!is_int($check['id']) || $check['id'] < 1) {
                $errors["$at.id"] = 'must be the id of one of this plan\'s checks, or left out for a new check';
            }
        }
        $key = $check['check'] ?? null;
        if (!is_string($key) || !PlanCatalog::known($key)) {
            $errors["$at.check"] = 'is required: one of ' . implode(', ', array_keys(PlanCatalog::KINDS));

            return $errors;
        }
        if (!in_array($key, $available, true)) {
            $errors["$at.check"] = 'is done on a page this version of Prosper202 does not have: one of ' . implode(', ', $available);

            return $errors;
        }
        $cadence = $check['cadence'] ?? null;
        if (!is_string($cadence) || !Cadence::isCadence($cadence)) {
            $errors["$at.cadence"] = 'is required: one of ' . implode(', ', Cadence::ALL);
        }
        $kind = PlanCatalog::kind($key);
        if ($kind !== PlanCatalog::KIND_ROWS) {
            foreach (self::ROWS_ONLY as $field) {
                if (($check[$field] ?? null) !== null) {
                    $errors["$at.$field"] = 'is read only by a check that flags report rows; ' . $key . ' does not';
                }
            }
        }
        if ($kind !== PlanCatalog::KIND_PACING && ($check['pace_tolerance_pct'] ?? null) !== null) {
            $errors["$at.pace_tolerance_pct"] = 'is read only by the pacing check';
        }
        if ($kind === PlanCatalog::KIND_PACING && !$hasBudget) {
            $errors["$at.check"] = 'pacing needs the plan\'s monthly_budget';
        }
        if ($kind === PlanCatalog::KIND_ROWS) {
            if (($check['scale_multiple'] ?? null) !== null && !PlanCatalog::KINDS[$key]['scale']) {
                $errors["$at.scale_multiple"] = $key . ' flags only rows to cut';
            }
            $errors += self::intField($check, $at, 'lookback_days', 1, 400, 'days to look back');
            $errors += self::intField($check, $at, 'skip_recent_days', 0, 60, 'most recent days to leave out, for sales still to come');
            $errors += self::intField($check, $at, 'min_conversions', 1, 10000, 'conversions a row needs before it is scaled');
            $errors += self::numberField($check, $at, 'cut_multiple', static fn (float $v): bool => $v > 1 && $v <= 10, 'a multiple of the target above 1 and at most 10', 3);
            $errors += self::numberField($check, $at, 'scale_multiple', static fn (float $v): bool => $v > 0 && $v < 1, 'a multiple of the target between 0 and 1', 3);
            $errors += self::numberField($check, $at, 'min_cost', static fn (float $v): bool => $v >= 0 && $v <= self::MAX_AMOUNT, 'the spend a row needs before it is judged, 0 or more', 2);
        }
        if ($kind === PlanCatalog::KIND_PACING) {
            $errors += self::numberField($check, $at, 'pace_tolerance_pct', static fn (float $v): bool => $v > 0 && $v <= 100, 'a percentage above 0 and at most 100', 2);
        }

        return $errors;
    }

    /**
     * @param array<array-key, mixed> $check
     * @return array<string, string>
     */
    private static function intField(array $check, string $at, string $field, int $min, int $max, string $what): array
    {
        $value = $check[$field] ?? null;
        if ($value === null || (is_int($value) && $value >= $min && $value <= $max)) {
            return [];
        }

        return ["$at.$field" => "must be a whole number from $min to $max ($what), or null for the default"];
    }

    /**
     * @param array<array-key, mixed> $check
     * @param callable(float): bool $ok
     * @return array<string, string>
     */
    private static function numberField(
        array $check,
        string $at,
        string $field,
        callable $ok,
        string $what,
        int $places,
    ): array {
        $value = $check[$field] ?? null;
        if ($value === null) {
            return [];
        }
        if (!self::isNumber($value) || !$ok((float) $value)) {
            return ["$at.$field" => "must be $what, or null for the default"];
        }
        if (self::finerThan((float) $value, $places)) {
            return ["$at.$field" => self::placesMessage($places)];
        }

        return [];
    }

    /**
     * Whether the column, which keeps $places decimals, would store another
     * number: 1.0004 as a cut stored as 1.000 makes every run fail, and a
     * target of 0.000001 is stored as 0.
     */
    private static function finerThan(float $value, int $places): bool
    {
        return round($value, $places) != $value;
    }

    private static function placesMessage(int $places): string
    {
        return "keeps $places decimal places at most: round it to $places";
    }

    private static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private static function floatOrNull(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
