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
if ($argv[2] === 'personal') {
    $_ = ['address' => str_repeat('a', 64) . '@' . $long, 'host' => $long, 'smtp' => 465,
        'webmail' => '', 'accountUrl' => 'https://mail.example.org/', 'passwords' => true, 'aliases' => true];
    require 'mailcow_integration/templates/personal.php';
    exit;
}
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
    'summary' => ['total' => 1, 'active' => 1, 'disabled' => 0, 'attention' => 1, 'used' => 4500000000, 'full' => 1, 'measured' => 1],
    'filter' => 'all', 'search' => '', 'matches' => 1, 'reportUrl' => '#mailcow-report',
    'mailboxes' => [[
        'uid' => 'alex', 'active' => true, 'issue' => '', 'audit_issue' => 'ok', 'due' => 0,
        'limit_bytes' => 5368709120, 'used_bytes' => 4500000000,
        'id' => 1, 'address' => str_repeat('a', 64) . '@' . $long,
        'desired' => 'active', 'status' => 'error', 'hint' => $long,
        'checked_at' => 1700000000, 'canRetry' => true, 'wanted' => 1, 'sso' => 1,
    ]],
];
require 'mailcow_integration/templates/admin.php';
