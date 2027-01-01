<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Settings;

use OCA\MailcowIntegration\Service\ConnectionStore;
use OCA\MailcowIntegration\Service\MailboxReport;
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
        private MailboxReport $report,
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
        $search = $this->request->getParam('mailcowSearch', '');
        $search = is_string($search) ? mb_substr(trim($search), 0, 255) : '';
        $filter = $this->request->getParam('mailcowFilter', 'all');
        $filter = in_array($filter, MailboxReport::FILTERS, true) ? $filter : 'all';
        $report = $allowed ? $this->report->read($page, $search, $filter) : null;
        $rows = $report['rows'] ?? [];
        $next = ($report['matches'] ?? 0) > ($page + 1) * MailboxReport::SIZE;
        foreach ($rows as &$row) {
            $row['active'] = $row['status'] === 'active';
            $row['issue'] = $this->labels->issue($row['audit_issue']);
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
            'mailboxes' => $rows,
            'summary' => $report['summary'] ?? [],
            'matches' => $report['matches'] ?? 0,
            'search' => $search,
            'filter' => $filter,
            'reportUrl' => $this->pageUrl(0, '', 'all'),
            'previousPage' => $page > 0 ? $this->pageUrl($page - 1, $search, $filter) : '',
            'nextPage' => $next ? $this->pageUrl($page + 1, $search, $filter) : '',
            'oidcEndpoints' => $allowed ? $this->oidc->endpoints() : [],
            'sso' => $allowed ? $this->sso->load() : null,
            'clients' => $allowed ? $this->clients->load() : ['host' => '', 'smtp' => 465],
            'rules' => $allowed ? $this->rules->load() : ['restricted' => false, 'rules' => []],
            'maxRules' => ProvisioningRules::MAX_RULES,
        ], '');
    }

    private function pageUrl(int $page, string $search, string $filter): string {
        return $this->urls->linkToRoute('settings.AdminSettings.index', [
            'section' => Section::ID, 'mailcowPage' => $page, 'mailcowSearch' => $search, 'mailcowFilter' => $filter,
        ]) . '#mailcow-report';
    }
}
