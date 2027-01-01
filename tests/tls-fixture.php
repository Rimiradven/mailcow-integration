<?php
declare(strict_types=1);

$context = stream_context_create(['ssl' => [
    'local_cert' => '/fixture/server.crt',
    'local_pk' => '/fixture/server.key',
]]);
$socket = stream_socket_server('tls://0.0.0.0:8443', $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($socket === false) {
    exit(1);
}
echo "TLS fixture ready\n";
$mailboxes = [
    'reserved@example.org' => ['username' => 'reserved@example.org', 'created' => 'fixture-reserved', 'active_int' => 1, 'authsource' => 'mailcow'],
    'mailcow-lab-user@example.org' => ['username' => 'mailcow-lab-user@example.org', 'created' => 'fixture-legacy', 'active_int' => 1, 'authsource' => 'generic-oidc'],
    'legacy-disabled-lab@example.org' => ['username' => 'legacy-disabled-lab@example.org', 'created' => 'fixture-legacy-disabled', 'active_int' => 1, 'authsource' => 'mailcow'],
    'legacy-existing-disabled-lab@example.org' => ['username' => 'legacy-existing-disabled-lab@example.org', 'created' => 'fixture-legacy-existing-disabled', 'active_int' => 1, 'authsource' => 'mailcow'],
    'upgrade-active-lab@example.org' => ['username' => 'upgrade-active-lab@example.org', 'created' => 'fixture-upgrade-active', 'active_int' => 1, 'authsource' => 'generic-oidc', 'name' => 'Existing mailbox'],
    'upgrade-disabled-lab@example.org' => ['username' => 'upgrade-disabled-lab@example.org', 'created' => 'fixture-upgrade-disabled', 'active_int' => 1, 'authsource' => 'mailcow', 'name' => 'Existing disabled mailbox'],
];
$sequence = 0;
$failFirstCreation = [
    'retry-lab@example.org' => true, 'pending-sso-lab@example.org' => true,
    'missed-disable@example.org' => true, 'manual-disable@example.org' => true,
];
$denyFirstCreation = ['write-denied-lab@example.org' => true];
$failNextLookup = [];
$denyDisable = [];
$domainUnavailable = false;
$oidcEndpoints = [];
$personalPasswords = [7 => ['id' => 7, 'name' => 'external-device', 'mailbox' => 'wizard-lab@example.org', 'password' => 'fixture-hash']];
$personalAliases = [8 => ['id' => '8', 'address' => 'external-alias@example.org', 'goto' => 'wizard-lab@example.org']];
$personalId = 100;
while (true) {
    $connection = @stream_socket_accept($socket, 10);
    if ($connection === false) {
        continue;
    }
    stream_set_timeout($connection, 2);
    $line = trim((string)@fgets($connection, 4096));
    $headers = [];
    while (($header = fgets($connection, 4096)) !== false && trim($header) !== '') {
        [$name, $value] = explode(':', $header, 2);
        $headers[strtolower($name)] = trim($value);
    }
    $logged = explode(' ', $line, 3);
    echo ($logged[0] ?? '?'), ' ', ($logged[1] ?? '?'), PHP_EOL;
    $method = $logged[0] ?? '';
    $path = $logged[1] ?? '';
    $bytes = (int)($headers['content-length'] ?? 0);
    $input = $bytes > 0 ? json_decode(stream_get_contents($connection, $bytes), true) : [];
    $status = '200 OK';
    $location = '';
    $body = '[]';
    if (!hash_equals((string)getenv('LAB_API_KEY'), $headers['x-api-key'] ?? '')) {
        $status = '403 Forbidden';
    } elseif ($line === 'GET /api/v1/get/domain/example.org HTTP/1.1') {
        if ($domainUnavailable) {
            $status = '503 Service Unavailable';
        } else {
            $body = '{"domain_name":"example.org","active_int":1}';
        }
    } elseif ($line === 'GET /api/v1/get/domain/team.example.org HTTP/1.1') {
        $body = '{"domain_name":"team.example.org","active_int":1}';
    } elseif ($line === 'GET /api/v1/get/domain/inactive.example.org HTTP/1.1') {
        $body = '{"domain_name":"inactive.example.org","active_int":0}';
    } elseif ($line === 'GET /api/v1/get/domain/redirect.example.org HTTP/1.1') {
        $status = '302 Found';
        $location = "Location: /must-not-follow\r\n";
    } elseif ($line === 'GET /api/v1/get/domain/large.example.org HTTP/1.1') {
        $body = str_repeat(' ', 132000);
    } elseif ($line === 'GET /api/v1/get/domain/unavailable.example.org HTTP/1.1') {
        $status = '503 Service Unavailable';
    } elseif ($line === 'GET /api/v1/get/identity-provider HTTP/1.1') {
        $body = json_encode([
            'authsource' => 'generic-oidc', 'ignore_ssl_error' => '', 'login_provisioning' => false,
            'client_id' => getenv('LAB_OIDC_CLIENT'), 'redirect_url' => 'https://mailcow.test:8443/',
            'client_scopes' => 'openid',
        ] + $oidcEndpoints, JSON_THROW_ON_ERROR);
    } elseif ($method === 'GET' && str_starts_with($path, '/api/v1/get/mailbox/')) {
        $address = rawurldecode(substr($path, strlen('/api/v1/get/mailbox/')));
        if (isset($failNextLookup[$address])) {
            unset($failNextLookup[$address]);
            $status = '503 Service Unavailable';
        } else {
            $body = json_encode($mailboxes[$address] ?? [], JSON_THROW_ON_ERROR);
        }
    } elseif ($method === 'GET' && str_starts_with($path, '/api/v1/get/app-passwd/all/')) {
        $address = rawurldecode(basename($path));
        $body = json_encode(array_values(array_filter($personalPasswords, fn($p) => $p['mailbox'] === $address)));
    } elseif ($method === 'GET' && $path === '/api/v1/get/alias/all/example.org') {
        $body = json_encode(array_values($personalAliases));
    } elseif ($method === 'POST' && $path === '/api/v1/add/app-passwd') {
        if (($input['username'] ?? '') !== 'wizard-lab@example.org' || strlen($input['app_passwd'] ?? '') < 32
            || $input['app_passwd'] !== $input['app_passwd2'] || $input['protocols'] !== ['imap_access', 'smtp_access']) {
            $body = '[{"type":"danger"}]';
        } else {
            $id = ++$personalId;
            $personalPasswords[$id] = [
                'mailbox' => $input['username'], 'id' => (string)$id, 'name' => $input['app_name'],
                'active' => $input['active'], 'password' => 'fixture-hash', 'imap_access' => 1, 'smtp_access' => 1,
                'eas_access' => 0, 'pop3_access' => 0, 'dav_access' => 0, 'sieve_access' => 0,
            ];
            $body = '[{"type":"success"}]';
        }
    } elseif ($method === 'POST' && $path === '/api/v1/add/alias') {
        if (($input['goto'] ?? '') !== 'wizard-lab@example.org' || $input['sender_allowed'] !== '0'
            || !preg_match('/\Anc-[a-f0-9]{16}-[a-z0-9-]+@example\.org\z/', $input['address'])) {
            $body = '[{"type":"danger"}]';
        } else {
            $id = ++$personalId;
            $personalAliases[$id] = ['id' => (string)$id] + $input;
            $personalAliases[9] = ['id' => 9, 'goto' => 'other@example.org', 'address' => str_replace('shop-', 'other-', $input['address'])] + $input;
            $personalAliases[10] = ['id' => 10, 'group_id' => 45] + $input;
            $body = '[{"type":"success"}]';
        }
    } elseif ($method === 'POST' && in_array($path, ['/api/v1/delete/app-passwd', '/api/v1/delete/alias'], true)) {
        $id = (int)($input[0] ?? 0);
        if (count($input) !== 1 || $id <= 100) {
            $body = '[{"type":"danger"}]';
        } else {
            if ($path === '/api/v1/delete/alias') {
                unset($personalAliases[$id]);
            } else {
                unset($personalPasswords[$id]);
            }
            $body = '[{"type":"success"}]';
        }
    } elseif ($method === 'POST' && $path === '/api/v1/add/mailbox') {
        $address = ($input['local_part'] ?? '') . '@' . ($input['domain'] ?? '');
        if (isset($failFirstCreation[$address])) {
            unset($failFirstCreation[$address]);
            $status = '503 Service Unavailable';
        } elseif (isset($denyFirstCreation[$address])) {
            unset($denyFirstCreation[$address]);
            $status = '403 Forbidden';
        } elseif (!in_array($input['quota'] ?? null, $address === 'mailbox-lab@example.org' ? [5120, 1200]
                : [(($input['domain'] ?? '') === 'team.example.org' ? 2048 : 5120)], true)
            || ($input['password'] ?? '') !== ($input['password2'] ?? null)
            || strlen($input['password'] ?? '') < 32 || isset($mailboxes[$address]) || ($input['active'] ?? null) !== '0'
            || isset($input['tags']) || preg_match('/\Anc-[a-f0-9]{24}\z/', $input['name'] ?? '') !== 1) {
            $body = '[{"type":"danger","msg":"invalid_request"}]';
        } else {
            $mailboxes[$address] = [
                'username' => $address, 'created' => 'fixture-' . ++$sequence,
                'active_int' => 0, 'authsource' => 'mailcow', 'name' => $input['name'], 'tags' => ['default'],
                'quota' => (string)($input['quota'] * 1048576), 'quota_used' => 1073741824,
            ];
            $body = '[{"type":"success"}]';
            if ($address === 'retry-lookup-lab@example.org') {
                $failNextLookup[$address] = true;
            }
            if (in_array($address, ['retry-response-lab@example.org', 'disabled-before-retry-lab@example.org'], true)) {
                $status = '503 Service Unavailable';
            }
            if ($address === 'retry-replaced-lab@example.org') {
                $mailboxes[$address]['name'] = 'Manually created';
                $mailboxes[$address]['created'] = 'fixture-manual-replacement';
                $mailboxes[$address]['active_int'] = 1;
                $status = '503 Service Unavailable';
            }
        }
    } elseif ($method === 'POST' && $path === '/api/v1/edit/mailbox') {
        $address = $input['items'][0] ?? '';
        $active = $input['attr']['active'] ?? null;
        if ($active === '0' && ($denyDisable[$address] ?? false)) {
            $status = '403 Forbidden';
        } elseif (isset($mailboxes[$address]) && in_array($active, ['0', '1'], true)
            && in_array(array_keys($input['attr']), [['active'], ['active', 'name']], true)) {
            $mailboxes[$address]['active_int'] = (int)$active;
            if (isset($input['attr']['name'])) {
                $mailboxes[$address]['name'] = $input['attr']['name'];
            }
            $body = '[{"type":"success"}]';
        } elseif (isset($mailboxes[$address]) && array_keys($input['attr'] ?? []) === ['quota']
            && is_int($input['attr']['quota']) && $input['attr']['quota'] <= 10240) {
            if ($input['attr']['quota'] !== 9876) {
                $mailboxes[$address]['quota'] = (string)($input['attr']['quota'] * 1048576);
            }
            $body = '[{"type":"success"}]';
        } elseif (isset($mailboxes[$address]) && array_keys($input['attr'] ?? []) === ['authsource']
            && in_array($input['attr']['authsource'], ['generic-oidc', 'mailcow'], true)) {
            $mailboxes[$address]['authsource'] = $input['attr']['authsource'];
            $body = '[{"type":"success"}]';
        } else {
            $body = '[{"type":"danger","msg":"invalid_request"}]';
        }
    } elseif ($method === 'POST' && $path === '/fixture/remove' && ($input['address'] ?? '') === 'mailbox-lab@example.org') {
        unset($mailboxes['mailbox-lab@example.org']);
    } elseif ($method === 'POST' && $path === '/fixture/outage') {
        $failNextLookup[!empty($input['wizard']) ? 'wizard-lab@example.org' : 'mailbox-lab@example.org'] = true;
    } elseif ($method === 'POST' && $path === '/fixture/oidc') {
        $oidcEndpoints = array_intersect_key($input ?? [], array_flip(['authorize_url', 'token_url', 'userinfo_url']));
    } elseif ($method === 'POST' && $path === '/fixture/deny-disable') {
        $denyDisable[$input['address']] = $input['deny'] === true;
    } elseif ($method === 'POST' && $path === '/fixture/domain-unavailable') {
        $domainUnavailable = $input['unavailable'] === true;
    }
    @fwrite($connection, "HTTP/1.1 $status\r\n$location"
        . "Content-Type: application/json\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
    fclose($connection);
}
