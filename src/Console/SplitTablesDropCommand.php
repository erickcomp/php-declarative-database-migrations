<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

#[AsCommand(name: 'split-tables:drop', description: 'Drop old tables of a split table, such as log_2019 (destructive)')]
final class SplitTablesDropCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('split-table', InputArgument::REQUIRED, 'Split table, by name or pattern')
            ->addArgument('keys', InputArgument::IS_ARRAY | InputArgument::OPTIONAL, 'Instances to drop, such as 2019 2020')
            ->addOption('before', null, InputOption::VALUE_REQUIRED, 'Drop every instance older than this one, such as 2022')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file     = ConfigFile::load((string) $input->getOption('config'));
        $loader   = DefinitionLoader::for($file->config);
        $database = $loader->load($file->config->paths);
        $migrator = new Migrator($file->connection(), $file->config);
        $before   = $input->getOption('before');
        $force    = (bool) $input->getOption('force');

        $result = $migrator->dropSplitTables(
            $database,
            (string) $input->getArgument('split-table'),
            array_values(array_map(strval(...), (array) $input->getArgument('keys'))),
            is_string($before) && $before !== '' ? $before : null,
            function (Plan $plan) use ($input, $output, $force): bool {
                if ($plan->isEmpty()) {
                    $output->write($plan->notices === [] ? "Nothing to drop.\n" : '');

                    foreach ($plan->notices as $notice) {
                        $output->writeln('notice: ' . $notice);
                    }

                    return true;
                }

                $output->writeln(sprintf('Dropping %d %s (destructive):', count($plan->steps), count($plan->steps) === 1 ? 'table' : 'tables'));

                foreach ($plan->steps as $step) {
                    $output->writeln('  ' . $step->description);
                }

                foreach ($plan->notices as $notice) {
                    $output->writeln('notice: ' . $notice);
                }

                if ($force) {
                    return true;
                }

                if (! $input->isInteractive()) {
                    $output->writeln('<error>Not interactive: use --force to drop. Nothing was changed.</error>');

                    return false;
                }

                $helper = $this->getHelper('question');
                assert($helper instanceof QuestionHelper);

                if (! $helper->ask($input, $output, new ConfirmationQuestion('Continue? [y/N] ', false))) {
                    $output->writeln('Nothing was changed.');

                    return false;
                }

                return true;
            },
            static function (Step $step) use ($output): void {
                $output->writeln(sprintf('<info>%s</info>', $step->description));
            },
            $loader->fingerprint($file->config->paths),
        );

        if (! $result->applied) {
            return Command::FAILURE;
        }

        if (! $result->plan->isEmpty()) {
            $output->writeln(sprintf('Done (run #%d in %s).', (int) $result->runId, $file->config->stateTable));
        }

        return Command::SUCCESS;
    }
}
