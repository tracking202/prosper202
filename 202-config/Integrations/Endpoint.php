<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

/** One URL a provider is given to notify, as GET /system/integrations lists it. */
final class Endpoint
{
    /**
     * @param string $key its `integration` in the API's list
     * @param string $label what the page calls the URL ("INS URL")
     * @param string $script the served script, from the install's folder
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $script,
        public readonly string $query = '',
    ) {
    }

    /** @param string $base the tracking base, ending in "/" */
    public function url(string $base): string
    {
        return $base . $this->script . ($this->query === '' ? '' : '?' . $this->query);
    }
}
