<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Console;

use Closure;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * A command that reads its configuration from the ddm.php file named by --config, or from a
 * loader given by the application that registers it (a framework adapter, for instance):
 *
 *     new PlanCommand(static fn (InputInterface $input): ConfigFile => ConfigFile::fromArray([...], $baseDir), 'ddm-ci3');
 *
 * With a loader, the --config option is not offered.
 */
abstract class ConfigurableCommand extends Command
{
    /**
     * @param (Closure(InputInterface): ConfigFile)|null $configLoader
     * @param string                                     $binary       How the user runs the commands, for hints such as "Apply it with: ddm apply"
     */
    public function __construct(
        private readonly ?Closure $configLoader = null,
        protected readonly string $binary = 'ddm',
    ) {
        parent::__construct();
    }

    protected function addConfigOption(): static
    {
        if ($this->configLoader === null) {
            $this->addOption('config', 'c', InputOption::VALUE_REQUIRED, 'Configuration file', 'ddm.php');
        }

        return $this;
    }

    protected function configFile(InputInterface $input): ConfigFile
    {
        return $this->configLoader !== null
            ? ($this->configLoader)($input)
            : ConfigFile::load((string) $input->getOption('config'));
    }
}
