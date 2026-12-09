<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\State;

enum RunStatus: string
{
    /** Started and not finished: still running, or the process died. */
    case Running = 'running';
    case Applied = 'applied';
    case Failed  = 'failed';
}
