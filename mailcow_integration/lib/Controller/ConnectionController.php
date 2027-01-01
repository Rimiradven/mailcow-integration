<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Controller;

use OCA\MailcowIntegration\Service\ConnectionError;
use OCA\MailcowIntegration\Service\ConnectionStore;
use OCA\MailcowIntegration\Service\Accounts;
use OCA\MailcowIntegration\Service\Endpoint;
use OCA\MailcowIntegration\Service\MailcowClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;

final class ConnectionController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private ConnectionStore $store,
        private MailcowClient $client,
        private IL10N $l10n,
        private Accounts $accounts,
    ) {
        parent::__construct($appName, $request);
    }

    public function check(): JSONResponse {
        return $this->verify(false);
    }

    public function save(): JSONResponse {
        return $this->verify(true);
    }

    private function verify(bool $save): JSONResponse {
        try {
            $endpoint = new Endpoint($this->input('url'), $this->input('domain'), $this->input('privateIp'));
            $key = trim($this->input('apiKey'));
            $stored = $this->store->load();
            if ($save && $stored !== null && ($stored['url'] !== $endpoint->url || $stored['domain'] !== $endpoint->domain
                || $stored['privateIp'] !== $endpoint->privateIp) && $this->accounts->page(0, 1) !== []) {
                throw new ConnectionError('target_in_use');
            }
            if ($key === '') {
                if ($stored === null || $stored['url'] !== $endpoint->url || $stored['privateIp'] !== $endpoint->privateIp) {
                    throw new ConnectionError('key_required');
                }
                $key = $stored['apiKey'];
            }
            $result = $this->client->checkDomain($endpoint, $key);
            if ($save) {
                $this->store->save($endpoint, $key, $result['checkedAt'], $this->input('autoProvision') === 'on');
            }
            return new JSONResponse([
                'domain' => $result['domain'], 'checkedAt' => $result['checkedAt'],
                'message' => $save ? $this->l10n->t('Connection saved.') : $this->l10n->t('The API is reachable and the mail domain is active.'),
            ]);
        } catch (ConnectionError $e) {
            return new JSONResponse(['message' => $this->explain($e->getMessage())], Http::STATUS_BAD_REQUEST);
        } catch (\Throwable) {
            return new JSONResponse(['message' => $this->l10n->t('Could not complete the connection check.')], Http::STATUS_SERVICE_UNAVAILABLE);
        }
    }

    private function input(string $name): string {
        $value = $this->request->getParam($name, '');
        if (!is_string($value) || strlen($value) > 1024) {
            throw new ConnectionError('invalid_input');
        }
        return $value;
    }

    private function explain(string $reason): string {
        return match ($reason) {
            'url_invalid' => $this->l10n->t('Enter an HTTPS server URL with a hostname and no path.'),
            'domain_invalid' => $this->l10n->t('Enter the domain that appears after @ in mailbox addresses.'),
            'private_ip_invalid' => $this->l10n->t('Enter an IPv4 or IPv6 address from a private network.'),
            'dns_error' => $this->l10n->t('Nextcloud could not resolve the mailcow hostname.'),
            'private_ip_required' => $this->l10n->t('The hostname has no public address. Specify its private IP address to approve the connection.'),
            'key_required' => $this->l10n->t('Enter an API key for this server address.'),
            'key_invalid' => $this->l10n->t('The API key is invalid. Copy it again from mailcow.'),
            'tls_error' => $this->l10n->t('The TLS connection could not be verified. Check the hostname and the certificate chain.'),
            'timeout' => $this->l10n->t('The connection to mailcow timed out.'),
            'connection_error' => $this->l10n->t('Nextcloud could not connect to the mailcow server.'),
            'api_rejected' => $this->l10n->t('Mailcow rejected the request. Check the API key and the allowed source addresses in mailcow.'),
            'domain_missing' => $this->l10n->t('This mail domain was not found in mailcow.'),
            'domain_inactive' => $this->l10n->t('This mail domain is disabled in mailcow.'),
            'curl_missing' => $this->l10n->t('The PHP cURL extension is required on the Nextcloud server.'),
            'api_unavailable' => $this->l10n->t('The mailcow API is temporarily unavailable.'),
            'target_in_use' => $this->l10n->t('This server connection is in use by managed mailboxes.'),
            'unexpected_reply', 'unexpected_status' => $this->l10n->t('The server did not return a valid mailcow domain record.'),
            default => $this->l10n->t('Check the values in the connection form.'),
        };
    }
}
