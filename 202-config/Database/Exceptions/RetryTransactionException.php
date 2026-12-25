<?php

declare(strict_types=1);

namespace Prosper202\Database\Exceptions;

/** Another writer changed what this transaction decided on: it rolls back and runs again (Connection::retryLockErrors()). */
final class RetryTransactionException extends QueryException
{
}
