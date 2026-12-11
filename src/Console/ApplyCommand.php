<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SkipDestructive;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

#[AsCommand(name: 'apply', description: 'Bring the database to the declared schema, or run a plan saved with "plan --out"')]
final class ApplyCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('plan', InputArgument::OPTIONAL, 'A plan file saved with "plan --out"; it runs only if planning now gives the same plan')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php')
            ->addOption('allow-destructive', null, InputOption::VALUE_NONE, 'Allow steps that drop columns or tables, or narrow types')
            ->addOption('skip-destructive', null, InputOption::VALUE_REQUIRED, 'Leave these destructive steps pending: comma-separated tables or table.column')
            ->addOption('skip-destructive-all', null, InputOption::VALUE_NONE, 'Leave every destructive step pending')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file     = ConfigFile::load((string) $input->getOption('config'));
        $planFile = $input->getArgument('plan');
        $saved    = is_string($planFile) && $planFile !== '' ? SavedPlan::read($planFile) : null;
        $loader   = DefinitionLoader::for($file->config);
        $database = $loader->load($file->config->paths);
        $migrator = new Migrator($file->connection(), $file->config);

        $review = function (Plan $plan) use ($input, $output, $saved): bool {
            if ($saved !== null) {
                $output->writeln(sprintf('Saved plan from %s, still valid:', $saved->createdAt->format('Y-m-d H:i:s P')));
            }

            $output->write($plan->toText());

            if ($plan->isEmpty() || $input->getOption('force') || ! $input->isInteractive()) {
                return true;
            }

            $helper = $this->getHelper('question');
            assert($helper instanceof QuestionHelper);

            if (! $helper->ask($input, $output, new ConfirmationQuestion('Apply this plan? [y/N] ', false))) {
                $output->writeln('Nothing was changed.');

                return false;
            }

            return true;
        };

        $onStep = static function (Step $step) use ($output): void {
            $output->writeln(sprintf('<info>%s</info> %s', $step->phase->label(), $step->description));
        };

        $allowDestructive = (bool) $input->getOption('allow-destructive');
        $definitionHash   = $loader->fingerprint($file->config->paths);
        $skip             = self::skip($input);

        $result = $saved === null
            ? $migrator->apply($database, $allowDestructive, $review, $onStep, $definitionHash, skip: $skip)
            : $migrator->applySaved($saved, $database, $allowDestructive, $review, $onStep, $definitionHash, skip: $skip);

        if (! $result->applied) {
            return Command::FAILURE;
        }

        if (! $result->plan->isEmpty()) {
            $output->writeln(sprintf('Done (run #%d in %s).', (int) $result->runId, $file->config->stateTable));
        }

        return Command::SUCCESS;
    }

    private static function skip(InputInterface $input): SkipDestructive
    {
        $list = $input->getOption('skip-destructive');

        if ($input->getOption('skip-destructive-all')) {
            if (is_string($list) && $list !== '') {
                throw new \InvalidArgumentException('Use --skip-destructive or --skip-destructive-all, not both.');
            }

            return SkipDestructive::all();
        }

        return is_string($list) && $list !== '' ? SkipDestructive::fromList($list) : SkipDestructive::none();
    }
}
