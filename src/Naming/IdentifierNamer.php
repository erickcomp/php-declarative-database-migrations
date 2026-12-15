<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Naming;

/**
 * Generates index and constraint names with Laravel's convention
 * (users_email_unique, posts_user_id_foreign, users_status_created_at_index), so that
 * databases created by Laravel migrations compare equal. Names always start with the
 * table name, which keeps them unique per table instance (log_2026_..., log_2027_...)
 * on databases where index names are schema-wide (PostgreSQL, SQLite, SQL Server).
 *
 * @internal
 */
final readonly class IdentifierNamer
{
    public function __construct(private int $maxLength = 63)
    {
    }

    /** @param list<string> $columns */
    public function index(string $table, array $columns, string $suffix): string
    {
        return $this->fit(strtolower($table . '_' . implode('_', $columns) . '_' . $suffix));
    }

    /**
     * Expands "{table}" in an explicit name, so split table templates can name indexes per instance.
     */
    public function explicit(string $name, string $table): string
    {
        return str_contains($name, '{table}') ? $this->fit(str_replace('{table}', $table, $name)) : $name;
    }

    private function fit(string $name): string
    {
        $name = preg_replace('/[^a-z0-9_]+/i', '_', $name) ?? $name;

        if (strlen($name) <= $this->maxLength) {
            return $name;
        }

        $hash = substr(hash('xxh32', $name), 0, 8);

        return substr($name, 0, $this->maxLength - 9) . '_' . $hash;
    }
}
