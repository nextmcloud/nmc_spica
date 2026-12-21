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

namespace OCA\NmcSpica\Model;

use JsonSerializable;

class Token implements JsonSerializable {

	/** @var string|null */
	private ?string $idToken;

	/** @var string */
	private string $accessToken;

	/** @var int */
	private int $expiresIn;

	/** @var string|null */
	private ?string $refreshToken;

	/** @var int */
	private int $createdAt;

	/** @var int|null */
	private ?int $providerId;

	public function __construct(array $tokenData) {
		$accessToken = $tokenData['access_token'] ?? null;
		$expiration = $tokenData['expires_in'] ?? null;
		$idToken = $tokenData['id_token'] ?? null;
		$refreshToken = $tokenData['refresh_token'] ?? null;
		$createdAt = $tokenData['created_at'] ?? time();
		$providerId = $tokenData['provider_id'] ?? null;

		if (!is_string($accessToken) || trim($accessToken) === '') {
			throw new \UnexpectedValueException('Invalid SPICA access token');
		}

		if (!is_int($expiration) && !is_string($expiration)) {
			throw new \UnexpectedValueException('Invalid SPICA token expiration');
		}

		$expiresIn = filter_var(
			$expiration,
			FILTER_VALIDATE_INT,
			['options' => ['min_range' => 0]]
		);

		if ($expiresIn === false) {
			throw new \UnexpectedValueException('Invalid SPICA token expiration');
		}

		if ($idToken !== null && !is_string($idToken)) {
			throw new \UnexpectedValueException('Invalid SPICA ID token');
		}

		if ($refreshToken !== null && !is_string($refreshToken)) {
			throw new \UnexpectedValueException('Invalid SPICA refresh token');
		}

		if (!is_int($createdAt) || $createdAt < 0) {
			throw new \UnexpectedValueException('Invalid SPICA token creation time');
		}

		if ($providerId !== null && (!is_int($providerId) || $providerId < 1)) {
			throw new \UnexpectedValueException('Invalid SPICA provider ID');
		}

		$this->accessToken = $accessToken;
		$this->expiresIn = $expiresIn;
		$this->idToken = $idToken;
		$this->refreshToken = $refreshToken;
		$this->createdAt = $createdAt;
		$this->providerId = $providerId;
	}

	public function getAccessToken(): string {
		return $this->accessToken;
	}

	public function getRefreshToken(): ?string {
		return $this->refreshToken;
	}

	public function getProviderId(): ?int {
		return $this->providerId;
	}

	public function isExpired(): bool {
		return time() > ($this->createdAt + $this->expiresIn);
	}

	public function isExpiring(): bool {
		return time() > ($this->createdAt + (int)($this->expiresIn / 2));
	}

	#[\Override]
	public function jsonSerialize(): array {
		return [
			'id_token' => $this->idToken,
			'access_token' => $this->accessToken,
			'expires_in' => $this->expiresIn,
			'refresh_token' => $this->refreshToken,
			'created_at' => $this->createdAt,
			'provider_id' => $this->providerId,
		];
	}
}
