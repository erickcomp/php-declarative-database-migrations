<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Patch;

use Closure;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Loads data patch files: PHP files that return a {@see DataPatch} instance or the name of a
 * DataPatch class. The file name without ".php" is the id of the patch, so it must be unique
 * across all the paths.
 *
 * @internal
 */
final readonly class DataPatchLoader
{
    /**
     * @param (Closure(class-string): DataPatch)|null $resolver builds a patch from the class name a file
     *                                                          returns (default: new $class); the Laravel
     *                                                          bridge resolves it from the container
     */
    public function __construct(private ?Closure $resolver = null)
    {
    }

    /** @param list<string> $paths directories (or files); a directory that does not exist is an error */
    public function loadInto(Database $database, array $paths): void
    {
        foreach ($paths as $path) {
            foreach (self::filesIn($path) as $file) {
                $id = pathinfo($file, PATHINFO_FILENAME);

                if (isset($database->dataPatches()[$id])) {
                    throw new DefinitionException(sprintf(
                        'Data patch "%s" is defined twice (%s and %s); file names must be unique across the patch paths.',
                        $id,
                        $database->dataPatches()[$id]->file ?? '?',
                        $file,
                    ));
                }

                $database->dataPatch(
                    $id,
                    $this->instantiate($file),
                    hash_file('sha256', $file) ?: '',
                    $file,
                );
            }
        }
    }

    private function instantiate(string $file): DataPatch
    {
        $value = (static fn (string $__file): mixed => require $__file)($file);

        if (is_string($value) && class_exists($value) && is_subclass_of($value, DataPatch::class)) {
            $patch = $this->resolver !== null ? ($this->resolver)($value) : new $value();

            if ($patch instanceof DataPatch) {
                return $patch;
            }
        }

        if ($value instanceof DataPatch) {
            return $value;
        }

        throw new DefinitionException(sprintf(
            'Data patch file %s must return an instance of %s (return new class extends DataPatch { ... };) or the name of such a class.',
            $file,
            DataPatch::class,
        ));
    }

    /** @return list<string> */
    private static function filesIn(string $path): array
    {
        if (is_file($path)) {
            return [$path];
        }

        if (! is_dir($path)) {
            throw new DefinitionException(sprintf('Data patch path %s does not exist.', $path));
        }

        $files    = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }
}
