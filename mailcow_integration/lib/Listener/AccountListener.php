<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Listener;

use OCA\MailcowIntegration\Service\Accounts;
use OCA\MailcowIntegration\Service\Lifecycle;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserCreatedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

final class AccountListener implements IEventListener {
    public function __construct(private Lifecycle $lifecycle, private LoggerInterface $logger) {}

    public function handle(Event $event): void {
        $wanted = match (true) {
            $event instanceof UserDeletedEvent => Accounts::RETIRED,
            $event instanceof UserCreatedEvent => $event->getUser()->isEnabled() ? Accounts::ACTIVE : Accounts::DISABLED,
            $event instanceof UserChangedEvent && $event->getFeature() === 'enabled' =>
                $event->getValue() === true ? Accounts::ACTIVE : Accounts::DISABLED,
            default => null,
        };
        if ($wanted !== null) {
            try {
                $this->lifecycle->onAccount($event->getUser(), $wanted);
            } catch (\Throwable) {
                $this->logger->error('Could not process mailbox account event.', ['app' => 'mailcow_integration']);
            }
        }
    }
}
