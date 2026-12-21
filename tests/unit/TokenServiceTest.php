<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NmcSpica\Tests\Unit;

use OCA\NmcSpica\Model\Token;
use OCA\NmcSpica\Service\TokenService;
use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Db\ProviderMapper;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TokenServiceTest extends TestCase {
	private TokenService $service;
	private Provider $provider;

	private ISession&MockObject $session;
	private IClient&MockObject $client;
	private ICrypto&MockObject $crypto;
	private ICache&MockObject $cache;
	private ProviderMapper&MockObject $providerMapper;
	private LoggerInterface&MockObject $logger;

	protected function setUp(): void {
		parent::setUp();

		$this->session = $this->createMock(ISession::class);
		$this->client = $this->createMock(IClient::class);
		$this->crypto = $this->createMock(ICrypto::class);
		$this->cache = $this->createMock(ICache::class);
		$this->providerMapper = $this->createMock(ProviderMapper::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->cache);

		$this->provider = new Provider();
		$this->provider->setId(42);
		$this->provider->setClientId('test-client');
		$this->provider->setClientSecret('encrypted-secret');
		$this->provider->setDiscoveryEndpoint(
			'https://oidc.example.test/discovery',
		);

		$this->service = new TokenService(
			$this->session,
			$clientService,
			$this->createMock(IURLGenerator::class),
			$this->createMock(IUserSession::class),
			$this->createMock(IRequest::class),
			$this->logger,
			$cacheFactory,
			$this->createMock(IConfig::class),
			$this->crypto,
			$this->providerMapper,
		);
	}

	private function createToken(
		?string $refreshToken = 'old-refresh-token',
		?int $providerId = 42,
	): Token {
		return new Token([
			'access_token' => 'old-access-token',
			'refresh_token' => $refreshToken,
			'expires_in' => 3600,
			'provider_id' => $providerId,
		]);
	}

	private function expectProvider(): void {
		$this->providerMapper->expects(self::once())
			->method('getProvider')
			->with(42)
			->willReturn($this->provider);
	}

	private function expectCachedDiscovery(): void {
		$this->cache->expects(self::once())
			->method('get')
			->with('discovery-42')
			->willReturn(json_encode([
				'token_endpoint' => 'https://oidc.example.test/token',
			], JSON_THROW_ON_ERROR));
	}

	private function expectDecryption(): void {
		$this->crypto->expects(self::once())
			->method('decrypt')
			->with('encrypted-secret')
			->willReturn('decrypted-secret');
	}

	/**
	 * @dataProvider refreshResponseProvider
	 */
	public function testSuccessfulRefresh(
		array $responseData,
		string $expectedRefreshToken,
	): void {
		$this->expectProvider();
		$this->expectCachedDiscovery();
		$this->expectDecryption();

		$response = $this->createMock(IResponse::class);
		$response->method('getBody')
			->willReturn(json_encode($responseData, JSON_THROW_ON_ERROR));

		$this->client->expects(self::once())
			->method('post')
			->with(
				'https://oidc.example.test/token',
				[
					'body' => [
						'client_id' => 'test-client',
						'client_secret' => 'decrypted-secret',
						'grant_type' => 'refresh_token',
						'refresh_token' => 'old-refresh-token',
						'scope' => 'spica',
					],
				],
			)
			->willReturn($response);

		$this->session->expects(self::once())
			->method('set')
			->with(
				'nmcuser-token',
				self::callback(
					static function (string $serialized) use (
						$expectedRefreshToken,
					): bool {
						$data = json_decode(
							$serialized,
							true,
							512,
							JSON_THROW_ON_ERROR,
						);

						return $data['access_token'] === 'new-access-token'
							&& $data['refresh_token'] === $expectedRefreshToken
							&& $data['provider_id'] === 42;
					},
				),
			);

		$this->logger->expects(self::never())->method('error');

		$token = $this->service->refresh($this->createToken());

		self::assertSame('new-access-token', $token->getAccessToken());
		self::assertSame($expectedRefreshToken, $token->getRefreshToken());
		self::assertSame(42, $token->getProviderId());
		self::assertSame(3600, $token->getExpiresIn());
	}

	public static function refreshResponseProvider(): array {
		return [
			'rotated refresh token' => [
				[
					'access_token' => 'new-access-token',
					'refresh_token' => 'new-refresh-token',
					'expires_in' => 3600,
				],
				'new-refresh-token',
			],
			'no new refresh token' => [
				[
					'access_token' => 'new-access-token',
					'expires_in' => 3600,
				],
				'old-refresh-token',
			],
		];
	}

	/**
	 * @dataProvider missingDataProvider
	 */
	public function testMissingRefreshData(
		?string $refreshToken,
		?int $providerId,
	): void {
		$this->providerMapper->expects(self::never())->method('getProvider');
		$this->crypto->expects(self::never())->method('decrypt');
		$this->client->expects(self::never())->method('post');
		$this->session->expects(self::never())->method('set');

		$token = $this->createToken($refreshToken, $providerId);

		self::assertSame($token, $this->service->refresh($token));
	}

	public static function missingDataProvider(): array {
		return [
			'missing refresh token' => [null, 42],
			'empty refresh token' => ['', 42],
			'missing provider' => ['old-refresh-token', null],
		];
	}

	public function testProviderLookupFailure(): void {
		$this->providerMapper->expects(self::once())
			->method('getProvider')
			->willThrowException(new \RuntimeException('Provider unavailable'));

		$this->assertRefreshFailure();
	}

	public function testDiscoveryFailure(): void {
		$this->expectProvider();

		$this->cache->method('get')->willReturn(null);

		$this->client->expects(self::once())
			->method('get')
			->willThrowException(new \RuntimeException('Discovery unavailable'));

		$this->assertRefreshFailure();
	}

	public function testDecryptionFailure(): void {
		$this->expectProvider();
		$this->expectCachedDiscovery();

		$this->crypto->expects(self::once())
			->method('decrypt')
			->willThrowException(new \RuntimeException('Decryption failed'));

		$this->assertRefreshFailure();
	}

	public function testHttpFailure(): void {
		$this->expectProvider();
		$this->expectCachedDiscovery();
		$this->expectDecryption();

		$this->client->expects(self::once())
			->method('post')
			->willThrowException(new \RuntimeException('HTTP request failed'));

		$this->assertRefreshFailure();
	}

	/**
	 * @dataProvider invalidResponseProvider
	 */
	public function testInvalidTokenResponse(string $responseBody): void {
		$this->expectProvider();
		$this->expectCachedDiscovery();
		$this->expectDecryption();

		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($responseBody);

		$this->client->expects(self::once())
			->method('post')
			->willReturn($response);

		$this->assertRefreshFailure();
	}

	public static function invalidResponseProvider(): array {
		return [
			'invalid JSON' => ['not-json'],
			'missing access token' => ['{"expires_in":3600}'],
			'empty access token' => ['{"access_token":"","expires_in":3600}'],
			'missing expiration' => ['{"access_token":"new-token"}'],
		];
	}

	private function assertRefreshFailure(): void {
		$this->session->expects(self::never())->method('set');

		$this->logger->expects(self::once())
			->method('error')
			->with('Failed to refresh spica scope token');

		$token = $this->createToken();

		self::assertSame($token, $this->service->refresh($token));
	}
}
