<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IUser;

final class PersonalMailbox {
    private const LIMIT = 10;
    private const NAME = '/\A[\p{L}\p{N}][\p{L}\p{N} ._()-]{0,39}\z/u';
    private const SUFFIX = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    public function __construct(
        private ConnectionStore $store,
        private ClientSettings $settings,
        private Accounts $accounts,
        private Lifecycle $lifecycle,
        private MailcowClient $client,
    ) {}

    private function connection(): array {
        $config = $this->store->load() ?? throw new ConnectionError('account_unavailable');
        return [$config, new Endpoint($config['url'], $config['domain'], $config['privateIp'] ?? '')];
    }

    private function marker(array $account): string {
        return substr(hash('sha256', implode('|', [
            $account['target'], $account['owner'], $account['address'], $account['mailbox_created'],
        ])), 0, 16);
    }

    private function verify(IUser $user, array $account, ?string $lease = null): array {
        [$config] = $this->connection();
        $current = $this->lifecycle->personalAccount($user, $config);
        if ($current['id'] !== $account['id'] || $current['revision'] !== $account['revision']
            || ($lease !== null && ($current['lease_token'] !== $lease || (int)$current['lease_until'] <= time()))) {
            throw new ConnectionError('account_unavailable');
        }
        $metrics = $this->lifecycle->inspect($current);
        if ($metrics['status'] !== 'active' || !in_array($metrics['issue'], ['ok', 'quota_changed'], true)) {
            throw new ConnectionError('account_unavailable');
        }
        $latest = $this->accounts->get($current['id']);
        if (($latest['revision'] ?? null) !== $current['revision']
            || ($lease !== null && ($latest['lease_token'] !== $lease || (int)$latest['lease_until'] <= time()))) {
            throw new ConnectionError('account_unavailable');
        }
        return $metrics;
    }

    public function overview(IUser $user): array {
        [$config, $endpoint] = $this->connection();
        $account = $this->lifecycle->personalAccount($user, $config);
        $metrics = $this->verify($user, $account);
        $settings = $this->settings->load();
        $result = [
            'address' => $account['address'], 'used' => $metrics['used'], 'limit' => $metrics['limit'],
            'sso' => (int)$account['sso'] === 1,
        ];
        foreach (['passwords', 'aliases'] as $kind) {
            if (empty($settings[$kind])) {
                continue;
            }
            try {
                $result[$kind] = array_values($this->items($endpoint, $config['apiKey'], $account, $kind));
            } catch (ConnectionError) {
                $result[$kind] = null;
            }
        }
        if (is_array($result['aliases'] ?? null)) {
            $result['prefix'] = 'nc-' . $this->marker($account) . '-';
        }
        return $result;
    }

    private function items(Endpoint $endpoint, #[\SensitiveParameter] string $key, array $account, string $kind, ?string $createdName = null): array {
        $alias = $kind === 'aliases';
        $address = $account['address'];
        $marker = $this->marker($account);
        $domain = explode('@', $address, 2)[1];
        $found = [];
        foreach ($this->client->personalItems($endpoint, $key, $address, $alias) as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                throw new ConnectionError('unexpected_reply');
            }
            if (!is_int($row['id']) && !is_string($row['id'])) {
                throw new ConnectionError('unexpected_reply');
            }
            $id = filter_var($row['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || isset($found[$id])) {
                throw new ConnectionError('unexpected_reply');
            }
            if ($alias) {
                $name = $row['address'] ?? '';
                if (($row['goto'] ?? null) !== $address || ($row['private_comment'] ?? null) !== 'Nextcloud ' . $marker
                    || !empty($row['group_id']) || !empty($row['is_catch_all']) || !empty($row['internal'])
                    || !empty($row['sender_allowed']) || !is_string($name)
                    || !preg_match('/\Anc-' . $marker . '-[a-z0-9-]{1,28}@' . preg_quote($domain, '/') . '\z/', $name)) {
                    continue;
                }
                $label = $name;
            } else {
                $name = $row['name'] ?? '';
                if (($row['mailbox'] ?? null) !== $address || !is_string($name)
                    || !preg_match('/\ANC-' . $marker . '-[a-f0-9]{12} (.+)\z/u', $name, $match)
                    || !preg_match(self::NAME, $match[1])) {
                    continue;
                }
                if ($createdName === $name) {
                    foreach (['imap', 'smtp', 'dav', 'eas', 'sieve', 'pop3'] as $protocol) {
                        $expected = in_array($protocol, ['imap', 'smtp'], true) ? [1, '1', true] : [0, '0', false];
                        if (!in_array($row[$protocol . '_access'] ?? null, $expected, true)) {
                            throw new ConnectionError('unconfirmed');
                        }
                    }
                }
                $label = $match[1];
            }
            $active = in_array($row['active_int'] ?? $row['active'] ?? null, [1, '1', true], true);
            $found[$id] = ['name' => $label, 'active' => $active, 'ref' => hash('sha256', $kind . ':' . $id . ':' . $name)];
        }
        return $found;
    }

    public function manage(IUser $user, string $kind, string $action, string $value): array {
        if (!in_array($kind, ['aliases', 'passwords'], true) || !in_array($action, ['create', 'revoke'], true)
            || empty($this->settings->load()[$kind])) {
            throw new ConnectionError('not_allowed');
        }
        [$config, $endpoint] = $this->connection();
        $account = $this->lifecycle->personalAccount($user, $config);
        $alias = $kind === 'aliases';
        $address = $account['address'];
        $key = $config['apiKey'];
        $marker = $this->marker($account);
        $token = bin2hex(random_bytes(16));
        if (!$this->accounts->claim($account['id'], $token)) {
            throw new ConnectionError('busy');
        }
        try {
            $this->verify($user, $account, $token);
            $before = $this->items($endpoint, $key, $account, $kind);
            if ($action === 'revoke') {
                $refs = array_map(static fn(array $entry): string => $entry['ref'], $before);
                $id = array_search($value, $refs, true);
                if ($id === false) {
                    throw new ConnectionError('not_allowed');
                }
                $this->verify($user, $account, $token);
                $this->client->removePersonalItem($endpoint, $key, $alias, $id);
                if (isset($this->items($endpoint, $key, $account, $kind)[$id])) {
                    throw new ConnectionError('unconfirmed');
                }
                return ['revoked' => true];
            }
            if (count($before) >= self::LIMIT) {
                throw new ConnectionError('limit');
            }
            $label = trim($value);
            if ($alias) {
                $label = strtolower($label);
                if (strlen($label) > 28 || !preg_match(self::SUFFIX, $label)) {
                    throw new ConnectionError('invalid_alias');
                }
                $label = 'nc-' . $marker . '-' . $label . '@' . explode('@', $address, 2)[1];
                if (strlen($label) > 254 || $label === $address) {
                    throw new ConnectionError('invalid_alias');
                }
            } elseif (!preg_match(self::NAME, $label)) {
                throw new ConnectionError('invalid_name');
            }
            foreach ($before as $entry) {
                if (mb_strtolower($entry['name']) === mb_strtolower($label)) {
                    throw new ConnectionError('duplicate');
                }
            }
            $this->verify($user, $account, $token);
            if ($alias) {
                $this->client->addAlias($endpoint, $key, $address, $label, 'Nextcloud ' . $marker);
            } else {
                $secret = 'Aa9!' . bin2hex(random_bytes(20));
                $name = 'NC-' . $marker . '-' . bin2hex(random_bytes(6)) . ' ' . $label;
                $this->client->addPassword($endpoint, $key, $address, $name, $secret);
            }
            $after = $this->items($endpoint, $key, $account, $kind, $name ?? null);
            foreach (array_diff_key($after, $before) as $id => $entry) {
                if ($entry['name'] === $label && $entry['active']
                    && ($alias || $entry['ref'] === hash('sha256', $kind . ':' . $id . ':' . $name))) {
                    $this->verify($user, $account, $token);
                    return $alias ? ['alias' => $label] : ['secret' => $secret];
                }
            }
            throw new ConnectionError('unconfirmed');
        } finally {
            $this->lifecycle->finishMailboxEdit($account['id'], $token, $account['revision']);
        }
    }
}
