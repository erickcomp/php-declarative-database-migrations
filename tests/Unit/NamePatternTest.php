<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Unit;

use DateTimeImmutable;
use ErickComp\DeclarativeDatabaseMigrations\Config\NameMatcher;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Evolve;
use ErickComp\DeclarativeDatabaseMigrations\Definition\NamePattern;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Period;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Definition\SplitTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NamePatternTest extends TestCase
{
    public function testYearPattern(): void
    {
        $pattern = new NamePattern('log_{year}');

        self::assertSame(Period::Year, $pattern->period);
        self::assertSame('2026', $pattern->keyOf('log_2026'));
        self::assertNull($pattern->keyOf('log_26'));
        self::assertNull($pattern->keyOf('log_2026_old'));
        self::assertNull($pattern->keyOf('catalog_2026'));
        self::assertSame('log_2027', $pattern->nameFor('2027'));
        self::assertSame('2026', $pattern->keyForDate(new DateTimeImmutable('2026-12-31')));
    }

    public function testYearMonthPatterns(): void
    {
        $compact = new NamePattern('events_{yearmonth}');
        $split   = new NamePattern('events_{year}_{month}');

        self::assertSame(Period::Month, $compact->period);
        self::assertSame(Period::Month, $split->period);
        self::assertSame('202612', $compact->keyForDate(new DateTimeImmutable('2026-12-09')));
        self::assertSame('2026_12', $split->keyForDate(new DateTimeImmutable('2026-12-09')));
        self::assertSame('events_2026_12', $split->nameFor('2026_12'));
        self::assertSame('2026_12', $split->keyOf('events_2026_12'));
    }

    public function testCustomSegmentIsNotPeriodic(): void
    {
        $pattern = new NamePattern('tenant_{tenant:[a-z]+}_orders');

        self::assertSame(Period::None, $pattern->period);
        self::assertSame('acme', $pattern->keyOf('tenant_acme_orders'));
        self::assertSame('tenant_acme_orders', $pattern->nameFor('acme'));
    }

    public function testUnknownSegmentIsRejected(): void
    {
        $this->expectException(DefinitionException::class);
        new NamePattern('log_{decade}');
    }

    public function testEnsureAheadAcrossYearEnd(): void
    {
        $splitTable = (new SplitTable('log', 'log_{year}', new Table('log')))->ensureAhead(1);

        self::assertSame(['2026', '2027'], $splitTable->requiredKeys(new DateTimeImmutable('2026-12-31 23:59:59')));
        self::assertSame(['2027', '2028'], $splitTable->requiredKeys(new DateTimeImmutable('2027-01-01 00:00:00')));
    }

    public function testMonthlyEnsureAheadAcrossYearEnd(): void
    {
        $splitTable = (new SplitTable('events', 'events_{yearmonth}', new Table('events')))->ensureAhead(2);

        self::assertSame(['202611', '202612', '202701'], $splitTable->requiredKeys(new DateTimeImmutable('2026-11-30')));
    }

    /** @return iterable<string, array{Evolve, string, bool}> */
    public static function evolveCases(): iterable
    {
        yield 'current: past year stays'   => [Evolve::currentOnward(), '2025', false];
        yield 'current: this year evolves' => [Evolve::currentOnward(), '2026', true];
        yield 'current: next year evolves' => [Evolve::currentOnward(), '2027', true];
        yield 'since 2025'                 => [Evolve::since(2025), '2025', true];
        yield 'since 2025, older'          => [Evolve::since(2025), '2024', false];
        yield 'all'                        => [Evolve::all(), '2001', true];
        yield 'none'                       => [Evolve::none(), '2027', false];
    }

    #[DataProvider('evolveCases')]
    public function testEvolve(Evolve $evolve, string $key, bool $expected): void
    {
        self::assertSame($expected, $evolve->applies(new NamePattern('log_{year}'), $key, '2026'));
    }

    public function testNameMatcher(): void
    {
        $matcher = new NameMatcher(['migrations', 'telescope_*', '/^tmp_\d+$/', 'users.legacy_*']);

        self::assertTrue($matcher->matchesTable('migrations'));
        self::assertTrue($matcher->matchesTable('MIGRATIONS'));
        self::assertTrue($matcher->matchesTable('telescope_entries'));
        self::assertTrue($matcher->matchesTable('tmp_123'));
        self::assertFalse($matcher->matchesTable('tmp_abc'));
        self::assertFalse($matcher->matchesTable('users'));
        self::assertTrue($matcher->matchesColumn('users', 'legacy_code'));
        self::assertFalse($matcher->matchesColumn('posts', 'legacy_code'));
    }
}
