<?php

declare(strict_types=1);

/**
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

$appRoot = dirname(__DIR__);
$serverRoot = getenv('NEXTCLOUD_SERVER_ROOT') ?: dirname($appRoot, 2);

require_once $appRoot . '/vendor/autoload.php';

if (!is_file($serverRoot . '/lib/public/IConfig.php')) {
	throw new RuntimeException(
		'Nextcloud server installation not found at: ' . $serverRoot,
	);
}

$userOidcRoot = null;

$userOidcCandidates = [
	getenv('USER_OIDC_ROOT') ?: null,
	dirname($appRoot) . '/user_oidc',
	$serverRoot . '/customapps/user_oidc',
	$serverRoot . '/apps/user_oidc',
];

foreach ($userOidcCandidates as $candidate) {
	if (
		$candidate !== null
		&& is_file($candidate . '/lib/Db/Provider.php')
		&& is_file($candidate . '/lib/Event/TokenObtainedEvent.php')
	) {
		$userOidcRoot = $candidate;
		break;
	}
}

if ($userOidcRoot === null) {
	throw new RuntimeException(
		'User OIDC app not found. '
		. 'Set USER_OIDC_ROOT to the app directory.',
	);
}

spl_autoload_register(
	static function (string $class) use (
		$appRoot,
		$serverRoot,
		$userOidcRoot,
	): void {
		$prefixes = [
			'OCA\\NmcSpica\\' => $appRoot . '/lib/',
			'OCA\\UserOIDC\\' => $userOidcRoot . '/lib/',
			'OCP\\' => $serverRoot . '/lib/public/',
			'OC\\' => $serverRoot . '/lib/private/',
		];

		foreach ($prefixes as $prefix => $directory) {
			if (!str_starts_with($class, $prefix)) {
				continue;
			}

			$relativeClass = substr($class, strlen($prefix));
			$file = $directory
				. str_replace('\\', '/', $relativeClass)
				. '.php';

			if (is_file($file)) {
				require_once $file;
			}

			return;
		}
	},
	true,
	true,
);
