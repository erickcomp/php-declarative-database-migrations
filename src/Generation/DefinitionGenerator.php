<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Table as DbalTable;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Config\NameMatcher;
use ErickComp\DeclarativeDatabaseMigrations\Config\UndeclaredPolicy;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\Names;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\DbmlLoader;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Naming\IdentifierNamer;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;
use ErickComp\DeclarativeDatabaseMigrations\Plan\PlanningException;

/**
 * Writes definition files that describe an existing database, so that a project can adopt
 * declarative migrations without writing its schema by hand. Right after generating, a plan with
 * the generated files is empty; whatever the files cannot reproduce is listed in
 * {@see GenerationResult::$differences}.
 *
 * Tables that are ignored by the configuration, or already declared, are left out.
 */
final class DefinitionGenerator
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Config $config = new Config(),
    ) {
    }

    /** @param Database|null $declared definitions that already exist; their tables are left out */
    public function generate(?Database $declared = null, GenerationOptions $options = new GenerationOptions(), ?DateTimeImmutable $now = null): GenerationResult
    {
        $now          ??= new DateTimeImmutable();
        $platform       = $this->connection->getDatabasePlatform();
        $schemaManager  = $this->connection->createSchemaManager();
        $namer          = new IdentifierNamer($platform instanceof AbstractMySQLPlatform ? 64 : 63);
        $writer         = new TableWriter($platform, $namer, $this->defaultCollation($platform), $this->config->nullableByDefault);
        $only           = $options->tables === [] ? null : new NameMatcher($options->tables);
        $dropped        = array_flip(array_map(strtolower(...), $declared?->droppedTables() ?? []));
        $tables         = [];
        $skipped        = [];

        foreach ($schemaManager->introspectTables() as $table) {
            $name = Names::table($table);

            if ($this->config->ignore->matchesTable($name) || ($only !== null && ! $only->matchesTable($name))) {
                continue;
            }

            if ($declared !== null && ($declared->getTable($name) !== null || $declared->splitTableOf($name) !== null || isset($dropped[strtolower($name)]))) {
                $skipped[] = $name;

                continue;
            }

            $tables[strtolower($name)] = $table;
        }

        ksort($tables, SORT_STRING);

        $skipColumns = function (DbalTable $table): array {
            $name    = Names::table($table);
            $ignored = [];

            foreach ($table->getColumns() as $column) {
                if ($this->config->ignore->matchesColumn($name, Names::column($column))) {
                    $ignored[] = strtolower(Names::column($column));
                }
            }

            return $ignored;
        };

        [$splitTables, $notices] = (new SplitTableDetector($writer, $skipColumns(...)))->detect(
            array_values($tables),
            $now,
            $options->splitTables,
            $options->guessSplitTables,
        );

        $inSplitTable = [];

        foreach ($splitTables as $splitTable) {
            foreach ($splitTable->tables as $name) {
                $inSplitTable[strtolower($name)] = true;
            }
        }

        $header   = $this->header($platform, $now);
        $phpHeader = $header . "\n" . ($this->config->nullableByDefault
            ? '// Columns accept NULL unless they say notNull() (php.nullable_by_default is on).'
            : '// Columns are NOT NULL unless they say nullable() (php.nullable_by_default is off).');
        $database = new Database($this->config->nullableByDefault);
        $files    = [];
        $contents = [];
        $byFile   = [];

        foreach ($tables as $key => $table) {
            if (isset($inSplitTable[$key])) {
                continue;
            }

            $name = Names::table($table);
            $code = $writer->write($table, false, $skipColumns($table));
            $file = self::fileName($name, $files);

            array_push($notices, ...$code->notes);

            $files[$file]    = self::renderTable($name, $code, $phpHeader);
            $contents[$file] = [$name];
            $database->table($name, static fn (Table $t) => $code->applyTo($t));
        }

        foreach ($splitTables as $splitTable) {
            $file = self::fileName($splitTable->name, $files, 'split_table');

            array_push($notices, ...$splitTable->template->notes);

            $files[$file]    = self::renderSplitTable($splitTable, $phpHeader);
            $contents[$file] = $splitTable->tables;
            $byFile[$file]   = $splitTable;
            $definition = $database->splitTable(
                $splitTable->name,
                $splitTable->pattern->pattern,
                static fn (Table $t) => $splitTable->template->applyTo($t),
            );

            if ($splitTable->ensureAhead !== null) {
                $definition->ensureAhead($splitTable->ensureAhead);
            }

            if ($splitTable->frozen !== []) {
                $definition->freeze(array_map(strval(...), array_keys($splitTable->frozen)));
            }
        }

        $database->validate();

        if ($options->format === GenerationOptions::DBML) {
            return $this->dbml($database, $options, $header, $contents, $byFile, $skipped, $notices, $tables, $now);
        }

        return new GenerationResult(
            $files,
            $contents,
            $skipped,
            array_values(array_unique($notices)),
            $this->verify($database, array_keys($tables), $now),
            $database,
            $byFile,
        );
    }

    /**
     * The generated definition as one DBML file. It is read back with the DBML loader and
     * planned, so the differences are those of the file itself.
     *
     * @param array<string, list<string>>     $contents
     * @param array<string, SplitTableSuggestion> $byFile
     * @param list<string>                    $skipped
     * @param list<string>                    $notices
     * @param array<string, DbalTable>        $tables
     */
    private function dbml(
        Database $database,
        GenerationOptions $options,
        string $header,
        array $contents,
        array $byFile,
        array $skipped,
        array $notices,
        array $tables,
        DateTimeImmutable $now,
    ): GenerationResult {
        $comments = [substr($header, 3)];
        $groups   = [];
        $plain    = [];

        foreach ($contents as $file => $names) {
            $splitTable = $byFile[$file] ?? null;

            if ($splitTable === null) {
                array_push($plain, ...$names);

                continue;
            }

            $groups[]   = [$names, $options->dbmlFile, $splitTable];
            $comments[] = sprintf(
                'Suggested split table: %s match "%s". The template comes from %s.',
                implode(', ', $splitTable->tables),
                $splitTable->pattern->pattern,
                $splitTable->templateTable,
            );

            foreach ($splitTable->frozen as $key => $why) {
                $comments[] = sprintf('%s differs from the template (%s), so it is frozen.', $splitTable->pattern->nameFor((string) $key), $why);
            }

            if ($splitTable->ensureAhead === 0 && $splitTable->nextTable !== null) {
                $comments[] = sprintf('%s does not exist yet; ensure_ahead: 1 creates it on the next apply.', $splitTable->nextTable);
            }
        }

        foreach (array_values(array_unique($notices)) as $notice) {
            $comments[] = 'Review: ' . $notice;
        }

        if ($plain !== []) {
            array_unshift($groups, [$plain, $options->dbmlFile, null]);
        }

        $code   = (new DbmlWriter($this->config->dbmlExplicitNullability))->write($database, $comments);
        $parsed = new Database();
        (new DbmlLoader($this->config->dbmlExplicitNullability))->load($code, $options->dbmlFile, $parsed);
        $parsed->validate();

        return new GenerationResult(
            [$options->dbmlFile => $code],
            [$options->dbmlFile => array_merge(...array_values($contents))],
            $skipped,
            array_values(array_unique($notices)),
            $this->verify($parsed, array_keys($tables), $now),
            $parsed,
            [],
            $groups,
        );
    }

    /**
     * Plans with the generated definition, the way `ddm plan` will, and lists the steps that
     * touch the generated tables: what the files do not reproduce. Undeclared tables are only
     * reported here, whatever the configuration says, since the files cover part of the database.
     *
     * @param list<string> $generated lower-cased table names
     *
     * @return list<string>
     */
    private function verify(Database $database, array $generated, DateTimeImmutable $now): array
    {
        $lenient = static fn (UndeclaredPolicy $p): UndeclaredPolicy => $p === UndeclaredPolicy::Fail ? UndeclaredPolicy::Report : $p;
        $config  = new Config(
            ignore: $this->config->ignore->patterns,
            undeclaredTables: UndeclaredPolicy::Report,
            undeclaredColumns: UndeclaredPolicy::Report,
            undeclaredIndexes: $lenient($this->config->undeclaredIndexes),
            undeclaredForeignKeys: $lenient($this->config->undeclaredForeignKeys),
            stateTable: $this->config->stateTable,
        );

        try {
            $plan = (new Planner($this->connection, $config))->plan($database, $now);
        } catch (PlanningException $e) {
            return [$e->getMessage()];
        }

        $generated      = array_flip($generated);
        $differences = [];

        foreach ($plan->steps as $step) {
            if (isset($generated[strtolower($step->table)])) {
                $differences[] = $step->description;
            }
        }

        return $differences;
    }

    private function defaultCollation(AbstractPlatform $platform): ?string
    {
        if ($platform instanceof SQLitePlatform) {
            return 'BINARY';
        }

        if (! $platform instanceof SQLServerPlatform) {
            return null;
        }

        $collation = $this->connection->fetchOne("SELECT CAST(DATABASEPROPERTYEX(DB_NAME(), 'Collation') AS NVARCHAR(128))");

        return is_string($collation) ? $collation : null;
    }

    private function header(AbstractPlatform $platform, DateTimeImmutable $now): string
    {
        $label = match (true) {
            $platform instanceof MariaDBPlatform        => 'MariaDB',
            $platform instanceof AbstractMySQLPlatform  => 'MySQL',
            $platform instanceof PostgreSQLPlatform     => 'PostgreSQL',
            $platform instanceof SQLitePlatform         => 'SQLite',
            $platform instanceof SQLServerPlatform      => 'SQL Server',
            default                                     => 'the database',
        };

        $database = $platform instanceof SQLitePlatform ? null : $this->connection->getDatabase();

        return sprintf(
            '// Generated by `ddm schema-from-db` from %s%s on %s. Review before committing.',
            $label,
            $database !== null && $database !== '' ? sprintf(' (%s)', $database) : '',
            $now->format('Y-m-d'),
        );
    }

    /** @param array<string, string> $files */
    private static function fileName(string $name, array $files, string $suffix = ''): string
    {
        $base = strtolower(trim((string) preg_replace('/[^A-Za-z0-9_]+/', '_', $name), '_'));
        $base = $base === '' ? 'table' : $base;
        $file = $base . '.php';

        for ($i = 2; isset($files[$file]); $i++) {
            $file = $base . ($suffix !== '' && $i === 2 ? '_' . $suffix : '_' . $i) . '.php';
        }

        return $file;
    }

    private static function preamble(string $header, array $comments): string
    {
        $lines = ['<?php', '', 'declare(strict_types=1);', '', $header];

        foreach ($comments as $comment) {
            $lines[] = '// ' . $comment;
        }

        array_push(
            $lines,
            '',
            'use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;',
            'use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;',
            '',
            'return static function (Database $s): void {',
        );

        return implode("\n", $lines) . "\n";
    }

    private static function renderTable(string $name, TableCode $code, string $header): string
    {
        return self::preamble($header, array_map(static fn (string $n): string => 'Review: ' . $n, $code->notes))
            . sprintf("    \$s->table(%s, static function (Table \$t): void {\n", Statement::value($name))
            . $code->render('        ') . "\n"
            . "    });\n"
            . "};\n";
    }

    private static function renderSplitTable(SplitTableSuggestion $splitTable, string $header): string
    {
        $comments = [sprintf(
            'Suggested split table: %s match "%s". The template comes from %s.',
            implode(', ', $splitTable->tables),
            $splitTable->pattern->pattern,
            $splitTable->templateTable,
        )];

        foreach ($splitTable->frozen as $key => $why) {
            $comments[] = sprintf('%s differs from the template (%s), so it is frozen.', $splitTable->pattern->nameFor((string) $key), $why);
        }

        foreach ($splitTable->template->notes as $note) {
            $comments[] = 'Review: ' . $note;
        }

        /** @var list<array{string, ?string}> $chain */
        $chain = [];

        if ($splitTable->ensureAhead !== null) {
            $chain[] = [
                sprintf('->ensureAhead(%d)', $splitTable->ensureAhead),
                $splitTable->ensureAhead === 0 && $splitTable->nextTable !== null
                    ? sprintf('%s does not exist yet; ensureAhead(1) creates it on the next apply', $splitTable->nextTable)
                    : null,
            ];
        }

        if ($splitTable->frozen !== []) {
            $chain[] = [sprintf('->freeze(%s)', Statement::value(array_map(strval(...), array_keys($splitTable->frozen)))), null];
        }

        $code = self::preamble($header, $comments)
            . sprintf(
                "    \$s->splitTable(%s, %s, static function (Table \$t): void {\n",
                Statement::value($splitTable->name),
                Statement::value($splitTable->pattern->pattern),
            )
            . $splitTable->template->render('        ') . "\n"
            . '    })';

        if ($chain === []) {
            return $code . ";\n};\n";
        }

        foreach ($chain as $i => [$call, $comment]) {
            $code .= "\n        " . $call . ($i === count($chain) - 1 ? ';' : '') . ($comment !== null ? ' // ' . $comment : '');
        }

        return $code . "\n};\n";
    }
}
