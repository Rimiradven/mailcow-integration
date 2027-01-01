<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Command;

use OCA\MailcowIntegration\Service\LegacyBindings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class LegacyCandidates extends Command {
    public function __construct(private LegacyBindings $bindings) {
        parent::__construct('mailcow:legacy-candidates');
    }

    protected function configure(): void {
        $this->setDescription('Export local account references for verification by the previous mailcow bridge');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        try {
            $output->writeln(json_encode($this->bindings->candidates(), JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        } catch (\Throwable) {
            $output->writeln('<error>Could not prepare legacy candidates. Check the saved mailcow connection.</error>');
            return self::FAILURE;
        }
    }
}
