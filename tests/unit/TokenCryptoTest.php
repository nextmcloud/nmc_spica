<?php

declare(strict_types=1);

namespace OCA\NmcSpica\Tests\Unit;

use OCA\NmcSpica\Listener\TokenObtainedEventListener;
use OCA\NmcSpica\Model\Token;
use OCA\NmcSpica\Service\SpicaMailService;
use OCA\NmcSpica\Service\TokenService;
use OCA\UserOIDC\Db\Provider;
use OCA\UserOIDC\Event\TokenObtainedEvent;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Security\ICrypto;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TokenCryptoTest extends TestCase {
	private SpicaMailService&MockObject $mailService;
	private TokenService&MockObject $tokenService;
	private IClient&MockObject $client;
	private ICrypto&MockObject $crypto;
	private LoggerInterface&MockObject $logger;

	private Provider $provider;
	private TokenObtainedEventListener $listener;

	protected function setUp(): void {
		parent::setUp();

		$this->tokenService = $this->createMock(TokenService::class);
		$this->mailService = $this->createMock(SpicaMailService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->crypto = $this->createMock(ICrypto::class);
		$this->client = $this->createMock(IClient::class);

		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);

		$this->provider = new Provider();
		$this->provider->setId(42);
		$this->provider->setClientId('test-client');
		$this->provider->setClientSecret('encrypted-secret');

		$this->listener = new TokenObtainedEventListener(
			$clientService,
			$this->tokenService,
			$this->mailService,
			$this->logger,
			$this->crypto,
		);
	}

	private function createEvent(array $token): TokenObtainedEvent {
		return new TokenObtainedEvent(
			$token,
			$this->provider,
			['token_endpoint' => 'https://oidc.example.test/token'],
		);
	}

	public function testClientSecretIsDecrypted(): void {
		$this->crypto->expects(self::once())
			->method('decrypt')
			->with('encrypted-secret')
			->willReturn('decrypted-secret');

		$tokenData = [
			'access_token' => 'spica-access-token',
			'refresh_token' => 'spica-refresh-token',
			'expires_in' => 3600,
		];

		$response = $this->createMock(IResponse::class);
		$response->method('getBody')
			->willReturn(json_encode($tokenData, JSON_THROW_ON_ERROR));

		$this->client->expects(self::once())
			->method('post')
			->with(
				'https://oidc.example.test/token',
				[
					'body' => [
						'client_id' => 'test-client',
						'client_secret' => 'decrypted-secret',
						'grant_type' => 'refresh_token',
						'refresh_token' => 'login-refresh-token',
						'scope' => 'spica',
					],
				],
			)
			->willReturn($response);

		$expectedData = array_merge($tokenData, ['provider_id' => 42]);

		$this->tokenService->expects(self::once())
			->method('storeToken')
			->with($expectedData)
			->willReturn(new Token($expectedData));

		$this->mailService->expects(self::once())
			->method('resetCache');

		$this->mailService->expects(self::once())
			->method('fetchUnreadCounter');

		$this->logger->expects(self::never())
			->method('error');

		$this->listener->handle(
			$this->createEvent([
				'refresh_token' => 'login-refresh-token',
				'access_token' => 'login-access-token',
			]),
		);
	}

	public function testNoRefreshToken(): void {
		$this->crypto->expects(self::never())->method('decrypt');
		$this->client->expects(self::never())->method('post');
		$this->tokenService->expects(self::never())->method('storeToken');
		$this->mailService->expects(self::never())->method('resetCache');
		$this->mailService->expects(self::never())->method('fetchUnreadCounter');
		$this->logger->expects(self::never())->method('error');

		$this->listener->handle(
			$this->createEvent([
				'access_token' => 'login-access-token',
			]),
		);
	}

	public function testTokenServiceErrorDoesNotInterruptLogin(): void {
		$this->crypto->method('decrypt')
			->willReturn('decrypted-secret');

		$this->client->expects(self::once())
			->method('post')
			->willThrowException(new \TypeError('Test error'));

		$this->tokenService->expects(self::never())->method('storeToken');
		$this->mailService->expects(self::never())->method('resetCache');
		$this->mailService->expects(self::never())->method('fetchUnreadCounter');

		$this->logger->expects(self::once())
			->method('error')
			->with(self::stringContains('oidc token'));

		$this->listener->handle(
			$this->createEvent([
				'refresh_token' => 'login-refresh-token',
			]),
		);
	}

	/**
	 * @dataProvider invalidLoginResponseProvider
	 */
	public function testInvalidLoginResponseDoesNotInterruptLogin(
		?string $body,
		bool $reachesStorage,
	): void {
		$this->crypto->method('decrypt')
			->willReturn('decrypted-secret');

		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);

		$this->client->expects(self::once())
			->method('post')
			->willReturn($response);

		$this->tokenService
			->expects($reachesStorage ? self::once() : self::never())
			->method('storeToken')
			->willReturnCallback(
				static fn (array $tokenData): Token => new Token($tokenData),
			);

		$this->mailService->expects(self::never())
			->method('resetCache');

		$this->mailService->expects(self::never())
			->method('fetchUnreadCounter');

		$this->logger->expects(self::once())
			->method('error')
			->with(self::stringContains('oidc token'));

		$this->listener->handle(
			$this->createEvent([
				'refresh_token' => 'login-refresh-token',
			]),
		);
	}

	public static function invalidLoginResponseProvider(): array {
		return [
			'missing response body' => [null, false],
			'invalid JSON' => ['not-json', false],
			'JSON null' => ['null', false],
			'missing expiration' => [
				'{"access_token":"test-token"}',
				true,
			],
			'invalid access token' => [
				'{"access_token":[],"expires_in":3600}',
				true,
			],
			'invalid refresh token' => [
				'{"access_token":"test-token","expires_in":3600,"refresh_token":42}',
				true,
			],
		];
	}
}
