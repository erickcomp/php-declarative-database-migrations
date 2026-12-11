<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Patch;

/** One line of "ddm patches": a declared patch, an applied one, or both. */
final readonly class PatchStatus
{
    public const string PENDING = 'pending';
    public const string APPLIED = 'applied';
    public const string MARKED  = 'marked';
    /** Applied, but the file changed since; it does not run again. */
    public const string CHANGED = 'changed';
    /** Recorded as applied, but no file declares it anymore. */
    public const string NO_FILE = 'no file';

    public function __construct(
        public string $id,
        public string $status,
        public ?PatchPhase $phase,
        public ?AppliedPatch $applied,
    ) {
    }
}
