<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\BackgroundJob;

use OCA\MailcowIntegration\Service\Lifecycle;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

final class RetryMailboxes extends TimedJob {
    public function __construct(ITimeFactory $time, private Lifecycle $lifecycle) {
        parent::__construct($time);
        $this->setInterval(60);
    }

    protected function run($argument): void {
        $this->lifecycle->retry();
    }
}
