<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;

final class ProvisioningRules {
    public const DEFAULT_QUOTA = 5120;
    public const MAX_RULES = 10;
    private const KEY = 'provisioning_rules';

    public function __construct(
        private IAppConfig $config,
        private IGroupManager $groups,
        private ConnectionStore $connection,
        private MailcowClient $client,
    ) {}

    public function load(): array {
        return json_decode($this->config->getValueString(ConnectionStore::APP, self::KEY, '{"restricted":false,"rules":[]}', true), true, 6, JSON_THROW_ON_ERROR);
    }

    public function forUser(IUser $user, string $defaultDomain): ?array {
        $settings = $this->load();
        $groups = $settings['rules'] === [] ? [] : $this->groups->getUserGroupIds($user);
        foreach ($settings['rules'] as $rule) {
            if (in_array($rule['group'], $groups, true)) {
                return ['domain' => $rule['domain'] ?: $defaultDomain, 'quota' => $rule['quota']];
            }
        }
        return $settings['restricted'] ? null : ['domain' => $defaultDomain, 'quota' => self::DEFAULT_QUOTA];
    }

    public function hasRules(): bool {
        return $this->load()['rules'] !== [];
    }

    public function usesGroup(string $group): bool {
        return in_array($group, array_column($this->load()['rules'], 'group'), true);
    }

    public function save(array $requested, bool $restricted): void {
        if (count($requested) > self::MAX_RULES || !array_is_list($requested)) {
            throw new ConnectionError('invalid_rules');
        }
        $connection = $this->connection->load();
        if ($connection === null) {
            throw new ConnectionError('connection_required');
        }
        $rules = [];
        $domains = [];
        foreach ($requested as $rule) {
            if (!is_array($rule)) {
                throw new ConnectionError('invalid_rules');
            }
            $group = $rule['group'] ?? null;
            $quota = $rule['quota'] ?? null;
            $domain = $rule['domain'] ?? null;
            if (!is_string($group) || $group === '' || strlen($group) > 255 || isset($rules[$group]) || !$this->groups->groupExists($group)
                || !is_int($quota) || $quota < 1 || $quota > 1048576 || !is_string($domain) || strlen($domain) > 253) {
                throw new ConnectionError('invalid_rules');
            }
            $domain = trim($domain);
            if ($domain !== '') {
                $endpoint = new Endpoint($connection['url'], $domain, $connection['privateIp'] ?? '');
                $domain = $endpoint->domain;
                if (!isset($domains[$domain])) {
                    $this->client->checkDomain($endpoint, $connection['apiKey']);
                    $domains[$domain] = true;
                }
            }
            $rules[$group] = ['group' => $group, 'domain' => $domain, 'quota' => $quota];
        }
        $this->config->setValueString(ConnectionStore::APP, self::KEY,
            json_encode(['restricted' => $restricted, 'rules' => array_values($rules)], JSON_THROW_ON_ERROR), true);
    }
}
