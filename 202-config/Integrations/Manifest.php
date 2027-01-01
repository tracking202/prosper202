<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

use InvalidArgumentException;

/**
 * What the page, the API, the CLIs, the redaction, the Slack notices and the
 * docs need to know of one integration.
 */
final class Manifest
{
    /**
     * @param string $id the name the API, the inbound log and the page's anchor use
     * @param string $docs its heading's anchor in documentation/tutorials-and-guides/09-3rd-party-integrations.md
     * @param Inbound|null $inbound for a provider that notifies this install
     * @param Outbound|null $outbound for a provider this install calls
     * @param Card|null $card null for one whose card on Account › API integrations is written by hand
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly AuthMethod $auth,
        public readonly Secret $secret,
        public readonly string $docs,
        public readonly ?Inbound $inbound = null,
        public readonly ?Card $card = null,
        public readonly ?Outbound $outbound = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9]{0,31}$/D', $id) !== 1) {
            throw new InvalidArgumentException('an integration\'s id is lower-case letters and digits: ' . $id);
        }
        if ($inbound !== null && $inbound->source->value !== $id) {
            throw new InvalidArgumentException($id . ' records under its own id, not ' . $inbound->source->value);
        }
        if ($inbound === null && $outbound === null) {
            throw new InvalidArgumentException($id . ' neither notifies this install nor is called by it');
        }
    }

    public function direction(): Direction
    {
        return $this->inbound === null ? Direction::OUTBOUND : Direction::INBOUND;
    }
}
