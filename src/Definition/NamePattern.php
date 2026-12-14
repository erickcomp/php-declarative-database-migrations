<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

use DateTimeImmutable;

/**
 * Table name pattern of a split table, such as "log_{year}" or "events_{year}_{month}".
 *
 * Built-in segments: {year} (4 digits), {month} (2 digits), {yearmonth} (6 digits),
 * {n} (digits). Custom segments: {name:regex}, e.g. {tenant:[a-z]+}.
 */
final class NamePattern
{
    private const array BUILT_IN = [
        'year'      => '\d{4}',
        'month'     => '\d{2}',
        'yearmonth' => '\d{6}',
        'n'         => '\d+',
    ];

    public readonly string $regex;
    /** @var list<string> */
    public readonly array $segments;
    public readonly Period $period;

    public function __construct(public readonly string $pattern)
    {
        $segments = [];
        $regex    = '';
        $offset   = 0;

        if (preg_match_all('/\{([a-z_][a-z0-9_]*)(?::([^}]+))?\}/i', $pattern, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            throw new DefinitionException(sprintf('Split table pattern "%s" has no {segment}.', $pattern));
        }

        foreach ($matches as $match) {
            [$whole, $wholeOffset] = $match[0];
            $name                  = strtolower($match[1][0]);
            $custom                = isset($match[2]) ? $match[2][0] : null;

            if (in_array($name, $segments, true)) {
                throw new DefinitionException(sprintf('Segment {%s} appears twice in "%s".', $name, $pattern));
            }

            $expression = $custom ?? self::BUILT_IN[$name] ?? throw new DefinitionException(sprintf(
                'Unknown segment {%s} in "%s"; use {%s:regex} for custom segments.',
                $name,
                $pattern,
                $name,
            ));

            $regex     .= preg_quote(substr($pattern, $offset, $wholeOffset - $offset), '/');
            $regex     .= sprintf('(?<%s>%s)', $name, $expression);
            $offset     = $wholeOffset + strlen($whole);
            $segments[] = $name;
        }

        $regex .= preg_quote(substr($pattern, $offset), '/');

        $this->regex    = '/^' . $regex . '$/i';
        $this->segments = $segments;
        $this->period   = match ($segments) {
            ['year']          => Period::Year,
            ['yearmonth'], ['year', 'month'] => Period::Month,
            default           => Period::None,
        };
    }

    /**
     * The instance key of a table name (e.g. "2026" for log_2026), or null when the
     * name does not belong to the split table.
     */
    public function keyOf(string $tableName): ?string
    {
        if (preg_match($this->regex, $tableName, $matches) !== 1) {
            return null;
        }

        return implode('_', array_map(static fn (string $s): string => $matches[$s], $this->segments));
    }

    /** Table name for an instance key, as returned by {@see keyOf()}. */
    public function nameFor(string $key): string
    {
        $parts = $this->period === Period::Month && $this->segments === ['year', 'month'] && strlen($key) === 6 && ctype_digit($key)
            ? [substr($key, 0, 4), substr($key, 4, 2)]
            : explode('_', $key, count($this->segments));

        if (count($parts) !== count($this->segments)) {
            throw new DefinitionException(sprintf('Key "%s" does not fit split table pattern "%s".', $key, $this->pattern));
        }

        $name = $this->pattern;

        foreach ($this->segments as $i => $segment) {
            $name = preg_replace('/\{' . $segment . '(?::[^}]+)?\}/i', $parts[$i], $name, 1) ?? $name;
        }

        if ($this->keyOf($name) === null) {
            throw new DefinitionException(sprintf('Key "%s" does not fit split table pattern "%s".', $key, $this->pattern));
        }

        return $name;
    }

    /** Instance key of the period that contains $date (periodic patterns only). */
    public function keyForDate(DateTimeImmutable $date): string
    {
        return match ($this->period) {
            Period::Year  => $date->format('Y'),
            Period::Month => $this->segments === ['yearmonth'] ? $date->format('Ym') : $date->format('Y_m'),
            Period::None  => throw new DefinitionException(sprintf(
                'Split table pattern "%s" is not periodic: it needs {year}, {yearmonth} or {year} and {month}.',
                $this->pattern,
            )),
        };
    }

    /** Comparable number for a periodic key, so that keys can be ordered. */
    public function ordinal(string $key): ?int
    {
        $digits = str_replace('_', '', $key);

        return $this->period !== Period::None && ctype_digit($digits) ? (int) $digits : null;
    }
}
