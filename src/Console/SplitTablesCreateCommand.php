<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'split-tables:create', description: 'Create the missing tables of split tables (such as next year\'s log_2027); never alters nor drops anything')]
final class SplitTablesCreateCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('split-tables', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Split tables, by name or pattern (default: all)')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php')
            ->addOption('ahead', null, InputOption::VALUE_REQUIRED, 'Periods ahead to create this time, instead of ensureAhead()')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the tables that would be created');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file     = ConfigFile::load((string) $input->getOption('config'));
        $loader   = DefinitionLoader::for($file->config);
        $database = $loader->load($file->config->paths);
        $migrator = new Migrator($file->connection(), $file->config);
        $ahead    = $input->getOption('ahead');
        $names    = array_values(array_map(strval(...), (array) $input->getArgument('split-tables')));
        $dryRun   = (bool) $input->getOption('dry-run');

        if ($ahead !== null && (! is_string($ahead) || ! ctype_digit($ahead))) {
            throw new \InvalidArgumentException('--ahead needs a number of periods, such as 1.');
        }

        $result = $migrator->createSplitTables(
            $database,
            $names,
            $ahead === null ? null : (int) $ahead,
            static function (Plan $plan) use ($output, $dryRun): bool {
                foreach ($plan->notices as $notice) {
                    $output->writeln('notice: ' . $notice);
                }

                if ($plan->isEmpty()) {
                    $output->writeln('Nothing to create: every required table exists.');
                } elseif ($dryRun) {
                    foreach ($plan->steps as $step) {
                        $output->writeln('would ' . $step->description);
                    }
                }

                return ! $dryRun;
            },
            static function (Step $step) use ($output): void {
                $output->writeln(sprintf('<info>%s</info>', $step->description));
            },
            $loader->fingerprint($file->config->paths),
        );

        if ($result->applied && ! $result->plan->isEmpty()) {
            $output->writeln(sprintf('Done (run #%d in %s).', (int) $result->runId, $file->config->stateTable));
        }

        return Command::SUCCESS;
    }
}
