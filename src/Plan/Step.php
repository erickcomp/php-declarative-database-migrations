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
     * @param (Closure(Connection, ?int): void)|null $action data operation run instead of $sql (batched backfills,
     *                                                       data patches), given the connection and the id of the
     *                                                       apply in the state table; $sql then only describes it
     * @param list<EmptinessCheck>             $checks  run before the step; a non-zero count stops the apply
     *                                                   (drops declared with requireEmpty: true)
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
        public array $checks = [],
    ) {
    }

    /**
     * The step as plain data, as written to saved plans.
     *
     * @return array{phase: string, table: string, description: string, sql: list<string>, params: list<list<mixed>>, types: list<list<string>>, destructive: bool, blocking: bool, data_operation: bool, checks?: list<array{sql: string, what: string}>}
     */
    public function toArray(): array
    {
        $array = [
            'phase'          => $this->phase->label(),
            'table'          => $this->table,
            'description'    => $this->description,
            'sql'            => $this->sql,
            'params'         => $this->params,
            'types'          => $this->types,
            'destructive'    => $this->destructive,
            'blocking'       => $this->blocking,
            'data_operation' => $this->action !== null,
        ];

        // Only when present, so that plans and hashes of steps without checks stay as they were.
        if ($this->checks !== []) {
            $array['checks'] = array_map(static fn (EmptinessCheck $check): array => $check->toArray(), $this->checks);
        }

        return $array;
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
