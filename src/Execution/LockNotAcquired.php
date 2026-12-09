<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use RuntimeException;

/** Another apply holds the lock; nothing was executed. */
final class LockNotAcquired extends RuntimeException
{
}
