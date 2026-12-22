<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AIHub\Service;

use OCP\ICacheFactory;
use OCP\IMemcache;

/**
 * How much may be asked: questions per user per minute, answers in progress per
 * user, and answers in progress for everyone together (0 = no limit). Counted in
 * the shared memory cache; without one that can count, nothing is limited.
 */
class LimitService {
	public function __construct(
		private ConfigService $config,
		private ICacheFactory $cacheFactory,
	) {
	}

	/** @return list<string>|null The counters to release afterwards, or null when a limit is reached. */
	public function take(string $userId): ?array {
		$cache = $this->cacheFactory->createDistributed('ai_hub');
		if (!$cache instanceof IMemcache) {
			return [];
		}
		// Each counter is created with its lifetime by add() (atomic; a no-op when it exists)
		// and only ever moved by inc()/dec(). Setting it to 1 after the first inc() let a second
		// arrival's count be overwritten, and one question more than the limit got through.
		$perMinute = $this->config->getRatePerMinute();
		if ($perMinute > 0) {
			$key = 'rate_' . $userId . '_' . intdiv(time(), 60);
			$cache->add($key, 0, 120);
			$n = $cache->inc($key);
			if ($n !== false && $n > $perMinute) {
				return null;
			}
		}
		// A crashed answer must not hold its place forever: the counters expire after the longest wait.
		// One question may call the model HubService::MAX_ROUNDS times, each up to the request
		// timeout: a counter that lapsed sooner let a running question's release take the
		// place of one that came after it, and the limit was passed.
		$ttl = HubService::MAX_ROUNDS * ($this->config->getRequestTimeout() + 15) + 120;
		$taken = [];
		foreach (['run_user_' . $userId => $this->config->getMaxParallelPerUser(), 'run_total' => $this->config->getMaxParallelTotal()] as $key => $max) {
			if ($max === 0) {
				continue;
			}
			$cache->add($key, 0, $ttl);
			$n = $cache->inc($key);
			if (!is_int($n)) {
				continue;
			}
			$taken[] = $key;
			if ($n > $max) {
				$this->release($taken);
				return null;
			}
		}
		return $taken;
	}

	/** @param list<string> $keys */
	public function release(array $keys): void {
		if ($keys === []) {
			return;
		}
		$cache = $this->cacheFactory->createDistributed('ai_hub');
		foreach ($keys as $key) {
			if (!$cache instanceof IMemcache) {
				continue;
			}
			$n = $cache->dec($key);
			if ($n === false || (is_int($n) && $n < 0)) {
				// gone (expired while the answer ran) or below zero: start the count afresh
				$cache->remove($key);
			}
		}
	}
}
