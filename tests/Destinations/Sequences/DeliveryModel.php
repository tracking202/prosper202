<?php

declare(strict_types=1);

namespace Tests\Destinations\Sequences;

use Prosper202\Destinations\DeliveryRows;
use Prosper202\Destinations\DeliveryStatus;
use Prosper202\Destinations\WithheldFor;
use Prosper202\Lifecycle\IllegalTransition;
use Prosper202\Notifications\NotificationOutbox;

/**
 * What 202_destination_deliveries should hold after each operation of its
 * owner: the reference the sequences are compared with. A status moves only
 * as DeliveryStatus::next() lists; the rest is the side facts that travel
 * with a state (documentation/invariants/seq-b-destination-deliveries.md).
 *
 * A row is [user, destination, conv, kind, status, attempts, next, code, error, sent_at, created].
 */
final class DeliveryModel
{
    /** @var array<int, array{user: int, destination: int, conv: ?int, kind: string, status: string, attempts: int, next: int, code: ?int, error: ?string, sent_at: ?int, created: int}> */
    public array $rows = [];
    /** @param array{user: int, destination: int, conv: ?int, kind: string, status: string, attempts: int, next: int, code: ?int, error: ?string, sent_at: ?int, created: int} $row */
    public function put(int $id, array $row): void
    {
        $this->rows[$id] = $row;
        ksort($this->rows);
    }

    private function state(int $id): ?DeliveryStatus
    {
        return isset($this->rows[$id]) ? DeliveryStatus::tryFrom($this->rows[$id]['status']) : null;
    }

    /** The row is pending, the account's, and its try count is the claim's. */
    private function held(int $user, int $id, int $claimed): bool
    {
        return $this->state($id) === DeliveryStatus::Pending && $this->rows[$id]['user'] === $user && $this->rows[$id]['attempts'] === $claimed;
    }

    private function requeue(int $id, int $now): void
    {
        $this->rows[$id] = array_replace($this->rows[$id], ['status' => DeliveryStatus::Pending->value, 'attempts' => 0, 'next' => $now, 'code' => null, 'error' => null, 'sent_at' => null]);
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
            'status' => DeliveryStatus::Pending->value, 'attempts' => 0, 'next' => $now, 'code' => null, 'error' => null, 'sent_at' => null, 'created' => $now]);

        return 1;
    }

    public function claim(int $user, int $id, int $attempts, int $now): bool
    {
        if (!$this->held($user, $id, $attempts) || $this->rows[$id]['next'] > $now) {
            return false;
        }
        $this->rows[$id]['attempts'] = $attempts + 1;
        $this->rows[$id]['next'] = $now + NotificationOutbox::backoff($attempts + 1);

        return true;
    }

    public function wait(int $user, int $id, int $claimed, ?int $code, string $reason, int $until): bool
    {
        if (!$this->held($user, $id, $claimed)) {
            return false;
        }
        if ($claimed < 1) {
            throw new \RangeException('a try that was never counted cannot be given back');
        }
        $this->rows[$id] = array_replace($this->rows[$id], ['attempts' => $claimed - 1, 'next' => $until, 'code' => $code, 'error' => self::said($reason)]);

        return true;
    }

    public function retryLater(int $user, int $id, int $claimed, ?int $code, string $reason): bool
    {
        if (!$this->held($user, $id, $claimed)) {
            return false;
        }
        $this->rows[$id] = array_replace($this->rows[$id], ['code' => $code, 'error' => self::said($reason), 'sent_at' => null]);

        return true;
    }

    public function finish(int $user, int $id, DeliveryStatus $to, ?int $claimed, ?int $code, string $reason, int $now): bool
    {
        if ($to === DeliveryStatus::Pending) {
            throw new \LogicException('not a way back into the queue');
        }
        $from = $this->state($id);
        if ($from === null || $this->rows[$id]['user'] !== $user || !$from->canMoveTo($to)) {
            return false;
        }
        // What did not deliver is written only by the claim's holder; a delivery is a fact about the platform.
        if ($to !== DeliveryStatus::Sent && $claimed !== null && $this->rows[$id]['attempts'] !== $claimed) {
            return false;
        }
        $this->rows[$id] = array_replace($this->rows[$id], ['status' => $to->value, 'code' => $code, 'error' => self::said($reason), 'sent_at' => $to === DeliveryStatus::Sent ? $now : null]);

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
                $this->rows[$id] = array_replace($row, ['status' => DeliveryStatus::Cancelled->value, 'error' => DeliveryRows::DESTINATION_DELETED]);
                $n++;
            }
        }

        return $n;
    }

    public function holdUntil(int $user, int $destination, int $until): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row['status'] === DeliveryStatus::Pending->value && $row['user'] === $user && $row['destination'] === $destination && $row['kind'] === 'conversion') {
                $this->rows[$id]['next'] = max($row['next'], $until);
            }
        }
    }

    public function makeDue(int $user, int $destination, int $now): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row['status'] === DeliveryStatus::Pending->value && $row['user'] === $user && $row['destination'] === $destination && $row['kind'] === 'conversion') {
                $this->rows[$id]['next'] = min($row['next'], $now);
            }
        }
    }
}
