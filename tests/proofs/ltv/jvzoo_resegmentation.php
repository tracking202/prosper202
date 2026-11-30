<?php

declare(strict_types=1);

/*
 * LTV-03, a counterexample: one signed JVZIPN reads as two different sales.
 *
 * JVZoo's cverify is over the values in field-name order, each followed by
 * "|", with no names. JVZooAdapter refuses a field JVZIPN v1 does not post,
 * but not a notification with a documented field missing, and it does not
 * read ctranspaymentmethod, ctransvendor or cupsellreceipt. So the holder of
 * one signed sale drops ctranspaymentmethod and ctranstime and moves the
 * values that follow one or two names along: the message hashed is the same
 * bytes, and ctransreceipt is now the payment method ("PYPL"), a receipt the
 * ledger has not seen. The processor records it as a second sale on the same
 * click at the same amount (executed through Receiver; see the catalogue).
 *
 * Run:  php tests/proofs/ltv/jvzoo_resegmentation.php     (no database)
 * Exit 1 while the counterexample stands, 0 once the adapter refuses it.
 * CI does not run this.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\JVZoo\JVZooAdapter;
use Prosper202\PaymentNotification\JVZoo\JVZooRole;
use Prosper202\PaymentNotification\JVZoo\JVZooSignature;

$key = 'account-three-JVZIPN-1';
$signed = [
    'caffitid' => '42', 'ccustcc' => 'US', 'ccustemail' => 'buyer@example.com', 'ccustname' => 'Joe Buyer',
    'ccuststate' => 'CA', 'cproditem' => '414851', 'cprodtitle' => 'Test Product', 'cprodtype' => 'STANDARD',
    'ctransaction' => 'SALE', 'ctransaffiliate' => '17', 'ctransamount' => '47.00',
    'ctranspaymentmethod' => 'PYPL', 'ctransreceipt' => '5CA16795AA047184W', 'ctranstime' => '1700000000',
    'ctransvendor' => '873381', 'cupsellreceipt' => '', 'cvendthru' => '',
];
$signed['cverify'] = JVZooSignature::sign((string) JVZooSignature::message($signed), $key);

// Two fields dropped, the rest moved along; cverify untouched.
$dropped = $signed;
unset($dropped['ctranspaymentmethod'], $dropped['ctranstime']);
$dropped['ctransreceipt'] = $signed['ctranspaymentmethod'];
$dropped['ctransvendor'] = $signed['ctransreceipt'];
$dropped['cupsellreceipt'] = $signed['ctranstime'];
$dropped['cvendthru'] = $signed['ctransvendor'] . '|' . $signed['cupsellreceipt'] . '|' . $signed['cvendthru'];

// Every documented field still present: ctranspaymentmethod takes two values, cupsellreceipt goes.
$shifted = $signed;
$shifted['ctranspaymentmethod'] = $signed['ctranspaymentmethod'] . '|' . $signed['ctransreceipt'];
$shifted['ctransreceipt'] = $signed['ctranstime'];
$shifted['ctranstime'] = $signed['ctransvendor'];
$shifted['ctransvendor'] = $signed['cupsellreceipt'];
unset($shifted['cupsellreceipt']);

$stands = false;
foreach (['as JVZoo sent it' => $signed, 'two fields dropped' => $dropped, 'one field dropped' => $shifted] as $name => $fields) {
    $request = new InboundRequest('POST', 'application/x-www-form-urlencoded', $fields, '203.0.113.9', '203.0.113.9');
    $adapter = new JVZooAdapter(JVZooRole::AFFILIATE);
    $verified = $adapter->verify($request, [3 => [$key]]);
    try {
        $n = $adapter->parse($request);
        $read = sprintf('%s of transaction %s at %s on click %d', $n->kind->value, $n->transactionId, $n->amount, $n->clickId);
        $stands = $stands || ($verified !== null && $n->transactionId !== $signed['ctransreceipt']);
    } catch (Throwable $e) {
        $read = 'refused: ' . $e->getMessage();
    }
    printf("%-18s message %s  verified %s  read as: %s\n", $name, sha1((string) JVZooSignature::message($fields)),
        $verified === null ? 'no' : 'yes', $read);
}
echo $stands ? "COUNTEREXAMPLE: one cverify, more than one transaction id.\n" : "Holds: the changed notifications are refused.\n";
exit($stands ? 1 : 0);
