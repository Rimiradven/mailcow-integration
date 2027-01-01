<?php
declare(strict_types=1);

// Render the production template without a Nextcloud instance.
function style(...$args): void {}
function script(...$args): void {}
function p(mixed $value): void {
    echo htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$translations = json_decode(file_get_contents('mailcow_integration/l10n/ru.json'), true)['translations'];
$l = new class($argv[1], $translations) {
    public function __construct(private string $lang, private array $translations) {}

    public function t(string $key, array $args = []): string {
        $message = $this->lang === 'ru' ? ($this->translations[$key] ?? throw new Exception($key)) : $key;
        return vsprintf($message, $args);
    }
};

$long = str_repeat('x', 62) . '.example.org';
$url = 'https://' . $long;
$_ = [
    'allowed' => true, 'url' => $url, 'domain' => $long, 'privateIp' => '192.0.2.1', 'hasKey' => true,
    'checkedAt' => null, 'autoProvision' => true, 'webmailUrl' => '',
    'previousPage' => '#previous', 'nextPage' => '#next',
    'oidcEndpoints' => [
        'authorize_url' => $url . '/authorize',
        'token_url' => $url . '/token',
        'userinfo_url' => $url . '/userinfo',
    ],
    'sso' => $argv[2] === 'sso' ? ['newMailboxes' => true] : null,
    'clients' => ['host' => '', 'smtp' => 465],
    'maxRules' => 10,
    'rules' => [
        'restricted' => false,
        'rules' => [['group' => 'support', 'domain' => $long, 'quota' => 1048576]],
    ],
    'mailboxes' => [[
        'id' => 1, 'address' => str_repeat('a', 64) . '@' . $long,
        'desired' => 'active', 'status' => 'error', 'hint' => $long,
        'checked_at' => 1700000000, 'canRetry' => true, 'wanted' => 1, 'sso' => 1,
    ]],
];
require 'mailcow_integration/templates/admin.php';
