<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Command;

use OCA\MailcowIntegration\Service\LegacyBindings;
use OCP\App\IAppManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class ImportLegacy extends Command {
    public function __construct(private LegacyBindings $bindings, private IAppManager $apps) {
        parent::__construct('mailcow:import-legacy');
    }

    protected function configure(): void {
        $this->setDescription('Preview verified legacy bindings from stdin')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Store verified bindings in Nextcloud');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $apply = (bool)$input->getOption('apply');
        if ($apply && $this->apps->isEnabledForAnyone('mailcow_provision')) {
            $output->writeln('<error>Disable the previous provisioning app before applying the import.</error>');
            return self::FAILURE;
        }
        try {
            $document = stream_get_contents(STDIN, 1048577);
            if ($document === false || strlen($document) > 1048576) {
                throw new \UnexpectedValueException();
            }
            $rows = json_decode($document, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new \UnexpectedValueException();
            }
            $results = [];
            foreach ($rows as $index => $row) {
                $results[$index] = is_array($row) ? $this->bindings->import($row, false) : 'invalid_row';
            }
            $errors = array_diff($results, ['ready', 'already_imported']);
            if ($apply && $errors === []) {
                foreach ($results as $index => $result) {
                    if ($result === 'ready') {
                        $results[$index] = $this->bindings->import($rows[$index], true);
                    }
                }
                $errors = array_diff($results, ['imported', 'already_imported']);
            }
            foreach ($results as $index => $result) {
                $output->writeln(json_encode(['row' => $index + 1, 'status' => $result], JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            }
            return $errors === [] ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable) {
            $output->writeln('<error>Import stopped. Check the manifest and the mailcow connection. A new preview shows any rows already imported.</error>');
            return self::FAILURE;
        }
    }
}
