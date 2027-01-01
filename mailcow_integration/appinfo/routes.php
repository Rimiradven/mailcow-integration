<?php
declare(strict_types=1);

return ['routes' => [
    ['name' => 'connection#check', 'url' => '/admin/connection/check', 'verb' => 'POST'],
    ['name' => 'connection#save', 'url' => '/admin/connection', 'verb' => 'POST'],
    ['name' => 'mailboxes#saveWebmail', 'url' => '/admin/webmail', 'verb' => 'POST'],
    ['name' => 'mailboxes#checkMailbox', 'url' => '/admin/report/{id}', 'verb' => 'POST'],
    ['name' => 'mailboxes#saveSso', 'url' => '/admin/sso', 'verb' => 'POST'],
    ['name' => 'mailboxes#changeSso', 'url' => '/admin/report/{id}/sso', 'verb' => 'POST'],
    ['name' => 'oidc#userInfo', 'url' => '/oidc/userinfo', 'verb' => 'GET'],
]];
