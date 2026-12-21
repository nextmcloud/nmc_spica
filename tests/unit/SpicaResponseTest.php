<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NmcSpica\Tests\Unit;

use OCA\NmcSpica\AppInfo\Application;
use OCA\NmcSpica\Model\Token;
use OCA\NmcSpica\Service\SpicaContactsService;
use OCA\NmcSpica\Service\SpicaMailService;
use OCA\NmcSpica\Service\TokenService;
use OCA\NmcSpica\ServiceException;
use OCA\NmcSpica\SpicaAddressBook;
use OCP\Config\IUserConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class SpicaResponseTest extends TestCase {
	private function createAppConfig(): IAppConfig {
		$config = $this->createMock(IAppConfig::class);

		$config->method('getValueString')
			->willReturnCallback(
				static function (
					string $app,
					string $key,
					string $default = '',
				): string {
					return match ($key) {
						Application::APP_CONFIG_SPICA_URL
							=> 'https://spica.example.test',
						Application::APP_CONFIG_SPICA_APPID
							=> 'test-app',
						Application::APP_CONFIG_SPICA_APPSECRET
							=> 'test-secret',
						default => $default,
					};
				},
			);

		return $config;
	}

	private function createTokenService(): TokenService {
		$service = $this->createMock(TokenService::class);

		$service->method('getToken')
			->willReturn(new Token([
				'access_token' => 'test-access-token',
				'expires_in' => 3600,
			]));

		return $service;
	}

	private function createClientService(
		?string $body,
		string $urlPrefix,
	): IClientService {
		$response = $this->createMock(IResponse::class);
		$response->method('getBody')->willReturn($body);

		$client = $this->createMock(IClient::class);

		$client->expects(self::once())
			->method('get')
			->with(
				self::stringStartsWith($urlPrefix),
				self::callback(
					static function (array $options): bool {
						return $options['headers']['X-UserToken']
							=== 'test-access-token'
							&& $options['auth'] === [
								'test-app',
								'test-secret',
							];
					},
				),
			)
			->willReturn($response);

		$clientService = $this->createMock(IClientService::class);

		$clientService->method('newClient')
			->willReturn($client);

		return $clientService;
	}

	/**
	 * @dataProvider unreadCounterProvider
	 */
	public function testUnreadCounterResponse(
		?string $body,
		int $expectedCount,
		bool $invalid,
	): void {
		$config = $this->createAppConfig();

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);

		$cache->expects(self::once())
			->method('set')
			->with(
				'test-user',
				$expectedCount,
				Application::APP_CONFIG_CACHE_TTL_MAIL_DEFAULT,
			);

		$cacheFactory = $this->createMock(ICacheFactory::class);

		$cacheFactory->method('createDistributed')
			->willReturn($cache);

		$userConfig = $this->createMock(IUserConfig::class);

		$userConfig->expects(self::once())
			->method('setValueString')
			->with(
				'test-user',
				Application::APP_ID,
				Application::USER_CONFIG_KEY_UNREAD_COUNT,
				(string)$expectedCount,
			)
			->willReturn(true);

		$logger = $this->createMock(LoggerInterface::class);

		$logger->expects($invalid ? self::once() : self::never())
			->method('error');

		$service = new SpicaMailService(
			$config,
			$this->createClientService(
				$body,
				'https://spica.example.test/rest/messaging/v1/emails/inbox/unread/count',
			),
			$logger,
			$this->createTokenService(),
			$cacheFactory,
			'test-user',
			$userConfig,
		);

		$service->fetchUnreadCounter();
	}

	public static function unreadCounterProvider(): array {
		return [
			'positive integer' => ['{"count":5}', 5, false],
			'numeric string' => ['{"count":"7"}', 7, false],
			'zero' => ['{"count":0}', 0, false],
			'negative integer' => ['{"count":-1}', 0, true],
			'boolean count' => ['{"count":true}', 0, true],
			'fractional count' => ['{"count":1.5}', 0, true],
			'invalid string' => ['{"count":"invalid"}', 0, true],
			'missing count' => ['{}', 0, true],
			'null count' => ['{"count":null}', 0, true],
			'invalid JSON' => ['not-json', 0, true],
			'missing response body' => [null, 0, true],
		];
	}

	public function testValidContactsResponse(): void {
		$expected = [
			'contacts' => [
				[
					'first' => 'Ada',
					'last' => 'Lovelace',
					'emails' => [
						['email' => 'ada@example.test'],
					],
				],
			],
		];

		$service = new SpicaContactsService(
			$this->createAppConfig(),
			$this->createTokenService(),
			$this->createClientService(
				json_encode($expected, JSON_THROW_ON_ERROR),
				'https://spica.example.test/rest/contacts/v1/query?',
			),
			$this->createMock(LoggerInterface::class),
			'test-user',
		);

		self::assertSame(
			$expected,
			$service->search('Ada', ['limit' => 10]),
		);
	}

	/**
	 * @dataProvider invalidContactsResponseProvider
	 */
	public function testInvalidContactsResponse(?string $body): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())->method('error');

		$service = new SpicaContactsService(
			$this->createAppConfig(),
			$this->createTokenService(),
			$this->createClientService(
				$body,
				'https://spica.example.test/rest/contacts/v1/query?',
			),
			$logger,
			'test-user',
		);

		$this->expectException(ServiceException::class);

		$service->search('Ada', []);
	}

	public static function invalidContactsResponseProvider(): array {
		return [
			'missing response body' => [null],
			'invalid JSON' => ['not-json'],
			'JSON null' => ['null'],
			'JSON integer' => ['42'],
			'JSON string' => ['"invalid"'],
		];
	}

	public function testAddressBookMapsValidContacts(): void {
		$contactsService = $this->createMock(SpicaContactsService::class);

		$contactsService->expects(self::once())
			->method('search')
			->with('test', [])
			->willReturn([
				'contacts' => [
					[
						'first' => 'Ada',
						'last' => 'Lovelace',
						'emails' => [
							['email' => 'ada@example.test'],
							['email' => 'ada2@example.test'],
							['email' => null],
							['invalid' => true],
						],
					],
					[
						'first' => 'Grace',
						'last' => 'Hopper',
					],
					null,
					'invalid contact',
					[
						'first' => [],
						'last' => 'Invalid',
					],
					[
						'first' => 'Invalid',
						'emails' => 'invalid',
					],
				],
			]);

		$expected = [
			[
				'UID' => 'ada@example.test',
				'FN' => 'Ada Lovelace',
				'EMAIL' => 'ada@example.test',
			],
			[
				'UID' => 'ada2@example.test',
				'FN' => 'Ada Lovelace',
				'EMAIL' => 'ada2@example.test',
			],
			[
				'UID' => 'Grace Hopper',
				'FN' => 'Grace Hopper',
				'EMAIL' => '',
			],
		];

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);

		$cache->expects(self::once())
			->method('set')
			->with(
				self::isType('string'),
				$expected,
				Application::APP_CONFIG_CACHE_TTL_CONTACTS_DEFAULT,
			);

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$addressBook = new SpicaAddressBook(
			$this->createAppConfig(),
			$cacheFactory,
			$contactsService,
			'test-user',
		);

		self::assertSame(
			$expected,
			$addressBook->search('test', ['FN', 'EMAIL'], []),
		);
	}

	public function testAddressBookHandlesServiceFailure(): void {
		$contactsService = $this->createMock(SpicaContactsService::class);

		$contactsService->method('search')
			->willThrowException(new ServiceException('Test failure'));

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturn(null);
		$cache->expects(self::never())->method('set');

		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($cache);

		$addressBook = new SpicaAddressBook(
			$this->createAppConfig(),
			$cacheFactory,
			$contactsService,
			'test-user',
		);

		self::assertSame(
			[],
			$addressBook->search('test', ['FN'], []),
		);
	}
}
