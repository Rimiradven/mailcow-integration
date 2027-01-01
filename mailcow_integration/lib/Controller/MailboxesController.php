<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Controller;

use OCA\MailcowIntegration\Service\Accounts;
use OCA\MailcowIntegration\Service\MailboxReport;
use OCA\MailcowIntegration\Service\ClientSettings;
use OCA\MailcowIntegration\Service\ConnectionError;
use OCA\MailcowIntegration\Service\Lifecycle;
use OCA\MailcowIntegration\Service\OperationLog;
use OCA\MailcowIntegration\Service\SsoSettings;
use OCA\MailcowIntegration\Service\Webmail;
use OCA\MailcowIntegration\Settings\MailboxLabels;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

final class MailboxesController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private Accounts $accounts,
        private MailboxReport $report,
        private Lifecycle $lifecycle,
        private Webmail $webmail,
        private MailboxLabels $labels,
        private IL10N $l10n,
        private SsoSettings $sso,
        private OperationLog $operations,
        private ClientSettings $clients,
    ) {
        parent::__construct($appName, $request);
    }

    public function saveSso(): JSONResponse {
        try {
            $client = $this->request->getParam('clientId', '');
            $redirect = $this->request->getParam('redirect', '');
            if (!is_string($client) || !is_string($redirect)) {
                throw new ConnectionError('oidc_client_invalid');
            }
            $this->sso->save($client, $redirect, $this->request->getParam('newMailboxes') === 'on');
            return new JSONResponse(['message' => $this->l10n->t('SSO settings saved.')]);
        } catch (ConnectionError $e) {
            $reason = $e->getMessage();
            $message = match ($reason) {
                'sso_unavailable' => $this->l10n->t('Enable OIDC Identity Provider 2.6.5 and save the mailcow connection first.'),
                'sso_in_use' => $this->l10n->t('Existing or pending mailboxes still need this SSO connection.'),
                'oidc_client_invalid', 'url_invalid' => $this->l10n->t('Use a confidential client with a single matching HTTPS mailcow redirect URL.'),
                default => $this->l10n->t('Check the Generic-OIDC settings in mailcow, including the endpoints, client and TLS settings.'),
            };
            $hint = match ($reason) {
                'sso_unavailable' => $this->l10n->t('Open Mailcow connection, verify and save it, then reload this page after enabling the provider app.'),
                'sso_in_use' => $this->l10n->t('Turn off SSO for newly managed mailboxes, let pending changes finish and restore mailcow login for linked mailboxes before removing SSO.'),
                'oidc_client_invalid', 'url_invalid' => $this->l10n->t('In OIDC Identity Provider, register exactly the mailcow HTTPS redirect URL shown here, including its trailing slash if present.'),
                default => $this->l10n->t('Copy the three endpoints shown here into mailcow, check the client credentials and openid scope, keep TLS verification enabled and turn off creation at first sign-in.'),
            };
            return new JSONResponse(['message' => $message, 'hint' => $hint], Http::STATUS_BAD_REQUEST);
        }
    }

    public function changeSso(string $id): JSONResponse {
        $enable = $this->request->getParam('enable');
        if (!is_bool($enable) || preg_match('/\A[a-f0-9]{64}\z/', $id) !== 1 || !$this->lifecycle->requestSso($id, $enable)) {
            return new JSONResponse([
                'message' => $this->l10n->t('SSO requires an active linked mailbox and a verified SSO connection.'),
                'hint' => $this->l10n->t('Refresh the report, confirm the mailbox and Nextcloud account are active, then verify the SSO settings above.'),
            ], Http::STATUS_CONFLICT);
        }
        return new JSONResponse(['message' => $this->l10n->t('Authentication change requested. Refresh the page to see the result.')]);
    }

    public function saveWebmail(): JSONResponse {
        try {
            $url = $this->request->getParam('url', '');
            if (!is_string($url)) {
                throw new ConnectionError('webmail_url_invalid');
            }
            $this->webmail->save($url);
            return new JSONResponse(['message' => $this->l10n->t('Saved. Reload the page to update the navigation.'), 'url' => $this->webmail->getUrl()]);
        } catch (ConnectionError) {
            return new JSONResponse([
                'message' => $this->l10n->t('Enter an HTTPS webmail URL without a query string or fragment.'),
                'hint' => $this->l10n->t('Use a link such as https://mail.example.org/SOGo/ or clear the field to remove the link.'),
            ], Http::STATUS_BAD_REQUEST);
        }
    }

    public function saveClients(): JSONResponse {
        $host = $this->request->getParam('host', '');
        $smtp = $this->request->getParam('smtp', '465');
        try {
            if (!is_string($host) || strlen($host) > 253 || !is_string($smtp)) {
                throw new ConnectionError('invalid_input');
            }
            $this->clients->save($host, $smtp,
                $this->request->getParam('passwords') === 'on',
                $this->request->getParam('aliases') === 'on');
            return new JSONResponse(['message' => $this->l10n->t('Mail client settings saved.')]);
        } catch (ConnectionError) {
            return new JSONResponse([
                'message' => $this->l10n->t('Enter a mail server hostname and choose port 465 or 587 for SMTP.'),
            ], Http::STATUS_BAD_REQUEST);
        }
    }

    public function summary(): JSONResponse {
        return new JSONResponse($this->report->read()['summary']);
    }

    public function checkIds(): JSONResponse {
        $after = $this->request->getParam('after', '');
        if (!is_string($after) || ($after !== '' && !preg_match('/\A[a-f0-9]{64}\z/', $after))) {
            return new JSONResponse([], Http::STATUS_BAD_REQUEST);
        }
        return new JSONResponse(['ids' => $this->accounts->checkIds($after)]);
    }

    public function changeQuota(string $id): JSONResponse {
        $mib = $this->request->getParam('quota');
        $expected = $this->request->getParam('expectedBytes');
        if (!is_int($mib) || $mib < 1 || $mib > 1048576 || !is_int($expected) || $expected < 0
            || !preg_match('/\A[a-f0-9]{64}\z/', $id)) {
            return new JSONResponse(['message' => $this->l10n->t('Enter an integer from 1 to 1048576 MiB and refresh the mailbox first.')], Http::STATUS_BAD_REQUEST);
        }
        try {
            $metrics = $this->lifecycle->changeQuota($id, $mib, $expected);
            return new JSONResponse($metrics + ['checkedAt' => time(), 'message' => $this->l10n->t('New quota: %s MiB', [$mib])]);
        } catch (ConnectionError $e) {
            $message = match ($e->getMessage()) {
                'quota_invalid' => $this->l10n->t('The quota cannot be smaller than the space already used.'),
                'quota_busy', 'quota_stale' => $this->l10n->t('The mailbox is busy or has changed. Check again before editing.'),
                'write_rejected', 'api_rejected' => $this->l10n->t('Check the domain quota and API write access.'),
                default => $this->l10n->t('The quota could not be confirmed. Refresh the mailbox before retrying.'),
            };
            return new JSONResponse(['message' => $message], Http::STATUS_CONFLICT);
        }
    }

    public function checkMailbox(string $id): JSONResponse {
        $account = $this->getAccount($id);
        if ($account === null) {
            return new JSONResponse([
                'message' => $this->l10n->t('Mailbox record not found.'),
                'hint' => $this->l10n->t('Reload this page to get the current list of managed mailboxes.'),
            ], Http::STATUS_NOT_FOUND);
        }
        $metrics = $this->lifecycle->inspect($account);
        $status = $metrics['status'];
        $checkedAt = time();
        $observed = !in_array($status, ['api_error', 'target_changed'], true);
        $this->accounts->recordObservation($id, $account['revision'], $status, $checkedAt, $metrics);
        $diagnosis = $observed && $account['status'] === 'write_failed' && (int)$account['due'] > 0
            ? 'write_failed' : $status;
        return new JSONResponse([
            'status' => $this->labels->status($status),
            'hint' => $this->labels->hint($diagnosis, (int)$account['wanted']),
            'checkedAt' => $checkedAt,
            'observed' => $observed,
            'used' => $metrics['used'],
            'limit' => $metrics['limit'],
            'issue' => $this->labels->issue($metrics['issue']),
            'editable' => $status === 'active' && (int)$account['wanted'] === Accounts::ACTIVE
                && (int)$account['due'] === 0 && in_array($metrics['issue'], ['ok', 'quota_changed'], true),
            'canRetry' => $this->lifecycle->needsRetry($observed ? array_replace($account, ['status' => $diagnosis]) : $account),
        ]);
    }

    public function history(string $id): JSONResponse {
        if ($this->getAccount($id) === null) {
            return new JSONResponse(['message' => $this->l10n->t('Mailbox record not found.')], Http::STATUS_NOT_FOUND);
        }
        $entries = [];
        foreach ($this->operations->recent($id) as $entry) {
            $entries[] = [
                'source' => $this->labels->source($entry['origin']),
                'desired' => $this->labels->desired((int)$entry['wanted']),
                'status' => $this->labels->status($entry['outcome']),
                'reason' => $this->labels->reason($entry['reason']),
                'attemptedAt' => (int)$entry['attempted_at'],
                'nextAt' => (int)$entry['next_at'],
            ];
        }
        return new JSONResponse(['entries' => $entries]);
    }

    public function retryMailbox(string $id): JSONResponse {
        $account = $this->getAccount($id);
        if ($account === null) {
            return new JSONResponse(['message' => $this->l10n->t('Mailbox record not found.')], Http::STATUS_NOT_FOUND);
        }
        if (!$this->lifecycle->retryMailbox($account)) {
            return new JSONResponse(['message' => $this->l10n->t('No retry is available. The operation may already be running.')], Http::STATUS_CONFLICT);
        }
        $current = $this->accounts->get($id);
        return new JSONResponse([
            'message' => $this->l10n->t('Mailbox retry requested.'),
            'status' => $this->labels->status($current['status']),
            'hint' => $this->labels->hint($current['status'], (int)$current['wanted']),
            'canRetry' => $this->lifecycle->needsRetry($current),
            'checkedAt' => (int)$current['checked_at'],
        ]);
    }

    private function getAccount(string $id): ?array {
        return preg_match('/\A[a-f0-9]{64}\z/', $id) === 1 ? $this->accounts->get($id) : null;
    }
}
