<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Settings;

use OCA\MailcowIntegration\Service\ConnectionStore;
use OCA\MailcowIntegration\Service\Accounts;
use OCA\MailcowIntegration\Service\ClientSettings;
use OCA\MailcowIntegration\Service\Lifecycle;
use OCA\MailcowIntegration\Service\OidcProvider;
use OCA\MailcowIntegration\Service\ProvisioningRules;
use OCA\MailcowIntegration\Service\SsoSettings;
use OCA\MailcowIntegration\Service\Webmail;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Settings\ISettings;

final class Admin implements ISettings {
    public function __construct(
        private ConnectionStore $store,
        private IUserSession $session,
        private IGroupManager $groups,
        private Accounts $accounts,
        private Webmail $webmail,
        private MailboxLabels $labels,
        private IRequest $request,
        private IURLGenerator $urls,
        private OidcProvider $oidc,
        private SsoSettings $sso,
        private Lifecycle $lifecycle,
        private ClientSettings $clients,
        private ProvisioningRules $rules,
    ) {}

    public function getSection(): string {
        return Section::ID;
    }

    public function getPriority(): int {
        return 10;
    }

    public function getForm(): TemplateResponse {
        $user = $this->session->getUser();
        $allowed = $user !== null && $this->groups->isAdmin($user->getUID());
        $stored = $allowed ? $this->store->load() : null;
        $requestedPage = $this->request->getParam('mailcowPage', '0');
        $page = is_scalar($requestedPage) ? min(100000, max(0, (int)$requestedPage)) : 0;
        $rows = $allowed ? $this->accounts->page($page) : [];
        $next = count($rows) > 25;
        foreach ($rows as &$row) {
            $row['canRetry'] = $this->lifecycle->needsRetry($row);
            $row['desired'] = $this->labels->desired((int)$row['wanted']);
            $row['hint'] = $this->labels->hint($row['status'], (int)$row['wanted']);
            $row['status'] = $this->labels->status($row['status']);
        }
        unset($row);
        return new TemplateResponse(ConnectionStore::APP, 'admin', [
            'allowed' => $allowed,
            'url' => $stored['url'] ?? '',
            'domain' => $stored['domain'] ?? '',
            'privateIp' => $stored['privateIp'] ?? '',
            'hasKey' => $stored !== null,
            'checkedAt' => $stored['checkedAt'] ?? null,
            'autoProvision' => $stored['autoProvision'] ?? false,
            'webmailUrl' => $allowed ? $this->webmail->getUrl() : '',
            'mailboxes' => array_slice($rows, 0, 25),
            'previousPage' => $page > 0 ? $this->pageUrl($page - 1) : '',
            'nextPage' => $next ? $this->pageUrl($page + 1) : '',
            'oidcEndpoints' => $allowed ? $this->oidc->endpoints() : [],
            'sso' => $allowed ? $this->sso->load() : null,
            'clients' => $allowed ? $this->clients->load() : ['host' => '', 'smtp' => 465],
            'rules' => $allowed ? $this->rules->load() : ['restricted' => false, 'rules' => []],
            'maxRules' => ProvisioningRules::MAX_RULES,
        ], '');
    }

    private function pageUrl(int $page): string {
        return $this->urls->linkToRoute('settings.AdminSettings.index', ['section' => Section::ID, 'mailcowPage' => $page]);
    }
}
