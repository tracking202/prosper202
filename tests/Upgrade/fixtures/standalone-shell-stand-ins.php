<?php

/**
 * What the standalone shell (info_top()) asks of the app that
 * lost-connection-runner.php stands in for: the install's address.
 */

declare(strict_types=1);

function get_absolute_url(): string
{
    return '/';
}
