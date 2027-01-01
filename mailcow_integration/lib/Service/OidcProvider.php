<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

use OCA\OIDCIdentityProvider\Controller\UserInfoController;
use OCA\OIDCIdentityProvider\Db\AccessTokenMapper;
use OCA\OIDCIdentityProvider\Db\ClientMapper;
use OCA\OIDCIdentityProvider\Db\RedirectUriMapper;
use OCA\OIDCIdentityProvider\Exceptions\ClientNotFoundException;
use OCP\App\IAppManager;
use OCP\AppFramework\Http;
use OCP\AppFramework\IAppContainer;
use OCP\IURLGenerator;

final class OidcProvider {
    public function __construct(private IAppManager $apps, private IURLGenerator $urls, private IAppContainer $container) {}

    public function available(): bool {
        // The provider exposes no public API that identifies the issuing client of an access token.
        return $this->apps->isEnabledForUser('oidc') && $this->apps->getAppVersion('oidc') === '2.6.5';
    }

    public function endpoints(): array {
        if (!$this->available()) {
            return [];
        }
        return [
            'authorize_url' => $this->urls->linkToRouteAbsolute('oidc.LoginRedirector.authorize'),
            'token_url' => $this->urls->linkToRouteAbsolute('oidc.OIDCApi.getToken'),
            'userinfo_url' => $this->urls->linkToRouteAbsolute('mailcow_integration.Oidc.userInfo'),
        ];
    }

    public function dedicatedClient(string $identifier, string $redirect): ?int {
        if (!$this->available() || preg_match('/\A[\x21-\x39\x3b-\x7e]{32,64}\z/', $identifier) !== 1) {
            return null;
        }
        try {
            $client = $this->container->get(ClientMapper::class)->getByIdentifier($identifier);
        } catch (ClientNotFoundException) {
            return null;
        }
        if ($client === null || $client->getType() !== 'confidential') {
            return null;
        }
        $redirects = $this->container->get(RedirectUriMapper::class)->getByClientId($client->getId());
        return array_map(static fn($uri): string => $uri->getRedirectUri(), array_values($redirects)) === [$redirect]
            ? $client->getId() : null;
    }

    public function userId(int $clientId, #[\SensitiveParameter] string $authorization): ?string {
        if (!$this->available() || strlen($authorization) > 8192
            || preg_match('/\ABearer[ \t]+([^\s,]+)[ \t]*\z/iD', $authorization, $matches) !== 1) {
            return null;
        }
        try {
            $token = $this->container->get(AccessTokenMapper::class)->getByAccessToken($matches[1]);
            if ($token->getClientId() !== $clientId || $token->getParentTokenId() > 0) {
                return null;
            }
            $response = $this->container->get(UserInfoController::class)->getInfo();
            $uid = $token->getUserId();
            return $response->getStatus() === Http::STATUS_OK && ($response->getData()['sub'] ?? null) === $uid
                ? $uid : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
