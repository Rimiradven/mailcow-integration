<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Controller;

use OCA\MailcowIntegration\Service\ConnectionError;
use OCA\MailcowIntegration\Service\ConnectionStore;
use OCA\MailcowIntegration\Service\Lifecycle;
use OCA\MailcowIntegration\Service\ProvisioningRules;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;

final class EnrollmentController extends Controller {
    private const SIZE = 5;

    public function __construct(
        string $appName,
        IRequest $request,
        private ConnectionStore $connection,
        private Lifecycle $lifecycle,
        private IUserManager $users,
        private IL10N $l10n,
        private ProvisioningRules $rules,
    ) {
        parent::__construct($appName, $request);
    }

    public function preview(): JSONResponse {
        $config = $this->connection->load();
        if ($config === null) {
            return $this->failure($this->l10n->t('Save the mailcow connection first.'), Http::STATUS_CONFLICT);
        }
        $search = $this->request->getParam('search', '');
        $page = $this->request->getParam('page', 0);
        if (!is_string($search) || strlen($search) > 100 || !is_int($page) || $page < 0 || $page > 100000) {
            return $this->failure($this->l10n->t('Enter a search term of up to 100 bytes.'), Http::STATUS_BAD_REQUEST);
        }
        $users = $this->users->search(trim($search), self::SIZE + 1, $page * self::SIZE);
        $rows = [];
        try {
            foreach (array_slice($users, 0, self::SIZE) as $user) {
                $plan = $this->lifecycle->previewEnrollment($user, $config);
                $rows[] = [
                    'uid' => $user->getUID(), 'address' => $plan['address'], 'ready' => $plan['state'] === 'ready',
                    'quota' => $plan['quota'],
                    'label' => $this->label($plan['state']),
                ];
            }
        } catch (ConnectionError) {
            return $this->failure($this->l10n->t('Could not verify mailbox availability. Check the mailcow connection and try again.'), Http::STATUS_SERVICE_UNAVAILABLE);
        }
        return new JSONResponse(['rows' => $rows, 'hasNext' => count($users) > self::SIZE]);
    }

    public function apply(): JSONResponse {
        $uid = $this->request->getParam('uid');
        $address = $this->request->getParam('address');
        $quota = $this->request->getParam('quota');
        if (!is_string($uid) || strlen($uid) > 255 || !is_string($address) || strlen($address) > 254 || !is_int($quota)) {
            return $this->failure($this->l10n->t('Refresh the preview and select a user.'), Http::STATUS_BAD_REQUEST);
        }
        $user = $this->users->get($uid);
        try {
            if ($user !== null && $user->getUID() === $uid && $this->lifecycle->enrollExisting($user, $address, $quota)) {
                return new JSONResponse(['message' => $this->l10n->t('Mailbox enrollment started. See the mailbox report for its result.')]);
            }
        } catch (ConnectionError) {
            return $this->failure($this->l10n->t('Could not verify mailbox availability. Check the mailcow connection and try again.'), Http::STATUS_SERVICE_UNAVAILABLE);
        }
        return $this->failure($this->l10n->t('The account or mailbox address changed. Refresh the preview.'), Http::STATUS_CONFLICT);
    }

    public function saveRules(): JSONResponse {
        $rules = $this->request->getParam('rules', []);
        $restricted = $this->request->getParam('restricted', false);
        if (!is_array($rules) || !is_bool($restricted)) {
            return $this->failure($this->l10n->t('Check the format of the enrollment rules.'), Http::STATUS_BAD_REQUEST);
        }
        try {
            $this->rules->save($rules, $restricted);
            return new JSONResponse(['message' => $this->l10n->t('Enrollment rules saved.')]);
        } catch (ConnectionError $e) {
            $message = match ($e->getMessage()) {
                'connection_required' => $this->l10n->t('Save the mailcow connection first.'),
                'invalid_rules' => $this->l10n->t('Use an existing Nextcloud group once per rule and a quota from 1 to 1048576 MiB.'),
                'domain_missing', 'domain_inactive', 'domain_invalid' => $this->l10n->t('Check that each rule uses an active mail domain in mailcow.'),
                default => $this->l10n->t('Could not verify the domains in the rules. Check the mailcow connection and try again.'),
            };
            return $this->failure($message, Http::STATUS_BAD_REQUEST);
        }
    }

    private function failure(string $message, int $status): JSONResponse {
        return new JSONResponse(['message' => $message], $status);
    }

    private function label(string $state): string {
        return match ($state) {
            'ready' => $this->l10n->t('Ready to create'),
            'managed' => $this->l10n->t('Already managed'),
            'disabled' => $this->l10n->t('Nextcloud account is disabled'),
            'conflict' => $this->l10n->t('Address in use. Verify ownership before importing an existing mailbox.'),
            'restricted' => $this->l10n->t('User does not match an enrollment rule'),
            default => $this->l10n->t('This account cannot be enrolled'),
        };
    }
}
