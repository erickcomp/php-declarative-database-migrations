<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\State;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;

/**
 * The schema state table: one row per apply, with the plan that ran, how far it got,
 * the hashes of the definition and of the database before and after, and how long it took.
 *
 * The planner never reads it (the diff is always against the live database); it is for
 * auditing, for knowing where an interrupted apply stopped, and for saved plans.
 * The table is created on the first apply and is always ignored by the planner.
 */
final class StateTable
{
    private const int MAX_ERROR_LENGTH = 60_000;

    /** @var array<int, float> run id => hrtime of the start, in ms */
    private array $startedAt = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly string $table = Config::DEFAULT_STATE_TABLE,
    ) {
    }

    public function name(): string
    {
        return $this->table;
    }

    public function exists(): bool
    {
        return $this->connection->createSchemaManager()->tablesExist([$this->table]);
    }

    public function ensureExists(): void
    {
        if ($this->exists()) {
            return;
        }

        $string = static fn (string $name, int $length, bool $notNull = true): Column => Column::editor()
            ->setUnquotedName($name)->setTypeName(Types::STRING)->setLength($length)->setNotNull($notNull)->create();
        $integer = static fn (string $name, bool $notNull = true): Column => Column::editor()
            ->setUnquotedName($name)->setTypeName(Types::INTEGER)->setNotNull($notNull)->create();
        $text = static fn (string $name, bool $notNull = true): Column => Column::editor()
            ->setUnquotedName($name)->setTypeName(Types::TEXT)->setLength(16_777_215)->setNotNull($notNull)->create();
        $dateTime = static fn (string $name, bool $notNull = true): Column => Column::editor()
            ->setUnquotedName($name)->setTypeName(Types::DATETIME_IMMUTABLE)->setNotNull($notNull)->create();

        $table = Table::editor()
            ->setUnquotedName($this->table)
            ->setColumns(
                Column::editor()->setUnquotedName('id')->setTypeName(Types::INTEGER)->setAutoincrement(true)->create(),
                $string('status', 20),
                $string('source', 20),
                $string('plan_hash', 64),
                $string('schema_hash_before', 64, false),
                $string('schema_hash_after', 64, false),
                $string('definition_hash', 64, false),
                $integer('steps_total'),
                $integer('steps_done'),
                $text('steps'),
                $text('error', false),
                $dateTime('started_at'),
                $dateTime('finished_at', false),
                $integer('duration_ms', false),
                $string('applied_by', 190, false),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName($this->table . '_plan_hash_index')->setUnquotedColumnNames('plan_hash')->create(),
            )
            ->create();

        foreach ($this->connection->getDatabasePlatform()->getCreateTableSQL($table) as $sql) {
            $this->connection->executeStatement($sql);
        }
    }

    /**
     * Records the start of an apply and returns its id.
     *
     * @param string $source "live" (planned and applied in one go) or "saved" (a plan file)
     */
    public function start(Plan $plan, string $source, ?string $definitionHash = null): int
    {
        $this->connection->insert(
            $this->table,
            [
                'status'             => RunStatus::Running->value,
                'source'             => $source,
                'plan_hash'          => $plan->hash(),
                'schema_hash_before' => $plan->schemaHash,
                'definition_hash'    => $definitionHash,
                'steps_total'        => count($plan->steps),
                'steps_done'         => 0,
                'steps'              => json_encode(
                    [
                        ...array_map(static fn (Step $s): array => $s->toArray(), $plan->steps),
                        // Destructive steps left out on purpose: recorded as pending, not counted in steps_total.
                        ...array_map(static fn (string $d): array => ['description' => $d, 'destructive' => true, 'skipped' => true], $plan->skipped),
                    ],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
                ),
                'started_at'         => new DateTimeImmutable(),
                'applied_by'         => self::appliedBy(),
            ],
            ['started_at' => Types::DATETIME_IMMUTABLE],
        );

        $id = (int) $this->connection->lastInsertId();

        $this->startedAt[$id] = hrtime(true) / 1e6;

        return $id;
    }

    public function progress(int $id, int $stepsDone): void
    {
        $this->connection->update($this->table, ['steps_done' => $stepsDone], ['id' => $id]);
    }

    public function finish(int $id, int $stepsDone, ?string $schemaHashAfter): void
    {
        $this->end($id, RunStatus::Applied, $stepsDone, ['schema_hash_after' => $schemaHashAfter]);
    }

    public function fail(int $id, int $stepsDone, string $error, ?string $schemaHashAfter = null): void
    {
        $this->end($id, RunStatus::Failed, $stepsDone, [
            'error'             => mb_substr($error, 0, self::MAX_ERROR_LENGTH),
            'schema_hash_after' => $schemaHashAfter,
        ]);
    }

    /** @return list<StateRecord> newest first */
    public function history(int $limit = 20): array
    {
        if (! $this->exists()) {
            return [];
        }

        $platform = $this->connection->getDatabasePlatform();
        $sql      = $platform->modifyLimitQuery(
            sprintf('SELECT * FROM %s ORDER BY id DESC', $this->connection->quoteSingleIdentifier($this->table)),
            $limit,
        );

        return array_map($this->record(...), $this->connection->fetchAllAssociative($sql));
    }

    public function last(): ?StateRecord
    {
        return $this->history(1)[0] ?? null;
    }

    /** The most recent run of the plan with this hash. */
    public function lastRunOf(string $planHash): ?StateRecord
    {
        if (! $this->exists()) {
            return null;
        }

        $sql = $this->connection->getDatabasePlatform()->modifyLimitQuery(
            sprintf('SELECT * FROM %s WHERE plan_hash = ? ORDER BY id DESC', $this->connection->quoteSingleIdentifier($this->table)),
            1,
        );

        $row = $this->connection->fetchAssociative($sql, [$planHash]);

        return $row === false ? null : $this->record($row);
    }

    /** @param array<string, mixed> $values */
    private function end(int $id, RunStatus $status, int $stepsDone, array $values): void
    {
        $started  = $this->startedAt[$id] ?? null;
        $duration = $started === null ? null : (int) round(hrtime(true) / 1e6 - $started);
        unset($this->startedAt[$id]);

        $this->connection->update(
            $this->table,
            [
                'status'      => $status->value,
                'steps_done'  => $stepsDone,
                'finished_at' => new DateTimeImmutable(),
                'duration_ms' => $duration,
                ...$values,
            ],
            ['id' => $id],
            ['finished_at' => Types::DATETIME_IMMUTABLE],
        );
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): StateRecord
    {
        $row      = array_change_key_case($row, CASE_LOWER);
        $platform = $this->connection->getDatabasePlatform();
        $date     = static fn (mixed $v): ?DateTimeImmutable => $v === null
            ? null
            : (DateTimeImmutable::createFromFormat($platform->getDateTimeFormatString(), (string) $v)
                ?: new DateTimeImmutable((string) $v));
        $steps = json_decode((string) $row['steps'], true);

        return new StateRecord(
            id: (int) $row['id'],
            status: RunStatus::tryFrom((string) $row['status']) ?? RunStatus::Failed,
            source: (string) $row['source'],
            planHash: (string) $row['plan_hash'],
            schemaHashBefore: $row['schema_hash_before'] === null ? null : (string) $row['schema_hash_before'],
            schemaHashAfter: $row['schema_hash_after'] === null ? null : (string) $row['schema_hash_after'],
            definitionHash: $row['definition_hash'] === null ? null : (string) $row['definition_hash'],
            stepsTotal: (int) $row['steps_total'],
            stepsDone: (int) $row['steps_done'],
            steps: is_array($steps) ? array_values($steps) : [],
            error: $row['error'] === null ? null : (string) $row['error'],
            startedAt: $date($row['started_at']) ?? new DateTimeImmutable('@0'),
            finishedAt: $date($row['finished_at']),
            durationMs: $row['duration_ms'] === null ? null : (int) $row['duration_ms'],
            appliedBy: $row['applied_by'] === null ? null : (string) $row['applied_by'],
        );
    }

    private static function appliedBy(): ?string
    {
        $user = get_current_user();
        $host = gethostname();

        $value = trim(($user !== '' ? $user : '?') . '@' . ($host !== false ? $host : '?'));

        return mb_substr($value, 0, 190);
    }
}
