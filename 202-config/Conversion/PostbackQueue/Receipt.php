<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackQueue;

use Prosper202\Conversion\Ledger\Amount;
use Prosper202\Conversion\Ledger\AmountOutOfRange;
use Prosper202\Conversion\Ledger\ConfirmedBy;
use Prosper202\Conversion\Ledger\MatchMethod;
use Prosper202\Identity\ClickIdentity;
use Prosper202\Identity\RequestSignals;

/**
 * A server postback that passed every check its endpoint makes: the arguments
 * p202RecordConversion() is owed, and the signed customer id the click is
 * linked to afterwards. Built only for a request whose answer does not depend
 * on what the writer finds; any other is null and is recorded before it is
 * answered.
 */
final class Receipt
{
    /** pb.php and gpb.php. A payment platform's adapter needs the writer's verdict, and a pixel has its own answer. */
    public const ENDPOINTS = ['pb', 'gpb'];

    private const LOG_FIELDS = [
        'click_id', 'user_id', 'conv_time', 'ip', 'pixel_type', 'user_agent', 'click_payout', 'source',
        'once_per_click', 'once_per_click_strict', 'notify_traffic_source',
    ];

    /**
     * @param array<string, scalar> $log
     * @param array<string, mixed> $customer
     * @param list<array<string, mixed>> $items
     * @param array<string, string> $identity what ClickIdentity::customerOnly() reads
     */
    private function __construct(
        public readonly array $log,
        public readonly MatchMethod $matchedBy,
        public readonly string $clickCpa,
        public readonly bool $usePixelPayout,
        public readonly string $clickPayout,
        public readonly string $transactionId,
        public readonly array $customer,
        public readonly array $items,
        public readonly array $identity,
        public readonly ConfirmedBy $confirmedBy,
    ) {
    }

    /**
     * @param array<string, mixed> $log p202RecordConversion()'s first argument
     * @param array<string, mixed> $customer
     * @param array<array-key, mixed> $items
     * @param array<array-key, mixed> $request
     */
    public static function of(
        array $log,
        MatchMethod $matchedBy,
        string $clickCpa,
        bool $usePixelPayout,
        string $clickPayout,
        string $transactionId,
        array $customer,
        array $items,
        array $request,
    ): ?self {
        $confirmedBy = ConfirmedBy::fromData($log);
        unset($log[ConfirmedBy::COLUMN]);
        // A reversal is answered with what it reversed or why it could not. A refusal
        // of consent is stored before the sender is told it was heard. An event, or a
        // PurLink's own offer, is decided by the writer.
        foreach ($log as $field => $value) {
            if (!in_array($field, self::LOG_FIELDS, true) && $value !== null && $value !== '' && $value !== false) {
                return null;
            }
        }
        $transactionId = trim($transactionId);
        if (
            (int) ($log['click_id'] ?? 0) <= 0 || (int) ($log['user_id'] ?? 0) <= 0 || (int) ($log['conv_time'] ?? 0) <= 0
            || !is_bool($log['once_per_click'] ?? null) || $log['once_per_click'] !== ($transactionId === '')
        ) {
            // Without an id and without once_per_click, a second try could not be told from a second sale.
            return null;
        }
        if ($usePixelPayout) {
            try {
                $units = Amount::checkedForColumn(
                    Amount::toUnits($clickPayout !== '' ? $clickPayout : (string) ($log['click_payout'] ?? '0')),
                    'payout'
                );
            } catch (AmountOutOfRange | \InvalidArgumentException) {
                return null;
            }
            // A negative amount may be a reversal of the sale it names.
            if ($units < 0) {
                return null;
            }
        }
        $identity = [];
        foreach ([...ClickIdentity::CUSTOMER_KEYS, RequestSignals::CONSENT_PARAM] as $name) {
            if (is_string($request[$name] ?? null)) {
                $identity[$name] = $request[$name];
            }
        }

        return new self(
            array_intersect_key($log, array_flip(self::LOG_FIELDS)),
            $matchedBy,
            $clickCpa,
            $usePixelPayout,
            $clickPayout,
            $transactionId,
            $customer,
            array_values($items),
            $identity,
            $confirmedBy
        );
    }

    /** Null when a value cannot be kept whole (bytes that are not UTF-8). */
    public function encode(): ?string
    {
        $json = json_encode([
            'log' => $this->log,
            'matched_by' => $this->matchedBy->value,
            'click_cpa' => $this->clickCpa,
            'use_pixel_payout' => $this->usePixelPayout,
            'click_payout' => $this->clickPayout,
            'transaction_id' => $this->transactionId,
            'customer' => $this->customer,
            'items' => $this->items,
            'identity' => $this->identity,
            'confirmed_by' => $this->confirmedBy->value,
        ], JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? null : $json;
    }

    /** @throws UnreadableReceipt */
    public static function decode(?string $json): self
    {
        $kept = $json === null ? null : json_decode($json, true);
        $matchedBy = is_array($kept) ? MatchMethod::tryFrom((string) ($kept['matched_by'] ?? '')) : null;
        if (!is_array($kept) || $matchedBy === null || !is_bool($kept['use_pixel_payout'] ?? null)) {
            throw new UnreadableReceipt('What was kept of the request cannot be read.');
        }
        $confirmedBy = is_string($kept['confirmed_by'] ?? null) ? ConfirmedBy::tryFrom($kept['confirmed_by']) : null;
        if ($confirmedBy === null) {
            throw new UnreadableReceipt('What was kept of the request does not say what proved it.');
        }
        foreach (['log', 'customer', 'items', 'identity'] as $part) {
            if (!is_array($kept[$part] ?? null)) {
                throw new UnreadableReceipt('What was kept of the request has no ' . $part . '.');
            }
        }
        foreach (['click_cpa', 'click_payout', 'transaction_id'] as $part) {
            if (!is_string($kept[$part] ?? null)) {
                throw new UnreadableReceipt('What was kept of the request has no ' . $part . '.');
            }
        }

        return new self(
            $kept['log'],
            $matchedBy,
            $kept['click_cpa'],
            $kept['use_pixel_payout'],
            $kept['click_payout'],
            $kept['transaction_id'],
            $kept['customer'],
            array_values($kept['items']),
            $kept['identity'],
            $confirmedBy
        );
    }

    public function clickId(): int
    {
        return (int) $this->log['click_id'];
    }

    public function userId(): int
    {
        return (int) $this->log['user_id'];
    }
}
