<?php

declare(strict_types=1);

namespace Prosper202\Integrations;

/**
 * One integration. Its class is a file of its own in Providers/, which is
 * all that lists it: Registry reads the folder.
 */
interface Provider
{
    public static function manifest(): Manifest;
}
