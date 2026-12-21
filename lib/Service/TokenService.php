<?php

/*
 * @copyright Copyright (c) 2021 Julius Härtl <jus@bitgrid.net>
 *
 * @author Julius Härtl <jus@bitgrid.net>
 *
 * @license GNU AGPL version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 *
 */

declare(strict_types=1);

namespace OCA\NmcSpica\Service;

use OCA\NmcSpica\AppInfo\Application;
use OCA\NmcSpica\Model\Token;
use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Db\ProviderMapper;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use Psr\Log\LoggerInterface;

class TokenService {

	private const int INVALIDATE_DISCOVERY_CACHE_AFTER_SECONDS = 3600;

	private const string SESSION_TOKEN_KEY = 'nmcuser-token';

	/** @var ISession */
	private $session;
	/** @var IClient */
	private $client;
	/** @var IURLGenerator */
	private $urlGenerator;
	/** @var IUserSession */
	private $userSession;
	/** @var IRequest */
	private $request;
	/** @var LoggerInterface */
	private $logger;
	/** @var ICache */
	private $cache;
	/** @var IAppConfig */
	private $config;

	private ICrypto $crypto;
	private ProviderMapper $providerMapper;

	/** @psalm-api */
	public function __construct(ISession $session, IClientService $client, IURLGenerator $urlGenerator, IUserSession $userSession, IRequest $request, LoggerInterface $logger, ICacheFactory $cacheFactory, IAppConfig $config, ICrypto $crypto, ProviderMapper $providerMapper) {
		$this->session = $session;
		$this->client = $client->newClient();
		$this->urlGenerator = $urlGenerator;
		$this->userSession = $userSession;
		$this->request = $request;
		$this->logger = $logger;
		$this->cache = $cacheFactory->createDistributed('nmc_spica');
		$this->config = $config;
		$this->crypto = $crypto;
		$this->providerMapper = $providerMapper;
	}

	public function storeToken(array $tokenData): Token {
		$token = new Token($tokenData);
		$this->session->set(self::SESSION_TOKEN_KEY, json_encode($token, JSON_THROW_ON_ERROR));
		return $token;
	}

	public function getUserDebugToken(): string {
		return $this->config->getValueString(Application::APP_ID, 'spica-usertoken', '');
	}

	public function getToken(bool $refresh = true): ?Token {
		$sessionData = $this->session->get(self::SESSION_TOKEN_KEY);

		if ($sessionData === null || $sessionData === '' || $sessionData === false) {
			return null;
		}

		try {
			if (!is_string($sessionData)) {
				throw new \UnexpectedValueException('Invalid SPICA session data');
			}

			$tokenData = json_decode(
				$sessionData,
				true,
				512,
				JSON_THROW_ON_ERROR
			);

			if (!is_array($tokenData)) {
				throw new \UnexpectedValueException('Invalid SPICA session token');
			}

			$token = new Token($tokenData);
		} catch (\JsonException|\UnexpectedValueException $e) {
			$this->session->remove(self::SESSION_TOKEN_KEY);

			$this->logger->warning(
				'Discarding invalid SPICA session token',
				['exceptionType' => get_class($e)]
			);

			return null;
		}

		if ($token->isExpired()) {
			return $token;
		}

		if ($refresh && $token->isExpiring()) {
			$token = $this->refresh($token);
		}
		return $token;
	}

	public function refresh(Token $token): Token {
		$providerId = $token->getProviderId();
		$refreshToken = $token->getRefreshToken();

		if ($providerId === null || $refreshToken === null || $refreshToken === '') {
			return $token;
		}

		try {
			$oidcProvider = $this->providerMapper->getProvider($providerId);
			$discovery = $this->obtainDiscovery($oidcProvider);

			$clientSecret = $oidcProvider->getClientSecret();
			if ($clientSecret !== '') {
				$clientSecret = $this->crypto->decrypt($clientSecret);
			}

			$result = $this->client->post(
				$discovery['token_endpoint'],
				[
					'body' => [
						'client_id' => $oidcProvider->getClientId(),
						'client_secret' => $clientSecret,
						'grant_type' => 'refresh_token',
						'refresh_token' => $refreshToken,
						'scope' => 'spica',
					],
				]
			);

			$responseBody = $result->getBody();

			if (!is_string($responseBody)) {
				throw new \UnexpectedValueException('Invalid SPICA token response body');
			}

			$tokenData = json_decode(
				$responseBody,
				true,
				512,
				JSON_THROW_ON_ERROR
			);

			if (!is_array($tokenData)) {
				throw new \UnexpectedValueException('Invalid SPICA token response');
			}

			if (!isset($tokenData['refresh_token']) || $tokenData['refresh_token'] === '') {
				$tokenData['refresh_token'] = $refreshToken;
			}

			$tokenData['provider_id'] = $providerId;
			unset($tokenData['created_at']);

			return $this->storeToken($tokenData);
		} catch (\Exception $e) {
			$this->logger->error('Failed to refresh spica scope token', ['exceptionType' => get_class($e)]);
			// Failed to refresh, return old token which will be retried or otherwise timeout if expired
			return $token;
		}
	}

	public function obtainDiscovery(Provider $provider): array {
		$cacheKey = 'discovery-' . $provider->getId();
		$cachedDiscovery = $this->cache->get($cacheKey);
		$cacheMiss = $cachedDiscovery === null;

		if ($cacheMiss) {
			$url = $provider->getDiscoveryEndpoint();

			if ($url === null || trim($url) === '') {
				throw new \UnexpectedValueException('Missing OIDC discovery endpoint');
			}

			$this->logger->debug('Obtaining SPICA OIDC discovery document');

			$response = $this->client->get($url);
			$cachedDiscovery = $response->getBody();
		}

		if (!is_string($cachedDiscovery)) {
			throw new \UnexpectedValueException('Invalid OIDC discovery response body');
		}

		$discovery = json_decode(
			$cachedDiscovery,
			true,
			512,
			JSON_THROW_ON_ERROR
		);

		if (!is_array($discovery)
			|| !is_string($discovery['token_endpoint'] ?? null)
			|| trim($discovery['token_endpoint']) === '') {
			throw new \UnexpectedValueException('Missing OIDC token endpoint');
		}

		if ($cacheMiss) {
			$this->cache->set(
				$cacheKey,
				$cachedDiscovery,
				self::INVALIDATE_DISCOVERY_CACHE_AFTER_SECONDS
			);
		}

		return $discovery;
	}

	public function reauthenticate(): void {
		$token = $this->getToken(false);
		$providerId = $token?->getProviderId();
		if ($providerId === null) {
			return;
		}

		// Logout the user and redirect to the oidc login flow to gather a fresh token
		$this->userSession->logout();
		$redirectUrl = $this->urlGenerator->getAbsoluteURL('/index.php/apps/user_oidc/login/' . $providerId)
			. '?redirectUrl=' . urlencode($this->request->getRequestUri());
		header('Location: ' . $redirectUrl);
		exit();
	}
}
