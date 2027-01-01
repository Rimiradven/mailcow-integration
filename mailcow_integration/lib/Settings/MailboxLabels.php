<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Settings;

use OCA\MailcowIntegration\Service\Accounts;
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

    public function hint(string $status, int $wanted): string {
        return match ($status) {
            'active' => $wanted !== Accounts::ACTIVE
                ? $this->l10n->t('Mailcow still allows access. Check the API write key and Nextcloud Cron for pending changes.') : '',
            'disabled', 'missing' => $wanted === Accounts::ACTIVE
                ? $this->l10n->t('Check provisioning, API write access and mailcow domain limits, then check whether a retry is pending in Nextcloud Cron.') : '',
            'pending' => $this->l10n->t('If this persists, check that Nextcloud Cron is running and verify the mailcow connection.'),
            'conflict' => $this->l10n->t('Verify who owns this address in mailcow. Use the legacy import instructions for a mailbox already managed by the previous integration.'),
            'target_changed' => $this->l10n->t('Restore the original server URL, mail domain and private IP. Plan a mailbox migration before changing the target.'),
            'write_failed' => $this->l10n->t('Mailcow refused a change. Check the API write key, allowed source IP and domain limits. For SSO changes, also verify Generic-OIDC.'),
            default => $this->l10n->t('Use Check connection to diagnose DNS, TLS or API access, then check the report again.'),
        };
    }
}
