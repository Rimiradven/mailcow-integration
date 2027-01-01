<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Controller;

use OCA\MailcowIntegration\Service\Lifecycle;
use OCA\MailcowIntegration\Service\OidcProvider;
use OCA\MailcowIntegration\Service\SsoSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserManager;

final class OidcController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private OidcProvider $oidc,
        private SsoSettings $settings,
        private Lifecycle $lifecycle,
        private IUserManager $users,
    ) {
        parent::__construct($appName, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function userInfo(): JSONResponse {
        try {
            $settings = $this->settings->load();
            $clientId = $settings === null ? null : $this->oidc->dedicatedClient($settings['clientId'], $settings['redirect']);
            if ($clientId !== null) {
                $uid = $this->oidc->userId($clientId, $this->request->getHeader('Authorization'));
                $user = $uid === null ? null : $this->users->get($uid);
                $address = $user === null ? null : $this->lifecycle->ssoMailbox($user);
                if ($address !== null) {
                    $response = new JSONResponse([
                        'sub' => $uid, 'email' => $address, 'name' => $user->getDisplayName(),
                        'mailcow_template' => '',
                    ]);
                    $response->addHeader('Cache-Control', 'no-store');
                    return $response;
                }
            }
        } catch (\Throwable) {
            // Token, API credentials and account details must stay out of public errors.
        }
        $response = new JSONResponse(['error' => 'invalid_token'], Http::STATUS_UNAUTHORIZED);
        $response->addHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
        $response->addHeader('Cache-Control', 'no-store');
        return $response;
    }
}
