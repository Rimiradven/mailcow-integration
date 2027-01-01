<?php
declare(strict_types=1);

style('mailcow_integration', 'admin');
if ($_['address'] !== null) {
    script('mailcow_integration', 'personal');
}
?>
<section class="section" id="mailcow-personal" aria-labelledby="mailcow-client-title">
    <h2 id="mailcow-client-title"><?php p($l->t('Mail client settings')); ?></h2>
    <?php if ($_['address'] === null): ?>
        <p><?php p($l->t('There is no active managed mailbox for this account. Contact your administrator if you need one.')); ?></p>
    <?php else: ?>
        <div id="mailcow-dashboard"
             data-error="<?php p($l->t('Unable to refresh. Check your connection and try again.')); ?>"
             data-confirm="<?php p($l->t('Confirm your identity by signing in to Nextcloud again, then retry.')); ?>"
             data-unknown="<?php p($l->t('Not checked')); ?>" data-unlimited="<?php p($l->t('Unlimited')); ?>"
             data-local="<?php p($l->t('Mailcow sign-in')); ?>"
             data-sso="<?php p($l->t('Sign in with Nextcloud')); ?>"
             data-changed="<?php p($l->t('Change confirmed by mailcow.')); ?>"
             data-retry="<?php p($l->t('Change not confirmed. Refresh the list before retrying. Revoke any password you did not receive.')); ?>">
            <h3><?php p($l->t('My mailbox')); ?></h3>
            <strong><?php p($_['address']); ?></strong>
            <span data-auth></span>
            <div class="mc-consumption">
                <label for="mc-fill"><?php p($l->t('Space used')); ?></label>
                <span data-size>—</span>
                <meter id="mc-fill" min="0" max="100" low="80" high="95" optimum="0" hidden></meter>
            </div>
            <button type="button" data-refresh><?php p($l->t('Refresh')); ?></button>
            <p role="status" data-feedback></p>
            <?php foreach (['passwords', 'aliases'] as $kind): ?>
                <?php if (empty($_[$kind])) { continue; } $password = $kind === 'passwords'; ?>
                <section data-kind="<?php p($kind); ?>" class="mc-panel"
                         data-remove="<?php p($password ? $l->t('Revoke') : $l->t('Remove')); ?>"
                         data-prompt="<?php p($password ? $l->t('Revoke this password? This client will need a new password.') : $l->t('Remove this alias? It will stop receiving mail.')); ?>"
                         data-inactive="<?php p($l->t('Disabled')); ?>"
                         data-empty="<?php p($password ? $l->t('No passwords created here yet.') : $l->t('No aliases created here yet.')); ?>"
                         data-unavailable="<?php p($l->t('List unavailable. Ask your administrator to check API compatibility and access.')); ?>">
                    <h3><?php p($password ? $l->t('App passwords') : $l->t('Email aliases')); ?></h3>
                    <p><?php p($password ? $l->t('Use one password per device for IMAP and SMTP. Only passwords created here can be revoked here.')
                        : $l->t('Receive mail at an additional address in this inbox. The prefix is fixed. Other aliases remain in mailcow.')); ?></p>
                    <form hidden method="post">
                        <label for="mc-<?php p($kind); ?>"><?php p($password ? $l->t('Device name') : $l->t('Alias suffix')); ?></label>
                        <div class="mc-fields">
                            <input id="mc-<?php p($kind); ?>" type="text" name="label" required autocomplete="off"
                                   maxlength="<?php p($password ? 40 : 28); ?>" placeholder="<?php p($password ? $l->t('Gmail on phone') : 'shopping'); ?>">
                            <button type="submit" class="primary"><?php p($password ? $l->t('Create app password') : $l->t('Create alias')); ?></button>
                        </div>
                        <?php if (!$password): ?><p data-preview></p><?php endif; ?>
                    </form>
                    <?php if ($password): ?>
                        <div data-result hidden>
                            <p><?php p($l->t('Copy this password now. It is shown only once and will disappear in 60 seconds.')); ?></p>
                            <code data-secret dir="ltr"></code>
                            <div class="mc-fields">
                                <button type="button" data-copy data-done="<?php p($l->t('Copied')); ?>" data-manual="<?php p($l->t('Select and copy the password manually.')); ?>"><?php p($l->t('Copy password')); ?></button>
                                <button type="button" data-hide><?php p($l->t('Hide password')); ?></button>
                            </div>
                        </div>
                    <?php endif; ?>
                    <div data-list></div>
                </section>
            <?php endforeach; ?>
        </div>
        <h3><?php p($l->t('Connection details')); ?></h3>
        <p><?php p($l->t('Use these details to add your mailbox in Gmail, Thunderbird, Nextcloud Mail or another mail client.')); ?></p>
        <dl class="mailcow-endpoints">
            <div>
                <dt><?php p($l->t('Mailbox address and sign-in name')); ?></dt>
                <dd><code><?php p($_['address']); ?></code></dd>
            </div>
            <div>
                <dt><?php p($l->t('Incoming mail (IMAP)')); ?></dt>
                <dd><code><?php p($_['host']); ?></code> <span>· 993 · SSL/TLS</span></dd>
            </div>
            <div>
                <dt><?php p($l->t('Outgoing mail (SMTP)')); ?></dt>
                <dd><code><?php p($_['host']); ?></code> <span>· <?php p($_['smtp']); ?> · <?php p($_['smtp'] === 587 ? 'STARTTLS' : 'SSL/TLS'); ?></span></dd>
            </div>
        </dl>
        <p><?php p($l->t('Use a separate mailcow app password for each mail client.')); ?></p>
        <details class="mailcow-guide" id="mailcow-guide-password">
            <summary><?php p($l->t('Where do I get a password for Gmail or Thunderbird?')); ?></summary>
            <ol>
                <li><?php p($l->t('Open your mailcow account using the link below. In Mailbox Settings → App Passwords create a password for this device, for example Gmail on phone.')); ?></li>
                <li><?php p($l->t('Allow IMAP and SMTP. If the tab is missing, ask your administrator to check the Manage app passwords permission.')); ?></li>
                <li><?php p($l->t('Choose IMAP in the mail client. Use your full email address and the generated app password for both servers. Enable SMTP authentication and use the exact ports and encryption shown above.')); ?></li>
            </ol>
        </details>
        <div class="mailcow-actions">
            <a class="button" href="<?php p($_['accountUrl']); ?>" target="_blank" rel="noopener noreferrer"><?php p($l->t('Open mailcow account')); ?></a>
            <?php if ($_['webmail'] !== ''): ?>
                <a class="button" href="<?php p($_['webmail']); ?>" target="_blank" rel="noopener noreferrer"><?php p($l->t('SOGo Webmail')); ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
