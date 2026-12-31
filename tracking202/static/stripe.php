<?php

declare(strict_types=1);

include_once(substr(__DIR__, 0, -19) . '/202-config/connect.php');
include_once(substr(__DIR__, 0, -19) . '/202-config/class-dataengine-slim.php');
include_once(substr(__DIR__, 0, -19) . '/202-config/static-endpoint-helpers.php');

// Stripe's webhooks (Workbench › Webhooks), verified by Stripe-Signature with
// an account's stored signing secrets (StripeAdapter); the sender is Stripe's
// server, so no privacy state applies.

$body = file_get_contents('php://input');
$receiver = new \Prosper202\PaymentNotification\Receiver(
    new \Prosper202\PaymentNotification\Stripe\StripeAdapter($db),
    $db
);
$outcome = $receiver->receive(
    \Prosper202\PaymentNotification\InboundRequest::fromGlobals($_SERVER, $_POST, $body === false ? '' : $body)
);
\Prosper202\PaymentNotification\Response::send($outcome, $receiver->status($outcome));
// A sale's traffic-source postbacks were queued with it; sent now that Stripe has its answer (QZ3M).
p202SendQueuedPostbacksAfterAnswer($db, (int) ($outcome->conversionId ?? 0));
