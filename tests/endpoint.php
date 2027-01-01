<?php
declare(strict_types=1);

use OCA\MailcowIntegration\Service\ConnectionError;
use OCA\MailcowIntegration\Service\Endpoint;

$app = getenv('MAILCOW_TEST_APP') ?: __DIR__ . '/../mailcow_integration';
require $app . '/lib/Service/ConnectionError.php';
require $app . '/lib/Service/Endpoint.php';

function expect(bool $condition, string $test): void {
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

$endpoint = new Endpoint('https://MAIL.example.org:443/', ' EXAMPLE.org ', 'FD00::100');
expect($endpoint->url === 'https://mail.example.org', 'Canonical URL');
expect($endpoint->domain === 'example.org', 'Canonical mail domain');
expect($endpoint->privateIp === 'fd00::100', 'Canonical IPv6 pin');
foreach ([
    ['http://mail.example.org', 'example.org', '', 'url_invalid'],
    ['https://mail.example.org:0', 'example.org', '', 'url_invalid'],
    ['https://mail.example.org/path', 'example.org', '', 'url_invalid'],
    ['https://mail.example.org/?p=1', 'example.org', '', 'url_invalid'],
    ['https://user:pass@mail.example.org', 'example.org', '', 'url_invalid'],
    ['https://127.0.0.1', 'example.org', '', 'url_invalid'],
    ['https://0x7f.0x0.0x0.0x1', 'example.org', '', 'url_invalid'],
    ['https://mail.localhost', 'example.org', '', 'url_invalid'],
    ['https://mail.example.org\@example.com', 'example.org', '', 'url_invalid'],
    ['https://mail.example.org', 'name@example.org', '', 'domain_invalid'],
    ['https://mail.example.org', 'example.org', '127.0.0.1', 'private_ip_invalid'],
    ['https://mail.example.org', 'example.org', '169.254.169.254', 'private_ip_invalid'],
    ['https://mail.example.org', 'example.org', '::ffff:10.0.0.1', 'private_ip_invalid'],
] as [$url, $domain, $ip, $expected]) {
    try {
        new Endpoint($url, $domain, $ip);
        throw new RuntimeException("Accepted invalid input: $url $domain $ip");
    } catch (ConnectionError $e) {
        expect($e->getMessage() === $expected, 'Expected input validation error');
    }
}
foreach (['10.1.2.3', '172.16.0.1', '192.168.10.20', 'fd00::100'] as $ip) {
    expect(Endpoint::isPrivateIp($ip) && !Endpoint::isPublicIp($ip), 'Private classification ' . $ip);
}
foreach (['8.8.8.8', '2606:4700:4700::1111'] as $ip) {
    expect(Endpoint::isPublicIp($ip) && !Endpoint::isPrivateIp($ip), 'Public classification ' . $ip);
}
foreach (['127.0.0.1', '0.0.0.0', '169.254.169.254', '100.100.100.200', '::1', '::ffff:127.0.0.1', '64:ff9b::a9fe:a9fe', '2002:a9fe:a9fe::1'] as $ip) {
    expect(!Endpoint::isPublicIp($ip) && !Endpoint::isPrivateIp($ip), 'Disallowed address ' . $ip);
}
echo "Endpoint tests passed\n";
