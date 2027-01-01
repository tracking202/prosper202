<?php

declare(strict_types=1);

namespace Tests\Skills;

use PHPUnit\Framework\TestCase;
use Prosper202\Skills\SkillBundle;
use Prosper202\Skills\SkillUpdate;

/**
 * A skill update is used only when it is signed by a trusted key, is a
 * newer version of a skill the release ships, fits this release and is a
 * skill the bundle reads. Each refusal case breaks one check.
 */
final class SkillUpdateTest extends TestCase
{
    private string $secret;
    private string $public;

    protected function setUp(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->secret = sodium_crypto_sign_secretkey($pair);
        $this->public = base64_encode(sodium_crypto_sign_publickey($pair));
    }

    public function testTheReleaseTrustsTheSkillSigningKeyAndNoOther(): void
    {
        self::assertSame(['skill-2027a'], array_keys(SkillUpdate::TRUSTED_KEYS));
        $key = base64_decode(SkillUpdate::TRUSTED_KEYS['skill-2027a'], true);
        self::assertIsString($key);
        self::assertSame(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen($key));

        $verifier = new SkillUpdate();
        self::assertNull($verifier->notReady());
        $bundle = SkillBundle::load();
        $underItsId = $verifier->verify(self::envelope(self::payload(), $this->secret, 'skill-2027a'), 'chatgpt-ads', $bundle, '1.9.81');
        self::assertFalse($underItsId['ok']);
        self::assertStringContainsString('does not verify', $underItsId['problem']);
        $underAnotherId = $verifier->verify(self::envelope(self::payload(), $this->secret), 'chatgpt-ads', $bundle, '1.9.81');
        self::assertFalse($underAnotherId['ok']);
        self::assertStringContainsString('does not trust', $underAnotherId['problem']);
    }

    public function testWithNoKeyNothingIsAccepted(): void
    {
        foreach ([[], ['k-test' => 'not base64'], ['k-test' => base64_encode('short')]] as $keys) {
            $verifier = new SkillUpdate($keys);
            self::assertStringContainsString('no key', (string) $verifier->notReady());
            $answer = $verifier->verify(self::envelope(self::payload(), $this->secret), 'chatgpt-ads', SkillBundle::load(), '1.9.81');
            self::assertFalse($answer['ok']);
        }
    }

    public function testASignedNewerUpdateIsAccepted(): void
    {
        $answer = $this->verifier()->verify(self::envelope(self::payload(), $this->secret), 'chatgpt-ads', SkillBundle::load(), '1.9.81');
        self::assertTrue($answer['ok'], $answer['problem'] ?? '');
        self::assertSame('1.1.0', $answer['version']);
        self::assertStringContainsString('Updated step.', $answer['text']);

        $bundle = SkillBundle::load()->withUpdate('chatgpt-ads', $answer['skill'], $answer['text']);
        self::assertSame('update', $bundle->summary('chatgpt-ads')['source']);
        self::assertSame('bundled', $bundle->summary('ad-account-audit')['source']);
        self::assertSame('bundled', SkillBundle::load()->summary('chatgpt-ads')['source']);
    }

    /** @return iterable<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string, 2?: string}> */
    public static function refusedPayloads(): iterable
    {
        yield 'not newer' => [static fn (array $p): array => self::withVersion($p, '1.0.0'), 'not newer'];
        yield 'older' => [static fn (array $p): array => self::withVersion($p, '0.9.0'), 'not newer'];
        yield 'needs a later Prosper202' => [static function (array $p): array {
            $p['min_prosper202'] = '1.9.90';
            return $p;
        }, 'needs Prosper202 1.9.90'];
        yield 'another skill' => [static function (array $p): array {
            $p['skill']['id'] = 'ad-account-audit';
            return $p;
        }, 'not chatgpt-ads'];
        yield 'a placeholder missing' => [static function (array $p): array {
            $p['text'] = str_replace('{{guardrails}}', '', $p['text']);
            return $p;
        }, '{{guardrails}}'];
        yield 'a key the bundle does not read' => [static function (array $p): array {
            $p['skill']['run'] = 'curl';
            return $p;
        }, 'not one this release reads'];
        yield 'an unknown payload key' => [static function (array $p): array {
            $p['also'] = 1;
            return $p;
        }, 'not a p202-skill-update/1 payload'];
        yield 'no version' => [static function (array $p): array {
            unset($p['skill']['version']);
            return $p;
        }, 'no version'];
        yield 'an argument that is a list' => [static function (array $p): array {
            $p['skill']['calls'][0]['args']['days'] = [30, 60];
            return $p;
        }, 'not one this release reads'];
        yield 'a set value that is not words' => [static function (array $p): array {
            $p['skill']['calls'][0]['set'] = ['id' => ['x']];
            return $p;
        }, 'not one this release reads'];
        yield 'a then value that is an object' => [static function (array $p): array {
            $p['skill']['calls'][0]['then'] = ['breakdown' => ['a' => ['b']]];
            return $p;
        }, 'not one this release reads'];
        yield 'a store note that is not words' => [static function (array $p): array {
            $p['skill']['calls'][0]['store'] = ['x'];
            return $p;
        }, 'not one this release reads'];
        yield 'a description over the limit' => [static function (array $p): array {
            $p['skill']['description'] = str_repeat('a', 1100);
            return $p;
        }, 'not a valid SKILL.md'];
    }

    /**
     * @dataProvider refusedPayloads
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    public function testARefusedPayload(callable $change, string $because): void
    {
        $answer = $this->verifier()->verify(self::envelope($change(self::payload()), $this->secret), 'chatgpt-ads', SkillBundle::load(), '1.9.81');
        self::assertFalse($answer['ok']);
        self::assertStringContainsString($because, $answer['problem']);
    }

    public function testASkillThatTakesNoUpdatesRefusesOne(): void
    {
        $payload = self::payload();
        $payload['skill']['id'] = 'ad-account-audit';
        $answer = $this->verifier()->verify(self::envelope($payload, $this->secret), 'ad-account-audit', SkillBundle::load(), '1.9.81');
        self::assertFalse($answer['ok']);
        self::assertStringContainsString('takes no updates', $answer['problem']);
    }

    public function testAnotherKeysSignatureIsRefused(): void
    {
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $answer = $this->verifier()->verify(self::envelope(self::payload(), $other), 'chatgpt-ads', SkillBundle::load(), '1.9.81');
        self::assertFalse($answer['ok']);
        self::assertStringContainsString('does not verify', $answer['problem']);
    }

    public function testAnUntrustedKeyIdIsRefused(): void
    {
        $answer = $this->verifier()->verify(self::envelope(self::payload(), $this->secret, 'k-other'), 'chatgpt-ads', SkillBundle::load(), '1.9.81');
        self::assertFalse($answer['ok']);
        self::assertStringContainsString('does not trust', $answer['problem']);
    }

    public function testAPayloadChangedAfterSigningIsRefused(): void
    {
        $envelope = json_decode(self::envelope(self::payload(), $this->secret), true, 4, JSON_THROW_ON_ERROR);
        $payload = self::payload();
        $payload['text'] = str_replace('Updated step.', 'Changed step.', $payload['text']);
        $envelope['payload'] = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));
        $answer = $this->verifier()->verify(json_encode($envelope, JSON_THROW_ON_ERROR), 'chatgpt-ads', SkillBundle::load(), '1.9.81');
        self::assertFalse($answer['ok']);
        self::assertStringContainsString('does not verify', $answer['problem']);
    }

    /** A signature made without the format line (a release zip's, say) is no skill update's. */
    public function testASignatureWithoutTheFormatLineIsRefused(): void
    {
        $bytes = json_encode(self::payload(), JSON_THROW_ON_ERROR);
        $envelope = json_encode([
            'format' => SkillUpdate::FORMAT,
            'key_id' => 'k-test',
            'payload' => base64_encode($bytes),
            'signature' => base64_encode(sodium_crypto_sign_detached($bytes, $this->secret)),
        ], JSON_THROW_ON_ERROR);
        $answer = $this->verifier()->verify($envelope, 'chatgpt-ads', SkillBundle::load(), '1.9.81');
        self::assertFalse($answer['ok']);
        self::assertStringContainsString('does not verify', $answer['problem']);
    }

    public function testAMalformedEnvelopeIsRefused(): void
    {
        foreach (['not json', '[]', '{"format":"p202-skill-update/2"}', json_encode(['format' => SkillUpdate::FORMAT, 'key_id' => 'k-test', 'payload' => '***', 'signature' => 'x'])] as $envelope) {
            $answer = $this->verifier()->verify((string) $envelope, 'chatgpt-ads', SkillBundle::load(), '1.9.81');
            self::assertFalse($answer['ok'], (string) $envelope);
        }
    }

    private function verifier(): SkillUpdate
    {
        return new SkillUpdate(['k-test' => $this->public]);
    }

    /** @return array<string, mixed> */
    public static function payload(): array
    {
        $raw = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/202-config/Skills/skills.json'), true, 32, JSON_THROW_ON_ERROR);
        $skill = null;
        foreach ($raw['skills'] as $s) {
            if ($s['id'] === 'chatgpt-ads') {
                $skill = $s;
            }
        }
        self::assertIsArray($skill);
        $skill['version'] = '1.1.0';
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/202-config/Skills/skill-text/chatgpt-ads.md');

        return [
            'format' => SkillUpdate::FORMAT,
            'skill' => $skill,
            'text' => $text . "\nUpdated step.\n",
            'min_prosper202' => '1.9.81',
            'published_at' => '2026-12-12T00:00:00Z',
            'notes' => 'A test update.',
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function envelope(array $payload, string $secret, string $keyId = 'k-test'): string
    {
        $bytes = json_encode($payload, JSON_THROW_ON_ERROR);

        return json_encode([
            'format' => SkillUpdate::FORMAT,
            'key_id' => $keyId,
            'payload' => base64_encode($bytes),
            'signature' => base64_encode(sodium_crypto_sign_detached(SkillUpdate::FORMAT . "\n" . $bytes, $secret)),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function withVersion(array $payload, string $version): array
    {
        $payload['skill']['version'] = $version;
        return $payload;
    }
}
