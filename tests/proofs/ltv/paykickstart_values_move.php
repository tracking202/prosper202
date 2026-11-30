<?php

declare(strict_types=1);

/*
 * LTV-04, a counterexample the code documents (PayKickstartSignature's
 * header) and no receiver can close: PayKickstart's hash covers the values
 * in field-name order, not which field each is in, and the adapter cannot
 * know which fields PayKickstart posts. The holder of one signed sale renames
 * fields so that another signed value sits under `amount` and another under
 * `custom_subid`: here the sale of 47 on click 42 becomes a sale of 9.99
 * (the affiliate's commission) on click 7 (the campaign's id), same hash.
 *
 * Run:  php tests/proofs/ltv/paykickstart_values_move.php   (no database)
 * Exit 1 while the counterexample stands. CI does not run this.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Prosper202\PaymentNotification\InboundRequest;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartAdapter;
use Prosper202\PaymentNotification\PayKickstart\PayKickstartSignature;

$key = 'pk-ipn-secret-key';
$signed = [
    'affiliate_commission_amount' => '9.99', 'amount' => '47', 'buyer_email' => 'buyer@example.com',
    'campaign_id' => '7', 'custom_subid' => '42', 'event' => 'sales', 'mode' => 'live',
    'transaction_id' => 'PK-TXN-1', 'transaction_time' => '1700000000',
];
$signed['hash'] = PayKickstartSignature::sign(PayKickstartSignature::message($signed), $key);

// The same values in the same order, under names that sort the same way.
$moved = [
    'amount' => '9.99',                      // was affiliate_commission_amount
    'b1' => '47',                            // was amount
    'b2' => 'buyer@example.com',
    'custom_subid' => '7',                   // was campaign_id
    'd' => '42',                             // was custom_subid
    'event' => 'sales', 'mode' => 'live', 'transaction_id' => 'PK-TXN-1', 'transaction_time' => '1700000000',
    'hash' => $signed['hash'],
];

$stands = false;
foreach (['as PayKickstart sent it' => $signed, 'values under other names' => $moved] as $name => $fields) {
    $request = new InboundRequest('POST', 'application/x-www-form-urlencoded', $fields, '203.0.113.9', '203.0.113.9');
    $adapter = new PayKickstartAdapter();
    $verified = $adapter->verify($request, [3 => [$key]]) !== null;
    $n = $adapter->parse($request);
    printf("%-26s verified %s  read as: %s of %s at %s on click %d\n", $name, $verified ? 'yes' : 'no',
        $n->kind->value, $n->transactionId, $n->amount, $n->clickId);
    $stands = $stands || ($verified && ($n->amount !== '47' || $n->clickId !== 42));
}
echo $stands ? "COUNTEREXAMPLE: one hash, two amounts and two clicks.\n" : "Holds.\n";
exit($stands ? 1 : 0);
