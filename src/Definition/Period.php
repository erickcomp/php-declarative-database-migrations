<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

use DateTimeImmutable;

enum Period
{
    case Year;
    case Month;
    case None;

    public function advance(DateTimeImmutable $date, int $steps): DateTimeImmutable
    {
        return match ($this) {
            self::Year  => $date->modify(sprintf('first day of january this year +%d years', $steps)),
            self::Month => $date->modify(sprintf('first day of this month +%d months', $steps)),
            self::None  => $date,
        };
    }
}
