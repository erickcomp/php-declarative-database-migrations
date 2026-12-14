<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Patch;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;

/**
 * The data patches table: one row per patch that ran (or was marked as applied), with the hash of
 * its file. Created when the first patch runs and always ignored by the planner.
 */
final class DataPatchTable
{
    private bool $exists = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $table = Config::DEFAULT_PATCHES_TABLE,
    ) {
    }

    public function name(): string
    {
        return $this->table;
    }

    public function exists(): bool
    {
        return $this->exists = $this->exists || $this->connection->createSchemaManager()->tablesExist([$this->table]);
    }

    public function ensureExists(): void
    {
        if ($this->exists()) {
            return;
        }

        $string = static fn (string $name, int $length, bool $notNull = true): Column => Column::editor()
            ->setUnquotedName($name)->setTypeName(Types::STRING)->setLength($length)->setNotNull($notNull)->create();
        $integer = static fn (string $name): Column => Column::editor()
            ->setUnquotedName($name)->setTypeName(Types::INTEGER)->setNotNull(false)->create();

        $table = Table::editor()
            ->setUnquotedName($this->table)
            ->setColumns(
                $string('id', 190),
                $string('hash', 64),
                $string('how', 10),
                Column::editor()->setUnquotedName('applied_at')->setTypeName(Types::DATETIME_IMMUTABLE)->create(),
                $integer('run_id'),
                $integer('duration_ms'),
                $string('applied_by', 190, false),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->create();

        foreach ($this->connection->getDatabasePlatform()->getCreateTableSQL($table) as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->exists = true;
    }

    /** @return array<string, AppliedPatch> keyed by id, in the order they were applied */
    public function applied(): array
    {
        if (! $this->exists()) {
            return [];
        }

        $platform = $this->connection->getDatabasePlatform();
        $date     = static fn (mixed $v): DateTimeImmutable => DateTimeImmutable::createFromFormat($platform->getDateTimeFormatString(), (string) $v)
            ?: new DateTimeImmutable((string) $v);
        $applied = [];
        $rows    = $this->connection->fetchAllAssociative(sprintf(
            'SELECT * FROM %s ORDER BY applied_at, id',
            $this->connection->quoteSingleIdentifier($this->table),
        ));

        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);

            $applied[(string) $row['id']] = new AppliedPatch(
                id: (string) $row['id'],
                hash: (string) $row['hash'],
                how: (string) $row['how'],
                appliedAt: $date($row['applied_at']),
                runId: $row['run_id'] === null ? null : (int) $row['run_id'],
                durationMs: $row['duration_ms'] === null ? null : (int) $row['duration_ms'],
                appliedBy: $row['applied_by'] === null ? null : (string) $row['applied_by'],
            );
        }

        return $applied;
    }

    /** @param string $how {@see AppliedPatch::HOW_APPLIED} or {@see AppliedPatch::HOW_MARKED} */
    public function record(string $id, string $hash, string $how, ?int $runId = null, ?int $durationMs = null): void
    {
        $this->ensureExists();

        $user = get_current_user();
        $host = gethostname();

        $this->connection->insert(
            $this->table,
            [
                'id'          => $id,
                'hash'        => $hash,
                'how'         => $how,
                'applied_at'  => new DateTimeImmutable(),
                'run_id'      => $runId,
                'duration_ms' => $durationMs,
                'applied_by'  => mb_substr(($user !== '' ? $user : '?') . '@' . ($host !== false ? $host : '?'), 0, 190),
            ],
            ['applied_at' => Types::DATETIME_IMMUTABLE],
        );
    }
}
