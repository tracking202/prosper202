<?php

declare(strict_types=1);

/*
 * LTV-05, a counterexample: a ClickBank notification with one bit of its
 * ciphertext or IV changed still "verifies".
 *
 * ClickBank's INS (6.0 and later) authenticates a notification only by its
 * decrypting, with AES-256-CBC and no MAC, into JSON that names a
 * transactionType. CBC lets whoever holds a ciphertext flip any bit of one
 * plaintext block by flipping the same bit of the block before it (the IV for
 * the first), at the price of that earlier block decrypting to noise; and
 * ClickBankCipher reads noise leniently (JSON_INVALID_UTF8_SUBSTITUTE), so
 * noise that falls inside a string, or that only renames a key, is an order.
 * A renamed key is an absent field: a refund without its totalAccountAmount
 * takes back the whole sale, and an order without its transactionTime is
 * dated when it arrived. No receiver can close this: it is the provider's
 * scheme. Only the transport (https) keeps a ciphertext from a third party.
 *
 * Run:  php tests/proofs/ltv/clickbank_ciphertext_malleability.php   (no database)
 * Exit 1 while a changed ciphertext is read as an order. CI does not run this.
 */

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Prosper202\PaymentNotification\ClickBank\ClickBankAdapter;
use Prosper202\PaymentNotification\ClickBank\ClickBankCipher;
use Prosper202\PaymentNotification\InboundRequest;

$secret = 'MYSECRETKEY12345';
// A partial refund: 7.00 of a sale of 47.00, as INS 8.0 orders its fields.
$order = [
    'transactionTime' => '2023-10-05T13:47:51-06:00', 'receipt' => 'CWOGBZLN', 'transactionType' => 'RFND',
    'vendor' => 'testacct', 'affiliate' => 'affacct', 'role' => 'AFFILIATE', 'totalAccountAmount' => '-7.00',
    'paymentMethod' => 'VISA', 'totalOrderAmount' => '47.00', 'totalTaxAmount' => '0.00',
    'totalShippingAmount' => '0.00', 'currency' => 'USD', 'orderLanguage' => 'EN', 'trackingCodes' => ['42'],
    'lineItems' => [['itemNo' => '1', 'productTitle' => 'A product with a long descriptive title here',
        'shippable' => false, 'recurring' => false, 'accountAmount' => '-7.00', 'quantity' => 1,
        'downloadUrl' => 'https://example.com/download/thank-you-page']],
    'customer' => ['billing' => ['firstName' => 'TEST', 'lastName' => 'USER', 'fullName' => 'Test User',
        'email' => 'testuser@somesite.com', 'address' => []]],
    'version' => 8.0, 'attemptCount' => 1, 'vendorVariables' => [],
];
$iv = str_repeat("\x11", 16);
$ciphertext = (string) openssl_encrypt((string) json_encode($order), ClickBankCipher::CIPHER, ClickBankCipher::key($secret), OPENSSL_RAW_DATA, $iv);

$read = static function (string $ciphertext, string $iv) use ($secret): ?string {
    $body = (string) json_encode(['notification' => base64_encode($ciphertext), 'iv' => base64_encode($iv)]);
    $request = new InboundRequest('POST', 'application/json', [], '203.0.113.9', '203.0.113.9', '', $body);
    $adapter = new ClickBankAdapter();
    try {
        if ($adapter->verify($request, [3 => [$secret]]) === null) {
            return null;
        }
        $n = $adapter->parse($request);
    } catch (Throwable) {
        return null;
    }

    return sprintf('%s of %s by %s, dated %s', $n->kind->value, $n->originalTransactionId ?? $n->transactionId,
        $n->amount ?? 'the whole sale', $n->occurredAt === null ? 'on arrival' : gmdate('c', $n->occurredAt));
};

$sent = $read($ciphertext, $iv);
echo "as ClickBank sent it:  $sent\n";
$flips = 0;
$readings = [];
foreach (['ciphertext' => $ciphertext, 'iv' => $iv] as $part => $bytes) {
    for ($i = 0; $i < strlen($bytes); $i++) {
        for ($bit = 0; $bit < 8; $bit++) {
            $changed = $bytes;
            $changed[$i] = chr(ord($bytes[$i]) ^ (1 << $bit));
            $flips++;
            $got = $part === 'iv' ? $read($ciphertext, $changed) : $read($changed, $iv);
            if ($got !== null) {
                $readings[$got] = ($readings[$got] ?? 0) + 1;
            }
        }
    }
}
$accepted = array_sum($readings);
printf("%d single-bit changes of the ciphertext or IV; %d still read as a verified notification:\n", $flips, $accepted);
arsort($readings);
foreach ($readings as $reading => $count) {
    printf("  %4d  %s%s\n", $count, $reading, $reading === $sent ? '   (unchanged reading)' : '   <-- a different reading');
}
$different = array_diff(array_keys($readings), [$sent]);
echo $different !== [] ? "COUNTEREXAMPLE: a changed ciphertext is read as a different notification.\n"
    : ($accepted > 0 ? "A changed ciphertext verifies, with the same reading.\n" : "Holds.\n");
exit($accepted > 0 ? 1 : 0);
