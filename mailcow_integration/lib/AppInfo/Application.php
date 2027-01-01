<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\AppInfo;

use OCA\MailcowIntegration\Listener\AccountListener;
use OCA\MailcowIntegration\Notification\Notifier;
use OCA\MailcowIntegration\Service\ConnectionStore;
use OCA\MailcowIntegration\Service\Webmail;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Group\Events\UserAddedEvent;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\User\Events\UserChangedEvent;
use OCP\User\Events\UserCreatedEvent;
use OCP\User\Events\UserDeletedEvent;

final class Application extends App implements IBootstrap {
    public function __construct() {
        parent::__construct(ConnectionStore::APP);
    }

    public function register(IRegistrationContext $context): void {
        $context->registerNotifierService(Notifier::class);
        $context->registerEventListener(UserCreatedEvent::class, AccountListener::class);
        $context->registerEventListener(UserChangedEvent::class, AccountListener::class);
        $context->registerEventListener(UserDeletedEvent::class, AccountListener::class);
        $context->registerEventListener(UserAddedEvent::class, AccountListener::class);
    }

    public function boot(IBootContext $context): void {
        $context->injectFn(static function (Webmail $webmail, INavigationManager $navigation, IURLGenerator $urls, IFactory $l10n): void {
            $webmail->registerLink($navigation, $urls, $l10n);
        });
    }
}
