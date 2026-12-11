<?php

declare(strict_types=1);

namespace Prosper202\Learning;

/**
 * Read side of the layer. resolve() answers the expert default when nothing
 * learned is stored or the stored value is of another learner version, and
 * THROWS when the store cannot be read: a failed read is never answered as
 * "nothing learned" (#1, #11).
 */
interface LearnedSettings
{
    public function resolve(int $userId, LearnedSetting $setting, Subject $subject): Resolved;
}
