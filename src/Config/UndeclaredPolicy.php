<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Config;

/**
 * What the planner does with objects that exist in the database but are neither
 * declared, ignored nor part of a split table.
 */
enum UndeclaredPolicy: string
{
    /** Keep them and list them as warnings in the plan. */
    case Report = 'report';
    /** Refuse to build a plan while they exist. */
    case Fail = 'fail';
    /** Drop them. Dropping tables or columns is destructive and needs --allow-destructive. */
    case Prune = 'prune';
}
