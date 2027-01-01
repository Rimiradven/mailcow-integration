<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Listener;

use OCA\MailcowIntegration\Service\Accounts;
use OCA\MailcowIntegration\Service\Lifecycle;
use OCA\MailcowIntegration\Service\ProvisioningRules;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\UserAddedEvent;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserCreatedEvent;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;

final class AccountListener implements IEventListener {
    public function __construct(private Lifecycle $lifecycle, private LoggerInterface $logger, private ProvisioningRules $rules) {}

    public function handle(Event $event): void {
        if ($event instanceof UserCreatedEvent && $this->rules->hasRules()
            || $event instanceof UserAddedEvent && $this->rules->usesGroup($event->getGroup()->getGID())) {
            $uid = $event->getUser()->getUID();
            // Nextcloud may add groups after emitting the account creation event in the same request.
            static $scheduled = [];
            if (isset($scheduled[$uid])) {
                return;
            }
            $scheduled[$uid] = true;
            register_shutdown_function(function () use ($uid): void {
                try {
                    $this->lifecycle->enrollUnmanaged($uid);
                } catch (\Throwable) {
                    $this->logger->error('Could not enroll mailbox after group assignment.', ['app' => 'mailcow_integration']);
                }
            });
            return;
        }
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
