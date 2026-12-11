<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Patch;

use DateTimeImmutable;

/** A row of the data patches table. */
final readonly class AppliedPatch
{
    public const string HOW_APPLIED = 'applied';
    public const string HOW_MARKED  = 'marked';

    /** @param string $how "applied" (it ran) or "marked" (recorded with patches:mark-applied, without running) */
    public function __construct(
        public string $id,
        public string $hash,
        public string $how,
        public DateTimeImmutable $appliedAt,
        public ?int $runId = null,
        public ?int $durationMs = null,
        public ?string $appliedBy = null,
    ) {
    }
}
