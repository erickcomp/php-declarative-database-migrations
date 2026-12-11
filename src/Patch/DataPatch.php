<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Patch;

use Doctrine\DBAL\Connection;

/**
 * A data change that runs once per database, for what the declarative schema cannot express:
 * splitting a column in two, moving rows between tables, removing duplicates before a unique
 * index is created.
 *
 * Each patch is a PHP file in one of the "patches" paths that returns an instance (usually of an
 * anonymous class) or a class name. The file name, without ".php", is the id of the patch:
 *
 *     // database/patches/2026_12_11_split_full_name.php
 *     return new class extends DataPatch {
 *         public function dependencies(): array { return ['2026_12_01_fix_emails']; }
 *
 *         public function apply(Connection $db): void
 *         {
 *             $db->executeStatement('UPDATE users SET first_name = ... WHERE first_name IS NULL');
 *         }
 *     };
 *
 * Pending patches are steps of the plan and run inside apply, at the moment given by phase().
 * A patch that ran is recorded in the data patches table and never runs again.
 */
abstract class DataPatch
{
    /** When the patch runs during apply. */
    public function phase(): PatchPhase
    {
        return PatchPhase::BeforeDrops;
    }

    /**
     * Ids of the patches that must run before this one. They must be applied already, or run
     * in the same phase or an earlier one.
     *
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * Changes the data. Runs in a transaction: the one of the whole plan on PostgreSQL, SQLite and
     * SQL Server, its own on MySQL and MariaDB. Do not run DDL here: on MySQL and MariaDB it
     * commits the transaction, and the schema belongs to the definition files.
     */
    abstract public function apply(Connection $db): void;
}
