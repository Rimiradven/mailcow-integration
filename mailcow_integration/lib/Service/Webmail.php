<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IAppConfig;
use OCP\INavigationManager;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

final class Webmail {
    public function __construct(private IAppConfig $config) {}

    public function getUrl(): string {
        return $this->config->getValueString(ConnectionStore::APP, 'webmail_url', '', true);
    }

    public function save(string $url): void {
        $url = trim($url);
        if ($url !== '') {
            $parts = strlen($url) <= 500 && !preg_match('/[\x00-\x20\x7f\\\\]/', $url) ? parse_url($url) : false;
            if ($parts === false || ($parts['scheme'] ?? '') !== 'https'
                || array_diff(array_keys($parts), ['scheme', 'host', 'port', 'path'])
                || preg_match('#\A/[a-zA-Z0-9._~/%-]*\z#D', $parts['path'] ?? '/') !== 1) {
                throw new ConnectionError('webmail_url_invalid');
            }
            $host = $parts['host'] ?? '';
            try {
                $endpoint = new Endpoint('https://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : ''), $host, '');
            } catch (ConnectionError) {
                throw new ConnectionError('webmail_url_invalid');
            }
            $url = $endpoint->url . ($parts['path'] ?? '/SOGo/');
        }
        $this->config->setValueString(ConnectionStore::APP, 'webmail_url', $url, true);
    }

    public function registerLink(INavigationManager $navigation, IURLGenerator $urls, IFactory $l10n): void {
        $url = $this->getUrl();
        if ($url !== '') {
            $navigation->add([
                'id' => 'mailcow_webmail', 'order' => 80, 'href' => $url,
                'icon' => $urls->imagePath('core', 'actions/mail.svg'),
                'name' => $l10n->get(ConnectionStore::APP)->t('SOGo Webmail'),
                'type' => 'link',
            ]);
        }
    }
}
