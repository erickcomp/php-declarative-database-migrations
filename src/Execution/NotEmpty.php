<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use RuntimeException;

/** A drop declared with requireEmpty: true found data at apply time; the DROP did not run. */
final class NotEmpty extends RuntimeException
{
}
