<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IAppConfig;

final class SsoSettings {
    public function __construct(
        private IAppConfig $config,
        private OidcProvider $oidc,
        private ConnectionStore $connection,
        private MailcowClient $client,
        private Accounts $accounts,
    ) {}

    public function load(): ?array {
        $value = $this->config->getValueString(ConnectionStore::APP, 'sso', '', true);
        return $value === '' ? null : json_decode($value, true, 8, JSON_THROW_ON_ERROR);
    }

    public function save(string $id, string $redirect, bool $newMailboxes): void {
        $id = trim($id);
        if ($id === '') {
            if ($this->accounts->hasSso()) {
                throw new ConnectionError('sso_in_use');
            }
            $this->config->deleteKey(ConnectionStore::APP, 'sso');
            return;
        }
        $connection = $this->connection->load();
        $redirect = trim($redirect);
        if ($connection === null || !$this->oidc->available()) {
            throw new ConnectionError('sso_unavailable');
        }
        // Mailcow returns to its root URL after the authorization-code flow.
        $public = new Endpoint($redirect, $connection['domain'], '');
        if (!in_array($redirect, [$public->url, $public->url . '/'], true)
            || $this->oidc->dedicatedClient($id, $redirect) === null) {
            throw new ConnectionError('oidc_client_invalid');
        }
        $endpoints = $this->oidc->endpoints();
        if (!$this->matchesMailcow($connection, $id, $redirect, $endpoints)) {
            throw new ConnectionError('oidc_provider_mismatch');
        }
        $this->config->setValueString(ConnectionStore::APP, 'sso', json_encode([
            'clientId' => $id, 'redirect' => $redirect, 'newMailboxes' => $newMailboxes, 'endpoints' => $endpoints,
        ], JSON_THROW_ON_ERROR), true);
    }

    public function matches(#[\SensitiveParameter] array $connection, string $id, string $redirect, array $endpoints): bool {
        return $this->oidc->dedicatedClient($id, $redirect) !== null
            && $this->matchesMailcow($connection, $id, $redirect, $endpoints);
    }

    private function matchesMailcow(#[\SensitiveParameter] array $connection, string $id, string $redirect, array $endpoints): bool {
        $expected = $endpoints + ['client_id' => $id, 'redirect_url' => $redirect];
        $endpoint = new Endpoint($connection['url'], $connection['domain'], $connection['privateIp'] ?? '');
        return $this->client->matchesIdentityProvider($endpoint, $connection['apiKey'], $expected);
    }
}
