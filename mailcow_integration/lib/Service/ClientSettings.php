<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IAppConfig;

final class ClientSettings {
    private const KEY = 'mail_clients';

    public function __construct(private IAppConfig $config) {}

    public function load(): array {
        return json_decode($this->config->getValueString(ConnectionStore::APP, self::KEY, '{"host":"","smtp":465}', true), true, 4, JSON_THROW_ON_ERROR);
    }

    public function save(string $host, string $smtp, bool $passwords = false, bool $aliases = false): void {
        $host = strtolower(trim($host));
        if ($host !== '' && (new Endpoint('https://' . $host, 'example.org', ''))->host !== $host) {
            throw new ConnectionError('url_invalid');
        }
        if (!in_array($smtp, ['465', '587'], true)) {
            throw new ConnectionError('invalid_input');
        }
        $this->config->setValueString(ConnectionStore::APP, self::KEY, json_encode([
            'host' => $host, 'smtp' => (int)$smtp, 'passwords' => $passwords, 'aliases' => $aliases,
        ], JSON_THROW_ON_ERROR), true);
    }
}
