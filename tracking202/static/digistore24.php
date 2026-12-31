<?php

declare(strict_types=1);

include_once(substr(__DIR__, 0, -19) . '/202-config/connect.php');
include_once(substr(__DIR__, 0, -19) . '/202-config/class-dataengine-slim.php');
include_once(substr(__DIR__, 0, -19) . '/202-config/static-endpoint-helpers.php');

// Digistore24's generic IPN, verified by sha_sign with an account's stored
// passphrase (Digistore24Adapter); the sender is Digistore24's server, so no
// privacy state applies.

$receiver = new \Prosper202\PaymentNotification\Receiver(
    new \Prosper202\PaymentNotification\Digistore24\Digistore24Adapter($db),
    $db
);
$outcome = $receiver->receive(\Prosper202\PaymentNotification\InboundRequest::fromGlobals($_SERVER, $_POST));
\Prosper202\PaymentNotification\Response::sendText(
    $outcome,
    $receiver->status($outcome),
    \Prosper202\PaymentNotification\Digistore24\Digistore24Adapter::SAID
);
// A sale's traffic-source postbacks were queued with it; sent now that the provider has its answer (QZ3M).
p202SendQueuedPostbacksAfterAnswer($db, (int) ($outcome->conversionId ?? 0));
