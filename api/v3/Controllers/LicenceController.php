<?php

declare(strict_types=1);

namespace Api\V3\Controllers;

use Api\V3\Exception\ConflictException;
use Api\V3\Exception\DatabaseException;
use Api\V3\Exception\UpstreamUnavailableException;
use Api\V3\Exception\ValidationException;
use Api\V3\Support\PayloadKeys;
use Prosper202\License\Entitlement\Bundle;
use Prosper202\License\Entitlement\LicenceView;
use Prosper202\License\Entitlement\Renewal;
use Prosper202\License\Entitlement\Standing;
use Prosper202\License\Entitlement\Taken;
use Prosper202\License\InstallLicence;

/**
 * This install's signed licence (Account › Licence, which runs this
 * controller too):
 *
 * - GET  /system/licence        what is held, when it ends and what to do
 * - POST /system/licence        install one: the body is the licence file
 *                               my.tracking202.com shows for an install that
 *                               cannot reach it
 * - POST /system/licence/renew  ask my.tracking202.com for one now
 *
 * Admin and access_to_settings, as the rest of /system's install settings,
 * and outside the Go CLI's licence gate: an install without a licence has to
 * be able to take one (CapabilitiesController::isCliGateExempt()). The
 * signed text is never answered back or logged.
 */
final class LicenceController
{
    private readonly InstallLicence $licence;

    public function __construct(\mysqli $db)
    {
        $this->licence = InstallLicence::of($db);
    }

    /** @return array{data: array<string, mixed>} */
    public function show(): array
    {
        return ['data' => LicenceView::of($this->licence->state())];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function install(array $payload): array
    {
        PayloadKeys::refuseUnknown($payload, Bundle::FILE_FIELDS, 'a licence file');
        $errors = Bundle::fileErrors($payload);
        if ($errors !== []) {
            throw new ValidationException('That is not a whole licence file', $errors);
        }

        return $this->take(Bundle::fromFile($payload));
    }

    /**
     * The licence file as text, from the page.
     *
     * @return array{data: array<string, mixed>}
     */
    public function installText(string $file): array
    {
        try {
            $bundle = Bundle::fromText($file);
        } catch (\InvalidArgumentException $e) {
            throw new ValidationException($e->getMessage(), ['licence_file' => $e->getMessage()]);
        }

        return $this->take($bundle);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{data: array<string, mixed>}
     */
    public function renew(array $payload = []): array
    {
        PayloadKeys::refuseUnknown($payload, [], 'a request for a licence (it takes no fields)');
        $this->requireUse();
        try {
            $asked = $this->licence->renewal()->runNow();
        } catch (\Throwable $e) {
            throw $this->failed($e);
        }
        if ($asked['outcome'] === Renewal::NO_ANSWER) {
            throw new UpstreamUnavailableException(
                'No new licence came, and what is installed stays as it is. ' . $asked['message'],
                UpstreamUnavailableException::RETRY_AFTER
            );
        }
        if ($asked['outcome'] !== Renewal::RENEWED) {
            throw new ConflictException($asked['message'], ['answer' => $asked['outcome']]);
        }

        return $this->after($asked['message']);
    }

    /** @return array{data: array<string, mixed>} */
    private function take(Bundle $bundle): array
    {
        $this->requireUse();
        try {
            $taken = $this->licence->take($bundle);
        } catch (\Throwable $e) {
            throw $this->failed($e);
        }
        if ($taken->outcome === Taken::REFUSED) {
            throw new ValidationException($taken->message, ['entitlement' => $taken->message]);
        }

        return $this->after($taken->message);
    }

    /** @return array{data: array<string, mixed>} */
    private function after(string $message): array
    {
        return ['data' => ['message' => $message] + LicenceView::of($this->licence->state())];
    }

    private function requireUse(): void
    {
        if (!$this->licence->usable()) {
            throw new ConflictException(LicenceView::UNAVAILABLE, ['state' => Standing::Unavailable->value]);
        }
    }

    private function failed(\Throwable $e): \Throwable
    {
        return $e instanceof \UnexpectedValueException
            ? new ConflictException($e->getMessage(), [], $e)
            : new DatabaseException('The licence could not be stored: ' . $e->getMessage(), $e);
    }
}
