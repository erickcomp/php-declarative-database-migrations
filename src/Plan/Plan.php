<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

/**
 * An ordered list of steps that brings the database to the declared schema,
 * plus what the planner noticed but left alone.
 */
final readonly class Plan
{
    /** @var list<Step> */
    public array $steps;

    /**
     * @param list<Step>   $steps
     * @param list<string> $warnings things that probably need attention (undeclared objects)
     * @param list<string> $notices    informational (split table instances left as they are)
     * @param string|null  $schemaHash {@see SchemaFingerprint} of the database the plan was made from
     * @param list<string> $skipped    destructive steps left out on purpose ({@see SkipDestructive}); still pending
     */
    public function __construct(
        array $steps,
        public array $warnings = [],
        public array $notices = [],
        public ?string $schemaHash = null,
        public array $skipped = [],
    ) {
        usort($steps, static fn (Step $a, Step $b): int => $a->phase->value <=> $b->phase->value);

        $this->steps = $steps;
    }

    public function isEmpty(): bool
    {
        return $this->steps === [];
    }

    /**
     * Identifies the plan by what it does: two plans with the same hash run the same
     * statements on the same tables, in the same order.
     */
    public function hash(): string
    {
        return hash('sha256', json_encode(
            array_map(static fn (Step $step): array => $step->toArray(), $this->steps),
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    public function hasDestructiveSteps(): bool
    {
        foreach ($this->steps as $step) {
            if ($step->destructive) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> every SQL statement, in order (data operations as comments) */
    public function toSql(): array
    {
        $sql = [];

        foreach ($this->steps as $step) {
            foreach ($step->checks as $check) {
                $sql[] = sprintf('-- requireEmpty: %s must return 0', $check->sql);
            }

            if ($step->action !== null) {
                $sql[] = '-- ' . $step->description;

                continue;
            }

            array_push($sql, ...$step->sql);
        }

        return $sql;
    }

    public function toText(): string
    {
        if ($this->isEmpty()) {
            $text = "Nothing to do: the database matches the definition.\n";
        } else {
            $text = '';

            foreach ($this->steps as $i => $step) {
                $text .= sprintf("%d. [%s] %s (%s)\n", $i + 1, $step->phase->label(), $step->description, $step->risk());

                foreach ($step->checks as $check) {
                    $text .= sprintf("   -- requireEmpty: %s must be empty, checked again on apply: %s\n", $check->what, $check->sql);
                }

                foreach ($step->sql as $j => $statement) {
                    $params = $step->params[$j] ?? [];
                    $text  .= '   ' . $statement . ($params === [] ? '' : '  -- params: ' . json_encode($params)) . "\n";
                }
            }
        }

        foreach ($this->skipped as $skipped) {
            $text .= 'skipped (destructive, still pending): ' . $skipped . "\n";
        }

        foreach ($this->warnings as $warning) {
            $text .= 'warning: ' . $warning . "\n";
        }

        foreach ($this->notices as $notice) {
            $text .= 'notice: ' . $notice . "\n";
        }

        return $text;
    }
}
