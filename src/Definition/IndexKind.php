<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

enum IndexKind: string
{
    case Index    = 'index';
    case Unique   = 'unique';
    case Fulltext = 'fulltext';
}
