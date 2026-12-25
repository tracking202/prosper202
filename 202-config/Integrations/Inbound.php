<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use Closure;
use InvalidArgumentException;
use Prosper202\Conversion\Ledger\ConversionSource;
use Prosper202\PaymentNotification\ProviderAdapter;

/**
 * The notifications a provider sends. What each event means and which field
 * carries what is the adapter's to say; it is reached from here.
 */
final class Inbound
{
    /**
     * @param non-empty-list<Endpoint> $endpoints
     * @param string $noun what the provider calls a notification ("INS")
     * @param Closure(\mysqli, string): ProviderAdapter $adapter for the endpoint of that key
     * @param bool $holdsOtherCurrencies whether a notification in another currency than the account's is held
     *     (its adapter keeps the stated currency), to be recorded once the account counts in it
     * @param list<string> $loggedFields the fields the inbound log keeps the values of; every other is redacted
     * @param array<string, list<string>> $loggedPairs query-string fields, and the pairs in them it keeps
     */
    public function __construct(
        public readonly ConversionSource $source,
        public readonly array $endpoints,
        public readonly string $noun,
        private readonly Closure $adapter,
        public readonly bool $holdsOtherCurrencies = false,
        public readonly array $loggedFields = [],
        public readonly array $loggedPairs = [],
    ) {
        if ($endpoints[0]->key !== $source->value) {
            throw new InvalidArgumentException('the first URL of ' . $source->value . ' is listed under its own id');
        }
    }

    /** @param string|null $endpoint the URL's key; null for the first */
    public function adapter(\mysqli $db, ?string $endpoint = null): ProviderAdapter
    {
        return ($this->adapter)($db, $endpoint === null ? $this->endpoints[0]->key : $this->endpoint($endpoint)->key);
    }

    public function endpoint(string $key): Endpoint
    {
        foreach ($this->endpoints as $endpoint) {
            if ($endpoint->key === $key) {
                return $endpoint;
            }
        }

        throw new InvalidArgumentException('no URL is listed under ' . $key);
    }
}
