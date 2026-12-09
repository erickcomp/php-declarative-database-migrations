<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Execution\Executor;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

#[AsCommand(name: 'apply', description: 'Bring the database to the declared schema')]
final class ApplyCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php')
            ->addOption('allow-destructive', null, InputOption::VALUE_NONE, 'Allow steps that drop columns or tables, or narrow types')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file       = ConfigFile::load((string) $input->getOption('config'));
        $database   = (new DefinitionLoader())->load($file->config->paths);
        $connection = $file->connection();
        $plan       = (new Planner($connection, $file->config))->plan($database);

        $output->write($plan->toText());

        if ($plan->isEmpty()) {
            return Command::SUCCESS;
        }

        if (! $input->getOption('force') && $input->isInteractive()) {
            $helper = $this->getHelper('question');
            assert($helper instanceof \Symfony\Component\Console\Helper\QuestionHelper);

            if (! $helper->ask($input, $output, new ConfirmationQuestion('Apply this plan? [y/N] ', false))) {
                $output->writeln('Nothing was changed.');

                return Command::FAILURE;
            }
        }

        (new Executor($connection))->apply(
            $plan,
            (bool) $input->getOption('allow-destructive'),
            static function (Step $step) use ($output): void {
                $output->writeln(sprintf('<info>%s</info> %s', $step->phase->label(), $step->description));
            },
        );

        $output->writeln('Done.');

        return Command::SUCCESS;
    }
}
