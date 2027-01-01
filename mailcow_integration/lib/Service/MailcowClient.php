<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

final class MailcowClient {
    private const MAX_RESPONSE = 131072;

    public function checkDomain(Endpoint $endpoint, #[\SensitiveParameter] string $key): array {
        $data = $this->request($endpoint, $key, 'get/domain/' . rawurlencode($endpoint->domain));
        if ($data === []) {
            throw new ConnectionError('domain_missing');
        }
        if (($data['domain_name'] ?? null) !== $endpoint->domain) {
            throw new ConnectionError('unexpected_reply');
        }
        if (!$this->active($data)) {
            throw new ConnectionError('domain_inactive');
        }
        return ['domain' => $endpoint->domain, 'checkedAt' => time()];
    }

    public function mailbox(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $address): ?array {
        $data = $this->request($endpoint, $key, 'get/mailbox/' . rawurlencode($address));
        if ($data === []) {
            return null;
        }
        if (($data['username'] ?? null) !== $address || !is_string($data['created'] ?? null)
            || $data['created'] === '' || strlen($data['created']) > 64) {
            throw new ConnectionError('unexpected_reply');
        }
        return [
            'created' => $data['created'],
            'used' => self::bytes($data['quota_used'] ?? null),
            'limit' => self::bytes($data['quota'] ?? null),
            'active' => $this->active($data),
            'authsource' => $data['authsource'] ?? '',
            'name' => is_string($data['name'] ?? null) ? $data['name'] : '',
        ];
    }

    private static function bytes(mixed $value): int {
        if (!is_int($value) && !is_string($value)) {
            return -1;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $number === false ? -1 : $number;
    }

    public function setQuota(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $address, int $mib): void {
        $this->write($endpoint, $key, 'edit/mailbox', ['items' => [$address], 'attr' => ['quota' => $mib]]);
    }

    public function matchesIdentityProvider(Endpoint $endpoint, #[\SensitiveParameter] string $key, array $expected): bool {
        $data = $this->request($endpoint, $key, 'get/identity-provider');
        $disabled = [false, 0, '0', 'false'];
        if (($data['authsource'] ?? null) !== 'generic-oidc'
            || !in_array($data['login_provisioning'] ?? null, $disabled, true)
            // Some mailcow versions return an empty string for this disabled setting.
            || !in_array($data['ignore_ssl_error'] ?? null, [...$disabled, ''], true)) {
            return false;
        }
        foreach ($expected as $field => $value) {
            if (($data[$field] ?? null) !== $value) {
                return false;
            }
        }
        return in_array('openid', preg_split('/\s+/', trim((string)($data['client_scopes'] ?? ''))), true);
    }

    public function createMailbox(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $localPart, string $domain, string $provisioningName, int $quota): void {
        $password = 'Nc!9-' . bin2hex(random_bytes(24));
        $this->write($endpoint, $key, 'add/mailbox', [
            'local_part' => $localPart, 'domain' => $domain, 'name' => $provisioningName,
            'quota' => $quota, 'password' => $password, 'password2' => $password,
            'active' => '0', 'force_pw_update' => '0',
        ]);
    }

    public function setMailboxState(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $address, bool $active, ?string $name): void {
        $attributes = ['active' => $active ? '1' : '0'];
        if ($name !== null) {
            $attributes['name'] = $name;
        }
        $this->write($endpoint, $key, 'edit/mailbox', [
            'items' => [$address], 'attr' => $attributes,
        ]);
    }

    public function setMailboxSso(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $address, bool $enable): void {
        $this->write($endpoint, $key, 'edit/mailbox', [
            'items' => [$address], 'attr' => ['authsource' => $enable ? 'generic-oidc' : 'mailcow'],
        ]);
    }

    public function personalItems(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $address, bool $aliases): array {
        $route = $aliases ? 'get/alias/all/' . rawurlencode(explode('@', $address, 2)[1])
            : 'get/app-passwd/all/' . rawurlencode($address);
        $items = $this->request($endpoint, $key, $route);
        if (!array_is_list($items)) {
            throw new ConnectionError('unexpected_reply');
        }
        // Never forward raw mailcow responses, which may contain hashes and private comments.
        return $items;
    }

    public function addPassword(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $address,
        string $name, #[\SensitiveParameter] string $secret): void {
        $this->write($endpoint, $key, 'add/app-passwd', [
            'username' => $address, 'app_name' => $name, 'app_passwd' => $secret, 'app_passwd2' => $secret,
            'active' => '1', 'protocols' => ['imap_access', 'smtp_access'],
        ]);
    }

    public function addAlias(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $address,
        string $alias, string $marker): void {
        $this->write($endpoint, $key, 'add/alias', [
            'address' => $alias, 'goto' => $address, 'private_comment' => $marker, 'public_comment' => '',
            'active' => '1', 'internal' => '0', 'sender_allowed' => '0', 'sogo_visible' => '0',
            'goto_null' => '0', 'goto_spam' => '0', 'goto_ham' => '0',
        ]);
    }

    public function removePersonalItem(Endpoint $endpoint, #[\SensitiveParameter] string $key, bool $alias, int $id): void {
        $this->write($endpoint, $key, $alias ? 'delete/alias' : 'delete/app-passwd', [(string)$id]);
    }

    private function write(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $route, #[\SensitiveParameter] array $body): void {
        $response = $this->request($endpoint, $key, $route, $body);
        $success = false;
        foreach (array_is_list($response) ? $response : [$response] as $entry) {
            if (!is_array($entry) || in_array($entry['type'] ?? null, ['danger', 'error'], true)) {
                throw new ConnectionError('write_rejected');
            }
            $success = $success || ($entry['type'] ?? null) === 'success';
        }
        if (!$success) {
            throw new ConnectionError('write_rejected');
        }
    }

    private function active(array $data): bool {
        return match ($data['active_int'] ?? $data['active'] ?? null) {
            0, '0', false => false,
            1, '1', true => true,
            default => throw new ConnectionError('unexpected_reply'),
        };
    }

    private function request(Endpoint $endpoint, #[\SensitiveParameter] string $key, string $route, #[\SensitiveParameter] ?array $payload = null): array {
        if (!function_exists('curl_init')) {
            throw new ConnectionError('curl_missing');
        }
        if (!preg_match('/\A[\x21-\x7e]{16,256}\z/', $key)) {
            throw new ConnectionError('key_invalid');
        }
        $ips = $endpoint->privateIp === null ? $this->publicAddresses($endpoint->host) : [$endpoint->privateIp];
        $addresses = array_map(static fn(string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $ips);
        $resolve = $endpoint->host . ':' . $endpoint->port . ':' . implode(',', $addresses);
        $handle = curl_init($endpoint->url . '/api/v1/' . $route);
        $body = '';
        $tooLarge = false;
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'X-API-Key: ' . $key],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_RESOLVE => [$resolve],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
        }
        if (curl_exec($handle) !== true) {
            $errno = curl_errno($handle);
            throw new ConnectionError(match (true) {
                $tooLarge => 'unexpected_reply',
                in_array($errno, [CURLE_SSL_CACERT, CURLE_SSL_CACERT_BADFILE, CURLE_SSL_CONNECT_ERROR], true) => 'tls_error',
                $errno === CURLE_OPERATION_TIMEDOUT => 'timeout',
                default => 'connection_error',
            });
        }
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status === 401 || $status === 403) {
            throw new ConnectionError('api_rejected');
        }
        if ($status !== 200) {
            throw new ConnectionError($status >= 500 ? 'api_unavailable' : 'unexpected_status');
        }
        $data = json_decode($body, true, 16);
        if (!is_array($data)) {
            throw new ConnectionError('unexpected_reply');
        }
        return $data;
    }

    private function publicAddresses(string $host): array {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $addresses = [];
        foreach ($records as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? '';
            if (Endpoint::isPublicIp($ip)) {
                $addresses[$ip] = $ip;
            }
        }
        if ($addresses === []) {
            throw new ConnectionError($records === [] ? 'dns_error' : 'private_ip_required');
        }
        return array_slice(array_values($addresses), 0, 8);
    }

}
