<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

/**
 * Which instances of a split table receive schema changes made to its template.
 * Instances outside the policy are left as they are: no ALTER, no warning.
 */
final readonly class Evolve
{
    /** @param 'all'|'none'|'current'|'since' $mode */
    private function __construct(
        private string $mode,
        private ?string $since = null,
    ) {
    }

    /**
     * Default: only the current period and the ones after it. Past periods are treated as
     * immutable (the usual expectation for log tables). Non-periodic split tables evolve nothing.
     */
    public static function currentOnward(): self
    {
        return new self('current');
    }

    /** Instances whose key is at least $key, e.g. since(2026) for log_{year}. */
    public static function since(int|string $key): self
    {
        return new self('since', (string) $key);
    }

    public static function all(): self
    {
        return new self('all');
    }

    public static function none(): self
    {
        return new self('none');
    }

    public function applies(NamePattern $pattern, string $key, ?string $currentKey): bool
    {
        return match ($this->mode) {
            'all'     => true,
            'none'    => false,
            'current' => $currentKey !== null && self::compare($pattern, $key, $currentKey) >= 0,
            'since'   => self::compare($pattern, $key, (string) $this->since) >= 0,
        };
    }

    public function describe(): string
    {
        return match ($this->mode) {
            'all'     => 'all instances',
            'none'    => 'no instances',
            'current' => 'current period onward',
            'since'   => 'since ' . $this->since,
        };
    }

    private static function compare(NamePattern $pattern, string $a, string $b): int
    {
        $ordinalA = $pattern->ordinal($a);
        $ordinalB = $pattern->ordinal($b);

        return $ordinalA !== null && $ordinalB !== null ? $ordinalA <=> $ordinalB : strcmp($a, $b);
    }
}
