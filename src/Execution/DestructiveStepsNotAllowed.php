<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use RuntimeException;

final class DestructiveStepsNotAllowed extends RuntimeException
{
}
