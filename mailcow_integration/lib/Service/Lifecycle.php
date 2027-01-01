<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IConfig;
use OCP\IUser;

final class Lifecycle {
    public const OWNER_KEY = 'mailbox_owner';

    public function __construct(
        private Accounts $accounts,
        private ConnectionStore $store,
        private MailcowClient $client,
        private IConfig $config,
        private SsoSettings $sso,
    ) {}

    public function onAccount(IUser $user, int $wanted): void {
        $config = $this->store->load();
        $uid = $user->getUID();
        if ($config === null || $user->getBackendClassName() !== 'Database') {
            return;
        }
        $address = MailboxAddress::forUid($uid, $config['domain']);
        if ($address === null) {
            return;
        }
        $id = hash('sha256', $address);
        $target = $this->target($config);
        $account = $this->accounts->get($id);
        if ($account === null) {
            if ($wanted !== Accounts::ACTIVE || !($config['autoProvision'] ?? false)) {
                return;
            }
            $owner = bin2hex(random_bytes(16));
            if ($this->accounts->enroll($id, [
                'target' => $target, 'uid' => $uid, 'address' => $address, 'owner' => $owner,
                'sso' => (int)($this->sso->load()['newMailboxes'] ?? false),
            ])) {
                $this->config->setUserValue($uid, ConnectionStore::APP, self::OWNER_KEY, $owner);
                $this->reconcile($id);
            }
            return;
        }
        if ($account['uid'] !== $uid || $account['target'] !== $target) {
            return;
        }
        $this->accounts->signal($account, $wanted === Accounts::ACTIVE && !$this->owns($account) ? Accounts::RETIRED : $wanted);
        $this->reconcile($id);
    }

    public function target(#[\SensitiveParameter] array $config): string {
        return hash('sha256', json_encode([$config['url'], $config['domain'], $config['privateIp']], JSON_THROW_ON_ERROR));
    }

    public function retry(): void {
        foreach ($this->accounts->pending() as $id) {
            $this->reconcile($id);
        }
    }

    public function observe(array $account): string {
        try {
            $config = $this->store->load();
            if ($config === null || $account['target'] !== $this->target($config)) {
                return 'target_changed';
            }
            $box = $this->client->mailbox($this->endpoint($config), $config['apiKey'], $account['address']);
            if ($box === null) {
                return 'missing';
            }
            if ($box['created'] !== $account['mailbox_created']) {
                return 'conflict';
            }
            return $box['active'] ? 'active' : 'disabled';
        } catch (ConnectionError) {
            return 'api_error';
        }
    }

    public function ssoMailbox(IUser $user): ?string {
        $config = $this->store->load();
        if ($config === null || !$user->isEnabled() || $user->getBackendClassName() !== 'Database') {
            return null;
        }
        $address = MailboxAddress::forUid($user->getUID(), $config['domain']);
        $account = $address === null ? null : $this->accounts->get(hash('sha256', $address));
        if ($account === null || $account['uid'] !== $user->getUID() || $account['target'] !== $this->target($config)
            || (int)$account['wanted'] !== Accounts::ACTIVE || (int)$account['sso'] !== 1 || !$this->owns($account)) {
            return null;
        }
        $box = $this->client->mailbox($this->endpoint($config), $config['apiKey'], $address);
        return $box !== null && $box['created'] === $account['mailbox_created']
            && $box['active'] && $box['authsource'] === 'generic-oidc' ? $address : null;
    }

    public function requestSso(string $id, bool $enable): bool {
        $account = $this->accounts->get($id);
        if ($account === null || (int)$account['wanted'] !== Accounts::ACTIVE || !$this->owns($account)
            || ($enable && $this->sso->load() === null) || (!$enable && (int)$account['sso'] !== 1)
            || $this->observe($account) !== 'active') {
            return false;
        }
        if (!$this->accounts->requestSso($id, $enable)) {
            return false;
        }
        $this->reconcile($id);
        return true;
    }

    private function reconcile(string $id): void {
        $token = bin2hex(random_bytes(16));
        if (!$this->accounts->claim($id, $token)) {
            return;
        }
        try {
            // Re-read the current revision when a second event arrived during the request to mailcow.
            for ($attempt = 0; $attempt < 3; $attempt++) {
                $account = $this->accounts->get($id);
                $config = $this->store->load();
                if ($account === null || (int)$account['due'] === 0 || $config === null) {
                    return;
                }
                $retry = false;
                try {
                    $status = $this->apply($account, $token, $config);
                } catch (ConnectionError $e) {
                    $status = match ($e->getMessage()) {
                        'api_rejected', 'write_rejected' => 'write_failed',
                        default => 'api_error',
                    };
                    $retry = true;
                }
                $restored = (int)$account['sso'] === -1 && $status === 'active';
                if ($this->accounts->complete($id, $token, $account['revision'], $status, $retry, $restored)) {
                    return;
                }
            }
        } finally {
            $this->accounts->release($id, $token);
        }
    }

    private function apply(array $account, string $token, #[\SensitiveParameter] array $config): string {
        if ($account['target'] !== $this->target($config)) {
            return 'target_changed';
        }
        $endpoint = $this->endpoint($config);
        $key = $config['apiKey'];
        $address = $account['address'];
        $active = (int)$account['wanted'] === Accounts::ACTIVE && $this->owns($account);
        $box = $this->client->mailbox($endpoint, $key, $address);
        if ($box === null) {
            if (!$active) {
                return 'missing';
            }
            $this->client->createMailbox($endpoint, $key, strstr($address, '@', true));
            $box = $this->client->mailbox($endpoint, $key, $address);
            if ($box === null) {
                throw new ConnectionError('creation_unconfirmed');
            }
            $this->accounts->bind($account['id'], $token, $box['created']);
        } elseif ($box['created'] !== $account['mailbox_created']) {
            return 'conflict';
        }
        if ($box['active'] !== $active) {
            $this->client->setMailboxActive($endpoint, $key, $address, $active);
            $current = $this->client->mailbox($endpoint, $key, $address);
            if ($current === null || $current['created'] !== $box['created'] || $current['active'] !== $active) {
                throw new ConnectionError('status_unconfirmed');
            }
        }
        if ($active && (int)$account['sso'] !== 0) {
            $this->applySso($endpoint, $account, $box, $config);
        }
        return $active ? 'active' : 'disabled';
    }

    private function applySso(Endpoint $endpoint, array $account, array $box, #[\SensitiveParameter] array $config): void {
        $enable = (int)$account['sso'] === 1;
        $source = $enable ? 'generic-oidc' : 'mailcow';
        if ($box['authsource'] === $source) {
            return;
        }
        if (!in_array($box['authsource'], ['mailcow', 'generic-oidc'], true)) {
            throw new ConnectionError('write_rejected');
        }
        if ($enable) {
            $sso = $this->sso->load();
            if ($sso === null || !$this->sso->matches($config, $sso['clientId'], $sso['redirect'], $sso['endpoints'])) {
                throw new ConnectionError('write_rejected');
            }
        }
        $this->client->setMailboxSso($endpoint, $config['apiKey'], $account['address'], $enable);
        $current = $this->client->mailbox($endpoint, $config['apiKey'], $account['address']);
        if ($current === null || $current['created'] !== $box['created'] || $current['authsource'] !== $source) {
            throw new ConnectionError('status_unconfirmed');
        }
    }

    private function endpoint(#[\SensitiveParameter] array $config): Endpoint {
        return new Endpoint($config['url'], $config['domain'], $config['privateIp'] ?? '');
    }

    private function owns(array $account): bool {
        return $account['owner'] === $this->config->getUserValue($account['uid'], ConnectionStore::APP, self::OWNER_KEY);
    }
}
