<?php

declare(strict_types=1);

namespace Prosper202\Cron;

/**
 * AutoCron was not asked to switch off because this install's deregister
 * token could not be read or is damaged (AutoCronClient): the message is the
 * sentence Account › Settings shows, and the setting is unchanged.
 */
final class AutoCronKeyUnreadable extends \RuntimeException
{
}
