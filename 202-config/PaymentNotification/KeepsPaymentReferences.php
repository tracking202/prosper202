<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

/**
 * A provider whose later notifications name an id of its own in place of the
 * click or of the sale (a Stripe renewal its subscription, a refund its
 * payment). The Receiver keeps what each verified notification says such an
 * id stands for, before it is processed; the adapter reads it back through
 * PaymentReferences.
 */
interface KeepsPaymentReferences
{
    /** @return list<PaymentReference> what the notification parse() last read says, none for a test */
    public function paymentReferences(): array;
}
