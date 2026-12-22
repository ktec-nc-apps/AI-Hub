<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AIHub\Engine;

/** The engine-agnostic outcome of one conversational turn. */
class TurnResult {

	public const KIND_OK = 'ok';
	public const KIND_AUTH_ERROR = 'auth_error';
	public const KIND_ERROR = 'error';

	/**
	 * Why there is no answer, where the person can be told in plain words (see
	 * HubService::problem()); '' for anything else, which 'detail' describes.
	 */
	public const REASON_OVERLOADED = 'overloaded';
	public const REASON_TIMEOUT = 'timeout';
	public const REASON_REFUSAL = 'refusal';
	public const REASON_CUT_OFF = 'cut-off';

	private function __construct(
		public readonly string $kind,
		public readonly string $output,
		public readonly string $detail,
		/** A session the hub asked to resume was gone; this came from the history instead. */
		public readonly bool $sessionLost = false,
		/** The answer stopped at a length limit: what is here is not all of it. */
		public readonly bool $truncated = false,
		/** One of the REASON_ constants, or ''. */
		public readonly string $reason = '',
	) {
	}

	/** The same outcome, marked as answered without the session the hub asked for. */
	public function withSessionLost(): self {
		return new self($this->kind, $this->output, $this->detail, true, $this->truncated, $this->reason);
	}

	public static function ok(string $output, bool $truncated = false): self {
		return new self(self::KIND_OK, $output, '', false, $truncated);
	}

	public static function authError(string $detail): self {
		return new self(self::KIND_AUTH_ERROR, '', $detail);
	}

	public static function error(string $detail, string $reason = ''): self {
		return new self(self::KIND_ERROR, '', $detail, false, false, $reason);
	}

	public function isOk(): bool {
		return $this->kind === self::KIND_OK;
	}
}
