<?php

/**
 * Prosper202 for WHMCS: a provisioning module for a product add-on of a cPanel product.
 *
 * WHMCS and its cPanel module make the account. This asks Prosper202's Partner Platform to put a Prosper202 on it, says
 * so only when it runs, and suspends, resumes and ends it with the add-on. Set-up is in build/whmcs/README.md of
 * https://github.com/tracking202/prosper202.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use Prosper202\Whmcs\Client;
use Prosper202\Whmcs\Installs;
use Prosper202\Whmcs\Lifecycle;
use Prosper202\Whmcs\Refused;
use Prosper202\Whmcs\Whmcs;

foreach (['Refused', 'Unanswered', 'Client', 'Whmcs', 'Credentials', 'Installs', 'Lifecycle'] as $prosper202_class) {
    require_once __DIR__ . '/lib/' . $prosper202_class . '.php';
}

function prosper202_MetaData()
{
    return ['DisplayName' => 'Prosper202', 'APIVersion' => '1.1', 'RequiresServer' => true, 'DefaultSSLPort' => '443'];
}

function prosper202_ConfigOptions()
{
    return [
        'Prosper202 host' => ['Type' => 'text', 'Size' => '40', 'Default' => '',
            'Description' => 'Leave empty: the cPanel server is found by its name. Or a host id (hst_...)'],
        'Plan code' => [
            'Type' => 'text',
            'Size' => '25',
            'Default' => 'partner-standard',
            'Description' => 'From your agreement with Prosper202',
        ],
        'Folder' => [
            'Type' => 'text',
            'Size' => '25',
            'Default' => 'p202',
            'Description' => 'Where under the domain. It must not exist yet',
        ],
    ];
}

/** @return array{host: string, plan: string, folder: string} */
function prosper202_settings(array $params)
{
    $settings = [];
    foreach (['host' => '', 'plan' => 'partner-standard', 'folder' => 'p202'] as $name => $default) {
        $value = trim((string) ($params['configoption' . (count($settings) + 1)] ?? ''));
        $settings[$name] = $value === '' ? $default : $value;
    }

    return $settings;
}

/** The API, as the module's parameters give it. */
function prosper202_client(array $params)
{
    return new Client(
        (string) $params['serverhostname'],
        !empty($params['serversecure']),
        (string) ($params['serverport'] ?? ''),
        (string) $params['serverpassword']
    );
}

/** The add-on's row and what acts on it. */
function prosper202_open(array $params)
{
    $model = $params['model'] ?? null;
    if (!is_object($model) || !method_exists($model, 'isAddon') || !$model->isAddon()) {
        throw new Refused('Prosper202 is sold as a product add-on of a cPanel product, not as a product of its own.');
    }
    Installs::make();

    return [
        new Lifecycle(prosper202_client($params)),
        Installs::open(
            (int) $model->id,
            (int) $params['serviceid'],
            (int) $params['serverid'],
            prosper202_settings($params)
        ),
    ];
}

/** Runs one action for WHMCS, which takes "success" or the reason to show to staff. */
function prosper202_answer(callable $action)
{
    try {
        return $action();
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
}

function prosper202_CreateAccount(array $params)
{
    return prosper202_answer(static function () use ($params) {
        [$lifecycle, $row] = prosper202_open($params);
        $row = $lifecycle->create($row);
        if (Lifecycle::runs($row)) {
            return 'success';
        }
        if ($row['last_error'] !== null) {
            $row = $lifecycle->retry($row);
        }

        return 'Not finished yet: '
            . Lifecycle::words($row)
            . '. This add-on becomes active by itself when Prosper202 runs.';
    });
}

function prosper202_SuspendAccount(array $params)
{
    return prosper202_change($params, 'suspend');
}

function prosper202_UnsuspendAccount(array $params)
{
    return prosper202_change($params, 'resume');
}

function prosper202_TerminateAccount(array $params)
{
    return prosper202_change($params, 'terminate');
}

function prosper202_change(array $params, string $action)
{
    return prosper202_answer(static function () use ($params, $action) {
        [$lifecycle, $row] = prosper202_open($params);
        $row = $lifecycle->change($row, $action);
        if ($action === 'resume' && !Lifecycle::runs($row)) {
            return 'There is nothing to resume: ' . Lifecycle::words($row) . '.';
        }

        return 'success';
    });
}

function prosper202_TestConnection(array $params)
{
    try {
        (new Lifecycle(prosper202_client($params)))->hosts();

        return ['success' => true, 'error' => ''];
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

function prosper202_AdminCustomButtonArray()
{
    return ['Check now' => 'check', 'Try again' => 'retry', 'New owner link' => 'newlink'];
}

function prosper202_ClientAreaCustomButtonArray()
{
    return ['New set-up link' => 'newlink'];
}

function prosper202_check(array $params)
{
    return prosper202_answer(static function () use ($params) {
        [$lifecycle, $row] = prosper202_open($params);
        if ($row['deployment_id'] !== null) {
            $lifecycle->read($row);
        }

        return 'success';
    });
}

function prosper202_retry(array $params)
{
    return prosper202_answer(static function () use ($params) {
        [$lifecycle, $row] = prosper202_open($params);
        $lifecycle->retry($row);

        return 'success';
    });
}

function prosper202_newlink(array $params)
{
    return prosper202_answer(static function () use ($params) {
        [$lifecycle, $row] = prosper202_open($params);
        if ($row['deployment_id'] === null) {
            return 'Prosper202 is not installed yet.';
        }
        $lifecycle->newOwnerLink($row);

        return 'success';
    });
}

function prosper202_AdminServicesTabFields(array $params)
{
    try {
        [, $row] = prosper202_open($params);
    } catch (\Throwable $e) {
        return ['Prosper202' => htmlspecialchars($e->getMessage(), ENT_QUOTES)];
    }
    $show = static function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES);
    };
    $fields = ['Prosper202' => $show(ucfirst(Lifecycle::words($row)))];
    if ($row['url'] !== null) {
        $fields['Address'] = $show($row['url']);
    }
    $fields['Deployment'] = $show($row['deployment_id'] ?? 'none yet');
    $read = (int) $row['checked_at'];
    $fields['Last read'] = $read === 0 ? 'never' : gmdate('Y-m-d H:i', $read) . ' UTC';

    return $fields;
}

/** The customer's page: where it stands, and the first account's link, which is read each time and never kept. */
function prosper202_ClientArea(array $params)
{
    $page = ['state' => 'coming', 'url' => '', 'link' => ''];
    try {
        [$lifecycle, $row] = prosper202_open($params);
        if (Lifecycle::runs($row)) {
            $page = ['state' => 'runs', 'url' => (string) $row['url'], 'link' => ''];
            $link = $lifecycle->ownerLink($row);
            if ($link['state'] === 'ready' && is_string($link['url'])) {
                $page = ['state' => 'ready', 'link' => $link['url']] + $page;
            } elseif (in_array($link['state'], ['coming', 'expired', 'failed'], true)) {
                $page['state'] = $link['state'] === 'coming' ? 'linkcoming' : 'expired';
            }
        } elseif (in_array($row['state'], ['suspended', 'terminated'], true)) {
            $page['state'] = 'off';
        }
    } catch (\Throwable $e) {
        // What went wrong is for staff; it is in the module log.
        $page['state'] = $page['state'] === 'runs' ? 'runs' : 'unknown';
    }

    return ['templatefile' => 'clientarea', 'vars' => ['prosper202' => $page]];
}
