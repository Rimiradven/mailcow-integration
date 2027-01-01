<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Notification;

use OCA\MailcowIntegration\Service\ConnectionStore;
use OCA\MailcowIntegration\Service\MailboxAlerts;
use OCA\MailcowIntegration\Settings\Section;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

final class Notifier implements INotifier {
    public function __construct(private IFactory $l10n, private IURLGenerator $urls) {}

    public function getID(): string {
        return ConnectionStore::APP;
    }

    public function getName(): string {
        return 'Mailcow Integration';
    }

    public function prepare(INotification $notification, string $languageCode): INotification {
        if ($notification->getApp() !== ConnectionStore::APP || $notification->getObjectType() !== MailboxAlerts::OBJECT) {
            throw new UnknownNotificationException();
        }
        $language = $this->l10n->get(ConnectionStore::APP, $languageCode);
        $subject = match ($notification->getSubject()) {
            'connection_failed' => $language->t('Mailcow connection has failed for at least 15 minutes'),
            'disable_failed' => $language->t('Mailbox access could not be disabled for %s', [$notification->getSubjectParameters()['address'] ?? '']),
            default => throw new UnknownNotificationException(),
        };
        return $notification->setParsedSubject($subject)
            ->setLink($this->urls->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Section::ID]))
            ->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(ConnectionStore::APP, 'app.svg')));
    }
}
