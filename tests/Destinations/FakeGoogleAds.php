<?php

declare(strict_types=1);

namespace Tests\Destinations;

use Prosper202\Attribution\WebhookGuard;
use Prosper202\Attribution\WebhookSender;
use Prosper202\Destinations\GoogleAdsApi;
use Prosper202\Destinations\GoogleAdsGeoBids;

/**
 * A Google Ads account for tests, reached through the guarded sender with a
 * stubbed resolver and transport (no network). It keeps one campaign's
 * location criteria and answers the GAQL searches and the
 * campaignCriteria:mutate GoogleAdsGeoBids sends, in the REST interface's
 * shapes (int64 as strings, resource names, canonical names); a mutate
 * that is not validateOnly changes the criteria, so a read-back sees it.
 */
final class FakeGoogleAds
{
    public const CUSTOMER = '4445556666';
    public const CAMPAIGN = '9001';
    public const ACCESS = 'ya29.accessTokenValue';

    /** @var array<string, array{name: string, canonical: string, country: string, type: string, status: string}> by id */
    public array $places = [
        '2840' => ['name' => 'United States', 'canonical' => 'United States', 'country' => 'US', 'type' => 'Country', 'status' => 'ENABLED'],
        '2124' => ['name' => 'Canada', 'canonical' => 'Canada', 'country' => 'CA', 'type' => 'Country', 'status' => 'ENABLED'],
        '21137' => ['name' => 'California', 'canonical' => 'California,United States', 'country' => 'US', 'type' => 'State', 'status' => 'ENABLED'],
        '21176' => ['name' => 'Texas', 'canonical' => 'Texas,United States', 'country' => 'US', 'type' => 'State', 'status' => 'ENABLED'],
        '21147' => ['name' => 'Illinois', 'canonical' => 'Illinois,United States', 'country' => 'US', 'type' => 'State', 'status' => 'ENABLED'],
        '21155' => ['name' => 'Missouri', 'canonical' => 'Missouri,United States', 'country' => 'US', 'type' => 'State', 'status' => 'ENABLED'],
        '20121' => ['name' => 'Ontario', 'canonical' => 'Ontario,Canada', 'country' => 'CA', 'type' => 'Province', 'status' => 'ENABLED'],
        '1026339' => ['name' => 'Austin', 'canonical' => 'Austin,Texas,United States', 'country' => 'US', 'type' => 'City', 'status' => 'ENABLED'],
        '1016367' => ['name' => 'Springfield', 'canonical' => 'Springfield,Illinois,United States', 'country' => 'US', 'type' => 'City', 'status' => 'ENABLED'],
        '1023191' => ['name' => 'Springfield', 'canonical' => 'Springfield,Missouri,United States', 'country' => 'US', 'type' => 'City', 'status' => 'ENABLED'],
        '9061234' => ['name' => 'Springfield', 'canonical' => 'Springfield,Illinois,United States', 'country' => 'US', 'type' => 'Neighborhood', 'status' => 'ENABLED'],
    ];
    /** @var array<string, array{name: string, status: string, channel: string, strategy: string}> by id */
    public array $campaigns = [self::CAMPAIGN => ['name' => 'Brand US', 'status' => 'ENABLED', 'channel' => 'SEARCH', 'strategy' => 'MANUAL_CPC']];
    /** @var array<string, array{id: string, negative: bool, modifier: ?float}> the campaign's criteria by geo id; it targets the United States */
    public array $criteria = ['2840' => ['id' => '1', 'negative' => false, 'modifier' => null]];
    /** @var list<array{id: string, type: string, negative: bool}> the campaign's radius and location group criteria */
    public array $otherCriteria = [];
    /** @var list<array<string, mixed>> every mutate body sent */
    public array $mutates = [];
    /** @var list<string> every GAQL query sent */
    public array $queries = [];
    /** @var list<array<string, string>> every request's headers by lower-case name */
    public array $headers = [];
    /** @var array{status: int, body?: string, error?: string, apply?: bool}|null what a mutate that writes answers; null: 200, applied */
    public ?array $mutateAnswer = null;
    /** @var array{status: int, body: string}|null what a validateOnly mutate answers; null: 200 */
    public ?array $checkAnswer = null;
    /** @var (callable(): void)|null run after a mutate that writes is applied */
    public $afterMutate = null;
    /** What a read of the campaign's criteria answers instead of them. */
    public ?string $criteriaBody = null;
    /** Overrides the fixture’s single-campaign response. */
    public ?string $campaignBody = null;
    /** The campaign's locations answer 500 once a mutate that writes was sent. */
    public bool $readBackFails = false;
    /** @var array{status: int, body: string, error?: ?string} */
    public array $tokenAnswer = ['status' => 200, 'body' => '{"access_token":"' . self::ACCESS . '","expires_in":3599,"token_type":"Bearer"}'];
    private int $nextCriterion = 100;

    /** @var (\Closure(string, string): string)|null */
    public ?\Closure $searchAnswer = null;
    public bool $adsDnsUnavailable = false;

    public function bids(): GoogleAdsGeoBids
    {
        return new GoogleAdsGeoBids(new GoogleAdsApi($this->sender()));
    }

    public function sender(): WebhookSender
    {
        $guard = new WebhookGuard(fn (string $host): array => $this->adsDnsUnavailable && $host === 'googleads.googleapis.com' ? [] : ['203.0.113.10'], '203.0.113.0/24');
        $transport = function (array $options): array {
            $url = (string) $options[CURLOPT_URL];
            $headers = [];
            foreach ((array) ($options[CURLOPT_HTTPHEADER] ?? []) as $line) {
                [$name, $value] = explode(': ', (string) $line, 2) + [1 => ''];
                $headers[strtolower($name)] = $value;
            }
            $this->headers[] = $headers;
            $ok = ['status' => 200, 'error' => null, 'primary_ip' => '203.0.113.10', 'location' => null, 'body' => ''];
            if (str_contains($url, 'oauth2.googleapis.com')) {
                return $this->tokenAnswer + $ok;
            }
            $body = json_decode((string) $options[CURLOPT_POSTFIELDS], true, 64, JSON_THROW_ON_ERROR);
            if (str_ends_with($url, '/googleAds:search')) {
                $written = array_filter($this->mutates, static fn (array $m): bool => $m['validateOnly'] === false) !== [];
                if ($this->readBackFails && $written && str_contains((string) $body['query'], 'FROM campaign_criterion')) {
                    return ['status' => 500, 'body' => '{"error":{"code":500,"message":"Internal error encountered.","status":"INTERNAL"}}'] + $ok;
                }

                if ($this->criteriaBody !== null && str_contains((string) $body['query'], 'FROM campaign_criterion')) {
                    return ['body' => $this->criteriaBody] + $ok;
                }

                if ($this->campaignBody !== null && str_contains((string) $body['query'], 'FROM campaign WHERE campaign.id =')) {
                    return ['body' => $this->campaignBody] + $ok;
                }

                $query = (string) $body['query'];
                $answer = $this->search($query);
                return ['body' => $this->searchAnswer === null ? $answer : ($this->searchAnswer)($query, $answer)] + $ok;
            }
            if (str_ends_with($url, '/campaignCriteria:mutate')) {
                return $this->mutate($body) + $ok;
            }

            return ['status' => 404, 'body' => '{}'] + $ok;
        };

        return new WebhookSender($guard, $transport);
    }

    /** @return list<array<string, mixed>> the mutates sent that write */
    public function writes(): array
    {
        return array_values(array_filter($this->mutates, static fn (array $m): bool => $m['validateOnly'] === false));
    }

    private function search(string $query): string
    {
        $this->queries[] = $query;
        $results = [];
        if (str_contains($query, 'FROM campaign_criterion')) {
            foreach ($this->criteria as $geo => $c) {
                $results[] = ['campaignCriterion' => array_filter([
                    'resourceName' => 'customers/' . self::CUSTOMER . '/campaignCriteria/' . self::CAMPAIGN . '~' . $c['id'],
                    'type' => 'LOCATION',
                    'negative' => $c['negative'],
                    'bidModifier' => $c['modifier'],
                    'location' => ['geoTargetConstant' => 'geoTargetConstants/' . $geo],
                ], static fn ($v): bool => $v !== null)];
            }
            foreach ($this->otherCriteria as $c) {
                $results[] = ['campaignCriterion' => array_filter([
                    'resourceName' => 'customers/' . self::CUSTOMER . '/campaignCriteria/' . self::CAMPAIGN . '~' . $c['id'],
                    'type' => $c['type'],
                    'negative' => $c['negative'] ? true : null,
                ], static fn ($v): bool => $v !== null)];
            }
        } elseif (str_contains($query, 'FROM campaign')) {
            preg_match('/campaign\.id = ([0-9]+)/', $query, $m);
            foreach ($this->campaigns as $id => $c) {
                if (isset($m[1]) && $m[1] !== (string) $id) {
                    continue;
                }
                $results[] = ['campaign' => ['resourceName' => 'customers/' . self::CUSTOMER . '/campaigns/' . $id, 'id' => (string) $id,
                    'name' => $c['name'], 'status' => $c['status'], 'advertisingChannelType' => $c['channel'], 'biddingStrategyType' => $c['strategy']]];
            }
        } elseif (str_contains($query, 'FROM geo_target_constant')) {
            foreach ($this->places as $id => $p) {
                if ($this->placeMatches($query, (string) $id, $p)) {
                    $results[] = ['geoTargetConstant' => ['resourceName' => 'geoTargetConstants/' . $id, 'id' => (string) $id, 'name' => $p['name'],
                        'canonicalName' => $p['canonical'], 'countryCode' => $p['country'], 'targetType' => $p['type'], 'status' => $p['status']]];
                }
            }
        }

        return (string) json_encode(['results' => $results]);
    }

    /** @param array{name: string, canonical: string, country: string, type: string, status: string} $p */
    private function placeMatches(string $query, string $id, array $p): bool
    {
        if (str_contains($query, "geo_target_constant.status = 'ENABLED'") && $p['status'] !== 'ENABLED') {
            return false;
        }
        if (preg_match("/target_type = '([A-Za-z]+)'/", $query, $m) === 1 && $p['type'] !== $m[1]) {
            return false;
        }
        if (preg_match('/country_code IN \(([^)]*)\)/', $query, $m) === 1 && !in_array("'" . $p['country'] . "'", array_map('trim', explode(',', $m[1])), true)) {
            return false;
        }
        if (preg_match("/country_code = '([A-Z]{2})'/", $query, $m) === 1 && $p['country'] !== $m[1]) {
            return false;
        }
        if (preg_match('/\.name IN \((.*)\)\z/', $query, $m) === 1) {
            preg_match_all('/"([^"]*)"|\'([^\']*)\'/', $m[1], $names, PREG_SET_ORDER);
            if (!in_array($p['name'], array_map(static fn (array $n): string => ($n[2] ?? '') !== '' ? $n[2] : $n[1], $names), true)) {
                return false;
            }
        }
        if (preg_match('/resource_name IN \(([^)]*)\)/', $query, $m) === 1 && !str_contains($m[1], "'geoTargetConstants/" . $id . "'")) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $body */
    private function mutate(array $body): array
    {
        $this->mutates[] = $body;
        if ($body['validateOnly'] === true) {
            return $this->checkAnswer ?? ['body' => '{}'];
        }
        $answer = $this->mutateAnswer ?? ['status' => 200, 'apply' => true];
        if ($answer['apply'] ?? false) {
            foreach ($body['operations'] as $op) {
                if (isset($op['update'])) {
                    $criterionId = substr((string) strrchr($op['update']['resourceName'], '~'), 1);
                    foreach ($this->criteria as $geo => $c) {
                        if ($c['id'] === $criterionId) {
                            $this->criteria[$geo]['modifier'] = (float) $op['update']['bidModifier'];
                        }
                    }
                } else {
                    $geo = substr($op['create']['location']['geoTargetConstant'], strlen('geoTargetConstants/'));
                    $this->criteria[$geo] = ['id' => (string) $this->nextCriterion++, 'negative' => ($op['create']['negative'] ?? false) === true,
                        'modifier' => isset($op['create']['bidModifier']) ? (float) $op['create']['bidModifier'] : null];
                }
            }
            if ($this->afterMutate !== null) {
                ($this->afterMutate)();
            }
        }
        unset($answer['apply']);

        return $answer + ['body' => '{"results":[]}'];
    }
}
