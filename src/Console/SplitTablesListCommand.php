<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\SplitTables\InstanceStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'split-tables:list', description: 'List the tables of each split table: current, missing, frozen, differing from the template')]
final class SplitTablesListCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('split-tables', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Split tables, by name or pattern (default: all)')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file     = ConfigFile::load((string) $input->getOption('config'));
        $database = DefinitionLoader::for($file->config)->load($file->config->paths);
        $names    = array_values(array_map(strval(...), (array) $input->getArgument('split-tables')));
        $status   = (new Migrator($file->connection(), $file->config))->splitTableStatus($database, $names);

        self::render($output, $database, $status, $names);

        return Command::SUCCESS;
    }

    /**
     * @param list<InstanceStatus> $status
     * @param list<string>         $names
     */
    public static function render(OutputInterface $output, Database $database, array $status, array $names = []): void
    {
        foreach ($database->splitTables() as $splitTable) {
            if ($names !== [] && ! in_array($splitTable->name, $names, true) && ! in_array($splitTable->pattern->pattern, $names, true)) {
                continue;
            }

            $output->writeln(sprintf(
                '<info>%s</info> (%s, ensureAhead %d, evolve: %s)',
                $splitTable->name,
                $splitTable->pattern->pattern,
                $splitTable->ensureAhead,
                $splitTable->evolve->describe(),
            ));

            $rows  = array_values(array_filter($status, static fn (InstanceStatus $s): bool => $s->splitTable === $splitTable->name));
            $width = max([0, ...array_map(static fn (InstanceStatus $s): int => strlen($s->table), $rows)]);

            if ($rows === []) {
                $output->writeln('  no table yet');
            }

            foreach ($rows as $row) {
                $output->writeln(sprintf('  %s  %s', str_pad($row->table, $width), $row->describe()));
            }
        }
    }
}
