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

namespace OCA\NmcSpica\AppInfo;

use OCA\NmcSpica\Listener\BeforeTemplateRenderedListener;
use OCA\NmcSpica\Listener\TokenObtainedEventListener;
use OCA\NmcSpica\Service\TokenService;
use OCA\NmcSpica\SpicaAddressBook;
use OCA\UserOIDC\Event\TokenObtainedEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\Contacts\IManager;

class Application extends App implements IBootstrap {
	public const string APP_ID = 'nmc_spica';

	public const string USER_CONFIG_KEY_UNREAD_COUNT = 'unread-count';

	public const string APP_CONFIG_WEBMAIL_URL = 'webmail-url';
	public const string APP_CONFIG_SPICA_URL = 'spica-baseurl';
	public const string APP_CONFIG_SPICA_APPID = 'spica-appid';
	public const string APP_CONFIG_SPICA_APPSECRET = 'spica-appsecret';

	public const string APP_CONFIG_CACHE_TTL_MAIL = 'cache-ttl-mail';
	public const int APP_CONFIG_CACHE_TTL_MAIL_DEFAULT = 60;
	public const string APP_CONFIG_CACHE_TTL_CONTACTS = 'cache-ttl-contacts';
	public const int APP_CONFIG_CACHE_TTL_CONTACTS_DEFAULT = 600;

	/** @psalm-api */
	public function __construct() {
		parent::__construct(self::APP_ID, []);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(TokenObtainedEvent::class, TokenObtainedEventListener::class);
		$context->registerEventListener(BeforeTemplateRenderedEvent::class, BeforeTemplateRenderedListener::class);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
		$context->injectFn(function (
			TokenService $tokenService,
			IManager $contactsManager,
			SpicaAddressBook $spicaAddressBook,
			?string $userId,
		) {

			if ($userId === null || $userId === '') {
				return;
			}

			$token = $tokenService->getToken();
			if ($token === null && $tokenService->getUserDebugToken() === '') {
				return;
			}

			$contactsManager->registerAddressBook($spicaAddressBook);

			if ($token !== null && $token->isExpired()) {
				$tokenService->reauthenticate();
			}
		});
	}
}
