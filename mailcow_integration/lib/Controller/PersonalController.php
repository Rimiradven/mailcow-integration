<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Controller;

use OCA\MailcowIntegration\Service\ConnectionError;
use OCA\MailcowIntegration\Service\PersonalMailbox;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

final class PersonalController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private IUserSession $session,
        private PersonalMailbox $mailbox,
        private IL10N $l10n,
    ) {
        parent::__construct($appName, $request);
    }

    #[NoAdminRequired]
    public function overview(): JSONResponse {
        return $this->respond(false);
    }

    #[NoAdminRequired]
    #[PasswordConfirmationRequired]
    public function manage(): JSONResponse {
        return $this->respond(true);
    }

    private function respond(bool $write): JSONResponse {
        try {
            $user = $this->session->getUser() ?? throw new ConnectionError('not_allowed');
            if ($write) {
                $kind = $this->request->getParam('kind');
                $action = $this->request->getParam('action');
                $value = $this->request->getParam('value');
                if (!is_string($kind) || !is_string($action) || !is_string($value) || strlen($value) > 160) {
                    throw new ConnectionError('invalid_name');
                }
                $data = $this->mailbox->manage($user, $kind, $action, $value);
            } else {
                $data = $this->mailbox->overview($user);
            }
            $response = new JSONResponse($data);
        } catch (ConnectionError $e) {
            $reason = $e->getMessage();
            $message = match ($reason) {
                'account_unavailable' => $this->l10n->t('Cannot verify an active mailbox. Refresh the page or ask your administrator to check the binding and connection.'),
                'not_allowed' => $this->l10n->t('This action is unavailable. Refresh the list and check your permissions.'),
                'busy' => $this->l10n->t('Another mailbox operation is in progress. Try again shortly.'),
                'limit' => $this->l10n->t('You have reached the limit of 10 items. Remove an unused item first.'),
                'invalid_alias' => $this->l10n->t('Enter up to 28 Latin letters and digits, separated by single hyphens.'),
                'invalid_name' => $this->l10n->t('Enter a device name of up to 40 characters, starting with a letter or digit.'),
                'duplicate' => $this->l10n->t('That name is already in use. Choose another one.'),
                'write_rejected', 'api_rejected' => $this->l10n->t('Mailcow refused the change. Check the name, domain limits and API permissions with your administrator.'),
                default => $this->l10n->t('Change not confirmed. Refresh the list before retrying. Revoke any password you did not receive.'),
            };
            $response = new JSONResponse(['message' => $message, 'personalError' => true], $reason === 'not_allowed' ? 403 : 409);
        }
        $response->addHeader('Cache-Control', 'private, no-store');
        return $response;
    }
}
