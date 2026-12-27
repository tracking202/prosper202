<?php

declare(strict_types=1);

namespace Prosper202\Home;

use Prosper202\Http\FixedHostRoute;
use Prosper202\Http\OutboundTimeouts;

/**
 * Home's Special offers: this server asks the ads host for them and keeps
 * the answer, so no signed-in page has the browser load that host. They are
 * asked for only while someone whose ad settings show them has Home open, at most once a
 * day, and an hour after an attempt that failed. Nothing is sent but the
 * request.
 *
 * @phpstan-import-type Offer from OfferPage
 * @phpstan-import-type Row from OfferStore
 */
final class HomeOffers
{
    public const REFRESH_SECONDS = 86400;
    public const RETRY_SECONDS = 3600;
    /** Offers older than this are not shown: their terms may have changed. */
    public const STALE_SECONDS = 7 * 86400;
    public const MAX_BYTES = 256 * 1024;
    private const PAGE = '/prosper202-home/';

    /** answer => what the button says, and how many days it hides the offer (0: for good) */
    public const ANSWERS = [
        'not_relevant' => ['Not relevant to me', 0],
        'have_it' => ['I already have this', 0],
        'too_often' => ['I see it too often', 30],
    ];

    /** @var callable(string): string */
    private $fetch;

    /** @param (callable(string): string)|null $fetch URL => the page, throwing \RuntimeException when there is none */
    public function __construct(private readonly OfferStore $store, ?callable $fetch = null)
    {
        $this->fetch = $fetch ?? self::fetch(...);
    }

    /** @param Row|null $row */
    public static function due(?array $row, int $now): bool
    {
        if ($row === null || $row['attempted_at'] > $now) {
            return true;
        }

        return $now - $row['attempted_at'] >= self::RETRY_SECONDS
            && ($row['offers'] === null || $now - $row['fetched_at'] >= self::REFRESH_SECONDS);
    }

    /**
     * The offer $userId sees now, or null, and whether the offers are due.
     * One a day, in turn, of those not hidden. None, and never due, where
     * the ad settings hide all of them.
     *
     * @param int $accountId whose ad settings apply
     * @return array{offer: Offer|null, due: bool}
     */
    public function shown(int $accountId, int $userId, int $now): array
    {
        if (!$this->store->wantedBy($accountId)) {
            return ['offer' => null, 'due' => false];
        }
        $row = $this->store->read();
        $due = self::due($row, $now);
        if ($row === null || $row['offers'] === null || $row['offers'] === [] || $now - $row['fetched_at'] >= self::STALE_SECONDS) {
            return ['offer' => null, 'due' => $due];
        }
        $hidden = $this->store->hidden($userId, $now);
        $left = array_values(array_filter($row['offers'], static fn (array $o): bool => !in_array($o['key'], $hidden, true)));

        return ['offer' => $left === [] ? null : $left[(intdiv($now, 86400) + $userId) % count($left)], 'due' => $due];
    }

    /**
     * Ask the ads host for the offers if the account's ad settings show them,
     * they are due and nobody else is asking. A failure is recorded and logged.
     *
     * @param string $host https://host
     */
    public function refresh(string $host, int $accountId, int $now): void
    {
        if (!$this->store->wantedBy($accountId) || !self::due($this->store->read(), $now) || !$this->store->claim($now, self::RETRY_SECONDS)) {
            return;
        }
        try {
            $offers = OfferPage::read(($this->fetch)($host . self::PAGE), $host);
        } catch (\RuntimeException $e) {
            $this->store->fail($e->getMessage());
            error_log('Home offers: ' . $host . self::PAGE . ' gave none: ' . $e->getMessage() . '. It is asked again in an hour.');

            return;
        }
        $this->store->keep($offers, $now);
    }

    /** Hide an offer for the user, with the answer they gave. False when it names no offer or answer there is. */
    public function hide(int $userId, mixed $key, mixed $answer, int $now): bool
    {
        if (!is_string($key) || !is_string($answer) || !isset(self::ANSWERS[$answer])) {
            return false;
        }
        if (!in_array($key, array_column($this->store->read()['offers'] ?? [], 'key'), true)) {
            return false;
        }
        $days = self::ANSWERS[$answer][1];
        $this->store->hide($userId, $key, $answer, $days === 0 ? 0 : $now + $days * 86400, $now);

        return true;
    }

    /** @throws \RuntimeException saying why there is no page */
    public static function fetch(string $url): string
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new \RuntimeException('curl could not start');
        }
        $body = FixedHostRoute::exec($ch, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERAGENT => 'Prosper202',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_NOSIGNAL => true,
        ] + OutboundTimeouts::options(5, 3), self::MAX_BYTES);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (!is_string($body)) {
            $error = curl_error($ch);
            throw new \RuntimeException('no answer' . ($error !== '' ? ': ' . $error : ''));
        }
        if ($status !== 200) {
            throw new \RuntimeException('HTTP ' . $status);
        }

        return $body;
    }
}
