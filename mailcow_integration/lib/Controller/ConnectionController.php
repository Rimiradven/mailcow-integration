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
        $endpoint = null;
        $checked = false;
        try {
            $endpoint = new Endpoint($this->input('url'), $this->input('domain'), $this->input('privateIp'));
            $key = trim($this->input('apiKey'));
            $stored = $this->store->load();
            if ($save && $stored !== null && ($stored['url'] !== $endpoint->url || $stored['domain'] !== $endpoint->domain
                || $stored['privateIp'] !== $endpoint->privateIp) && $this->accounts->checkIds('') !== []) {
                throw new ConnectionError('target_in_use');
            }
            if ($key === '') {
                if ($stored === null || $stored['url'] !== $endpoint->url || $stored['privateIp'] !== $endpoint->privateIp) {
                    throw new ConnectionError('key_required');
                }
                $key = $stored['apiKey'];
            }
            $result = $this->client->checkDomain($endpoint, $key);
            $checked = true;
            if ($save) {
                $this->store->save($endpoint, $key, $result['checkedAt'], $this->input('autoProvision') === 'on');
            }
            return new JSONResponse([
                'domain' => $result['domain'], 'checkedAt' => $result['checkedAt'],
                'message' => $save ? $this->l10n->t('Connection saved.') : $this->l10n->t('The API is reachable and the mail domain is active.'),
                'diagnostics' => $this->diagnostics($endpoint, ''),
            ]);
        } catch (ConnectionError $e) {
            $reason = $e->getMessage();
            return new JSONResponse([
                'message' => $this->explain($reason), 'hint' => $this->hint($reason),
                'diagnostics' => $this->diagnostics($endpoint, $reason),
            ], Http::STATUS_BAD_REQUEST);
        } catch (\Throwable) {
            return new JSONResponse([
                'message' => $this->l10n->t('Could not complete the connection check.'),
                'hint' => $this->l10n->t('Check the Nextcloud log for this request, then retry.'),
                'diagnostics' => $this->diagnostics($endpoint, $checked ? 'save_error' : 'internal_error'),
            ], Http::STATUS_SERVICE_UNAVAILABLE);
        }
    }

    private function diagnostics(?Endpoint $endpoint, string $reason): array {
        $steps = [
            'settings' => $this->l10n->t('Connection settings'),
            'dns' => $this->l10n->t('DNS and private address'),
            'https' => $this->l10n->t('HTTPS connection'),
            'tls' => $this->l10n->t('TLS certificate'),
            'api' => $this->l10n->t('Mailcow API'),
            'domain' => $this->l10n->t('Mail domain'),
        ];
        $failedAt = match ($reason) {
            '' => null,
            'save_error' => 'save',
            'dns_error', 'private_ip_required' => 'dns',
            'timeout', 'connection_error' => 'https',
            'tls_error' => 'tls',
            'api_rejected', 'api_unavailable', 'unexpected_reply', 'unexpected_status' => 'api',
            'domain_missing', 'domain_inactive' => 'domain',
            default => 'settings',
        };
        if ($failedAt === 'save') {
            $steps['save'] = $this->l10n->t('Saving connection settings');
        }
        $items = [];
        $skipped = false;
        foreach ($steps as $key => $label) {
            $state = match (true) {
                $skipped => 'skipped',
                $key === $failedAt => 'failed',
                $key === 'dns' && $endpoint?->privateIp !== null => 'private',
                default => 'passed',
            };
            $items[] = ['step' => $key, 'label' => $label, 'state' => $state, 'result' => match ($state) {
                'failed' => $this->l10n->t('Failed'),
                'skipped' => $this->l10n->t('Not checked'),
                'private' => $this->l10n->t('Configured private address used'),
                default => $this->l10n->t('Passed'),
            }];
            $skipped = $skipped || $key === $failedAt;
        }
        return [
            'checkedAt' => gmdate(DATE_ATOM),
            'result' => $reason === '' ? 'passed' : 'failed',
            'reason' => $failedAt === 'settings' ? 'settings' : $reason,
            'steps' => $items,
        ];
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

    private function hint(string $reason): string {
        return match ($reason) {
            'url_invalid' => $this->l10n->t('Use a base URL such as https://mail.example.org. Remove any path, query string or fragment.'),
            'domain_invalid' => $this->l10n->t('Enter only the mail domain, for example example.org.'),
            'private_ip_invalid', 'private_ip_required' => $this->l10n->t('Enter the internal mailcow address reachable from the Nextcloud server under Private network.'),
            'dns_error' => $this->l10n->t('Check DNS from the Nextcloud server. For an internal address, fill in Private network.'),
            'key_required', 'key_invalid' => $this->l10n->t('Copy a valid API key from the mailcow administration settings for this server.'),
            'tls_error' => $this->l10n->t('Use the hostname covered by the certificate and configure mailcow or its proxy to serve the full certificate chain.'),
            'timeout', 'connection_error' => $this->l10n->t('From the Nextcloud server, check the route and firewall for the configured HTTPS host and port.'),
            'api_rejected' => $this->l10n->t('Allow the source IP that mailcow sees for Nextcloud and use a read/write API key if the app manages mailboxes.'),
            'domain_missing' => $this->l10n->t('Add the mail domain in mailcow or correct the domain in this form.'),
            'domain_inactive' => $this->l10n->t('Enable this mail domain in mailcow, then check the connection again.'),
            'curl_missing' => $this->l10n->t('Enable cURL in the PHP runtime serving Nextcloud and in the PHP runtime used by Cron.'),
            'api_unavailable' => $this->l10n->t('Check mailcow and its reverse proxy for service errors, then retry.'),
            'target_in_use' => $this->l10n->t('Restore the original server URL, mail domain and private IP. Plan a mailbox migration before changing the target.'),
            'unexpected_reply', 'unexpected_status' => $this->l10n->t('Check that the reverse proxy forwards /api/v1/ to mailcow without redirection or an extra sign-in page.'),
            default => $this->l10n->t('Review the server URL, mail domain, private IP and API key fields and try again.'),
        };
    }
}
