<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Settings;

use OCA\MailcowIntegration\Service\ClientSettings;
use OCA\MailcowIntegration\Service\ConnectionStore;
use OCA\MailcowIntegration\Service\Lifecycle;
use OCA\MailcowIntegration\Service\Webmail;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IUserSession;
use OCP\Settings\ISettings;

final class Personal implements ISettings {
    public function __construct(
        private IUserSession $session,
        private ConnectionStore $connection,
        private Lifecycle $lifecycle,
        private ClientSettings $clients,
        private Webmail $webmail,
    ) {}

    public function getSection(): string {
        return PersonalSection::ID;
    }

    public function getPriority(): int {
        return 10;
    }

    public function getForm(): TemplateResponse {
        $user = $this->session->getUser();
        $config = $user === null ? null : $this->connection->load();
        $address = $config === null ? null : $this->lifecycle->clientMailbox($user, $config);
        $settings = $address === null ? [] : $this->clients->load();
        return new TemplateResponse(ConnectionStore::APP, 'personal', [
            'address' => $address,
            'passwords' => $settings['passwords'] ?? false,
            'aliases' => $settings['aliases'] ?? false,
            'host' => $address === null ? '' : ($settings['host'] ?: parse_url($config['url'], PHP_URL_HOST)),
            'smtp' => $settings['smtp'] ?? 465,
            'webmail' => $address === null ? '' : $this->webmail->getUrl(),
            'accountUrl' => $address === null ? '' : $config['url'] . '/',
        ], '');
    }
}
