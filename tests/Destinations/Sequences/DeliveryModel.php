<?php

declare(strict_types=1);

namespace Tests\Destinations\Sequences;

use Prosper202\Destinations\DeliveryRows;
use Prosper202\Destinations\DeliveryStatus;
use Prosper202\Destinations\SendResult;
use Prosper202\Destinations\WithheldFor;
use Prosper202\Lifecycle\IllegalTransition;
use Prosper202\Notifications\NotificationOutbox;

/**
 * What 202_destination_deliveries should hold after each operation of its
 * owner: the reference the sequences are compared with. A status moves only
 * as DeliveryStatus::next() lists; the rest is the side facts that travel
 * with a state (documentation/invariants/seq-b-destination-deliveries.md).
 *
 * A row is [user, destination, conv, kind, status, attempts, claim, next, code, error, sent_at, created]:
 * claim is the token of the claim whose send is out, null when none is.
 */
final class DeliveryModel
{
    /** @var array<int, array{user: int, destination: int, conv: ?int, kind: string, status: string, attempts: int, claim: ?int, next: int, code: ?int, error: ?string, sent_at: ?int, created: int}> */
    public array $rows = [];
    /** @param array{user: int, destination: int, conv: ?int, kind: string, status: string, attempts: int, claim: ?int, next: int, code: ?int, error: ?string, sent_at: ?int, created: int} $row */
    public function put(int $id, array $row): void
    {
        $this->rows[$id] = $row;
        ksort($this->rows);
    }

    private function state(int $id): ?DeliveryStatus
    {
        return isset($this->rows[$id]) ? DeliveryStatus::tryFrom($this->rows[$id]['status']) : null;
    }

    /** The row is pending, the account's, and the claim's token is the row's. */
    private function held(int $user, int $id, int $claim): bool
    {
        return $this->state($id) === DeliveryStatus::Pending && $this->rows[$id]['user'] === $user && $this->rows[$id]['claim'] === $claim;
    }

    private function requeue(int $id, int $now): void
    {
        $this->rows[$id] = array_replace($this->rows[$id], ['status' => DeliveryStatus::Pending->value, 'attempts' => 0, 'claim' => null, 'next' => $now, 'code' => null, 'error' => null, 'sent_at' => null]);
    }

    private static function said(string $reason): ?string
    {
        return $reason === '' ? null : DeliveryRows::clip($reason);
    }

    /** $id is the id the server gives the row when it is a new one. */
    public function queue(int $user, int $destination, int $conv, int $now, int $id): int
    {
        foreach ($this->rows as $row) {
            if ($row['destination'] === $destination && $row['conv'] === $conv && $row['kind'] === 'conversion') {
                return 0;
            }
        }
        $this->put($id, ['user' => $user, 'destination' => $destination, 'conv' => $conv, 'kind' => 'conversion',
            'status' => DeliveryStatus::Pending->value, 'attempts' => 0, 'claim' => null, 'next' => $now, 'code' => null, 'error' => null, 'sent_at' => null, 'created' => $now]);

        return 1;
    }

    /** $token is what the real claim wrote: a token is drawn at random, so the model is told it. */
    public function claim(int $user, int $id, int $attempts, int $now, ?int $token): bool
    {
        if ($this->state($id) !== DeliveryStatus::Pending || $this->rows[$id]['user'] !== $user || $this->rows[$id]['attempts'] !== $attempts || $this->rows[$id]['next'] > $now) {
            return false;
        }
        if ($token === null) {
            throw new \LogicException('the model takes a claim the owner did not');
        }
        $this->rows[$id]['attempts'] = $attempts + 1;
        $this->rows[$id]['claim'] = $token;
        $this->rows[$id]['next'] = $now + NotificationOutbox::backoff($attempts + 1);

        return true;
    }

    public function wait(int $user, int $id, int $claim, ?int $code, string $reason, int $until): bool
    {
        if (!$this->held($user, $id, $claim) || $this->rows[$id]['attempts'] < 1) {
            return false;
        }
        $this->rows[$id] = array_replace($this->rows[$id], ['attempts' => $this->rows[$id]['attempts'] - 1, 'claim' => null, 'next' => $until, 'code' => $code, 'error' => self::said($reason)]);

        return true;
    }

    public function retryLater(int $user, int $id, int $claim, ?int $code, string $reason): bool
    {
        if (!$this->held($user, $id, $claim)) {
            return false;
        }
        $this->rows[$id] = array_replace($this->rows[$id], ['claim' => null, 'code' => $code, 'error' => self::said($reason), 'sent_at' => null]);

        return true;
    }

    public function finish(int $user, int $id, DeliveryStatus $to, ?int $claim, ?int $code, string $reason, int $now): bool
    {
        if ($to === DeliveryStatus::Pending) {
            throw new \LogicException('not a way back into the queue');
        }
        $from = $this->state($id);
        if ($from === null || $this->rows[$id]['user'] !== $user || !$from->canMoveTo($to)) {
            return false;
        }
        // What did not deliver is written only by the claim's holder; a delivery is a fact about the platform.
        if ($to !== DeliveryStatus::Sent && $claim !== null && $this->rows[$id]['claim'] !== $claim) {
            return false;
        }
        $this->rows[$id] = array_replace($this->rows[$id], ['status' => $to->value, 'claim' => null, 'code' => $code, 'error' => self::said($reason), 'sent_at' => $to === DeliveryStatus::Sent ? $now : null]);

        return true;
    }

    public function resendOne(int $user, int $destination, int $id, int $now): int
    {
        $from = $this->state($id);
        if ($from === null || !$from->canMoveTo(DeliveryStatus::Pending) || $this->rows[$id]['user'] !== $user
            || $this->rows[$id]['destination'] !== $destination || $this->rows[$id]['kind'] !== 'conversion') {
            return 0;
        }
        $this->requeue($id, $now);

        return 1;
    }

    public function resendAll(int $user, int $destination, DeliveryStatus $from, int $since, int $limit, int $now): int
    {
        if (!$from->canMoveTo(DeliveryStatus::Pending)) {
            throw IllegalTransition::between($from, DeliveryStatus::Pending);
        }
        $n = 0;
        foreach ($this->rows as $id => $row) {
            if ($n < max(1, $limit) && $row['status'] === $from->value && $row['user'] === $user && $row['destination'] === $destination
                && $row['kind'] === 'conversion' && $row['created'] >= $since) {
                $this->requeue($id, $now);
                $n++;
            }
        }

        return $n;
    }

    public function release(int $user, WithheldFor $reason, int $now): int
    {
        $n = 0;
        foreach ($this->rows as $id => $row) {
            if ($row['status'] === DeliveryStatus::Withheld->value && $row['user'] === $user && $row['kind'] === 'conversion' && $row['error'] === $reason->value) {
                $this->requeue($id, $now);
                $n++;
            }
        }

        return $n;
    }

    public function cancelForDeletedDestination(int $user, int $destination): int
    {
        $n = 0;
        foreach ($this->rows as $id => $row) {
            if ($row['user'] === $user && $row['destination'] === $destination && $this->state($id)?->canMoveTo(DeliveryStatus::Cancelled) === true) {
                $this->rows[$id] = array_replace($row, ['status' => DeliveryStatus::Cancelled->value, 'claim' => null, 'error' => DeliveryRows::DESTINATION_DELETED]);
                $n++;
            }
        }

        return $n;
    }

    /** The rows that wait with the destination: unclaimed, due before $until; marked with the operator's answer. */
    public function holdUntil(int $user, int $destination, int $until, ?int $code, string $reason): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row['status'] === DeliveryStatus::Pending->value && $row['user'] === $user && $row['destination'] === $destination && $row['kind'] === 'conversion'
                && $row['claim'] === null && $row['next'] < $until) {
                $this->rows[$id] = array_replace($row, ['next' => $until, 'code' => $code, 'error' => DeliveryRows::clip($reason)]);
            }
        }
    }

    /** Only rows withheld waiting for the operator, and none whose send is out (SEQB-DD-16). */
    public function makeDue(int $user, int $destination, int $now): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row['status'] === DeliveryStatus::Pending->value && $row['user'] === $user && $row['destination'] === $destination && $row['kind'] === 'conversion'
                && $row['claim'] === null && $row['next'] > $now && self::waitsForTheOperator($row['error'])) {
                $this->rows[$id]['next'] = $now;
            }
        }
    }

    /** The column's collation folds case, as LIKE compares it. */
    private static function waitsForTheOperator(?string $error): bool
    {
        return $error !== null && str_starts_with(mb_strtolower($error), mb_strtolower(SendResult::FOR_OPERATOR));
    }
}
