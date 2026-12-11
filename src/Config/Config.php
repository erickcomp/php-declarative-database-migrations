<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Config;

use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;

final readonly class Config
{
    public const string DEFAULT_STATE_TABLE = 'ddm_schema_state';
    public const int DEFAULT_LOCK_TIMEOUT   = 60;

    public NameMatcher $ignore;

    /**
     * @param list<string> $paths  directories (or files) holding definition files
     * @param list<string> $ignore table names or "table.column" names, as exact names, globs or /regex/
     */
    public function __construct(
        public array $paths = [],
        array $ignore = [],
        public UndeclaredPolicy $undeclaredTables = UndeclaredPolicy::Report,
        public UndeclaredPolicy $undeclaredColumns = UndeclaredPolicy::Report,
        public UndeclaredPolicy $undeclaredIndexes = UndeclaredPolicy::Prune,
        public UndeclaredPolicy $undeclaredForeignKeys = UndeclaredPolicy::Prune,
        public string $stateTable = self::DEFAULT_STATE_TABLE,
        /** Seconds apply waits for another apply on the same database to finish. */
        public int $lockTimeout = self::DEFAULT_LOCK_TIMEOUT,
        /** Every column in .dbml files must say "null" or "not null" (pk counts as not null). */
        public bool $dbmlExplicitNullability = false,
        /**
         * PHP definitions: columns accept NULL unless they say notNull() (SQL's and DBML's rule).
         * false gives Laravel's rule: NOT NULL unless they say nullable(). DBML files always
         * follow DBML's rule.
         */
        public bool $nullableByDefault = true,
    ) {
        $this->ignore = new NameMatcher([...$ignore, $stateTable]);
    }

    /**
     * Builds the configuration from an array, as returned by a config file:
     *
     *     ['paths' => [...], 'ignore' => [...], 'undeclared' => ['tables' => 'report', ...],
     *      'state_table' => 'ddm_schema_state', 'lock_timeout' => 60,
     *      'php' => ['nullable_by_default' => true], 'dbml' => ['explicit_nullability' => false]]
     *
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $undeclared = $config['undeclared'] ?? [];

        if (! is_array($undeclared)) {
            throw new DefinitionException('"undeclared" must be an array.');
        }

        $policy = static function (string $kind, UndeclaredPolicy $default) use ($undeclared): UndeclaredPolicy {
            $value = $undeclared[$kind] ?? null;

            return match (true) {
                $value === null => $default,
                $value instanceof UndeclaredPolicy => $value,
                is_string($value) => UndeclaredPolicy::tryFrom($value) ?? throw new DefinitionException(sprintf(
                    'Unknown policy "%s" for undeclared %s; use report, fail or prune.',
                    $value,
                    $kind,
                )),
                default => throw new DefinitionException(sprintf('Invalid policy for undeclared %s.', $kind)),
            };
        };

        $dbml = $config['dbml'] ?? [];

        if (! is_array($dbml)) {
            throw new DefinitionException('"dbml" must be an array.');
        }

        $php = $config['php'] ?? [];

        if (! is_array($php)) {
            throw new DefinitionException('"php" must be an array.');
        }

        return new self(
            paths: array_values((array) ($config['paths'] ?? [])),
            ignore: array_values((array) ($config['ignore'] ?? [])),
            undeclaredTables: $policy('tables', UndeclaredPolicy::Report),
            undeclaredColumns: $policy('columns', UndeclaredPolicy::Report),
            undeclaredIndexes: $policy('indexes', UndeclaredPolicy::Prune),
            undeclaredForeignKeys: $policy('foreign_keys', UndeclaredPolicy::Prune),
            stateTable: (string) ($config['state_table'] ?? self::DEFAULT_STATE_TABLE),
            lockTimeout: (int) ($config['lock_timeout'] ?? self::DEFAULT_LOCK_TIMEOUT),
            dbmlExplicitNullability: (bool) ($dbml['explicit_nullability'] ?? false),
            nullableByDefault: (bool) ($php['nullable_by_default'] ?? true),
        );
    }
}
