<?php

declare(strict_types=1);

/**
 * @copyright Copyright (c) 2023 T-Systems International
 *
 * @author M. Mura <mauro-efisio.mura@t-systems.com>
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\NmcSpica\Listener;

use OCA\NmcSpica\AppInfo\Application;
use OCA\NmcSpica\Service\SpicaMailService;
use OCP\AppFramework\Http\Events\BeforeTemplateRenderedEvent;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IAppConfig;
use OCP\Util;

/** @implements IEventListener<BeforeTemplateRenderedEvent> */
class BeforeTemplateRenderedListener implements IEventListener {
	/** @psalm-api */
	public function __construct(
		private IAppConfig $config,
		private IInitialState $initialState,
		private SpicaMailService $spicaMailService,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof BeforeTemplateRenderedEvent) {
			return;
		}

		if (!$event->isLoggedIn()
			|| $event->getResponse()->getRenderAs() !== TemplateResponse::RENDER_AS_USER) {
			return;
		}

		$this->initialState->provideLazyInitialState(
			'unread-counter',
			fn (): int => $this->spicaMailService->getUnreadCounter(),
		);

		$this->initialState->provideLazyInitialState(
			'mail-url',
			fn (): string => $this->config->getValueString(
				Application::APP_ID,
				Application::APP_CONFIG_WEBMAIL_URL,
				'',
			),
		);

		Util::addScript(Application::APP_ID, 'nmc_spica');
		Util::addStyle(Application::APP_ID, 'nmc_spica');
	}
}
