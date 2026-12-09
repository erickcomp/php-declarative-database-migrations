<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use RuntimeException;

/** A saved plan no longer matches the database or the definition; nothing was executed. */
final class StalePlan extends RuntimeException
{
}
