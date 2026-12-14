<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

/** @internal What the planner found for one existing table. */
final class TablePlan
{
    /** @var list<Step> */
    public array $steps = [];
    /** @var list<string> */
    public array $warnings = [];
    /** @var list<string> */
    public array $problems = [];
    /** @var list<string> drops with requireEmpty: true whose column holds data now */
    public array $notEmpty = [];
}
