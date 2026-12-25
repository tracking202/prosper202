<?php

declare(strict_types=1);

/** An extension's report (its reporting.tabs slot), opened from the Analyze strip. */

include_once dirname(__DIR__, 2) . '/202-config/connect.php';
require_once dirname(__DIR__, 2) . '/202-config/functions-extensions-ui.php';

AUTH::require_user();
AUTH::require_permissions('access_to_campaign_data');

p202_extension_page('reporting.tabs', is_string($_GET['extension'] ?? null) ? $_GET['extension'] : '');
