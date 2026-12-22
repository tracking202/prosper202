<?php

declare(strict_types=1);

namespace Prosper202\Setup\TrackingCheck;

use Prosper202\Conversion\UnfilledPlaceholder;

/**
 * A postback or pixel URL as an operator pasted it into a network, read so a
 * tracking check can call this install's own endpoint the way the network
 * would. The URL is never requested as given: its host is only compared and
 * named, and the request is made from the parameters the endpoints match,
 * value and authenticate a conversion by. The rest is named, not sent.
 */
final class TestUrl
{
    public const MAX_LENGTH = 2000;
    public const POSTBACK = 'gpb';
    /** The endpoints Setup › Postback / Pixel hands out. */
    public const ENDPOINTS = ['gpb', 'gpx', 'upx'];
    /** The names an order number is read from, in the order static-endpoint-helpers.php reads them. */
    public const TRANSACTION_NAMES = ['txid', 'transaction_id', 'transactionid', 'order_id', 'orderid', 'oid', 't202txid'];
    private const TOKEN = 'p202_token';

    /** @param array<string, string> $values the URL's parameters, decoded */
    private function __construct(
        public readonly string $endpoint,
        public readonly string $host,
        private readonly array $values,
    ) {
    }

    /** The URL in $text (a URL, or a pixel tag's src), or why it cannot be tested. */
    public static function parse(string $text): self|string
    {
        $text = trim($text);
        if (strlen($text) > self::MAX_LENGTH) {
            return 'The URL is longer than ' . self::MAX_LENGTH . ' characters.';
        }
        if (str_starts_with($text, '<')) {
            if (str_contains($text, 'vars202') || preg_match('/\ssrc\s*=\s*(["\'])(.*?)\1/is', $text, $m) !== 1) {
                return 'Paste the URL itself, or the image or iframe tag: a script tag has no single URL to test.';
            }
            $text = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        // Read by hand: a macro such as #s2# would end the query as a fragment.
        if (preg_match('~\Ahttps?://([A-Za-z0-9.\-]+(?::[0-9]{1,5})?|\[[0-9A-Fa-f:.]+\](?::[0-9]{1,5})?)(/[^?#\s]*)(?:\?(.*))?\z~is', $text, $m) !== 1) {
            return 'Paste the whole URL, from http:// or https:// on.';
        }
        if (preg_match('~/tracking202/static/([a-z0-9_]+)\.php\z~', $m[2], $file) !== 1 || !in_array($file[1], self::ENDPOINTS, true)) {
            return 'This is not a postback or pixel URL from Setup › Postback / Pixel: those end in'
                . ' /tracking202/static/gpb.php, gpx.php or upx.php.';
        }
        $values = [];
        foreach (explode('&', $m[3] ?? '') as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            if ($name !== '') {
                $values[urldecode($name)] = urldecode($value);
            }
        }
        if (isset($values['p202_sig'])) {
            return 'This URL carries a signature, which is made for each request. Paste the URL without p202_sig.';
        }

        return new self($file[1], strtolower($m[1]), $values);
    }

    /** Why no conversion the network sends could name its click, or null. */
    public function problem(): ?string
    {
        [$name, $value] = $this->subid();
        if ($name === null) {
            return $this->endpoint === self::POSTBACK
                ? 'The URL gives no SubID, so your network cannot say which click converted. Put its SubID macro after subid=, such as subid={aff_sub}.'
                : null;
        }
        if (preg_match('/\A\[\[.*\]\]\z/s', $value) === 1) {
            return $value . ' is Prosper202\'s own token, which your network does not fill. Put the network\'s SubID macro after ' . $name . '=.';
        }
        if (preg_match('/\A[0-9]+\z/', $value) === 1) {
            return $name . '=' . $value . ' is a fixed number, so every conversion would go to that click. Put your network\'s SubID macro there.';
        }

        return null;
    }

    /**
     * What a network would send for click $clickId, and what the ledger should then hold.
     *
     * @return array{query: array<string, string>, cookie: ?string, amount: ?string, transaction_id: ?string}
     */
    public function request(int $clickId, string $testTransactionId): array
    {
        $query = [];
        [$subid] = $this->subid();
        if ($subid !== null) {
            $query[$subid] = (string) $clickId;
        }
        $amount = trim($this->values['amount'] ?? '');
        if ($amount !== '') {
            $amount = is_numeric($amount) ? $amount : TrackingCheck::AMOUNT;
            $query['amount'] = $amount;
        }
        [$name, $transactionId] = $this->transaction();
        if ($name !== null) {
            $query[$name] = $transactionId = self::isFixed($transactionId) ? $transactionId : $testTransactionId;
        }
        if (isset($this->values[self::TOKEN])) {
            $query[self::TOKEN] = $this->values[self::TOKEN];
        }

        return [
            'query' => $query,
            // The cookie the click left in the visitor's browser, where the pixel would be loaded.
            'cookie' => $subid === null ? 'tracking202subid=' . $clickId : null,
            'amount' => $amount === '' ? null : $amount,
            'transaction_id' => $name === null ? null : $transactionId,
        ];
    }

    /** @return list<string> the URL's parameters the test leaves out */
    public function notSent(): array
    {
        $sent = $this->request(1, 'x')['query'];

        return array_values(array_filter(
            array_map(strval(...), array_keys($this->values)),
            fn (string $name): bool => !isset($sent[$name]) && trim($this->values[$name]) !== ''
        ));
    }

    /** @return list<string> what works, and may still not be what was meant */
    public function notes(string $trackingDomain): array
    {
        $notes = [];
        if ($trackingDomain !== '' && preg_replace('/:(?:80|443)\z/', '', $this->host) !== preg_replace('/:(?:80|443)\z/', '', strtolower($trackingDomain))) {
            $notes[] = 'This URL is on ' . $this->host . ', and your tracking domain is ' . $trackingDomain . '. The test did not open '
                . $this->host . ': check that it points to this install.';
        }
        [$subid] = $this->subid();
        if ($subid === null) {
            $notes[] = 'The pixel names no SubID, so it relies on the cookie from the click. Browsers that block it lose the conversion: add your network\'s SubID macro after subid= if it has one.';
        }
        $amount = trim($this->values['amount'] ?? '');
        if ($amount === '') {
            $notes[] = 'The URL sends no amount, so each conversion is worth its campaign\'s payout.';
        } elseif (is_numeric($amount)) {
            $notes[] = 'Every conversion will be worth ' . $amount . '. To record what each sale paid, put your network\'s payout macro after amount=.';
        }
        [$name, $transactionId] = $this->transaction();
        if ($name === null) {
            $notes[] = 'The URL sends no transaction id, so a click converts once, however many sales follow. Add your network\'s macro as txid= to record each one.';
        } elseif (self::isFixed($transactionId)) {
            $notes[] = $name . '=' . $transactionId . ' is the same for every sale, so a click converts once. Put your network\'s transaction id macro there.';
        }
        if ($this->notSent() !== []) {
            $notes[] = 'Not tested: ' . implode(', ', $this->notSent()) . '.';
        }

        return $notes;
    }

    /** @return array{0: ?string, 1: string} the parameter that names the click, as the endpoints pick it */
    private function subid(): array
    {
        foreach (['subid', 'sid'] as $name) {
            $value = trim($this->values[$name] ?? '');
            if ($value !== '') {
                return [$name, $value];
            }
        }

        return [null, ''];
    }

    /** @return array{0: ?string, 1: string} */
    private function transaction(): array
    {
        foreach (self::TRANSACTION_NAMES as $name) {
            $value = trim($this->values[$name] ?? '');
            if ($value !== '') {
                return [$name, $value];
            }
        }

        return [null, ''];
    }

    /** A number is a value; anything else may be a macro (xxC1xx has no delimiters). */
    private static function isFixed(string $value): bool
    {
        return !UnfilledPlaceholder::isUnfilled($value) && preg_match('/\A[0-9]+\z/', $value) === 1;
    }
}
