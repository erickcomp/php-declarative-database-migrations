<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

enum BackfillKind
{
    case Literal;
    case Expression;
    case Callback;
}
