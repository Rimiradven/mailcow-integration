<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IConfig;
use OCP\IUserManager;

final class LegacyBindings {
    public function __construct(
        private IConfig $config,
        private IUserManager $users,
        private ConnectionStore $connection,
        private Accounts $accounts,
        private Lifecycle $lifecycle,
        private MailcowClient $client,
    ) {}

    public function candidates(): array {
        $connection = $this->configuredConnection();
        $rows = [];
        for ($offset = 0; ; $offset += 100) {
            $users = $this->users->search('', 100, $offset);
            foreach ($users as $user) {
                if ($user->getBackendClassName() !== 'Database') {
                    continue;
                }
                $uid = $user->getUID();
                $address = MailboxAddress::forUid($uid, $connection['domain']);
                $owner = $this->legacyOwner($uid);
                if ($address !== null && $owner !== null) {
                    $rows[] = ['uid' => $uid, 'address' => $address, 'owner' => $owner];
                }
            }
            if (count($users) < 100) {
                return $rows;
            }
        }
    }

    public function import(array $proof, bool $apply): string {
        $connection = $this->configuredConnection();
        $uid = $proof['uid'] ?? null;
        $address = $proof['address'] ?? null;
        $ownerHash = $proof['ownerHash'] ?? null;
        $created = $proof['created'] ?? null;
        if (!is_string($uid) || !is_string($address) || !is_string($ownerHash) || !is_string($created)
            || $address !== MailboxAddress::forUid($uid, $connection['domain'])) {
            return 'invalid_row';
        }
        $user = $this->users->get($uid);
        $legacyOwner = $this->legacyOwner($uid);
        if ($user === null || $user->getUID() !== $uid || $user->getBackendClassName() !== 'Database' || $legacyOwner === null
            || !hash_equals(hash('sha256', $legacyOwner), $ownerHash)) {
            return 'owner_changed';
        }
        $endpoint = new Endpoint($connection['url'], $connection['domain'], $connection['privateIp'] ?? '');
        $box = $this->client->mailbox($endpoint, $connection['apiKey'], $address);
        if ($box === null || $box['created'] !== $created || !in_array($box['authsource'], ['mailcow', 'generic-oidc'], true)) {
            return 'mailbox_changed';
        }
        $id = hash('sha256', $address);
        $target = $this->lifecycle->target($connection);
        $owner = $this->config->getUserValue($uid, ConnectionStore::APP, Lifecycle::OWNER_KEY);
        $newOwner = substr(hash('sha256', 'mailcow_integration/legacy/' . $legacyOwner), 0, 32);
        $enabled = $user->isEnabled();
        $needsDisable = !$enabled && $box['active'];
        $row = $this->accounts->get($id) ?? $this->accounts->forUser($uid, $target);
        if ($row !== null) {
            if ($row['id'] !== $id || $row['uid'] !== $uid || $row['owner'] !== $newOwner || $row['target'] !== $target
                || $row['mailbox_created'] !== $created || (int)$row['wanted'] === Accounts::RETIRED
                || ($owner !== '' && $owner !== $newOwner)) {
                return 'address_in_use';
            }
            if ($apply) {
                if ($owner !== $newOwner) {
                    $this->config->setUserValue($uid, ConnectionStore::APP, Lifecycle::OWNER_KEY, $newOwner);
                }
                if ($needsDisable || (!$enabled && (int)$row['wanted'] === Accounts::ACTIVE)) {
                    $this->accounts->queueImportedDisable($row);
                }
            }
            if ($owner === $newOwner) {
                return 'already_imported';
            }
            return $apply ? 'imported' : 'ready';
        }
        if (!$apply) {
            return 'ready';
        }
        if (!$this->accounts->enroll($id, [
            'target' => $target, 'uid' => $uid, 'address' => $address, 'owner' => $newOwner,
            'sso' => (int)($box['authsource'] === 'generic-oidc'), 'mailbox_created' => $created,
            'wanted' => $enabled ? Accounts::ACTIVE : Accounts::DISABLED,
            'status' => $needsDisable ? 'pending' : ($box['active'] ? 'active' : 'disabled'),
            'due' => $needsDisable ? time() : 0, 'checked_at' => time(),
        ])) {
            return 'address_in_use';
        }
        $this->config->setUserValue($uid, ConnectionStore::APP, Lifecycle::OWNER_KEY, $newOwner);
        return 'imported';
    }

    private function configuredConnection(): array {
        $connection = $this->connection->load();
        if ($connection === null) {
            throw new ConnectionError('connection_required');
        }
        return $connection;
    }

    private function legacyOwner(string $uid): ?string {
        $owner = $this->config->getUserValue($uid, 'mailcow_provision', 'owner');
        return preg_match('/\A[a-f0-9]{64}\z/', $owner) === 1 ? $owner : null;
    }
}
