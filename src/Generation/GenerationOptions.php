<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

final readonly class GenerationOptions
{
    /**
     * @param list<string> $tables   only these tables: exact names, globs or /regex/ (all when empty)
     * @param list<string> $splitTables split table patterns to use, such as log_{year}, instead of guessing them
     * @param bool         $guessSplitTables look for split tables on their own
     * @param string       $format   "php" (one file per table or split table) or "dbml" (one DBML file)
     * @param string       $dbmlFile name of the DBML file
     */
    public function __construct(
        public array $tables = [],
        public array $splitTables = [],
        public bool $guessSplitTables = true,
        public string $format = self::PHP,
        public string $dbmlFile = 'schema.dbml',
    ) {
        if ($format !== self::PHP && $format !== self::DBML) {
            throw new \InvalidArgumentException(sprintf('Unknown format "%s"; use php or dbml.', $format));
        }
    }

    public const string PHP  = 'php';
    public const string DBML = 'dbml';
}
