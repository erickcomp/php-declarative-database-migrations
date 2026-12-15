<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Patch;

/**
 * A data patch found in the patches paths (or registered in code).
 *
 * @internal
 */
final readonly class DeclaredPatch
{
    /**
     * @param string      $hash sha256 of the file that defines it
     * @param string|null $file where it was loaded from
     */
    public function __construct(
        public string $id,
        public DataPatch $patch,
        public string $hash,
        public ?string $file = null,
    ) {
    }
}
