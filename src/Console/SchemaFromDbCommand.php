<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Generation\DefinitionGenerator;
use ErickComp\DeclarativeDatabaseMigrations\Generation\GenerationOptions;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'schema-from-db', description: 'Write definition files from the existing database, suggesting split tables')]
final class SchemaFromDbCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php')
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Directory to write to (default: the first of "paths")')
            ->addOption('tables', 't', InputOption::VALUE_REQUIRED, 'Only these tables, comma-separated: names, globs or /regex/')
            ->addOption('split-table', 's', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Split table pattern to use, such as log_{year}, instead of guessing')
            ->addOption('no-split-tables', null, InputOption::VALUE_NONE, 'Do not look for split tables: one file per table')
            ->addOption('format', null, InputOption::VALUE_REQUIRED, 'php (one file per table or split table) or dbml (one DBML file)', 'php')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite files that already exist')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the files instead of writing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file       = ConfigFile::load((string) $input->getOption('config'));
        $connection = $file->connection();
        $out        = $input->getOption('out');
        $format     = (string) $input->getOption('format');
        $dbmlFile   = 'schema.dbml';

        // With --format=dbml, --out may name the file itself.
        if ($format === GenerationOptions::DBML && is_string($out) && str_ends_with(strtolower($out), '.dbml')) {
            $dbmlFile = basename($out);
            $out      = dirname($out);
        }

        $directory  = is_string($out) && $out !== '' ? $out : ($file->config->paths[0] ?? 'database/schema');
        $existing   = array_values(array_filter($file->config->paths, static fn (string $p): bool => file_exists($p)));
        $declared   = $existing === [] ? new Database($file->config->nullableByDefault) : DefinitionLoader::for($file->config)->load($existing);
        $tables     = $input->getOption('tables');

        $result = (new DefinitionGenerator($connection, $file->config))->generate($declared, new GenerationOptions(
            tables: is_string($tables) && $tables !== '' ? array_values(array_filter(array_map(trim(...), explode(',', $tables)))) : [],
            splitTables: array_values(array_map(strval(...), (array) $input->getOption('split-table'))),
            guessSplitTables: ! $input->getOption('no-split-tables'),
            format: $format,
            dbmlFile: $dbmlFile,
        ));

        if ($result->skipped !== []) {
            $output->writeln(sprintf('Already declared, left out: %s.', implode(', ', $result->skipped)));
        }

        if ($result->isEmpty()) {
            $output->writeln('Nothing to generate: every table is declared or ignored.');

            return Command::SUCCESS;
        }

        $display = static function (string $path): string {
            $cwd = getcwd();

            return $cwd !== false && str_starts_with($path, $cwd . '/') ? substr($path, strlen($cwd) + 1) : $path;
        };

        if ($input->getOption('dry-run')) {
            foreach ($result->files as $name => $code) {
                $output->writeln(sprintf('<comment>// %s</comment>', $display(rtrim($directory, '/\\') . '/' . $name)));
                $output->writeln($code, OutputInterface::OUTPUT_RAW);
            }
        } else {
            $taken = $result->existingFiles($directory);

            if ($taken !== [] && ! $input->getOption('force')) {
                $output->writeln(sprintf(
                    '<error>These files already exist: %s. Nothing was written; use --force to overwrite them.</error>',
                    implode(', ', $taken),
                ));

                return Command::FAILURE;
            }

            $result->write($directory);
        }

        foreach ($result->summary($directory, $display) as $line) {
            $output->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        return Command::SUCCESS;
    }
}
