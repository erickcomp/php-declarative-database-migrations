<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Dump\Dumper;
use ErickComp\DeclarativeDatabaseMigrations\Dump\DumpOptions;
use ErickComp\DeclarativeDatabaseMigrations\Dump\DumpResult;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'dump', description: 'Write definition files from the existing database, suggesting table families')]
final class DumpCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php')
            ->addOption('out', 'o', InputOption::VALUE_REQUIRED, 'Directory to write to (default: the first of "paths")')
            ->addOption('tables', 't', InputOption::VALUE_REQUIRED, 'Only these tables, comma-separated: names, globs or /regex/')
            ->addOption('family', 'f', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Family pattern to use, such as log_{year}, instead of guessing')
            ->addOption('no-families', null, InputOption::VALUE_NONE, 'Do not look for families: one file per table')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite files that already exist')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print the files instead of writing them');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file       = ConfigFile::load((string) $input->getOption('config'));
        $connection = $file->connection();
        $out        = $input->getOption('out');
        $directory  = is_string($out) && $out !== '' ? $out : ($file->config->paths[0] ?? 'database/schema');
        $existing   = array_values(array_filter($file->config->paths, static fn (string $p): bool => file_exists($p)));
        $declared   = $existing === [] ? new Database() : (new DefinitionLoader())->load($existing);
        $tables     = $input->getOption('tables');

        $result = (new Dumper($connection, $file->config))->dump($declared, new DumpOptions(
            tables: is_string($tables) && $tables !== '' ? array_values(array_filter(array_map(trim(...), explode(',', $tables)))) : [],
            families: array_values(array_map(strval(...), (array) $input->getOption('family'))),
            guessFamilies: ! $input->getOption('no-families'),
        ));

        if ($result->skipped !== []) {
            $output->writeln(sprintf('Already declared, left out: %s.', implode(', ', $result->skipped)));
        }

        if ($result->isEmpty()) {
            $output->writeln('Nothing to dump: every table is declared or ignored.');

            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            foreach ($result->files as $name => $code) {
                $output->writeln(sprintf('<comment>// %s</comment>', self::path($directory, $name)));
                $output->writeln($code);
            }

            $this->report($result, $directory, $output);

            return Command::SUCCESS;
        }

        $taken = array_values(array_filter(
            array_keys($result->files),
            static fn (string $name): bool => file_exists($directory . DIRECTORY_SEPARATOR . $name),
        ));

        if ($taken !== [] && ! $input->getOption('force')) {
            $output->writeln(sprintf(
                '<error>These files already exist: %s. Nothing was written; use --force to overwrite them.</error>',
                implode(', ', array_map(static fn (string $n): string => self::path($directory, $n), $taken)),
            ));

            return Command::FAILURE;
        }

        if (! is_dir($directory) && ! mkdir($directory, 0o777, true) && ! is_dir($directory)) {
            $output->writeln(sprintf('<error>Cannot create directory %s.</error>', $directory));

            return Command::FAILURE;
        }

        foreach ($result->files as $name => $code) {
            file_put_contents($directory . DIRECTORY_SEPARATOR . $name, $code);
        }

        $this->report($result, $directory, $output);

        return Command::SUCCESS;
    }

    private function report(DumpResult $result, string $directory, OutputInterface $output): void
    {
        $count = array_sum(array_map(count(...), $result->contents));
        $output->writeln(sprintf('Read %d table%s.', $count, $count === 1 ? '' : 's'));

        foreach ($result->contents as $name => $tables) {
            $family = $result->families[$name] ?? null;

            $output->writeln(sprintf(
                '  %-40s -> %s%s',
                implode(', ', $tables),
                self::path($directory, $name),
                $family === null ? '' : sprintf('  (suggested family "%s", pattern %s)', $family->name, $family->pattern->pattern),
            ));
        }

        if ($result->notices !== []) {
            $output->writeln('Notices:');

            foreach ($result->notices as $notice) {
                $output->writeln('  - ' . $notice);
            }
        }

        if ($result->differences !== []) {
            $output->writeln('<comment>The files do not reproduce everything; a plan would still do:</comment>');

            foreach ($result->differences as $difference) {
                $output->writeln('  - ' . $difference);
            }

            return;
        }

        $output->writeln('A plan with these files shows no changes. Review them, then run "ddm plan".');
    }

    private static function path(string $directory, string $name): string
    {
        $path = rtrim($directory, '/\\') . '/' . $name;
        $cwd  = getcwd();

        return $cwd !== false && str_starts_with($path, $cwd . '/') ? substr($path, strlen($cwd) + 1) : $path;
    }
}
