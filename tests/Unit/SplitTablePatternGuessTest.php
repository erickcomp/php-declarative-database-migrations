<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Unit;

use ErickComp\DeclarativeDatabaseMigrations\Generation\SplitTableDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SplitTablePatternGuessTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function names(): iterable
    {
        yield 'year'                => ['log_2026', 'log_{year}'];
        yield 'year with suffix'    => ['sales_2026_archive', 'sales_{year}_archive'];
        yield 'year and month'      => ['events_2026_11', 'events_{year}_{month}'];
        yield 'yearmonth'           => ['events_202611', 'events_{yearmonth}'];
        yield 'number'              => ['shard_7', 'shard_{n}'];
        yield 'not a year'          => ['code_1234', 'code_{n}'];
        yield 'last number wins'    => ['v2_log_2026', 'v2_log_{year}'];
        yield 'no number'           => ['users', null];
        yield 'only a number'       => ['2026', null];
        yield 'not a month'         => ['events_2026_13', 'events_2026_{n}'];
    }

    #[DataProvider('names')]
    public function testGuessesThePattern(string $table, ?string $pattern): void
    {
        self::assertSame($pattern, SplitTableDetector::guessPattern($table));
    }
}
