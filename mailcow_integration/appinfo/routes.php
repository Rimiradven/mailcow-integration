<?php
declare(strict_types=1);

return ['routes' => [
    ['name' => 'personal#overview', 'url' => '/personal/overview', 'verb' => 'POST'],
    ['name' => 'personal#manage', 'url' => '/personal/manage', 'verb' => 'POST'],
    ['name' => 'connection#check', 'url' => '/admin/connection/check', 'verb' => 'POST'],
    ['name' => 'connection#save', 'url' => '/admin/connection', 'verb' => 'POST'],
    ['name' => 'mailboxes#saveWebmail', 'url' => '/admin/webmail', 'verb' => 'POST'],
    ['name' => 'mailboxes#saveClients', 'url' => '/admin/clients', 'verb' => 'POST'],
    ['name' => 'mailboxes#summary', 'url' => '/admin/summary', 'verb' => 'POST'],
    ['name' => 'mailboxes#checkIds', 'url' => '/admin/check-ids', 'verb' => 'POST'],
    ['name' => 'mailboxes#changeQuota', 'url' => '/admin/report/{id}/quota', 'verb' => 'POST'],
    ['name' => 'mailboxes#checkMailbox', 'url' => '/admin/report/{id}', 'verb' => 'POST'],
    ['name' => 'mailboxes#history', 'url' => '/admin/report/{id}/history', 'verb' => 'POST'],
    ['name' => 'mailboxes#retryMailbox', 'url' => '/admin/report/{id}/retry', 'verb' => 'POST'],
    ['name' => 'mailboxes#saveSso', 'url' => '/admin/sso', 'verb' => 'POST'],
    ['name' => 'mailboxes#changeSso', 'url' => '/admin/report/{id}/sso', 'verb' => 'POST'],
    ['name' => 'enrollment#preview', 'url' => '/admin/enrollment/preview', 'verb' => 'POST'],
    ['name' => 'enrollment#apply', 'url' => '/admin/enrollment', 'verb' => 'POST'],
    ['name' => 'enrollment#saveRules', 'url' => '/admin/enrollment/rules', 'verb' => 'POST'],
    ['name' => 'oidc#userInfo', 'url' => '/oidc/userinfo', 'verb' => 'GET'],
]];
