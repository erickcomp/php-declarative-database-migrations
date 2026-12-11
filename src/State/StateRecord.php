<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\State;

use DateTimeImmutable;

/** One apply, as recorded in the state table. */
final readonly class StateRecord
{
    /** @param list<array<string, mixed>> $steps the steps of the plan, as {@see \ErickComp\DeclarativeDatabaseMigrations\Plan\Step::toArray()} */
    public function __construct(
        public int $id,
        public RunStatus $status,
        public string $source,
        public string $planHash,
        public ?string $schemaHashBefore,
        public ?string $schemaHashAfter,
        public ?string $definitionHash,
        public int $stepsTotal,
        public int $stepsDone,
        public array $steps,
        public ?string $error,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $finishedAt,
        public ?int $durationMs,
        public ?string $appliedBy,
    ) {
    }

    /** @return list<string> descriptions of the destructive steps that this apply left pending */
    public function skipped(): array
    {
        $skipped = [];

        foreach ($this->steps as $step) {
            if (($step['skipped'] ?? false) === true) {
                $skipped[] = (string) ($step['description'] ?? '');
            }
        }

        return $skipped;
    }
}
