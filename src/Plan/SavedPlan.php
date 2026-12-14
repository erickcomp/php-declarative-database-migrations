<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Connection;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\TableBuilder;
use ErickComp\DeclarativeDatabaseMigrations\Execution\StalePlan;
use InvalidArgumentException;
use JsonException;

/**
 * A plan written to a file (`plan --out plan.json`) to be reviewed and applied later
 * (`apply plan.json`), exactly as it was reviewed.
 *
 * The file holds the steps with their SQL, a hash of the steps, and a hash of the database
 * structure the plan was made from. Before running, apply checks that the database still
 * has that structure and that planning again gives the same steps (same definition, same
 * data-dependent choices such as backfills, same split table instances); if anything differs it
 * refuses, and nothing runs.
 */
final readonly class SavedPlan
{
    public const string FORMAT  = 'erickcomp/declarative-database-migrations:plan';
    public const int    VERSION = 1;

    /**
     * @param list<array<string, mixed>> $steps
     * @param list<string>               $warnings
     * @param list<string>               $notices
     */
    public function __construct(
        public string $planHash,
        public ?string $schemaHash,
        public ?string $definitionHash,
        public string $platform,
        public ?string $database,
        public DateTimeImmutable $createdAt,
        public array $steps,
        public array $warnings = [],
        public array $notices = [],
    ) {
    }

    public static function fromPlan(Plan $plan, Connection $connection, ?string $definitionHash = null, ?DateTimeImmutable $now = null): self
    {
        return new self(
            planHash: $plan->hash(),
            schemaHash: $plan->schemaHash,
            definitionHash: $definitionHash,
            platform: TableBuilder::platformFamily($connection->getDatabasePlatform()),
            database: $connection->getDatabase(),
            createdAt: $now ?? new DateTimeImmutable(),
            steps: array_map(static fn (Step $s): array => $s->toArray(), $plan->steps),
            warnings: $plan->warnings,
            notices: $plan->notices,
        );
    }

    public static function read(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException(sprintf('Plan file %s not found.', $path));
        }

        return self::fromJson((string) file_get_contents($path), $path);
    }

    public static function fromJson(string $json, string $source = 'the plan'): self
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException(sprintf('%s is not valid JSON: %s', $source, $e->getMessage()), 0, $e);
        }

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            throw new InvalidArgumentException(sprintf('%s is not a plan saved by plan --out.', $source));
        }

        if (($data['version'] ?? null) !== self::VERSION) {
            throw new InvalidArgumentException(sprintf(
                '%s has format version %s; this version of the package reads version %d. Plan again.',
                $source,
                json_encode($data['version'] ?? null),
                self::VERSION,
            ));
        }

        $steps = $data['steps'] ?? null;

        if (! is_array($steps) || ! array_is_list($steps) || ! is_string($data['plan_hash'] ?? null)) {
            throw new InvalidArgumentException(sprintf('%s has no steps or no plan_hash.', $source));
        }

        $saved = new self(
            planHash: $data['plan_hash'],
            schemaHash: is_string($data['schema_hash'] ?? null) ? $data['schema_hash'] : null,
            definitionHash: is_string($data['definition_hash'] ?? null) ? $data['definition_hash'] : null,
            platform: (string) ($data['platform'] ?? ''),
            database: is_string($data['database'] ?? null) ? $data['database'] : null,
            createdAt: new DateTimeImmutable((string) ($data['created_at'] ?? 'now')),
            steps: $steps,
            warnings: array_values(array_map('strval', (array) ($data['warnings'] ?? []))),
            notices: array_values(array_map('strval', (array) ($data['notices'] ?? []))),
        );

        if ($saved->stepsHash() !== $saved->planHash) {
            throw new StalePlan(sprintf(
                'The steps in %s do not match its plan_hash: the file was edited after it was saved. Plan again.',
                $source,
            ));
        }

        return $saved;
    }

    public function toJson(): string
    {
        return json_encode([
            'format'                => self::FORMAT,
            'version'               => self::VERSION,
            'created_at'            => $this->createdAt->format(DateTimeInterface::ATOM),
            'platform'              => $this->platform,
            'database'              => $this->database,
            'plan_hash'             => $this->planHash,
            'schema_hash'           => $this->schemaHash,
            'definition_hash'       => $this->definitionHash,
            'has_destructive_steps' => $this->hasDestructiveSteps(),
            'steps'                 => $this->steps,
            'warnings'              => $this->warnings,
            'notices'               => $this->notices,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n";
    }

    public function write(string $path): void
    {
        if (file_put_contents($path, $this->toJson()) === false) {
            throw new InvalidArgumentException(sprintf('Cannot write the plan to %s.', $path));
        }
    }

    public function isEmpty(): bool
    {
        return $this->steps === [];
    }

    public function hasDestructiveSteps(): bool
    {
        foreach ($this->steps as $step) {
            if (($step['destructive'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /** The saved plan as a {@see Plan} to show it (data operations cannot run from it). */
    public function toPlan(): Plan
    {
        $phases = [];

        foreach (Phase::cases() as $phase) {
            $phases[$phase->label()] = $phase;
        }

        $steps = array_map(static fn (array $s): Step => new Step(
            phase: $phases[(string) ($s['phase'] ?? '')] ?? Phase::Expand,
            table: (string) ($s['table'] ?? ''),
            description: (string) ($s['description'] ?? ''),
            sql: array_values(array_map('strval', (array) ($s['sql'] ?? []))),
            destructive: (bool) ($s['destructive'] ?? false),
            blocking: (bool) ($s['blocking'] ?? false),
            params: array_values((array) ($s['params'] ?? [])),
            types: array_values((array) ($s['types'] ?? [])),
            checks: array_values(array_map(
                static fn (mixed $c): EmptinessCheck => new EmptinessCheck((string) ($c['sql'] ?? ''), (string) ($c['what'] ?? '')),
                (array) ($s['checks'] ?? []),
            )),
        ), $this->steps);

        return new Plan($steps, $this->warnings, $this->notices, $this->schemaHash);
    }

    /**
     * Checks that $current, planned just now against the same database, is the plan that
     * was saved.
     *
     * @throws StalePlan
     */
    public function assertMatches(Plan $current, Connection $connection): void
    {
        $platform = TableBuilder::platformFamily($connection->getDatabasePlatform());

        if ($this->platform !== '' && $this->platform !== $platform) {
            throw new StalePlan(sprintf(
                'The plan was made for %s, but this connection is %s. Nothing was changed.',
                $this->platform,
                $platform,
            ));
        }

        if ($this->schemaHash !== null && $current->schemaHash !== $this->schemaHash) {
            throw new StalePlan(sprintf(
                "The database structure changed since the plan was made (%s); nothing was changed. Plan again.\n%s",
                $this->createdAt->format(DateTimeInterface::ATOM),
                $this->describeDifference($current),
            ));
        }

        if ($current->hash() !== $this->planHash) {
            throw new StalePlan(sprintf(
                "Planning again now gives a different plan than the one saved on %s (the definition, the data or the date changed); nothing was changed. Plan again.\n%s",
                $this->createdAt->format(DateTimeInterface::ATOM),
                $this->describeDifference($current),
            ));
        }
    }

    private function stepsHash(): string
    {
        return hash('sha256', json_encode($this->steps, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    private function describeDifference(Plan $current): string
    {
        $saved = array_map(static fn (array $s): string => (string) ($s['description'] ?? ''), $this->steps);
        $now   = array_map(static fn (Step $s): string => $s->description, $current->steps);

        $lines = [];

        foreach (array_diff($saved, $now) as $description) {
            $lines[] = '  - only in the saved plan: ' . $description;
        }

        foreach (array_diff($now, $saved) as $description) {
            $lines[] = '  + only in a new plan:     ' . $description;
        }

        if ($lines === []) {
            $lines[] = '  (same steps, different SQL or order)';
        }

        return implode("\n", $lines);
    }
}
