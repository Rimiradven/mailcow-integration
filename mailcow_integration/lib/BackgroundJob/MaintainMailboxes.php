<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\BackgroundJob;

use OCA\MailcowIntegration\Service\MailboxAlerts;
use OCA\MailcowIntegration\Service\OperationLog;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class MaintainMailboxes extends TimedJob {
    public function __construct(ITimeFactory $time, private MailboxAlerts $alerts, private OperationLog $operations) {
        parent::__construct($time);
        $this->setInterval(300);
    }

    protected function run($argument): void {
        $this->alerts->check();
        $this->operations->prune();
    }
}
