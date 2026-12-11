<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Executor;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;
use PHPUnit\Framework\TestCase;

/**
 * Runs against the database in DDM_TEST_DATABASE_URL (e.g. mysql://root:secret@127.0.0.1:3306/ddm),
 * or an in-memory SQLite database when it is not set. Every test starts from an empty database.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::connect();
        $this->dropEverything();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public static function connect(): Connection
    {
        $url = getenv('DDM_TEST_DATABASE_URL');

        if ($url === false || $url === '') {
            return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        }

        $params = (new DsnParser([
            'mysql'      => 'pdo_mysql',
            'mariadb'    => 'pdo_mysql',
            'postgres'   => 'pdo_pgsql',
            'postgresql' => 'pdo_pgsql',
            'pgsql'      => 'pdo_pgsql',
            'sqlite'     => 'pdo_sqlite',
            'sqlsrv'     => 'pdo_sqlsrv',
            'mssql'      => 'pdo_sqlsrv',
        ]))->parse($url);

        if (($params['driver'] ?? null) === 'pdo_sqlsrv') {
            $params['driverOptions'] = ['TrustServerCertificate' => 1];
        }

        return DriverManager::getConnection($params);
    }

    protected function dropEverything(): void
    {
        $tables = $this->connection->createSchemaManager()->introspectTables();

        foreach ((new Schema($tables))->toDropSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /** @param Closure(Database): void $definition */
    /** Most tests are written with Laravel's rule (NOT NULL unless nullable()); pass true for SQL's. */
    protected function define(Closure $definition, bool $nullableByDefault = false): Database
    {
        $database = new Database($nullableByDefault);
        $definition($database);
        $database->validate();

        return $database;
    }

    protected function plan(Database $database, ?Config $config = null, ?DateTimeImmutable $now = null): Plan
    {
        return (new Planner($this->connection, $config ?? new Config()))->plan($database, $now);
    }

    protected function apply(Database $database, ?Config $config = null, bool $allowDestructive = false, ?DateTimeImmutable $now = null): Plan
    {
        $plan = $this->plan($database, $config, $now);
        (new Executor($this->connection))->apply($plan, $allowDestructive);

        return $plan;
    }

    /** The property that matters most: right after apply, the plan is empty. */
    protected function assertConverged(Database $database, ?Config $config = null, ?DateTimeImmutable $now = null): void
    {
        $plan = $this->plan($database, $config, $now);

        self::assertTrue($plan->isEmpty(), "Expected an empty plan after apply, got:\n" . $plan->toText());
    }

    /** @param list<array<string, mixed>> $rows */
    protected function insert(string $table, array $rows): void
    {
        foreach ($rows as $row) {
            $this->connection->insert($table, $row);
        }
    }

    /** @return list<string> */
    protected function tableNames(): array
    {
        $names = array_map(
            static fn ($t): string => $t->getObjectName()->getUnqualifiedName()->getValue(),
            $this->connection->createSchemaManager()->introspectTables(),
        );
        sort($names);

        return $names;
    }

    /** @return list<string> */
    protected function columnNames(string $table): array
    {
        $columns = $this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName($table);

        return array_values(array_map(static fn ($c): string => strtolower($c->getObjectName()->getIdentifier()->getValue()), $columns));
    }

    protected function platformIs(string $family): bool
    {
        return \ErickComp\DeclarativeDatabaseMigrations\Dbal\TableBuilder::platformFamily($this->connection->getDatabasePlatform()) === $family;
    }
}
