<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

final class Lifecycle {
    public const OWNER_KEY = 'mailbox_owner';

    public function __construct(
        private Accounts $accounts,
        private ConnectionStore $store,
        private MailcowClient $client,
        private IConfig $config,
        private SsoSettings $sso,
        private OperationLog $operations,
        private LoggerInterface $logger,
        private ProvisioningRules $rules,
        private IUserManager $users,
    ) {}

    public function onAccount(IUser $user, int $wanted): void {
        $config = $this->store->load();
        $uid = $user->getUID();
        if ($config === null || $user->getBackendClassName() !== 'Database') {
            return;
        }
        $target = $this->target($config);
        $account = $this->accounts->forUser($uid, $target);
        if ($account === null) {
            if ($wanted === Accounts::ACTIVE) {
                $this->autoEnroll($user, $config);
            }
            return;
        }
        if ($account['uid'] !== $uid || $account['target'] !== $target) {
            return;
        }
        $this->accounts->signal($account, $wanted === Accounts::ACTIVE && !$this->owns($account) ? Accounts::RETIRED : $wanted);
        $this->reconcile($account['id'], 'event');
    }

    public function enrollUnmanaged(string $uid): void {
        $config = $this->store->load();
        if (!($config['autoProvision'] ?? false) || $this->accounts->forUser($uid, $this->target($config)) !== null) {
            return;
        }
        $user = $this->users->get($uid);
        if ($user !== null && $user->getUID() === $uid) {
            $this->autoEnroll($user, $config);
        }
    }

    private function autoEnroll(IUser $user, #[\SensitiveParameter] array $config): void {
        if (!($config['autoProvision'] ?? false) || !$user->isEnabled() || $user->getBackendClassName() !== 'Database') {
            return;
        }
        $rule = $this->rules->forUser($user, $config['domain']);
        $address = $rule === null ? null : MailboxAddress::forUid($user->getUID(), $rule['domain']);
        if ($address !== null) {
            $this->enroll($user, $address, $rule['quota'], $this->target($config), 'event');
        }
    }

    public function target(#[\SensitiveParameter] array $config): string {
        return hash('sha256', json_encode([$config['url'], $config['domain'], $config['privateIp']], JSON_THROW_ON_ERROR));
    }

    public function previewEnrollment(IUser $user, #[\SensitiveParameter] array $config): array {
        $uid = $user->getUID();
        if ($user->getBackendClassName() !== 'Database') {
            return ['state' => 'unsupported', 'address' => '', 'quota' => 0];
        }
        $target = $this->target($config);
        $bound = $this->accounts->forUser($uid, $target);
        $rule = $bound === null ? $this->rules->forUser($user, $config['domain']) : null;
        $address = $bound['address'] ?? ($rule === null ? null : MailboxAddress::forUid($uid, $rule['domain']));
        $quota = (int)($bound['quota_mib'] ?? $rule['quota'] ?? 0);
        if ($address === null) {
            return ['state' => $rule === null ? 'restricted' : 'unsupported', 'address' => '', 'quota' => 0];
        }
        if (!$user->isEnabled()) {
            return ['state' => 'disabled', 'address' => $address, 'quota' => $quota];
        }
        $account = $bound ?? $this->accounts->get(hash('sha256', $address));
        if ($account !== null) {
            return [
                'state' => $account['uid'] === $uid && $account['target'] === $target
                    && (int)$account['wanted'] !== Accounts::RETIRED && $account['status'] !== 'conflict'
                    && $this->owns($account) ? 'managed' : 'conflict',
                'address' => $address,
                'quota' => $quota,
            ];
        }
        $box = $this->client->mailbox($this->endpoint($config), $config['apiKey'], $address);
        return ['state' => $box === null ? 'ready' : 'conflict', 'address' => $address, 'quota' => $quota];
    }

    public function enrollExisting(IUser $user, string $address, int $quota): bool {
        $config = $this->store->load();
        if ($config === null) {
            return false;
        }
        $plan = $this->previewEnrollment($user, $config);
        if ($plan['state'] !== 'ready' || $plan['address'] !== $address || $plan['quota'] !== $quota) {
            return false;
        }
        return $this->enroll($user, $address, $plan['quota'], $this->target($config), 'wizard');
    }

    private function enroll(IUser $user, string $address, int $quota, string $target, string $origin): bool {
        $uid = $user->getUID();
        $id = hash('sha256', $address);
        $owner = bin2hex(random_bytes(16));
        if (!$this->accounts->enroll($id, [
            'target' => $target, 'uid' => $uid, 'address' => $address, 'owner' => $owner, 'quota_mib' => $quota,
            'sso' => (int)($this->sso->load()['newMailboxes'] ?? false),
        ])) {
            return false;
        }
        $this->config->setUserValue($uid, ConnectionStore::APP, self::OWNER_KEY, $owner);
        $this->reconcile($id, $origin);
        return true;
    }

    public function retry(): void {
        foreach ($this->accounts->pending() as $id) {
            $this->reconcile($id, 'scheduled');
        }
    }

    public function needsRetry(array $account): bool {
        return (int)$account['due'] > 0
            || !in_array($account['status'], ['active', 'disabled', 'missing'], true)
            || ((int)$account['wanted'] === Accounts::ACTIVE) !== ($account['status'] === 'active');
    }

    public function retryMailbox(array $account): bool {
        if (!$this->needsRetry($account) || !$this->accounts->queueRetry($account)) {
            return false;
        }
        $this->reconcile($account['id'], 'manual');
        return true;
    }

    public function observe(array $account): string {
        return $this->inspect($account)['status'];
    }

    private function accountIssue(array $account): string {
        $user = $this->users->get($account['uid']);
        if ((int)$account['wanted'] === Accounts::RETIRED) {
            return $user === null ? 'ok' : 'owner_changed';
        }
        if ($user === null || $user->getUID() !== $account['uid']
            || $user->getBackendClassName() !== 'Database' || !$this->owns($account)) {
            return 'owner_changed';
        }
        return $user->isEnabled() === ((int)$account['wanted'] === Accounts::ACTIVE) ? 'ok' : 'account_changed';
    }

    public function inspect(array $account): array {
        $metrics = ['used' => -1, 'limit' => -1, 'issue' => $this->accountIssue($account)];
        $box = null;
        $status = $this->observeMailbox($account, $box);
        if (in_array($status, ['active', 'disabled', 'sso_mismatch'], true)) {
            $metrics['used'] = $box['used'];
            $metrics['limit'] = $box['limit'];
            if ($metrics['issue'] === 'ok' && $box['limit'] >= 0 && $box['limit'] !== (int)$account['quota_mib'] * 1048576) {
                $metrics['issue'] = 'quota_changed';
            }
        }
        return ['status' => $status] + $metrics;
    }

    private function observeMailbox(array $account, ?array &$box): string {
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
                return $box['name'] === $this->provisioningName($account) ? 'pending' : 'conflict';
            }
            if ($box['active'] && (int)$account['wanted'] === Accounts::ACTIVE
                && (int)$account['sso'] === 1 && $box['authsource'] !== 'generic-oidc') {
                return 'sso_mismatch';
            }
            return $box['active'] ? 'active' : 'disabled';
        } catch (ConnectionError) {
            return 'api_error';
        }
    }

    public function changeQuota(string $id, int $mib, int $expectedBytes): array {
        $token = bin2hex(random_bytes(16));
        if (!$this->accounts->claim($id, $token)) {
            throw new ConnectionError('quota_busy');
        }
        try {
            $account = $this->accounts->get($id);
            $config = $this->store->load();
            if ($account === null || $config === null || $account['target'] !== $this->target($config)
                || (int)$account['wanted'] !== Accounts::ACTIVE || (int)$account['due'] !== 0
                || $account['status'] !== 'active' || !in_array($account['audit_issue'], ['ok', 'quota_changed'], true)
                || (int)$account['limit_bytes'] !== $expectedBytes || (int)$account['used_bytes'] < 0
                || $account['mailbox_created'] === '' || $this->accountIssue($account) !== 'ok') {
                throw new ConnectionError('quota_stale');
            }
            $endpoint = $this->endpoint($config);
            $box = $this->client->mailbox($endpoint, $config['apiKey'], $account['address']);
            if ($box === null || $box['created'] !== $account['mailbox_created'] || !$box['active']
                || ((int)$account['sso'] === 1 && $box['authsource'] !== 'generic-oidc')
                || $box['limit'] !== $expectedBytes || $box['limit'] < 0 || $box['used'] < 0
                || !$this->hasCurrentRevision($account, $token)) {
                throw new ConnectionError('quota_stale');
            }
            if ($mib < 1 || $mib > 1048576 || $mib * 1048576 < $box['used']) {
                throw new ConnectionError('quota_invalid');
            }
            if ($mib * 1048576 !== $box['limit']) {
                $this->client->setQuota($endpoint, $config['apiKey'], $account['address'], $mib);
                $current = $this->client->mailbox($endpoint, $config['apiKey'], $account['address']);
                if ($current === null || $current['created'] !== $box['created'] || !$current['active']
                    || $current['authsource'] !== $box['authsource'] || $current['limit'] !== $mib * 1048576
                    || $current['used'] < 0) {
                    throw new ConnectionError('status_unconfirmed');
                }
                $box = $current;
            }
            if (!$this->accounts->saveQuota($account, $token, $mib, $box['used'])) {
                throw new ConnectionError('status_unconfirmed');
            }
            try {
                $this->operations->record($id, 'quota', Accounts::ACTIVE, 'active', 'mib_' . $mib, time(), 0);
            } catch (\Exception) {
                $this->logger->warning('Could not write the mailbox operation log.', ['app' => ConnectionStore::APP]);
            }
            return ['used' => $box['used'], 'limit' => $box['limit']];
        } finally {
            $this->finishMailboxEdit($id, $token, $account['revision'] ?? null);
        }
    }

    public function finishMailboxEdit(string $id, string $token, ?string $revision): void {
        $this->accounts->release($id, $token);
        // A disable event may have arrived while this edit held the lease.
        $latest = $this->accounts->get($id);
        if ($latest !== null && $revision !== null && $revision !== $latest['revision']
            && (int)$latest['due'] > 0 && (int)$latest['due'] <= time()
            && (int)$latest['wanted'] !== Accounts::ACTIVE) {
            $this->reconcile($id, 'event');
        }
    }

    public function ssoMailbox(IUser $user): ?string {
        $config = $this->store->load();
        $account = $config === null ? null : $this->activeAccount($user, $config);
        if ($account === null || (int)$account['sso'] !== 1) {
            return null;
        }
        $address = $account['address'];
        $box = $this->client->mailbox($this->endpoint($config), $config['apiKey'], $address);
        return $box !== null && $box['created'] === $account['mailbox_created']
            && $box['active'] && $box['authsource'] === 'generic-oidc' ? $address : null;
    }

    public function personalAccount(IUser $user, #[\SensitiveParameter] array $config): array {
        $account = $this->activeAccount($user, $config);
        if ($account === null || $account['status'] !== 'active' || (int)$account['due'] !== 0
            || $account['mailbox_created'] === '' || $account['owner'] === '') {
            throw new ConnectionError('account_unavailable');
        }
        return $account;
    }

    public function clientMailbox(IUser $user, #[\SensitiveParameter] array $config): ?string {
        $account = $this->activeAccount($user, $config);
        return $account !== null && in_array($account['status'], ['active', 'sso_mismatch'], true)
            ? $account['address'] : null;
    }

    private function activeAccount(IUser $user, #[\SensitiveParameter] array $config): ?array {
        if (!$user->isEnabled() || $user->getBackendClassName() !== 'Database') {
            return null;
        }
        $account = $this->accounts->forUser($user->getUID(), $this->target($config));
        return $account !== null && $account['uid'] === $user->getUID()
            && (int)$account['wanted'] === Accounts::ACTIVE && $this->owns($account) ? $account : null;
    }

    public function requestSso(string $id, bool $enable): bool {
        $account = $this->accounts->get($id);
        if ($account === null || (int)$account['wanted'] !== Accounts::ACTIVE || !$this->owns($account)
            || ($enable && $this->sso->load() === null) || (!$enable && (int)$account['sso'] !== 1)
            || $this->accountIssue($account) !== 'ok' || !in_array($this->observe($account), ['active', 'sso_mismatch'], true)) {
            return false;
        }
        if (!$this->accounts->requestSso($id, $enable)) {
            return false;
        }
        $this->reconcile($id, 'sso');
        return true;
    }

    private function reconcile(string $id, string $origin): void {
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
                // An account event may have been missed while the app was disabled.
                // Never let an old request for activation override a newer revision.
                if ((int)$account['wanted'] === Accounts::ACTIVE) {
                    $user = $this->users->get($account['uid']);
                    if ($user === null || $user->getUID() !== $account['uid']
                        || $user->getBackendClassName() !== 'Database' || !$this->owns($account)) {
                        $this->accounts->signal($account, Accounts::RETIRED, $token);
                        continue;
                    }
                    if (!$user->isEnabled()) {
                        $this->accounts->signal($account, Accounts::DISABLED, $token);
                        continue;
                    }
                }
                $reason = '';
                try {
                    $status = $this->apply($account, $token, $config);
                } catch (ConnectionError $e) {
                    $reason = $e->getMessage();
                    if ($reason === 'lease_lost') {
                        return;
                    }
                    $status = match ($reason) {
                        'api_rejected', 'write_rejected' => 'write_failed',
                        default => 'api_error',
                    };
                }
                $restored = (int)$account['sso'] === -1 && $status === 'active';
                $at = time();
                $nextAt = $reason !== '' || $status === 'pending' ? $at + 60 : 0;
                if ($this->accounts->complete($account, $token, $status, $at, $nextAt, $restored)) {
                    try {
                        $this->operations->record($id, $origin, (int)$account['wanted'], $status, $reason, $at, $nextAt);
                    } catch (\Exception) {
                        $this->logger->warning('Could not write the mailbox operation log.', ['app' => ConnectionStore::APP]);
                    }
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
        $localPart = strstr($address, '@', true);
        $provisioningName = $this->provisioningName($account);
        $active = (int)$account['wanted'] === Accounts::ACTIVE;
        $box = $this->client->mailbox($endpoint, $key, $address);
        $creating = $box === null;
        if ($creating) {
            if (!$active) {
                return 'missing';
            }
            if (!$this->hasCurrentRevision($account, $token)) {
                return 'pending';
            }
            $mailboxDomain = substr($address, strlen($localPart) + 1);
            $this->client->createMailbox($endpoint, $key, $localPart, $mailboxDomain, $provisioningName, (int)$account['quota_mib']);
            $box = $this->client->mailbox($endpoint, $key, $address);
            if ($box === null) {
                throw new ConnectionError('creation_unconfirmed');
            }
        }
        $hasProvisioningName = $box['name'] === $provisioningName;
        if ($creating || $box['created'] !== $account['mailbox_created']) {
            if (!$hasProvisioningName) {
                return 'conflict';
            }
            if ($box['created'] !== $account['mailbox_created']
                && !$this->accounts->bind($account['id'], $token, $box['created'])) {
                throw new ConnectionError('lease_lost');
            }
        }
        if ($active && (int)$account['sso'] !== 0) {
            if (!$this->hasCurrentRevision($account, $token)) {
                return 'pending';
            }
            $box = $this->applySso($endpoint, $account, $box, $config);
        }
        $hasProvisioningName = $box['name'] === $provisioningName;
        if ($box['active'] !== $active || $hasProvisioningName) {
            if (!$this->hasCurrentRevision($account, $token)) {
                return 'pending';
            }
            $name = $hasProvisioningName ? $localPart : null;
            $this->client->setMailboxState($endpoint, $key, $address, $active, $name);
            $current = $this->client->mailbox($endpoint, $key, $address);
            if ($current === null || $current['created'] !== $box['created'] || $current['active'] !== $active
                || ($name !== null && $current['name'] !== $name)) {
                throw new ConnectionError('status_unconfirmed');
            }
        }
        return $active ? 'active' : 'disabled';
    }

    private function applySso(Endpoint $endpoint, array $account, array $box, #[\SensitiveParameter] array $config): array {
        $enable = (int)$account['sso'] === 1;
        $source = $enable ? 'generic-oidc' : 'mailcow';
        if ($box['authsource'] === $source) {
            return $box;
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
        return $current;
    }

    private function hasCurrentRevision(array $account, string $token): bool {
        $latest = $this->accounts->get($account['id']);
        if (($latest['lease_token'] ?? null) !== $token) {
            throw new ConnectionError('lease_lost');
        }
        return $latest['revision'] === $account['revision'];
    }

    private function endpoint(#[\SensitiveParameter] array $config): Endpoint {
        return new Endpoint($config['url'], $config['domain'], $config['privateIp'] ?? '');
    }

    private function provisioningName(array $account): string {
        // A temporary name survives an uncertain create without replacing the template's tags.
        return 'nc-' . substr(hash('sha256', $account['owner']), 0, 24);
    }

    private function owns(array $account): bool {
        return $account['owner'] === $this->config->getUserValue($account['uid'], ConnectionStore::APP, self::OWNER_KEY);
    }
}
