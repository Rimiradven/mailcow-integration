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
            'sso_mismatch' => $this->l10n->t('Active, but SSO is not configured in mailcow'),
            'conflict' => $this->l10n->t('Mailbox belongs to another account or is unlinked'),
            'target_changed' => $this->l10n->t('Server connection changed'),
            'write_failed' => $this->l10n->t('Mailcow refused the change. Check write access and domain limits.'),
            default => $this->l10n->t('Mailcow could not be checked'),
        };
    }

    public function desired(int $wanted): string {
        return match ($wanted) {
            Accounts::ACTIVE => $this->l10n->t('Active'),
            Accounts::DISABLED => $this->l10n->t('Disabled'),
            default => $this->l10n->t('Deleted'),
        };
    }

    public function source(string $source): string {
        return match ($source) {
            'manual' => $this->l10n->t('Manual retry'),
            'scheduled' => $this->l10n->t('Scheduled retry'),
            'wizard' => $this->l10n->t('Mailbox onboarding'),
            'quota' => $this->l10n->t('Quota change'),
            'sso' => $this->l10n->t('Authentication change'),
            default => $this->l10n->t('Nextcloud account event'),
        };
    }

    public function reason(string $reason): string {
        if (preg_match('/\Amib_([0-9]+)\z/', $reason, $matches)) {
            return $this->l10n->t('New quota: %s MiB', [$matches[1]]);
        }
        return match ($reason) {
            '' => '',
            'timeout' => $this->l10n->t('The connection to mailcow timed out.'),
            'tls_error' => $this->l10n->t('The TLS connection could not be verified. Check the hostname and the certificate chain.'),
            'api_unavailable' => $this->l10n->t('The mailcow API is temporarily unavailable.'),
            'api_rejected', 'write_rejected' => $this->status('write_failed'),
            'creation_unconfirmed', 'status_unconfirmed' => $this->l10n->t('Mailcow did not confirm the requested change.'),
            default => $this->l10n->t('Check the mailcow connection for more information.'),
        };
    }

    public function issue(string $issue): string {
        return match ($issue) {
            'api_error', 'target_changed' => $this->status($issue),
            'owner_changed' => $this->l10n->t('The local account is missing or its owner changed. Verify the binding before making changes.'),
            'account_changed' => $this->l10n->t('The Nextcloud account state differs from the binding. Check the user and the operation log.'),
            'quota_changed' => $this->l10n->t('The mailcow limit differs from the saved quota. Verify the limit before restoring this mailbox.'),
            default => '',
        };
    }

    public function hint(string $status, int $wanted): string {
        return match ($status) {
            'sso_mismatch' => $this->l10n->t('Check Generic-OIDC in mailcow, then retry to restore Nextcloud sign-in.'),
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
