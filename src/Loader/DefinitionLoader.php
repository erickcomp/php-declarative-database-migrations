<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Loader;

use Closure;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Loads definition files. Each file returns a closure that receives the {@see Database}.
 * Directories are read recursively, files in path order, so that a module can extend()
 * a table defined in a file loaded before it.
 */
final class DefinitionLoader
{
    /** @param list<string> $paths */
    public function load(array $paths): Database
    {
        $database = new Database();

        foreach ($paths as $path) {
            foreach ($this->filesIn($path) as $file) {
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

        $database->validate();

        return $database;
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
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }
}
