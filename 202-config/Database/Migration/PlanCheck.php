<?php

declare(strict_types=1);

namespace Prosper202\Database\Migration;

use Prosper202\Database\Connection;
use Prosper202\Database\Exceptions\QueryException;

/**
 * A plan against the database it is run on: before, whether it may run there, and after, whether what it said is so.
 */
final class PlanCheck
{
    private function __construct()
    {
    }

    /**
     * The plan an upgrade follows, made again here: $shown was kept outside,
     * and its statements and words are not run or trusted, only compared.
     * Asked with the upgrade lock held, so that no other upgrade moves what
     * was read.
     *
     * @throws PlanRefused when it is not the plan that was shown, or may not run
     * @throws UnreadableSchema
     */
    public static function confirmed(Plan $shown, \mysqli $db, Target $code): Plan
    {
        $live = LiveSchema::read($db);
        $stale = $shown->staleness($live, $code);
        if ($stale !== null) {
            throw new PlanRefused('the plan is out of date: ' . $stale . '. Make a new one');
        }
        $plan = Planner::plan($live, $code);
        if ($plan->id() !== $shown->id()) {
            throw new PlanRefused('the plan is not the one this database and this code give. Make a new one');
        }
        if (!$plan->mayRun() && $plan->state !== State::Current) {
            throw new PlanRefused($plan->blockers === [] ? 'the plan says nothing may run: ' . $plan->why
                : 'the plan names what is in the way: ' . implode(' ', $plan->blockers));
        }

        return $plan;
    }

    /**
     * What the plan says and the database does not show, in words; none when
     * the upgrade did all of it.
     *
     * @return list<string>
     * @throws UnreadableSchema
     */
    public static function unmet(Plan $plan, \mysqli $db): array
    {
        $unmet = $plan->unfinished(LiveSchema::read($db));
        foreach ($plan->operations as $operation) {
            if ($operation->remaining === null) {
                continue;
            }
            $rows = self::count($db, $operation->remaining);
            if ($rows === null) {
                $unmet[] = $operation->id . ': what it left could not be counted';
            } elseif ($rows !== 0) {
                $unmet[] = $operation->id . ': ' . $rows . ' rows are left to do';
            }
        }

        return $unmet;
    }

    /** Null when it could not be counted. */
    private static function count(\mysqli $db, string $sql): ?int
    {
        try {
            $conn = new Connection($db);
            $row = $conn->fetchOne($conn->prepareWrite($sql));
        } catch (\mysqli_sql_exception | QueryException) {
            return null;
        }
        $counted = $row === null ? null : array_values($row)[0] ?? null;

        return is_numeric($counted) ? (int) $counted : null;
    }
}
