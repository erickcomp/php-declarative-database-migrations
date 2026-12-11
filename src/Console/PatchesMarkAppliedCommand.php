<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'patches:mark-applied', description: 'Record data patches as applied without running them (changes already made by hand)')]
final class PatchesMarkAppliedCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('patches', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Ids of the patches (file names without .php)')
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file     = ConfigFile::load((string) $input->getOption('config'));
        $database = DefinitionLoader::for($file->config)->load($file->config->paths);
        /** @var list<string> $ids */
        $ids    = array_values((array) $input->getArgument('patches'));
        $marked = (new Migrator($file->connection(), $file->config))->markPatchesApplied($database, $ids);

        foreach ($ids as $id) {
            $output->writeln(in_array($id, $marked, true)
                ? sprintf('<info>%s</info> marked as applied; it will not run.', $id)
                : sprintf('%s was already recorded; left as it is.', $id));
        }

        return Command::SUCCESS;
    }
}
