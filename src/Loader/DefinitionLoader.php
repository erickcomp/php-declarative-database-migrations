<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Loader;

use Closure;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\DbmlLoader;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DataPatch;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DataPatchLoader;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Loads definition files: PHP files that return a closure receiving the {@see Database}, and
 * DBML files (see {@see DbmlLoader}). Directories are read recursively, files in path order,
 * so that a module can extend() a table defined in a file loaded before it. Data patch files
 * (see {@see DataPatchLoader}) are loaded from their own paths into the same {@see Database}.
 */
final class DefinitionLoader
{
    /**
     * @param bool $dbmlExplicitNullability every DBML column must say "null" or "not null"
     * @param bool $nullableByDefault       PHP definitions: columns accept NULL unless they say notNull()
     * @param list<string> $patchPaths      directories (or files) with data patch files
     * @param (Closure(class-string<DataPatch>): DataPatch)|null $patchResolver
     */
    public function __construct(
        private readonly bool $dbmlExplicitNullability = false,
        private readonly bool $nullableByDefault = true,
        private readonly array $patchPaths = [],
        private readonly ?Closure $patchResolver = null,
    ) {
    }

    /** With the options of the configuration (DBML, nullability, data patches). */
    public static function for(Config $config): self
    {
        return new self($config->dbmlExplicitNullability, $config->nullableByDefault, $config->patchPaths, $config->patchResolver);
    }

    /** @param list<string> $paths */
    public function load(array $paths): Database
    {
        $database = new Database($this->nullableByDefault);

        foreach ($paths as $path) {
            foreach ($this->filesIn($path) as $file) {
                if (self::isDbml($file)) {
                    (new DbmlLoader($this->dbmlExplicitNullability))->loadFile($file, $database);

                    continue;
                }

                $definition = (static fn (string $__file): mixed => require $__file)($file);

                if (! $definition instanceof Closure) {
                    throw new DefinitionException(sprintf(
                        'Definition file %s must return a closure: return static function (Database $s): void { ... };',
                        $file,
                    ));
                }

                $definition($database);
            }
        }

        (new DataPatchLoader($this->patchResolver))->loadInto($database, $this->patchPaths);

        $database->validate();

        return $database;
    }

    /**
     * A hash of the definition files (names relative to their path, and contents), stored
     * in the state table and in saved plans to tell which definition produced a plan.
     *
     * @param list<string> $paths
     */
    public function fingerprint(array $paths): string
    {
        $context = hash_init('sha256');

        foreach ($paths as $path) {
            $base = is_dir($path) ? rtrim($path, '/\\') . DIRECTORY_SEPARATOR : '';

            foreach ($this->filesIn($path) as $file) {
                $name = $base !== '' && str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file);
                $code = (string) file_get_contents($file);

                hash_update($context, str_replace('\\', '/', $name) . "\0" . strlen($code) . "\0" . $code);
            }
        }

        return hash_final($context);
    }

    /** @return list<string> */
    private function filesIn(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }

        if (! is_dir($path)) {
            throw new DefinitionException(sprintf('Definition path %s does not exist.', $path));
        }

        $files    = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && ($file->getExtension() === 'php' || self::isDbml($file->getPathname()))) {
                $files[] = $file->getPathname();
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    private static function isDbml(string $file): bool
    {
        return strtolower(pathinfo($file, PATHINFO_EXTENSION)) === 'dbml';
    }
}
