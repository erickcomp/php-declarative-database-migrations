<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

use Closure;
use DateTimeImmutable;

/**
 * A set of tables that share one structure and a name pattern, such as log_2025,
 * log_2026, log_2027 (manual partitioning). Tables matching the pattern are never
 * dropped by the planner.
 */
final class SplitTable
{
    public readonly NamePattern $pattern;
    public private(set) int $ensureAhead = 0;
    public private(set) Evolve $evolve;
    /** @var array<string, true> */
    private array $frozen = [];
    /** @var (Closure(DateTimeImmutable): list<string>)|null */
    public private(set) ?Closure $instanceProvider = null;

    public function __construct(
        public readonly string $name,
        string $pattern,
        public readonly Table $template,
    ) {
        $this->pattern = new NamePattern($pattern);
        $this->evolve  = Evolve::currentOnward();
    }

    /**
     * On every apply, make sure the current period and the next $periods ones exist.
     * Needs a periodic pattern ({year}, {yearmonth} or {year}_{month}).
     */
    public function ensureAhead(int $periods = 1): self
    {
        if ($periods < 0) {
            throw new DefinitionException('ensureAhead() needs zero or more periods.');
        }

        if ($this->pattern->period === Period::None) {
            throw new DefinitionException(sprintf(
                'Split table "%s" has a non-periodic pattern; use instances() instead of ensureAhead().',
                $this->name,
            ));
        }

        $this->ensureAhead = $periods;

        return $this;
    }

    public function evolve(Evolve $evolve): self
    {
        $this->evolve = $evolve;

        return $this;
    }

    /**
     * Legacy instances that are protected but never altered nor reported.
     *
     * @param list<int|string> $keys
     */
    public function freeze(array $keys): self
    {
        foreach ($keys as $key) {
            $this->frozen[(string) $key] = true;
        }

        return $this;
    }

    /**
     * Instance keys that must exist, computed at plan time. For non-periodic patterns.
     *
     * @param Closure(DateTimeImmutable): list<string> $provider
     */
    public function instances(Closure $provider): self
    {
        $this->instanceProvider = $provider;

        return $this;
    }

    /** @return list<string> */
    public function frozenKeys(): array
    {
        return array_map(strval(...), array_keys($this->frozen));
    }

    public function isFrozen(string $key): bool
    {
        return isset($this->frozen[$key]);
    }

    /** @return list<string> instance keys that must exist at $now */
    public function requiredKeys(DateTimeImmutable $now): array
    {
        $keys = [];

        if ($this->pattern->period !== Period::None && $this->ensureAhead > 0) {
            for ($i = 0; $i <= $this->ensureAhead; $i++) {
                $keys[] = $this->pattern->keyForDate($this->pattern->period->advance($now, $i));
            }
        }

        if ($this->instanceProvider !== null) {
            foreach (($this->instanceProvider)($now) as $key) {
                $keys[] = (string) $key;
            }
        }

        return array_values(array_unique($keys));
    }

    public function currentKey(DateTimeImmutable $now): ?string
    {
        return $this->pattern->period === Period::None ? null : $this->pattern->keyForDate($now);
    }

    public function evolves(string $key, DateTimeImmutable $now): bool
    {
        return ! $this->isFrozen($key) && $this->evolve->applies($this->pattern, $key, $this->currentKey($now));
    }
}
