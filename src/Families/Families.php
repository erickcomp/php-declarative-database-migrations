<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Families;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\TableBuilder;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\TableFamily;
use ErickComp\DeclarativeDatabaseMigrations\Naming\IdentifierNamer;

/**
 * Runtime access to table families, for applications that pick or create the table
 * of a period while running:
 *
 *     $table = $families->tableFor('log', new DateTimeImmutable());   // "log_2026"
 *     $families->ensure('log', new DateTimeImmutable('+1 year'));     // creates log_2027 if missing
 */
final class Families
{
    /** @var array<string, true> tables known to exist, per process */
    private array $known = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Database $database,
    ) {
    }

    /** Table name of the instance that holds $date (periodic families) or of key $key. */
    public function tableFor(string $family, DateTimeInterface|int|string $dateOrKey): string
    {
        $definition = $this->family($family);

        return $definition->pattern->nameFor($this->keyFor($definition, $dateOrKey));
    }

    /**
     * Creates the instance when it does not exist yet, with the template's structure.
     * Idempotent and cheap after the first call in a process. Returns the table name.
     */
    public function ensure(string $family, DateTimeInterface|int|string $dateOrKey): string
    {
        $definition = $this->family($family);
        $name       = $definition->pattern->nameFor($this->keyFor($definition, $dateOrKey));
        $key        = strtolower($name);

        if (isset($this->known[$key])) {
            return $name;
        }

        $schemaManager = $this->connection->createSchemaManager();

        if (! $schemaManager->tableExists($name)) {
            $platform = $this->connection->getDatabasePlatform();
            $builder  = new TableBuilder($platform, new IdentifierNamer($platform instanceof AbstractMySQLPlatform ? 64 : 63));
            $table    = $builder->build($definition->template, $name);

            try {
                foreach ($platform->getCreateTableSQL($table) as $sql) {
                    $this->connection->executeStatement($sql);
                }
            } catch (\Doctrine\DBAL\Exception\TableExistsException) {
                // Another process created it in the meantime.
            }
        }

        $this->known[$key] = true;

        return $name;
    }

    /** @return list<string> existing instance tables of the family, oldest first */
    public function instances(string $family): array
    {
        $definition = $this->family($family);
        $instances  = [];

        foreach ($this->connection->createSchemaManager()->introspectTableNames() as $tableName) {
            $name = $tableName->getUnqualifiedName()->getValue();
            $key  = $definition->pattern->keyOf($name);

            if ($key !== null) {
                $instances[$key] = $name;
            }
        }

        uksort($instances, static fn (string $a, string $b): int => ($definition->pattern->ordinal($a) ?? 0) <=> ($definition->pattern->ordinal($b) ?? 0) ?: strcmp($a, $b));

        return array_values($instances);
    }

    private function family(string $name): TableFamily
    {
        foreach ($this->database->families() as $family) {
            if (strcasecmp($family->name, $name) === 0) {
                return $family;
            }
        }

        throw new DefinitionException(sprintf('Unknown table family "%s".', $name));
    }

    private function keyFor(TableFamily $family, DateTimeInterface|int|string $dateOrKey): string
    {
        return $dateOrKey instanceof DateTimeInterface
            ? $family->pattern->keyForDate(DateTimeImmutable::createFromInterface($dateOrKey))
            : (string) $dateOrKey;
    }
}
