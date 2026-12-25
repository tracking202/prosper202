<?php

declare(strict_types=1);

/** An extension's own page (its navigation.extensions slot), opened from the account menu. */

include_once dirname(__DIR__) . '/202-config/connect.php';
require_once dirname(__DIR__) . '/202-config/functions-extensions-ui.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');

p202_extension_page('navigation.extensions', is_string($_GET['extension'] ?? null) ? $_GET['extension'] : '');
