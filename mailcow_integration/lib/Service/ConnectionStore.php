<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IAppConfig;

final class ConnectionStore {
    public const APP = 'mailcow_integration';
    private const KEY = 'connection';

    public function __construct(private IAppConfig $config) {}

    public function load(): ?array {
        $stored = $this->config->getValueString(self::APP, self::KEY, '', true);
        return $stored === '' ? null : json_decode($stored, true, 8, JSON_THROW_ON_ERROR);
    }

    public function save(Endpoint $endpoint, #[\SensitiveParameter] string $key, int $checkedAt, bool $autoProvision): void {
        $data = [
            'url' => $endpoint->url, 'domain' => $endpoint->domain, 'privateIp' => $endpoint->privateIp,
            'apiKey' => $key, 'checkedAt' => $checkedAt, 'autoProvision' => $autoProvision,
        ];
        $this->config->setValueString(self::APP, self::KEY, json_encode($data, JSON_THROW_ON_ERROR), true, true);
    }
}
