<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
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
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Save the plan to this file (JSON), to run it later with "apply <file>"')
            ->addOption('exit-code', null, InputOption::VALUE_NONE, 'Exit with 2 when the plan is not empty (for CI)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file       = ConfigFile::load((string) $input->getOption('config'));
        $loader     = DefinitionLoader::for($file->config);
        $database   = $loader->load($file->config->paths);
        $connection = $file->connection();
        $plan       = (new Planner($connection, $file->config))->plan($database);

        $output->write($input->getOption('sql') ? implode(";\n", $plan->toSql()) . ($plan->isEmpty() ? '' : ";\n") : $plan->toText());

        $out = $input->getOption('out');

        if (is_string($out) && $out !== '') {
            SavedPlan::fromPlan($plan, $connection, $loader->fingerprint($file->config->paths))->write($out);
            $messages = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $messages->writeln(sprintf('<info>Plan saved to %s.</info> Apply it with: ddm apply %s', $out, $out));
        }

        return $input->getOption('exit-code') && ! $plan->isEmpty() ? self::EXIT_CHANGES : Command::SUCCESS;
    }
}
