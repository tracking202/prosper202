<?php

declare(strict_types=1);

namespace Prosper202\Conversion\PostbackAuth;

/**
 * A postback an account saved (202_saved_postbacks), without its credentials:
 * its name, what its requests must present, and whether that was chosen for
 * it (modeIsOwn) or taken from the account's setting.
 */
final class SavedPostback
{
    public function __construct(
        public readonly int $id,
        public readonly string $publicId,
        public readonly int $userId,
        public readonly string $name,
        public readonly PostbackAuthMode $mode,
        public readonly bool $modeIsOwn,
        public readonly ?int $tokenRequiredFrom,
        public readonly ?int $switchCheckedAt,
        public readonly int $createdAt,
        public readonly int $updatedAt,
        public readonly ?int $deletedAt,
    ) {
    }

    public function isDeleted(): bool
    {
        return $this->deletedAt !== null;
    }

    /** Its mode and the token's date, no credential read. */
    public function requirement(): PostbackAuthSettings
    {
        return PostbackAuthSettings::modeOnly($this->mode, $this->tokenRequiredFrom, $this->switchCheckedAt);
    }
}
