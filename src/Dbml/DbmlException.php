<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml;

use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;

/** A DBML file that cannot be read or mapped, with the place where the problem is. */
final class DbmlException extends DefinitionException
{
    public static function at(string $file, int $line, int $column, string $message): self
    {
        return new self(sprintf('%s:%d:%d: %s', $file, $line, $column, $message));
    }
}
