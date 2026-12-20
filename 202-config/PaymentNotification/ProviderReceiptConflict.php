<?php

declare(strict_types=1);

namespace Prosper202\PaymentNotification;

/** A verified receipt already belongs to a different sale of this account. */
final class ProviderReceiptConflict extends \RuntimeException
{
}
