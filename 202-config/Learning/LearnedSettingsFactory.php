<?php

declare(strict_types=1);

namespace Prosper202\Learning;

use Prosper202\Database\Connection;

/** The one way code that reads a learned value gets the layer. */
final class LearnedSettingsFactory
{
    private function __construct()
    {
    }

    public static function forConnection(Connection $db): LearnedSettings
    {
        return new MysqlLearnedSettings(new LearnedSettingStore($db));
    }
}
