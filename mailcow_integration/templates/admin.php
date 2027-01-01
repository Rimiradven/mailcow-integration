<?php
declare(strict_types=1);

style('mailcow_integration', 'admin');
script('mailcow_integration', 'admin');
?>
<?php if ($_['allowed']):
    $exampleUrl = $_['url'] ?: 'https://mail.example.org';
    $exampleDomain = $_['domain'] ?: 'example.org';
    $exampleHost = parse_url($exampleUrl, PHP_URL_HOST);
?>
    <section class="section" id="mailcow-connection" aria-labelledby="mailcow-connection-title"
             data-request-hint="<?php p($l->t('Reload the administration page and retry. If the error persists, check the Nextcloud log.')); ?>">
        <h2 id="mailcow-connection-title"><?php p($l->t('Mailcow connection')); ?></h2>
        <details class="mailcow-guide" id="mailcow-guide-start">
            <summary><?php p($l->t('Where to find the connection settings')); ?></summary>
            <ol>
                <li><?php p($l->t('Open the mailcow admin panel. Copy the address up to the first path, including any custom port. For example, %s/admin becomes %s.', [$exampleUrl, $exampleUrl])); ?></li>
                <li><?php p($l->t('In mailcow go to E-Mail → Configuration → Domains. Find the active domain for the new addresses. For alex@%s enter %s.', [$exampleDomain, $exampleDomain])); ?></li>
                <li><?php p($l->t('Copy a dedicated API key using the instructions below. Test the connection, then save it and reload the page to see the rules and the mailbox preview.')); ?></li>
                <li><?php p($l->t('Set up group rules and optional SSO before turning on automatic enrollment. Use the preview for people who already have a Nextcloud account.')); ?></li>
            </ol>
        </details>
        <form id="mailcow-connection-form" method="post"
              data-checking="<?php p($l->t('Checking the connection…')); ?>"
              data-failed="<?php p($l->t('Could not complete the connection check.')); ?>"
              data-saved-key="<?php p($l->t('API key saved')); ?>">
            <label for="mailcow-url"><?php p($l->t('Mailcow server URL')); ?></label>
            <input id="mailcow-url" name="url" type="url" placeholder="https://mail.example.org"
                   value="<?php p($_['url']); ?>" maxlength="270" aria-describedby="mailcow-url-help" required>
            <p id="mailcow-url-help" class="mailcow-field-help">
                <?php p($l->t('Use the HTTPS address covered by the server certificate. Omit /admin, /SOGo/ and /api. Example: %s', [$exampleUrl])); ?>
            </p>

            <label for="mailcow-domain"><?php p($l->t('Mail domain')); ?></label>
            <input id="mailcow-domain" name="domain" type="text" placeholder="example.org"
                   value="<?php p($_['domain']); ?>" maxlength="253" autocapitalize="off" spellcheck="false"
                   aria-describedby="mailcow-domain-help" required>
            <p id="mailcow-domain-help" class="mailcow-field-help">
                <?php p($l->t('Copy the active domain from the mailcow Domains list. Enter only the part after @, for example %s.', [$exampleDomain])); ?>
            </p>

            <label for="mailcow-api-key"><?php p($l->t('Mailcow API key')); ?></label>
            <input id="mailcow-api-key" name="apiKey" type="password" maxlength="256" autocomplete="new-password"
                   placeholder="<?php p($_['hasKey'] ? $l->t('API key saved') : ''); ?>"
                   aria-describedby="mailcow-api-help">
            <div id="mailcow-api-help" class="mailcow-field-help">
                <p><?php p($l->t('A read-only key can check the connection and mailbox status. To create, disable or enable mailboxes and manage SSO, use a read/write key.')); ?></p>
                <p><?php p($l->t('Use a dedicated mailcow API key. Keep passwords and the OIDC client secret out of this field.')); ?></p>
                <p><?php p($l->t('After saving a key, leave this field empty to reuse it for the same server URL and private IP. Enter the key again if either address changes.')); ?></p>
            </div>

            <details class="mailcow-guide" id="mailcow-guide-api">
                <summary><?php p($l->t('How to create the key and allow the correct IP')); ?></summary>
                <ol>
                    <li><?php p($l->t('In the mailcow administrator panel open System → Configuration → Access → Administrators → API. Look for Add API key or the read/write key in older versions.')); ?></li>
                    <li><?php p($l->t('Name the key Nextcloud, choose the required access and enable it. Allow the source IP seen by mailcow in its access log. With NAT or a proxy this can be the gateway address. Keep IP checks enabled.')); ?></li>
                    <li><?php p($l->t('If requests arrive from 192.168.10.5 and mailcow listens on 192.168.10.20, allow 192.168.10.5 in mailcow and enter 192.168.10.20 under Private network here.')); ?></li>
                    <li><?php p($l->t('Save the key in mailcow and use its copy button. Paste it above. If you see a 403 error, check the source IP and whether the key is active.')); ?></li>
                </ol>
                <a href="https://docs.mailcow.email/manual-guides/mailcow-UI/u_e-mailcow_ui-api/" target="_blank" rel="noopener noreferrer"><?php p($l->t('Mailcow API guide')); ?></a>
            </details>
            <details<?php if ($_['privateIp'] !== ''): ?> open<?php endif; ?>>
                <summary><?php p($l->t('Private network')); ?></summary>
                <label for="mailcow-private-ip"><?php p($l->t('Private IP address')); ?></label>
                <input id="mailcow-private-ip" name="privateIp" type="text" maxlength="45" autocomplete="off"
                       value="<?php p($_['privateIp']); ?>" placeholder="192.168.10.20" aria-describedby="mailcow-private-help">
                <p id="mailcow-private-help" class="mailcow-field-help">
                    <?php p($l->t('Leave empty if DNS works from Nextcloud. Otherwise use the internal IP of the mailcow server or HTTPS proxy from its network settings. Keep the hostname in the URL for TLS verification.')); ?>
                </p>
            </details>

            <label for="mailcow-auto-provision">
                <input id="mailcow-auto-provision" name="autoProvision" type="checkbox"
                       aria-describedby="mailcow-auto-help"<?php if ($_['autoProvision']): ?> checked<?php endif; ?>>
                <?php p($l->t('Manage mailboxes for new and re-enabled local users')); ?>
            </label>
            <p id="mailcow-auto-help" class="mailcow-field-help">
                <?php p($l->t('A new or re-enabled local user Alex gets alex@%s with 5 GiB by default. Group rules can change these defaults. Unchecking this option pauses new enrollments. Linked mailboxes still follow account status.', [$exampleDomain])); ?>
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
            <details id="mailcow-diagnostics" hidden>
                <summary><?php p($l->t('Connection diagnostics')); ?></summary>
                <ul></ul>
                <button type="button" data-download><?php p($l->t('Download diagnostics')); ?></button>
                <p class="mailcow-field-help"><?php p($l->t('The report contains test results and excludes addresses, credentials and API replies.')); ?></p>
            </details>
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
                <?php p($l->t('Open SOGo from mailcow and copy the URL up to and including /SOGo/, for example %s/SOGo/. Omit the personal folder path. Save and reload to see the menu link. Clear the field to hide it.', [$exampleUrl])); ?>
            </p>
            <button type="submit" class="primary"><?php p($l->t('Save link')); ?></button>
            <p id="mailcow-webmail-result" role="status">
                <span data-message></span><span class="mailcow-hint" data-hint hidden></span>
            </p>
        </form>
    </section>
    <section class="section" id="mailcow-clients" aria-labelledby="mailcow-clients-title">
        <h2 id="mailcow-clients-title"><?php p($l->t('Mail client settings')); ?></h2>
        <form id="mailcow-clients-form" method="post" data-failed="<?php p($l->t('Could not complete the request.')); ?>">
            <label for="mailcow-clients-host"><?php p($l->t('Hostname for IMAP and SMTP')); ?></label>
            <input id="mailcow-clients-host" name="host" type="text" maxlength="253" placeholder="mail.example.org"
                   value="<?php p($_['clients']['host']); ?>" aria-describedby="mailcow-clients-help">
            <p id="mailcow-clients-help" class="mailcow-field-help"><?php p($l->t('Use the incoming and outgoing server name from a working mail client, without https:// or a port. Leave blank to use %s. Users can find the result in Personal settings → Mail client settings.', [$exampleHost])); ?></p>
            <label for="mailcow-clients-smtp"><?php p($l->t('Outgoing mail (SMTP)')); ?></label>
            <select id="mailcow-clients-smtp" name="smtp" aria-describedby="mailcow-smtp-help">
                <option value="465"<?php if ($_['clients']['smtp'] === 465): ?> selected<?php endif; ?>>465 · SSL/TLS</option>
                <option value="587"<?php if ($_['clients']['smtp'] === 587): ?> selected<?php endif; ?>>587 · STARTTLS</option>
            </select>
            <p class="mailcow-field-help" id="mailcow-smtp-help"><?php p($l->t('Check the SMTP port on your mail server. Use 465 with SSL/TLS or 587 with STARTTLS. IMAP uses 993 with SSL/TLS. This choice only changes the instructions shown to users.')); ?></p>
            <fieldset class="mailcow-permissions">
                <legend><?php p($l->t('Personal mailbox controls')); ?></legend>
                <label><input type="checkbox" name="passwords"<?php if (!empty($_['clients']['passwords'])): ?> checked<?php endif; ?>> <?php p($l->t('Allow IMAP and SMTP app passwords')); ?></label>
                <label><input type="checkbox" name="aliases"<?php if (!empty($_['clients']['aliases'])): ?> checked<?php endif; ?>> <?php p($l->t('Allow personal receiving aliases')); ?></label>
                <p class="mailcow-field-help"><?php p($l->t('Both controls are off by default. Enable them only if your policy allows the integration to use its API key on behalf of active mailbox owners. Users can manage up to 10 passwords and 10 aliases created here. Turning a control off does not revoke existing items.')); ?></p>
            </fieldset>
            <button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
            <p id="mailcow-clients-result" role="status"><span data-message></span><span class="mailcow-hint" data-hint hidden></span></p>
        </form>
    </section>
    <section class="section" id="mailcow-sso" aria-labelledby="mailcow-sso-title">
        <h2 id="mailcow-sso-title"><?php p($l->t('Sign in with Nextcloud')); ?></h2>
        <details class="mailcow-guide" id="mailcow-guide-oidc">
            <summary><?php p($l->t('Set up SSO step by step')); ?></summary>
            <ol>
                <li><?php p($l->t('Save the connection. In Nextcloud Apps enable OIDC Identity Provider 2.6.5 and open Administration → OpenID Connect Provider.')); ?></li>
                <li><?php p($l->t('Create a confidential client for mailcow with one redirect URI, for example %s/. For an existing setup use the registered client.', [$exampleUrl])); ?></li>
                <li><?php p($l->t('In mailcow open System → Configuration → Access → Identity Provider and select Generic-OIDC. Copy Client ID and Client Secret from the Nextcloud client into the corresponding mailcow fields. Enter only the Client ID on this page.')); ?></li>
                <li><?php p($l->t('Copy the three URLs below into Authorization Endpoint, Token Endpoint and User Info Endpoint in that order. Use the UserInfo URL from this integration so mailcow receives the linked mailbox address.')); ?></li>
                <li><?php p($l->t('Use openid for Client Scopes. Turn off Ignore SSL Errors and Auto-create users on login. Save in mailcow, then save SSO here and test one linked mailbox before enabling SSO for new users.')); ?></li>
            </ol>
            <a href="https://docs.mailcow.email/manual-guides/mailcow-UI/u_e-mailcow_ui-generic-oidc/" target="_blank" rel="noopener noreferrer"><?php p($l->t('Mailcow Generic-OIDC guide')); ?></a>
        </details>
        <?php if ($_['oidcEndpoints'] === []): ?>
            <p><?php p($l->t('Enable OIDC Identity Provider 2.6.5 and save the mailcow connection first.')); ?></p>
        <?php else: ?>
            <p><?php p($l->t('In mailcow, configure Generic-OIDC with a dedicated confidential client, the openid scope and TLS verification. Turn off mailbox creation at first sign-in.')); ?></p>
            <dl class="mailcow-endpoints">
                <div>
                    <dt><?php p($l->t('Authorization endpoint')); ?></dt>
                    <dd><code id="mailcow-authorize-url"><?php p($_['oidcEndpoints']['authorize_url']); ?></code></dd>
                </div>
                <div>
                    <dt><?php p($l->t('Token endpoint')); ?></dt>
                    <dd><code id="mailcow-token-url"><?php p($_['oidcEndpoints']['token_url']); ?></code></dd>
                </div>
                <div>
                    <dt><?php p($l->t('UserInfo endpoint')); ?></dt>
                    <dd><code id="mailcow-userinfo-url"><?php p($_['oidcEndpoints']['userinfo_url']); ?></code></dd>
                </div>
            </dl>
            <form id="mailcow-sso-form" method="post" data-failed="<?php p($l->t('Could not save SSO settings.')); ?>">
                <label for="mailcow-oidc-id"><?php p($l->t('OIDC client ID')); ?></label>
                <input aria-describedby="mailcow-oidc-id-help" id="mailcow-oidc-id" type="text" name="clientId" maxlength="128" value="<?php p($_['sso']['clientId'] ?? ''); ?>">
                <p class="mailcow-field-help" id="mailcow-oidc-id-help"><?php p($l->t('Copy Client ID from the mailcow client in the Nextcloud OpenID Connect Provider. Clearing this field requests removal of the SSO configuration.')); ?></p>
                <label for="mailcow-oidc-redirect"><?php p($l->t('Mailcow redirect URL')); ?></label>
                <input aria-describedby="mailcow-oidc-redirect-help" id="mailcow-oidc-redirect" type="url" name="redirect" maxlength="270" value="<?php p($_['sso']['redirect'] ?? ($_['url'] === '' ? '' : $_['url'] . '/')); ?>">
                <p class="mailcow-field-help" id="mailcow-oidc-redirect-help"><?php p($l->t('The registered redirect URI, the mailcow Redirect URL and this field must match exactly, including the final slash. Example: %s/', [$exampleUrl])); ?></p>
                <label for="mailcow-oidc-new">
                    <input aria-describedby="mailcow-oidc-new-help" id="mailcow-oidc-new" type="checkbox" name="newMailboxes"<?php if ($_['sso']['newMailboxes'] ?? false): ?> checked<?php endif; ?>>
                    <?php p($l->t('Enable SSO for newly managed mailboxes')); ?>
                </label>
                <p class="mailcow-field-help" id="mailcow-oidc-new-help"><?php p($l->t('This affects future enrollments. For existing mailboxes use Enable SSO in Mailbox status.')); ?></p>
                <p class="mailcow-field-help"><?php p($l->t('Verify existing IMAP and SMTP clients with separate mailcow app passwords before switching an existing mailbox to SSO.')); ?></p>
                <button type="submit" class="primary"><?php p($l->t('Save SSO settings')); ?></button>
                <p id="mailcow-sso-result" role="status">
                    <span data-message></span><span class="mailcow-hint" data-hint hidden></span>
                </p>
            </form>
        <?php endif; ?>
    </section>
    <?php if ($_['hasKey']): ?>
    <section class="section" id="mailcow-rules" aria-labelledby="mailcow-rules-title">
        <h2 id="mailcow-rules-title"><?php p($l->t('Enrollment rules')); ?></h2>
        <details class="mailcow-guide" id="mailcow-guide-rules">
            <summary><?php p($l->t('Example of a group rule and quota')); ?></summary>
            <ol>
                <li><?php p($l->t('In Nextcloud open Accounts and find the group. Use its exact ID. If the display name differs, an administrator can check the IDs with occ group:list.')); ?></li>
                <li><?php p($l->t('For an existing group support, leave the domain blank and enter 10240 MiB. Alex in this group will get alex@%s with 10 GiB. To use another domain, first activate it in mailcow.', [$exampleDomain])); ?></li>
                <li><?php p($l->t('Use 5120 for 5 GiB. Check the per-mailbox limit and free domain quota in mailcow. Restricting enrollment without any matching rules blocks all new enrollments.')); ?></li>
            </ol>
        </details>
        <p><?php p($l->t('The first matching group sets the mail domain and quota for new enrollments. Leave the domain empty to use the main domain. Existing bindings keep their address and quota.')); ?></p>
        <form id="mailcow-rules-form" method="post" data-limit="<?php p($_['maxRules']); ?>"
              data-failed="<?php p($l->t('Could not complete the request.')); ?>">
            <label>
                <input type="checkbox" aria-describedby="mailcow-guide-rules" name="restricted"<?php if ($_['rules']['restricted']): ?> checked<?php endif; ?>>
                <?php p($l->t('Enroll only users in a matching group')); ?>
            </label>
            <div class="mailcow-table-wrap">
                <table>
                    <thead><tr>
                        <th scope="col"><?php p($l->t('Nextcloud group ID')); ?></th>
                        <th scope="col"><?php p($l->t('Mail domain')); ?></th>
                        <th scope="col"><?php p($l->t('Quota in MiB')); ?></th>
                        <th scope="col"><?php p($l->t('Actions')); ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($_['rules']['rules'] as $rule): ?>
                        <tr>
                            <td><input data-group placeholder="support" type="text" maxlength="255" required aria-label="<?php p($l->t('Nextcloud group ID')); ?>" value="<?php p($rule['group']); ?>"></td>
                            <td><input data-domain placeholder="<?php p($exampleDomain); ?>" type="text" maxlength="253" aria-label="<?php p($l->t('Mail domain')); ?>" value="<?php p($rule['domain']); ?>"></td>
                            <td><input data-quota placeholder="5120" type="number" min="1" max="1048576" required aria-label="<?php p($l->t('Quota in MiB')); ?>" value="<?php p($rule['quota']); ?>"></td>
                            <td><button type="button" data-remove-rule><?php p($l->t('Remove rule')); ?></button></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <template>
                <tr>
                    <td><input data-group placeholder="support" type="text" maxlength="255" required aria-label="<?php p($l->t('Nextcloud group ID')); ?>"></td>
                    <td><input data-domain placeholder="<?php p($exampleDomain); ?>" type="text" maxlength="253" aria-label="<?php p($l->t('Mail domain')); ?>"></td>
                    <td><input data-quota placeholder="5120" type="number" min="1" max="1048576" required aria-label="<?php p($l->t('Quota in MiB')); ?>" value="5120"></td>
                    <td><button type="button" data-remove-rule><?php p($l->t('Remove rule')); ?></button></td>
                </tr>
            </template>
            <button type="button" data-add-rule><?php p($l->t('Add rule')); ?></button>
            <button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
            <p id="mailcow-rules-result" role="status"><span data-message></span><span class="mailcow-hint" data-hint hidden></span></p>
        </form>
    </section>
    <section class="section" id="mailcow-enrollment" aria-labelledby="mailcow-enrollment-title">
        <h2 id="mailcow-enrollment-title"><?php p($l->t('Mailboxes for existing users')); ?></h2>
        <p><?php p($l->t('Preview the addresses and select enabled local users whose mailbox addresses are available. Review occupied addresses before using the verified legacy import.')); ?></p>
        <form id="mailcow-enrollment-form" data-empty="<?php p($l->t('No matching users.')); ?>"
              data-failed="<?php p($l->t('Could not complete the request.')); ?>">
            <label for="mailcow-enrollment-search"><?php p($l->t('Find a Nextcloud user')); ?></label>
            <input id="mailcow-enrollment-search" name="search" type="search" maxlength="100" placeholder="Alex" aria-describedby="mailcow-search-help">
            <p class="mailcow-field-help" id="mailcow-search-help"><?php p($l->t('Use a login from Nextcloud Accounts, such as Alex, or leave this blank to list users. Preview does not create mailboxes. Select free addresses and click Create selected mailboxes.')); ?></p>
            <button type="submit"><?php p($l->t('Preview mailboxes')); ?></button>
            <p id="mailcow-enrollment-result" role="status"><span data-message></span><span data-hint hidden></span></p>
            <div class="mailcow-table-wrap" data-enrollment-preview hidden>
                <table>
                    <thead>
                        <tr>
                            <th scope="col"><?php p($l->t('Nextcloud account')); ?></th>
                            <th scope="col"><?php p($l->t('Mailbox address')); ?></th>
                            <th scope="col"><?php p($l->t('Quota in MiB')); ?></th>
                            <th scope="col"><?php p($l->t('Enrollment status')); ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
            <div class="mailcow-actions" data-enrollment-actions hidden>
                <button type="button" data-page="-1"><?php p($l->t('Previous page')); ?></button>
                <button type="button" data-page="1"><?php p($l->t('Next page')); ?></button>
                <button type="button" class="primary" data-enroll disabled><?php p($l->t('Create selected mailboxes')); ?></button>
            </div>
        </form>
    </section>
    <?php endif; ?>
    <section class="section" id="mailcow-report" aria-labelledby="mailcow-report-title">
        <h2 id="mailcow-report-title"><?php p($l->t('Mailbox status')); ?></h2>
        <details class="mailcow-guide" id="mailcow-guide-report">
            <summary><?php p($l->t('How to read the report and retry a change')); ?></summary>
            <ol>
                <li><?php p($l->t('Check now reads the mailcow state for this page. Compare it with the requested state in the Nextcloud column.')); ?></li>
                <li><?php p($l->t('Review all mailboxes checks every linked address across pages. Keep this page open. Check an active mailbox to show its quota editor. For users without bindings, use Preview mailboxes above.')); ?></li>
                <li><?php p($l->t('If a disabled user still has an active mailbox, check the operation log, API write access and Cron. After fixing the cause, click Retry operation and check again.')); ?></li>
                <li><?php p($l->t('The log shows up to ten operations from the past 30 days. A status check alone does not add an entry.')); ?></li>
            </ol>
        </details>
        <p><?php p($l->t('Administrators receive a Nextcloud notification if the connection or a mailbox disable operation fails for at least 15 minutes.')); ?></p>
        <?php
        $summary = $_['summary'];
        $counters = [
            'total' => $l->t('Managed mailboxes'), 'active' => $l->t('Active mailboxes'),
            'disabled' => $l->t('Disabled mailboxes'), 'attention' => $l->t('Needs attention'),
            'full' => $l->t('At least %s full', ['80%']), 'used' => $l->t('Space used'),
        ];
        $filters = [
            'all' => $l->t('All mailboxes'), 'active' => $counters['active'], 'disabled' => $counters['disabled'],
            'attention' => $counters['attention'], 'full' => $counters['full'], 'missing' => $l->t('Missing'),
            'conflict' => $l->t('Address conflicts'), 'pending' => $l->t('Pending'), 'sso' => $l->t('SSO'),
        ];
        ?>
        <div class="mailcow-summary" data-unknown="<?php p($l->t('Not checked')); ?>"
             data-unlimited="<?php p($l->t('Unlimited')); ?>" data-used="<?php p($summary['used']); ?>">
            <?php foreach ($counters as $key => $title): ?>
                <div><span><?php p($title); ?></span>
                    <strong data-count="<?php p($key); ?>"><?php p($key === 'used' ? '—' : $summary[$key]); ?></strong>
                </div>
            <?php endforeach; ?>
        </div>
        <p class="mailcow-field-help"><?php p($l->t('Storage measured for')); ?>
            <span data-measured><?php p($summary['measured']); ?></span> / <span data-total><?php p($summary['total']); ?></span>.
            <?php p($l->t('Totals cover all bindings at their last check. Review compares the local account and mailbox without changing access.')); ?>
        </p>
        <form class="mailcow-filters" action="<?php p($_['reportUrl']); ?>" method="get">
            <label><?php p($l->t('Login, address or domain')); ?>
                <input type="search" name="mailcowSearch" maxlength="255" value="<?php p($_['search']); ?>" placeholder="alex@example.org">
            </label>
            <label><?php p($l->t('Filter')); ?>
                <select name="mailcowFilter">
                    <?php foreach ($filters as $key => $title): ?>
                        <option value="<?php p($key); ?>"<?php if ($_['filter'] === $key): ?> selected<?php endif; ?>><?php p($title); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="submit"><?php p($l->t('Find')); ?></button>
            <a class="button" href="<?php p($_['reportUrl']); ?>"><?php p($l->t('Reset filters')); ?></a>
        </form>
        <p><?php p($l->t('Matches: %s', [$_['matches']])); ?></p>
        <?php if ($_['mailboxes'] === []): ?>
            <p><?php p($l->t('No managed mailboxes on this page.')); ?></p>
        <?php else: ?>
            <div class="mailcow-actions">
            <button id="mailcow-report-check" type="button"
                    data-checking="<?php p($l->t('Checking the mailboxes on this page…')); ?>"
                    data-complete="<?php p($l->t('Mailbox check finished.')); ?>"
                    data-failed="<?php p($l->t('Some mailbox checks failed.')); ?>"
                    data-error="<?php p($l->t('Mailcow could not be checked')); ?>"><?php p($l->t('Check now')); ?></button>
            <button type="button" data-review-all><?php p($l->t('Review all mailboxes')); ?></button>
            <button type="button" data-stop-review hidden><?php p($l->t('Stop review')); ?></button>
            </div>
            <p id="mailcow-report-result" data-stopped="<?php p($l->t('Review stopped.')); ?>"
               data-refresh="<?php p($l->t('Reapply the filter to update the list of matches.')); ?>" role="status">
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
                            <th scope="col"><?php p($l->t('Operations')); ?></th>
                            <?php if ($_['sso'] !== null): ?><th scope="col"><?php p($l->t('SSO')); ?></th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($_['mailboxes'] as $row): ?>
                            <tr data-id="<?php p($row['id']); ?>">
                                <th scope="row">
                                    <?php p($row['address']); ?>
                                    <div class="mailcow-usage" data-used="<?php p($row['used_bytes']); ?>" data-limit="<?php p($row['limit_bytes']); ?>">
                                        <span data-storage></span>
                                        <meter min="0" max="100" low="80" high="95" optimum="0" hidden
                                               aria-label="<?php p($l->t('Space used')); ?>"></meter>
                                    </div>
                                </th>
                                <td><?php p($row['uid']); ?><br><?php p($row['desired']); ?></td>
                                <td>
                                    <span data-status><?php p($row['status']); ?></span>
                                    <span class="mailcow-hint" data-hint<?php if ($row['hint'] === ''): ?> hidden<?php endif; ?>><?php p($row['hint']); ?></span>
                                    <span class="mailcow-hint" data-issue><?php p($row['issue']); ?></span>
                                </td>
                                <td><time><?php p($row['checked_at'] ? gmdate('Y-m-d H:i:s', (int)$row['checked_at']) . ' UTC' : '—'); ?></time></td>
                                <td>
                                    <button type="button" class="mailcow-retry"<?php if (!$row['canRetry']): ?> hidden<?php endif; ?>><?php p($l->t('Retry operation')); ?></button>
                                    <details class="mailcow-quota"<?php if ((int)$row['wanted'] !== 1 || (int)$row['due'] !== 0
                                        || (int)$row['limit_bytes'] < 0 || (int)$row['used_bytes'] < 0 || !$row['active']
                                        || !in_array($row['audit_issue'], ['ok', 'quota_changed'], true)): ?> hidden<?php endif; ?>>
                                        <summary><?php p($l->t('Change quota')); ?></summary>
                                        <form method="post">
                                            <label><?php p($l->t('Quota in MiB')); ?>
                                                <input type="number" name="quota" required min="1" max="1048576" step="1" placeholder="5120">
                                            </label>
                                            <p><?php p($l->t('5120 MiB = 5 GiB. Applies only to this mailbox.')); ?></p>
                                            <button type="submit"><?php p($l->t('Apply quota')); ?></button>
                                        </form>
                                    </details>
                                    <div role="status" data-quota-message></div>
                                    <details class="mailcow-history"
                                             data-empty="<?php p($l->t('No mailbox operations recorded yet.')); ?>"
                                             data-next="<?php p($l->t('Next retry')); ?>"
                                             data-desired="<?php p($l->t('Desired state')); ?>">
                                        <summary><?php p($l->t('Operation log')); ?></summary>
                                        <p data-history-result role="status"></p>
                                        <ol data-history-entries></ol>
                                    </details>
                                </td>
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
