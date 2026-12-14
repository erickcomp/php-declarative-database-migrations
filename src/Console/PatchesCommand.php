<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Patch\PatchStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'patches', description: 'List the data patches: pending, applied, marked as applied, or changed since')]
final class PatchesCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file     = ConfigFile::load((string) $input->getOption('config'));
        $database = DefinitionLoader::for($file->config)->load($file->config->paths);
        $status   = (new Migrator($file->connection(), $file->config))->patchStatus($database);

        if ($status === []) {
            $output->writeln('No data patches.');

            return Command::SUCCESS;
        }

        self::render($output, $status);

        return Command::SUCCESS;
    }

    /** @param list<PatchStatus> $status */
    public static function render(OutputInterface $output, array $status): void
    {
        $table = new Table($output);
        $table->setHeaders(['Patch', 'Status', 'Runs', 'Applied', 'Apply', 'By']);

        foreach ($status as $s) {
            $table->addRow([
                $s->id,
                $s->status,
                $s->phase?->describe() ?? '',
                $s->applied?->appliedAt->format('Y-m-d H:i:s') ?? '',
                $s->applied?->runId === null ? '' : '#' . $s->applied->runId,
                $s->applied->appliedBy ?? '',
            ]);
        }

        $table->render();

        $pending = count(array_filter($status, static fn (PatchStatus $s): bool => $s->status === PatchStatus::PENDING));

        $output->writeln($pending === 0 ? 'No pending data patches.' : sprintf('%d pending: they run on the next apply.', $pending));

        foreach ($status as $s) {
            if ($s->status === PatchStatus::CHANGED) {
                $output->writeln(sprintf('<comment>%s changed after it was applied; it does not run again. To run a new version, give it a new file name.</comment>', $s->id));
            }
        }
    }
}
