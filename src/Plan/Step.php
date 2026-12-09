<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

use Closure;
use Doctrine\DBAL\Connection;

/**
 * One unit of a plan: a few SQL statements about one table, or a data operation.
 */
final readonly class Step
{
    /**
     * @param list<string>                     $sql     statements run in order (shown in the plan)
     * @param list<list<mixed>>                $params  positional parameters, one list per statement
     * @param list<list<string>>               $types   DBAL type names of the parameters
     * @param (Closure(Connection): void)|null $action  data operation run instead of $sql (batched backfills);
     *                                                  $sql then only describes it
     */
    public function __construct(
        public Phase $phase,
        public string $table,
        public string $description,
        public array $sql = [],
        public bool $destructive = false,
        public bool $blocking = false,
        public array $params = [],
        public array $types = [],
        public ?Closure $action = null,
    ) {
    }

    public function risk(): string
    {
        return match (true) {
            $this->destructive && $this->blocking => 'destructive, blocking',
            $this->destructive                    => 'destructive',
            $this->blocking                       => 'blocking',
            default                               => 'safe',
        };
    }
}
