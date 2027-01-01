<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Settings;

use OCP\IL10N;

final class MailboxLabels {
    public function __construct(private IL10N $l10n) {}

    public function status(string $status): string {
        return match ($status) {
            'active' => $this->l10n->t('Active'),
            'disabled' => $this->l10n->t('Disabled'),
            'missing' => $this->l10n->t('Missing'),
            'pending' => $this->l10n->t('Pending'),
            'conflict' => $this->l10n->t('Mailbox belongs to another account or is unlinked'),
            'target_changed' => $this->l10n->t('Server connection changed'),
            'write_failed' => $this->l10n->t('Mailcow refused the change. Check write access and domain limits.'),
            default => $this->l10n->t('Mailcow could not be checked'),
        };
    }
}
