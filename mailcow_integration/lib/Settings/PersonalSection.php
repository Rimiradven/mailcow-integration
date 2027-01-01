<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Settings;

use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

final class PersonalSection implements IIconSection {
    public const ID = 'mailcow-client';

    public function __construct(private IL10N $l10n, private IURLGenerator $urls) {}

    public function getID(): string {
        return self::ID;
    }

    public function getName(): string {
        return $this->l10n->t('Mail client settings');
    }

    public function getPriority(): int {
        return 55;
    }

    public function getIcon(): string {
        return $this->urls->imagePath('core', 'actions/mail.svg');
    }
}
