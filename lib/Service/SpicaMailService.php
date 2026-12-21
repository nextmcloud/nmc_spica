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

use Exception;
use OCA\NmcSpica\AppInfo\Application;
use OCP\Config\IUserConfig;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

class SpicaMailService extends SpicaBaseService {

	/** @var IAppConfig */
	private $config;
	/** @var IClientService */
	private $clientService;
	/** @var LoggerInterface */
	private $logger;
	/** @var ICache */
	private $cache;
	/** @var string|null */
	private $userId;

	/** @psalm-api */
	public function __construct(
		IAppConfig $config,
		IClientService $clientService,
		LoggerInterface $logger,
		TokenService $tokenService,
		ICacheFactory $cacheFactory,
		?string $userId,
		private IUserConfig $userConfig,
	) {
		parent::__construct($config, $logger, $tokenService, $userId);
		$this->config = $config;
		$this->clientService = $clientService;
		$this->logger = $logger;
		$this->cache = $cacheFactory->createDistributed(Application::APP_ID . '_unread');
		$this->userId = $userId;
	}

	public function fetchUnreadCounter(): void {
		if ($this->userId === null || $this->userId === '') {
			return;
		}

		if (!$this->checkSetup()) {
			return;
		}

		$cachedUnreadCount = $this->cache->get($this->userId);
		if ($cachedUnreadCount !== null) {
			return;
		}

		$unreadUrl = $this->getSpicaBaseUrl('/rest/messaging/v1/emails/inbox/unread/count');
		try {
			$client = $this->clientService->newClient();
			$response = $client->get($unreadUrl, array_merge($this->getSpicaOptions(), [ 'timeout' => 5 ]));
			$responseBody = $response->getBody();

			if (!is_string($responseBody)) {
				throw new Exception('Invalid SPICA unread counter response body');
			}

			$result = json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR);

			if (!is_array($result) || !isset($result['count'])) {
				throw new Exception('Missing SPICA unread email count');
			}

			$rawCount = $result['count'];

			if (!is_int($rawCount) && !is_string($rawCount)) {
				throw new Exception('Invalid SPICA unread email count');
			}

			$count = filter_var(
				$rawCount,
				FILTER_VALIDATE_INT,
				['options' => ['min_range' => 0]]
			);

			if ($count === false) {
				throw new Exception('Invalid SPICA unread email count');
			}

			$this->setUnreadCounter($count);

		} catch (Exception $e) {
			$this->logger->error('Failed to fetch unread email counter for user ' . $this->userId, ['exceptionType' => get_class($e)]);
			$this->setUnreadCounter(0);
		}
	}

	public function getUnreadCounter(): int {
		if ($this->userId === null || $this->userId === '') {
			return 0;
		}

		if (!$this->checkSetup()) {
			return 0;
		}
		$this->fetchUnreadCounter();
		return (int)$this->userConfig->getValueString($this->userId, Application::APP_ID, Application::USER_CONFIG_KEY_UNREAD_COUNT, '0');
	}

	public function setUnreadCounter(int $counter): void {
		if ($this->userId === null || $this->userId === '') {
			return;
		}

		$this->cache->set($this->userId, $counter,
			(int)$this->config->getValueString(Application::APP_ID, Application::APP_CONFIG_CACHE_TTL_MAIL, (string)Application::APP_CONFIG_CACHE_TTL_MAIL_DEFAULT)
		);
		$this->userConfig->setValueString($this->userId, Application::APP_ID, Application::USER_CONFIG_KEY_UNREAD_COUNT, (string)$counter);
	}

	public function resetCache(): void {
		if ($this->userId === null || $this->userId === '') {
			return;
		}

		$this->cache->remove($this->userId);
	}
}
