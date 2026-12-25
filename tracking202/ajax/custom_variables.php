<?php
declare(strict_types=1);
include_once(substr(__DIR__, 0,-17) . '/202-config/connect.php');

AUTH::require_user();
AUTH::require_permissions('access_to_setup_section');
// Adding and changing a variable is Setup's; removing one asks for this as well,
// as DELETE /ppc-networks/{id}/variables/{variableId} does.
$mayRemove = $userObj->hasPermission('remove_traffic_source');

/*
 * A traffic source's custom variables: saved and cleared from the variables
 * dialog on Setup › Traffic Sources.
 *
 * Both actions write, so both require the session token, as every other
 * Setup write does (error pattern #5): the classic page never sent one and
 * nothing here asked for it. The v2 page posts through jQuery, whose
 * prefilter in template.php attaches the token to every same-origin POST.
 *
 * The source must be the signed-in user's, and a variable id is only ever
 * updated or kept within that source: before U4 an id from another source
 * (or a string spliced into the NOT IN list) reached the SQL as posted.
 *
 * The dialog posts the whole list, so a variable it leaves out is one removed:
 * a role that may not remove is refused by name and nothing is written. A row
 * keeps its variable by its id, so a variable swapped for a new row is one
 * left out.
 *
 * The markup fragments this file used to return (add_more_variables,
 * get_vars) went with the classic page; the v2 page renders the variables
 * itself.
 */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('POST only');
}

if (!AUTH::check_csrf_token()) {
    http_response_code(403);
    die('Invalid token, please reload the page and try again.');
}

// The refusals name variables, which are the user's own text.
header('Content-Type: text/plain; charset=utf-8');

$ppcNetworkId = \Prosper202\Http\PostedId::read($_POST['ppc_network_id'] ?? null) ?? 0;
$userId = (int) ($_SESSION['user_id'] ?? 0);
$owner = $db->query("SELECT ppc_network_id FROM 202_ppc_networks WHERE ppc_network_id = '" . $ppcNetworkId . "' AND user_id = '" . $userId . "' AND ppc_network_deleted = 0");
if (!$owner instanceof mysqli_result) {
    record_mysql_error($db, 'SELECT ppc_network_id FROM 202_ppc_networks (custom variables owner check)');
}
if ($owner->num_rows === 0) {
    http_response_code(404);
    die('That traffic source is not yours, or it was removed.');
}

if (isset($_POST['post_vars']) && $_POST['post_vars'] == true && isset($_POST['vars']) && is_array($_POST['vars'])) {
    $sql = "SELECT ppc_variable_id, name FROM 202_ppc_network_variables WHERE ppc_network_id = '" . $ppcNetworkId . "' AND deleted = '0' ORDER BY ppc_variable_id ASC";
    $found = $db->query($sql);
    if (!$found instanceof mysqli_result) {
        record_mysql_error($db, $sql);
    }
    $left = array_column($found->fetch_all(MYSQLI_ASSOC), 'name', 'ppc_variable_id');

    // The whole list is read before anything is written.
    $rows = [];
    foreach ($_POST['vars'] as $var) {
        $row = ['id' => null];
        foreach (['name', 'parameter', 'placeholder'] as $field) {
            $value = is_array($var) ? ($var[$field] ?? null) : null;
            if (!is_string($value) || trim($value) === '') {
                http_response_code(400);
                die("Fill in every variable's name, parameter and placeholder. Nothing was saved");
            }
            $row[$field] = $value;
        }
        if (($var['id'] ?? 'false') !== 'false') {
            $row['id'] = \Prosper202\Http\PostedId::read($var['id']);
            if ($row['id'] === null || !array_key_exists($row['id'], $left)) {
                http_response_code(409);
                die('"' . $row['name'] . '" is not one of this traffic source\'s variables any more, or is in the list twice. Nothing was saved; reload the page');
            }
            unset($left[$row['id']]);
        }
        $rows[] = $row;
    }
    if ($left !== [] && !$mayRemove) {
        http_response_code(403);
        die("This account's role does not have the 'remove_traffic_source' permission, which removing a variable needs, and this list leaves out: "
            . implode(', ', $left) . '. Nothing was saved; reload the page to see every variable');
    }

    $kept = [];
    foreach ($rows as $row) {
        $mysql['name'] = $db->real_escape_string($row['name']);
        $mysql['parameter'] = $db->real_escape_string($row['parameter']);
        $mysql['placeholder'] = $db->real_escape_string($row['placeholder']);
        $variableId = $row['id'];

        $set = "SET ppc_network_id = '" . $ppcNetworkId . "', name = '" . $mysql['name'] . "', parameter = '" . $mysql['parameter'] . "', placeholder = '" . $mysql['placeholder'] . "'";
        $sql = $variableId === null
            ? "INSERT INTO 202_ppc_network_variables " . $set
            : "UPDATE 202_ppc_network_variables " . $set . " WHERE ppc_variable_id = '" . $variableId . "' AND ppc_network_id = '" . $ppcNetworkId . "'";
        $db->query($sql) or record_mysql_error($db, $sql);

        $kept[] = $variableId ?? \Prosper202\Audit\AuditedMysqli::insertIdOf($db);
    }

    // Everything this source had that the dialog no longer lists is retired.
    if ($mayRemove) {
        $keptList = $kept === [] ? '0' : implode(', ', $kept);
        $sql = "UPDATE 202_ppc_network_variables SET deleted = '1' WHERE ppc_variable_id NOT IN (" . $keptList . ") AND ppc_network_id = '" . $ppcNetworkId . "'";
        $db->query($sql) or record_mysql_error($db, $sql);
    }

    echo 'DONE!';
    exit;
}

if (isset($_POST['delete_vars']) && $_POST['delete_vars'] == true) {
    AUTH::require_permissions('remove_traffic_source');
    $sql = "DELETE FROM 202_ppc_network_variables WHERE ppc_network_id = '" . $ppcNetworkId . "' AND deleted = '0'";
    $db->query($sql) or record_mysql_error($db, $sql);
    echo 'DONE!';
    exit;
}

http_response_code(400);
echo 'Unknown action.';
