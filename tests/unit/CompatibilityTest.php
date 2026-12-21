<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NmcSpica\Tests\Unit;

use OCA\NmcSpica\AppInfo\Application;
use OCA\NmcSpica\Controller\PageController;
use OCA\NmcSpica\Listener\BeforeTemplateRenderedListener;
use OCA\NmcSpica\Listener\TokenObtainedEventListener;
use OCA\NmcSpica\Model\Token;
use OCA\NmcSpica\Service\SpicaBaseService;
use OCA\NmcSpica\Service\SpicaContactsService;
use OCA\NmcSpica\Service\SpicaMailService;
use OCA\NmcSpica\Service\TokenService;
use OCA\NmcSpica\ServiceException;
use OCA\NmcSpica\SpicaAddressBook;
use PHPUnit\Framework\TestCase;

class CompatibilityTest extends TestCase {
	/**
	 * @dataProvider classProvider
	 */
	public function testClassCanBeLoaded(string $class): void {
		self::assertTrue(class_exists($class));
	}

	public static function classProvider(): array {
		return [
			[Application::class],
			[PageController::class],
			[BeforeTemplateRenderedListener::class],
			[TokenObtainedEventListener::class],
			[Token::class],
			[SpicaBaseService::class],
			[SpicaContactsService::class],
			[SpicaMailService::class],
			[TokenService::class],
			[ServiceException::class],
			[SpicaAddressBook::class],
		];
	}
}
