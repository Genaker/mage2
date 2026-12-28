<?php
declare(strict_types=1);

namespace Mage\Console;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * bin/magento tinker: PHP in the terminal with the shop inside
 */
class Tinker extends Command
{
    protected function configure(): void
    {
        $this->setName('tinker')
            ->setDescription('PHP in the terminal with the shop inside, for example: Mage::products()->count()')
            ->addOption('area', null, InputOption::VALUE_REQUIRED, 'frontend, adminhtml, crontab or global', 'global')
            ->addOption('execute', null, InputOption::VALUE_REQUIRED, 'Run this code and stop');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!class_exists(\Psy\Shell::class)) {
            $output->writeln('<error>Install the terminal first: composer require --dev psy/psysh</error>');

            return Command::FAILURE;
        }
        \Mage::boot($input->getOption('area'));
        $shell = new \Psy\Shell(new \Psy\Configuration(['updateCheck' => 'never', 'startupMessage' => 'Try: Mage::products()->first()']));
        $code = $input->getOption('execute');
        if ($code !== null) {
            $shell->setOutput($output);
            $shell->writeReturnValue($shell->execute($code));

            return Command::SUCCESS;
        }

        return $shell->run();
    }
}
