<?php
declare(strict_types=1);

style('mailcow_integration', 'admin');
script('mailcow_integration', 'admin');
?>
<?php if ($_['allowed']): ?>
    <section class="section" id="mailcow-connection" aria-labelledby="mailcow-connection-title"
             data-request-hint="<?php p($l->t('Reload the administration page and retry. If the error persists, check the Nextcloud log.')); ?>">
        <h2 id="mailcow-connection-title"><?php p($l->t('Mailcow connection')); ?></h2>
        <form id="mailcow-connection-form" method="post"
              data-checking="<?php p($l->t('Checking the connection…')); ?>"
              data-failed="<?php p($l->t('Could not complete the connection check.')); ?>"
              data-saved-key="<?php p($l->t('API key saved')); ?>">
            <label for="mailcow-url"><?php p($l->t('Mailcow server URL')); ?></label>
            <input id="mailcow-url" name="url" type="url" placeholder="https://mail.example.org"
                   value="<?php p($_['url']); ?>" maxlength="270" aria-describedby="mailcow-url-help" required>
            <p id="mailcow-url-help" class="mailcow-field-help">
                <?php p($l->t('Enter the base HTTPS address of the mailcow web interface, such as https://mail.example.org. Use the hostname covered by its TLS certificate. If the interface uses a custom HTTPS port, add it after the hostname. The integration adds the API path itself.')); ?>
            </p>

            <label for="mailcow-domain"><?php p($l->t('Mail domain')); ?></label>
            <input id="mailcow-domain" name="domain" type="text" placeholder="example.org"
                   value="<?php p($_['domain']); ?>" maxlength="253" autocapitalize="off" spellcheck="false"
                   aria-describedby="mailcow-domain-help" required>
            <p id="mailcow-domain-help" class="mailcow-field-help">
                <?php p($l->t('Enter the part after @ in the addresses you want to create. For alex@example.org, enter example.org, even if the server is mail.example.org. This domain must be active in mailcow.')); ?>
            </p>

            <label for="mailcow-api-key"><?php p($l->t('Mailcow API key')); ?></label>
            <input id="mailcow-api-key" name="apiKey" type="password" maxlength="256" autocomplete="new-password"
                   placeholder="<?php p($_['hasKey'] ? $l->t('API key saved') : ''); ?>"
                   aria-describedby="mailcow-api-help">
            <div id="mailcow-api-help" class="mailcow-field-help">
                <p><?php p($l->t('In the mailcow admin interface, open the API settings and copy a key. A read-only key is enough to check the connection and view mailbox status. Use a read/write key to create or enable and disable mailboxes or change their sign-in method.')); ?></p>
                <p><?php p($l->t('In the API allowlist, enter the source IP that mailcow sees for requests from Nextcloud. If the traffic passes through NAT or a proxy, this may be the address of that gateway.')); ?></p>
                <p><?php p($l->t('After saving a key, leave this field empty to reuse it for the same server URL and private IP. Enter the key again if either address changes.')); ?></p>
            </div>

            <details<?php if ($_['privateIp'] !== ''): ?> open<?php endif; ?>>
                <summary><?php p($l->t('Private network')); ?></summary>
                <label for="mailcow-private-ip"><?php p($l->t('Private IP address')); ?></label>
                <input id="mailcow-private-ip" name="privateIp" type="text" maxlength="45" autocomplete="off"
                       value="<?php p($_['privateIp']); ?>" placeholder="192.168.10.20" aria-describedby="mailcow-private-help">
                <p id="mailcow-private-help" class="mailcow-field-help">
                    <?php p($l->t('Leave this field empty when Nextcloud can reach mailcow through its public DNS address. If Nextcloud must use a private route, enter the internal IPv4 or IPv6 address reachable from the Nextcloud server. Requests go to that IP and still use the hostname from the HTTPS URL to verify TLS.')); ?>
                </p>
            </details>

            <label for="mailcow-auto-provision">
                <input id="mailcow-auto-provision" name="autoProvision" type="checkbox"
                       aria-describedby="mailcow-auto-help"<?php if ($_['autoProvision']): ?> checked<?php endif; ?>>
                <?php p($l->t('Manage mailboxes for new and re-enabled local users')); ?>
            </label>
            <p id="mailcow-auto-help" class="mailcow-field-help">
                <?php p($l->t('When a local account is created or re-enabled, the integration uses its login in lowercase to build the mailbox address. New mailboxes have a 5 GiB quota. Clearing this option pauses enrollment of new mailboxes. Mailboxes already linked continue to follow their account status.')); ?>
            </p>

            <div class="mailcow-actions">
                <button type="submit" value="check" aria-describedby="mailcow-actions-help"><?php p($l->t('Check connection')); ?></button>
                <button type="submit" value="save" class="primary" aria-describedby="mailcow-actions-help"><?php p($l->t('Save')); ?></button>
            </div>
            <p id="mailcow-actions-help" class="mailcow-field-help">
                <?php p($l->t('Check connection tests HTTPS, API access and whether the domain is active using the values in this form. It only reads the domain record. Save repeats the check and stores the settings if it succeeds.')); ?>
            </p>
            <p id="mailcow-connection-result" role="status">
                <span data-message></span><span class="mailcow-hint" data-hint hidden></span>
            </p>
            <p class="mailcow-last-check">
                <?php p($l->t('Last successful check')); ?>
                <time id="mailcow-checked-at"<?php if ($_['checkedAt'] !== null): ?> datetime="<?php p(gmdate(DATE_ATOM, $_['checkedAt'])); ?>"<?php endif; ?>>
                    <?php p($_['checkedAt'] === null ? '—' : gmdate('Y-m-d H:i:s', $_['checkedAt']) . ' UTC'); ?>
                </time>
            </p>
        </form>
    </section>
    <section class="section" id="mailcow-webmail" aria-labelledby="mailcow-webmail-title">
        <h2 id="mailcow-webmail-title"><?php p($l->t('SOGo Webmail')); ?></h2>
        <form id="mailcow-webmail-form" method="post" data-failed="<?php p($l->t('Could not save the webmail link.')); ?>">
            <label for="mailcow-webmail-url"><?php p($l->t('Webmail URL')); ?></label>
            <input id="mailcow-webmail-url" type="url" name="url" maxlength="500" placeholder="https://mail.example.org/SOGo/"
                   value="<?php p($_['webmailUrl']); ?>" aria-describedby="mailcow-webmail-help">
            <p id="mailcow-webmail-help" class="mailcow-field-help">
                <?php p($l->t('The link appears in the Nextcloud navigation. Clear this field to hide it.')); ?>
            </p>
            <button type="submit" class="primary"><?php p($l->t('Save link')); ?></button>
            <p id="mailcow-webmail-result" role="status">
                <span data-message></span><span class="mailcow-hint" data-hint hidden></span>
            </p>
        </form>
    </section>
    <section class="section" id="mailcow-sso" aria-labelledby="mailcow-sso-title">
        <h2 id="mailcow-sso-title"><?php p($l->t('Sign in with Nextcloud')); ?></h2>
        <?php if ($_['oidcEndpoints'] === []): ?>
            <p><?php p($l->t('Enable OIDC Identity Provider 2.6.5 and save the mailcow connection first.')); ?></p>
        <?php else: ?>
            <p><?php p($l->t('In mailcow, configure Generic-OIDC with a dedicated confidential client, the openid scope and TLS verification. Turn off mailbox creation at first sign-in.')); ?></p>
            <dl class="mailcow-endpoints">
                <dt><?php p($l->t('Authorization endpoint')); ?></dt><dd><code id="mailcow-authorize-url"><?php p($_['oidcEndpoints']['authorize_url']); ?></code></dd>
                <dt><?php p($l->t('Token endpoint')); ?></dt><dd><code id="mailcow-token-url"><?php p($_['oidcEndpoints']['token_url']); ?></code></dd>
                <dt><?php p($l->t('UserInfo endpoint')); ?></dt><dd><code id="mailcow-userinfo-url"><?php p($_['oidcEndpoints']['userinfo_url']); ?></code></dd>
            </dl>
            <form id="mailcow-sso-form" method="post" data-failed="<?php p($l->t('Could not save SSO settings.')); ?>">
                <label for="mailcow-oidc-id"><?php p($l->t('OIDC client ID')); ?></label>
                <input id="mailcow-oidc-id" type="text" name="clientId" maxlength="128" value="<?php p($_['sso']['clientId'] ?? ''); ?>">
                <label for="mailcow-oidc-redirect"><?php p($l->t('Mailcow redirect URL')); ?></label>
                <input id="mailcow-oidc-redirect" type="url" name="redirect" maxlength="270" value="<?php p($_['sso']['redirect'] ?? ($_['url'] === '' ? '' : $_['url'] . '/')); ?>">
                <label for="mailcow-oidc-new">
                    <input id="mailcow-oidc-new" type="checkbox" name="newMailboxes"<?php if ($_['sso']['newMailboxes'] ?? false): ?> checked<?php endif; ?>>
                    <?php p($l->t('Enable SSO for newly managed mailboxes')); ?>
                </label>
                <p class="mailcow-field-help"><?php p($l->t('Verify existing IMAP and SMTP clients with separate mailcow app passwords before switching an existing mailbox to SSO.')); ?></p>
                <button type="submit" class="primary"><?php p($l->t('Save SSO settings')); ?></button>
                <p id="mailcow-sso-result" role="status">
                    <span data-message></span><span class="mailcow-hint" data-hint hidden></span>
                </p>
            </form>
        <?php endif; ?>
    </section>
    <section class="section" id="mailcow-report" aria-labelledby="mailcow-report-title">
        <h2 id="mailcow-report-title"><?php p($l->t('Mailbox status')); ?></h2>
        <?php if ($_['mailboxes'] === []): ?>
            <p><?php p($l->t('No managed mailboxes on this page.')); ?></p>
        <?php else: ?>
            <button id="mailcow-report-check" type="button"
                    data-checking="<?php p($l->t('Checking the mailboxes on this page…')); ?>"
                    data-complete="<?php p($l->t('Mailbox check finished.')); ?>"
                    data-failed="<?php p($l->t('Some mailbox checks failed.')); ?>"
                    data-error="<?php p($l->t('Mailcow could not be checked')); ?>"><?php p($l->t('Check now')); ?></button>
            <p id="mailcow-report-result" role="status">
                <span data-message></span><span class="mailcow-hint" data-hint hidden></span>
            </p>
            <div class="mailcow-table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th scope="col"><?php p($l->t('Mailbox address')); ?></th>
                            <th scope="col"><?php p($l->t('Nextcloud account')); ?></th>
                            <th scope="col"><?php p($l->t('Mailcow status')); ?></th>
                            <th scope="col"><?php p($l->t('Checked at')); ?></th>
                            <?php if ($_['sso'] !== null): ?><th scope="col"><?php p($l->t('SSO')); ?></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($_['mailboxes'] as $row): ?>
                            <tr data-id="<?php p($row['id']); ?>">
                                <th scope="row"><?php p($row['address']); ?></th>
                                <td><?php p(match ((int)$row['wanted']) {
                                    1 => $l->t('Active'), 0 => $l->t('Disabled'), default => $l->t('Deleted'),
                                }); ?></td>
                                <td>
                                    <span data-status><?php p($row['status']); ?></span>
                                    <span class="mailcow-hint" data-hint<?php if ($row['hint'] === ''): ?> hidden<?php endif; ?>><?php p($row['hint']); ?></span>
                                </td>
                                <td><time><?php p($row['checked_at'] ? gmdate('Y-m-d H:i:s', (int)$row['checked_at']) . ' UTC' : '—'); ?></time></td>
                                <?php if ($_['sso'] !== null): ?>
                                    <td>
                                        <?php if ((int)$row['sso'] === -1): ?>
                                            <?php p($l->t('Restoring mailcow login')); ?>
                                        <?php elseif ((int)$row['wanted'] === 1 && (int)$row['sso'] === 1): ?>
                                            <button type="button" class="mailcow-change-sso" data-enable="false"><?php p($l->t('Restore mailcow login')); ?></button>
                                        <?php elseif ((int)$row['wanted'] === 1): ?>
                                            <button type="button" class="mailcow-change-sso" data-enable="true"><?php p($l->t('Enable SSO')); ?></button>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <div class="mailcow-actions">
            <?php if ($_['previousPage'] !== ''): ?><a class="button" href="<?php p($_['previousPage']); ?>"><?php p($l->t('Previous page')); ?></a><?php endif; ?>
            <?php if ($_['nextPage'] !== ''): ?><a class="button" href="<?php p($_['nextPage']); ?>"><?php p($l->t('Next page')); ?></a><?php endif; ?>
        </div>
    </section>
<?php endif; ?>
