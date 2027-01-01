<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Controller;

use OCA\MailcowIntegration\Service\Accounts;
use OCA\MailcowIntegration\Service\ConnectionError;
use OCA\MailcowIntegration\Service\Lifecycle;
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
        private Lifecycle $lifecycle,
        private Webmail $webmail,
        private MailboxLabels $labels,
        private IL10N $l10n,
        private SsoSettings $sso,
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
            $message = match ($e->getMessage()) {
                'sso_unavailable' => $this->l10n->t('Enable OIDC Identity Provider 2.6.5 and save the mailcow connection first.'),
                'sso_in_use' => $this->l10n->t('Existing or pending mailboxes still need this SSO connection.'),
                'oidc_client_invalid', 'url_invalid' => $this->l10n->t('Use a confidential client with a single matching HTTPS mailcow redirect URL.'),
                default => $this->l10n->t('Check the Generic-OIDC settings in mailcow, including the endpoints, client and TLS settings.'),
            };
            return new JSONResponse(['message' => $message], Http::STATUS_BAD_REQUEST);
        }
    }

    public function changeSso(string $id): JSONResponse {
        $enable = $this->request->getParam('enable');
        if (!is_bool($enable) || preg_match('/\A[a-f0-9]{64}\z/', $id) !== 1 || !$this->lifecycle->requestSso($id, $enable)) {
            return new JSONResponse(['message' => $this->l10n->t('SSO requires an active linked mailbox and a verified SSO connection.')], Http::STATUS_CONFLICT);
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
            return new JSONResponse(['message' => $this->l10n->t('Enter an HTTPS webmail URL without a query string or fragment.')], Http::STATUS_BAD_REQUEST);
        }
    }

    public function checkMailbox(string $id): JSONResponse {
        $account = preg_match('/\A[a-f0-9]{64}\z/', $id) === 1 ? $this->accounts->get($id) : null;
        if ($account === null) {
            return new JSONResponse(['message' => $this->l10n->t('Mailbox record not found.')], Http::STATUS_NOT_FOUND);
        }
        $status = $this->lifecycle->observe($account);
        $checkedAt = time();
        $observed = !in_array($status, ['api_error', 'target_changed'], true);
        if ($observed) {
            $this->accounts->recordObservation($id, $account['revision'], $status, $checkedAt);
        }
        return new JSONResponse(['status' => $this->labels->status($status), 'checkedAt' => $checkedAt, 'observed' => $observed]);
    }
}
