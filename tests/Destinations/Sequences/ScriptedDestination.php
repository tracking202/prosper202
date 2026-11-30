<?php

declare(strict_types=1);

namespace Tests\Destinations\Sequences;

use Prosper202\Destinations\ConversionFacts;
use Prosper202\Destinations\DestinationType;
use Prosper202\Destinations\SendResult;

/**
 * A destination type whose platform is the test: each send is recorded and
 * answered by $answer, which may also hand control to another actor first.
 * A destination of this type carries its own id as settings.tag.
 */
final class ScriptedDestination implements DestinationType
{
    public const TYPE = 'scripted';

    /** @var list<array{conv: ?int, destination: int, test: bool}> every send, in order */
    public array $sends = [];

    /** @param \Closure(?int, int, bool): SendResult $answer (conversion, destination, test) */
    public function __construct(public \Closure $answer)
    {
    }

    public function validate(array $settings, ?array $credentials): array
    {
        return [$settings, $credentials];
    }

    public function send(array $settings, array $credentials, ConversionFacts $facts, bool $test, int $now): SendResult
    {
        $this->sends[] = ['conv' => $facts->convId, 'destination' => (int) $settings['tag'], 'test' => $test];

        return ($this->answer)($facts->convId, (int) $settings['tag'], $test);
    }

    public function settingKeys(): array
    {
        return ['tag'];
    }

    public function credentialKeys(): array
    {
        return [];
    }

    public function host(array $settings): string
    {
        return 'platform-' . (int) ($settings['tag'] ?? 0) . '.example';
    }

    public function backfillDays(): int
    {
        return 30;
    }

    public function takesConsent(): bool
    {
        return true;
    }

    public function configured(array $settings): bool
    {
        return true;
    }

    public function hashEmail(?string $email): ?string
    {
        return null;
    }

    public function hashPhone(?string $phone): ?string
    {
        return null;
    }

    public function formSettings(array $post, array $settings): array
    {
        return $settings;
    }

    public function label(array $settings): string
    {
        return 'scripted';
    }
}
