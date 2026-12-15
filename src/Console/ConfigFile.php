<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;

/**
 * Reads the CLI configuration file (ddm.php by default):
 *
 *     return [
 *         'connection' => ['url' => 'mysql://user:secret@127.0.0.1/app'],   // or DBAL params, or fn (): Connection
 *         'paths'      => [__DIR__ . '/database/schema'],
 *         'ignore'     => ['migrations', '/^tmp_/'],
 *         'undeclared' => ['tables' => 'report', 'columns' => 'report'],
 *         'patches'    => [__DIR__ . '/database/patches'],                   // default when it exists
 *     ];
 */
final readonly class ConfigFile
{
    private function __construct(
        public Config $config,
        private Closure $connectionFactory,
    ) {
    }

    public static function load(string $path): self
    {
        if (! is_file($path)) {
            throw new DefinitionException(sprintf('Configuration file %s not found. Create it or pass --config.', $path));
        }

        $values = (static fn (string $__file): mixed => require $__file)($path);

        if (! is_array($values)) {
            throw new DefinitionException(sprintf('Configuration file %s must return an array.', $path));
        }

        /** @var array<string, mixed> $values */
        return self::fromArray($values, dirname((string) realpath($path)), sprintf('Configuration file %s', $path));
    }

    /**
     * Builds the configuration from the values of a ddm.php file, for adapters that read their
     * settings elsewhere. Relative paths are relative to $baseDir; $source names where the values
     * came from, in error messages.
     *
     * @param array<string, mixed> $values
     */
    public static function fromArray(array $values, string $baseDir, string $source = 'The configuration'): self
    {
        $connection = $values['connection'] ?? throw new DefinitionException(sprintf('%s has no "connection".', $source));

        $factory = match (true) {
            $connection instanceof Closure => $connection,
            $connection instanceof Connection => static fn (): Connection => $connection,
            is_array($connection) => static fn (): Connection => self::connect($connection),
            is_string($connection) => static fn (): Connection => self::connect(['url' => $connection]),
            default => throw new DefinitionException('"connection" must be DBAL parameters, a URL, a Connection or a closure.'),
        };

        $absolute = static fn (string $p): string => str_starts_with($p, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $p) === 1 ? $p : $baseDir . '/' . $p;

        $values['paths'] = array_map($absolute, array_values((array) ($values['paths'] ?? ['database/schema'])));

        // Without "patches", database/patches is used when it exists; paths given explicitly must exist.
        $values['patches'] = array_key_exists('patches', $values)
            ? array_map($absolute, array_values((array) $values['patches']))
            : (is_dir($baseDir . '/database/patches') ? [$baseDir . '/database/patches'] : []);

        return new self(Config::fromArray($values), $factory);
    }

    public function connection(): Connection
    {
        $connection = ($this->connectionFactory)();

        if (! $connection instanceof Connection) {
            throw new DefinitionException('The "connection" closure must return a Doctrine\DBAL\Connection.');
        }

        return $connection;
    }

    /** @param array<string, mixed> $params */
    private static function connect(array $params): Connection
    {
        if (isset($params['url']) && is_string($params['url'])) {
            $url = $params['url'];
            unset($params['url']);

            $params = [...(new DsnParser([
                'mysql'      => 'pdo_mysql',
                'mariadb'    => 'pdo_mysql',
                'postgres'   => 'pdo_pgsql',
                'postgresql' => 'pdo_pgsql',
                'pgsql'      => 'pdo_pgsql',
                'sqlite'     => 'pdo_sqlite',
                'sqlsrv'     => 'pdo_sqlsrv',
                'mssql'      => 'pdo_sqlsrv',
            ]))->parse($url), ...$params];
        }

        /** @phpstan-ignore argument.type */
        return DriverManager::getConnection($params);
    }
}
