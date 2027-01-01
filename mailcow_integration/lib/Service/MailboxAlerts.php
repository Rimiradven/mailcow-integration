<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\Notification\IManager;

final class MailboxAlerts {
    private const DELAY = 900;
    private const FAILURE = 'connection_failure_since';
    private const ALERTED = 'connection_alerted';
    public const OBJECT = 'mailcow_alert';

    public function __construct(
        private Accounts $accounts,
        private ConnectionStore $connection,
        private MailcowClient $client,
        private IAppConfig $config,
        private IGroupManager $groups,
        private IManager $notifications,
    ) {}

    public function check(): void {
        $now = time();
        $this->checkConnection($now);
        foreach ($this->accounts->resolvedAlerts() as $account) {
            $this->clear($account['id']);
            $this->accounts->setAlert($account, 0);
        }
        foreach ($this->accounts->needsAlert($now - self::DELAY) as $account) {
            if ($this->accounts->setAlert($account, $now)) {
                try {
                    $this->notify($account['id'], 'disable_failed', ['address' => $account['address']]);
                } catch (\Exception $e) {
                    $this->accounts->setAlert($account, 0);
                    throw $e;
                }
            }
        }
    }

    private function checkConnection(int $now): void {
        $config = $this->connection->load();
        if ($config === null) {
            return;
        }
        $failedSince = $this->config->getValueInt(ConnectionStore::APP, self::FAILURE);
        $alerted = $this->config->getValueInt(ConnectionStore::APP, self::ALERTED);
        try {
            $endpoint = new Endpoint($config['url'], $config['domain'], $config['privateIp'] ?? '');
            $this->client->checkDomain($endpoint, $config['apiKey']);
        } catch (ConnectionError) {
            if ($failedSince === 0) {
                $this->config->setValueInt(ConnectionStore::APP, self::FAILURE, $now);
            } elseif ($failedSince <= $now - self::DELAY && $alerted === 0) {
                $this->notify('connection', 'connection_failed');
                $this->config->setValueInt(ConnectionStore::APP, self::ALERTED, 1);
            }
            return;
        }
        if ($alerted !== 0 || $failedSince !== 0) {
            $this->clear('connection');
            $this->config->setValueInt(ConnectionStore::APP, self::ALERTED, 0);
            $this->config->setValueInt(ConnectionStore::APP, self::FAILURE, 0);
        }
    }

    private function notify(string $id, string $subject, array $parameters = []): void {
        $this->clear($id);
        foreach ($this->groups->get('admin')?->getUsers() ?? [] as $admin) {
            if ($admin->isEnabled()) {
                $this->notifications->notify($this->notifications->createNotification()
                    ->setApp(ConnectionStore::APP)->setUser($admin->getUID())
                    ->setDateTime(new \DateTime())->setObject(self::OBJECT, $id)
                    ->setSubject($subject, $parameters));
            }
        }
    }

    private function clear(string $id): void {
        $this->notifications->markProcessed($this->notifications->createNotification()
            ->setApp(ConnectionStore::APP)->setObject(self::OBJECT, $id));
    }
}
