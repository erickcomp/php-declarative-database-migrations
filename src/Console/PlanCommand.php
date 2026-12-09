<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'plan', description: 'Show what apply would change, without changing anything')]
final class PlanCommand extends Command
{
    public const int EXIT_CHANGES = 2;

    protected function configure(): void
    {
        $this
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php')
            ->addOption('sql', null, InputOption::VALUE_NONE, 'Print only the SQL statements')
            ->addOption('exit-code', null, InputOption::VALUE_NONE, 'Exit with 2 when the plan is not empty (for CI)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file     = ConfigFile::load((string) $input->getOption('config'));
        $database = (new DefinitionLoader())->load($file->config->paths);
        $plan     = (new Planner($file->connection(), $file->config))->plan($database);

        $output->write($input->getOption('sql') ? implode(";\n", $plan->toSql()) . ($plan->isEmpty() ? '' : ";\n") : $plan->toText());

        return $input->getOption('exit-code') && ! $plan->isEmpty() ? self::EXIT_CHANGES : Command::SUCCESS;
    }
}
