<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use Closure;

/** The card of an integration that is one secret and one Save, on Account › API integrations. */
final class Card
{
    /**
     * @param string|null $icon a file in 202-img/icons/integrations/
     * @param string $help showHelpUrl()'s name for its help article, or ''
     * @param array{0: string, 1: string}|null $link a link after the description: its text and address
     * @param (Closure(): ?string)|null $unavailable why this server cannot run it, or null when it can
     */
    public function __construct(
        public readonly string $description,
        public readonly ?string $icon = null,
        public readonly string $help = '',
        public readonly ?array $link = null,
        private readonly ?Closure $unavailable = null,
    ) {
    }

    public function unavailable(): ?string
    {
        return $this->unavailable === null ? null : ($this->unavailable)();
    }
}
