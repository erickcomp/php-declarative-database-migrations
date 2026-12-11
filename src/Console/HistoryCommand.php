<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\State\StateRecord;
use ErickComp\DeclarativeDatabaseMigrations\State\StateTable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'history', description: 'List the latest applies recorded in the schema state table')]
final class HistoryCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'How many applies to list', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file    = ConfigFile::load((string) $input->getOption('config'));
        $records = (new StateTable($file->connection(), $file->config->stateTable))->history(max(1, (int) $input->getOption('limit')));

        if ($records === []) {
            $output->writeln('No apply recorded yet.');

            return Command::SUCCESS;
        }

        self::render($output, $records);

        return Command::SUCCESS;
    }

    /** @param list<StateRecord> $records */
    public static function render(OutputInterface $output, array $records): void
    {
        $table = new Table($output);
        $table->setHeaders(['#', 'Started', 'Status', 'Source', 'Steps', 'Duration', 'Plan', 'By']);

        foreach ($records as $r) {
            $table->addRow([
                $r->id,
                $r->startedAt->format('Y-m-d H:i:s'),
                $r->status->value,
                $r->source,
                sprintf('%d/%d', $r->stepsDone, $r->stepsTotal) . ($r->skipped() === [] ? '' : sprintf(' (+%d skipped)', count($r->skipped()))),
                $r->durationMs === null ? '' : sprintf('%.1f s', $r->durationMs / 1000),
                substr($r->planHash, 0, 12),
                (string) $r->appliedBy,
            ]);
        }

        $table->render();

        foreach ($records as $r) {
            foreach ($r->skipped() as $skipped) {
                $output->writeln(sprintf('<comment>#%d:</comment> skipped, still pending: %s', $r->id, $skipped));
            }

            if ($r->error !== null) {
                $output->writeln(sprintf('<comment>#%d:</comment> %s', $r->id, $r->error));
            }
        }
    }
}
