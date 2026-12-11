<?php

declare(strict_types=1);

namespace Prosper202\Lpo;

/**
 * Maxx (the landing page optimizer) agent API on the SaaS control plane,
 * /api/v1/mcp/lpo: the same API the hosted Maxx MCP server proxies, reached
 * with the install's Prosper202 customer API key as its Bearer. Requests go
 * through PairingClient::httpsExchange (https only, no redirects, strict TLS,
 * short timeouts). An answer is returned as it came, status and decoded JSON
 * body, for MaxxController to map; only "nothing came back" throws.
 */
final class MaxxClient
{
    public const PATH = '/api/v1/mcp/lpo';

    /** How Maxx's change feed names the writer (X-Actor-Label). */
    public const ACTOR_LABEL = 'Tracking202 MCP';

    private string $baseUrl;

    /** @var callable(string, string, ?string, list<string>): array{0: int, 1: string} */
    private $transport;

    /**
     * @param ?callable $transport test seam: fn(method, url, jsonBody, headers) => [status, body]
     */
    public function __construct(private readonly string $customerKey, ?string $baseUrl = null, ?callable $transport = null)
    {
        $this->baseUrl = rtrim($baseUrl !== null && $baseUrl !== '' ? $baseUrl : PairingClient::saasBaseUrl(), '/');
        $this->transport = $transport ?? PairingClient::httpsExchange(...);
    }

    /**
     * @param array<string, string> $query
     * @return array{status: int, body: ?array<string, mixed>}
     * @throws PairingRequestException KIND_TRANSPORT when Maxx was not reached
     */
    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path . ($query === [] ? '' : '?' . http_build_query($query)), null);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: ?array<string, mixed>}
     * @throws PairingRequestException KIND_TRANSPORT when Maxx was not reached
     * @throws \JsonException when the body cannot be encoded
     */
    public function post(string $path, array $body): array
    {
        return $this->send('POST', $path, json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR));
    }

    /** @return array{status: int, body: ?array<string, mixed>} */
    private function send(string $method, string $path, ?string $json): array
    {
        [$status, $raw] = ($this->transport)($method, $this->baseUrl . self::PATH . $path, $json, [
            'Authorization: Bearer ' . $this->customerKey,
            'X-Actor-Type: agent',
            'X-Actor-Label: ' . self::ACTOR_LABEL,
        ]);
        $decoded = json_decode($raw, true);

        return ['status' => $status, 'body' => is_array($decoded) ? $decoded : null];
    }
}
