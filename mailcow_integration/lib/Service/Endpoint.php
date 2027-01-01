<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

final readonly class Endpoint {
    public string $url;
    public string $host;
    public int $port;
    public string $domain;
    public ?string $privateIp;

    public function __construct(string $url, string $domain, string $privateIp) {
        $url = trim($url);
        $parts = strlen($url) <= 270 && !preg_match('/[\x00-\x20\x7f\\\\]/', $url) ? parse_url($url) : false;
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https'
            || array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)) {
            throw new ConnectionError('url_invalid');
        }
        $host = strtolower($parts['host'] ?? '');
        if (!self::isHostname($host) || filter_var($host, FILTER_VALIDATE_IP) !== false || $host === 'localhost'
            || str_ends_with($host, '.localhost')) {
            throw new ConnectionError('url_invalid');
        }
        $port = $parts['port'] ?? 443;
        if ($port < 1 || $port > 65535) {
            throw new ConnectionError('url_invalid');
        }
        $domain = strtolower(trim($domain));
        if (!self::isHostname($domain) || filter_var($domain, FILTER_VALIDATE_IP) !== false) {
            throw new ConnectionError('domain_invalid');
        }
        $privateIp = trim($privateIp);
        if ($privateIp !== '' && !self::isPrivateIp($privateIp)) {
            throw new ConnectionError('private_ip_invalid');
        }
        $this->host = $host;
        $this->port = $port;
        $this->url = 'https://' . $host . ($port === 443 ? '' : ':' . $port);
        $this->domain = $domain;
        $this->privateIp = $privateIp === '' ? null : inet_ntop(inet_pton($privateIp));
    }

    private static function isHostname(string $name): bool {
        return str_contains($name, '.') && !str_ends_with($name, '.')
            && filter_var($name, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            // Some URL parsers interpret decimal and hexadecimal hostnames as IP literals.
            && preg_match('/\.[a-z][a-z0-9-]*\z/', $name) === 1;
    }

    public static function isPrivateIp(string $ip): bool {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) !== false ? inet_pton($ip) : false;
        if ($packed === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            return (ord($packed[0]) & 0xfe) === 0xfc;
        }
        $first = ord($packed[0]);
        $second = ord($packed[1]);
        return $first === 10 || ($first === 172 && $second >= 16 && $second <= 31)
            || ($first === 192 && $second === 168);
    }

    public static function isPublicIp(string $ip): bool {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($ip);
        if (strlen($packed) === 4) {
            return true;
        }
        // Use native global IPv6 addresses. Exclude 6to4 and Teredo transition addresses.
        return (ord($packed[0]) & 0xe0) === 0x20
            && !str_starts_with($packed, "\x20\x02")
            && !str_starts_with($packed, "\x20\x01\x00\x00");
    }
}
