<?php
declare(strict_types=1);

style('mailcow_integration', 'admin');
?>
<section class="section" id="mailcow-personal" aria-labelledby="mailcow-client-title">
    <h2 id="mailcow-client-title"><?php p($l->t('Mail client settings')); ?></h2>
    <?php if ($_['address'] === null): ?>
        <p><?php p($l->t('There is no active managed mailbox for this account. Contact your administrator if you need one.')); ?></p>
    <?php else: ?>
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
