<?php

declare(strict_types=1);

namespace Tests\Benchmarks;

use PHPUnit\Framework\TestCase;
use Prosper202\Benchmarks\BenchmarksClient;
use Prosper202\Benchmarks\Period;
use Prosper202\Benchmarks\ServiceAnswer;

final class StandInContractTest extends TestCase
{
    public function testAcknowledgmentsMatchTheNativeContributionAndDeletionContracts(): void
    {
        if (!extension_loaded('pdo_sqlite') || !extension_loaded('curl') || !function_exists('proc_open')) {
            $this->markTestSkipped('The stand-in contract test needs pdo_sqlite, curl and proc_open.');
        }
        $service = StandInService::start();
        try {
            $client = new BenchmarksClient($service->url(), 5);
            $period = Period::current(time());
            $identity = ['api_key' => 'stand-in-key', 'install_hash' => 'stand-in-install', 'p202_version' => '1.9.81'];
            $contributor = str_repeat('a', 32);
            $contribution = [
                'tool' => 'payback.lifetime', 'version' => 1, 'period' => $period, 'encoding' => 'plain-v1',
                'group' => [
                    'business_type' => 'ecommerce', 'region' => 'europe',
                    'source_type' => 'search', 'price_band' => '<50',
                ],
                'values' => ['churn' => ['1' => 0.12, '2-3' => 0.08, '4-12' => null], 'revenue_kept_12' => 0.6],
            ];
            $post = static function (array $value) use ($client, $identity, $contributor): ServiceAnswer {
                $body = json_encode(
                    ['identity' => $identity, 'contributor_id' => $contributor, 'contribution' => $value],
                    JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
                );

                return $client->contribute($body);
            };
            $expected = [
                'ok' => true, 'status' => 'stored', 'tool' => 'payback.lifetime', 'version' => 1,
                'period' => $period, 'sha256' => 'bfc9faee93d20f8e985fc84dc612e31b1ba4a7134f63946318b9cb82d9c34097',
            ];
            $stored = $post($contribution);
            $this->assertSame(200, $stored->status, $stored->error);
            $this->assertSame($expected, $stored->json);
            $this->assertArrayNotHasKey('receipt_id', $stored->json);

            $duplicate = $contribution;
            $duplicate['group'] = array_reverse($duplicate['group'], true);
            $duplicate['values'] = array_reverse($duplicate['values'], true);
            $duplicate['replaces'] = true;
            $again = $post($duplicate);
            $this->assertSame(200, $again->status, $again->error);
            $this->assertSame(array_replace($expected, ['status' => 'already_stored']), $again->json);

            $contribution['values']['churn']['1'] = 0.14;
            $conflict = $post($contribution);
            $this->assertSame(409, $conflict->status);
            $this->assertFalse($conflict->json['ok']);
            $this->assertSame('contribution.replaces', $conflict->json['field']);
            $contribution['replaces'] = true;
            $replaced = $post($contribution);
            $this->assertSame(200, $replaced->status, $replaced->error);
            $this->assertSame(array_replace($expected, [
                'status' => 'replaced', 'sha256' => '32090610961bed02fe222494021d0155456b02b79832ad12590e8e4c8d479c46',
            ]), $replaced->json);

            $contribution['values']['revenue_kept_12'] = 1;
            $integer = $post($contribution);
            $this->assertSame(200, $integer->status, $integer->error);
            $this->assertSame('replaced', $integer->json['status']);
            $contribution['values']['revenue_kept_12'] = 1.0;
            $contribution['replaces'] = false;
            $floating = $post($contribution);
            $this->assertSame(200, $floating->status, $floating->error);
            $this->assertSame(array_replace($integer->json, ['status' => 'already_stored']), $floating->json);
            $this->assertSame(1, (int) $service->sqlite()->query('SELECT COUNT(*) FROM rows')->fetchColumn());

            $deleteBody = json_encode([
                'identity' => $identity, 'contributor_id' => $contributor, 'tool' => 'payback.lifetime',
            ], JSON_THROW_ON_ERROR);
            $deleted = $client->delete($deleteBody);
            $this->assertSame(200, $deleted->status, $deleted->error);
            $this->assertSame(['ok', 'receipt_id', 'deleted', 'published'], array_keys($deleted->json));
            $this->assertTrue($deleted->json['ok']);
            $this->assertSame(['payback.lifetime' => 1], $deleted->json['deleted']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $deleted->json['receipt_id']);
            $this->assertSame(
                'Releases already published stay as they are; they are differentially private,'
                    . ' and your rows are not in the next one.',
                $deleted->json['published']
            );
            $retried = $client->delete($deleteBody);
            $this->assertSame(200, $retried->status, $retried->error);
            $this->assertSame(['payback.lifetime' => 0], $retried->json['deleted']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $retried->json['receipt_id']);
            $this->assertNotSame($deleted->json['receipt_id'], $retried->json['receipt_id']);
            $this->assertSame(0, (int) $service->sqlite()->query('SELECT COUNT(*) FROM rows')->fetchColumn());
        } finally {
            $service->stop();
        }
    }
}
