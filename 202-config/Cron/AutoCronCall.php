<?php

declare(strict_types=1);

namespace Prosper202\Cron;

/**
 * One register or deregister call (AutoCronClient::call()): the service's
 * decoded answer (null when it could not be reached or read, which
 * AutoCronAnswer::refusal() says), and a sentence for the page when the
 * switch changed but a deregister token it sent could not be kept.
 */
final class AutoCronCall
{
    public function __construct(
        public readonly mixed $answer,
        public readonly ?string $warning = null,
    ) {
    }
}
