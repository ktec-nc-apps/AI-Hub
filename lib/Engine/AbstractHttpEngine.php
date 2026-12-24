<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AIHub\Engine;

use OCA\AIHub\Service\Redact;

use OCA\AIHub\Service\ConfigService;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;

/**
 * Shared JSON plumbing for the HTTP based engines.
 *
 * Local addresses are allowed on purpose: pointing the hub at Ollama, vLLM or
 * LM Studio on the same machine is one of its supported setups.
 */
abstract class AbstractHttpEngine implements IEngine {

	/** How often a question that failed for a passing reason is sent again. */
	private const MAX_RETRIES = 2;
	/** The longest wait before sending again, in seconds: this holds a PHP worker. */
	private const MAX_WAIT = 60;
	/** Sent again only when at least this much of the time allowed is left, in seconds. */
	private const MIN_LEFT = 5;
	/**
	 * Error codes of a spent budget. They come as a 429 like a rate limit does, but asking
	 * again cannot help until somebody raises the limit or pays.
	 */
	private const SPENT = [
		'enforced_spend_limit_reached',
		'insufficient_quota', 'credit_balance_exhausted', 'organization_spend_limit_exceeded',
		'project_spend_limit_exceeded', 'api_key_spend_limit_exceeded', 'organization_usage_limit_exceeded',
	];

	/** An app's own choice of model, when it has one. */
	protected ?string $model = null;

	public function __construct(
		protected ConfigService $config,
		protected IClientService $clientService,
		protected LoggerInterface $logger,
	) {
	}

	public function useModel(string $model): void {
		$this->model = $model !== '' ? $model : null;
	}

	/** The model to call: the app's own choice, else the one set for the provider. */
	protected function model(string $provider): string {
		return $this->model ?? $this->config->getModel($provider);
	}

	/** When a question starting now must be answered by: every request it takes shares the one time limit. */
	protected function deadline(): float {
		return microtime(true) + $this->config->getRequestTimeout();
	}

	/**
	 * Send a question, and send it again when the service was only busy or the connection
	 * broke: at most MAX_RETRIES times, after the wait the service asks for (else 1 and 2
	 * seconds, a little apart), and never past $deadline. A question has no effect on the
	 * service's side, so sending it twice is safe; the tools run here, not there.
	 *
	 * @param array<string, string> $headers
	 * @return array{status: int, body: array<mixed>, error: string, raw: string, headers: array<string, string>}
	 */
	protected function ask(string $url, array $headers, array $json, float $deadline): array {
		for ($try = 0; ; $try += 1) {
			$result = $this->request('POST', $url, $headers, $json, max(1, (int)ceil($deadline - microtime(true))));
			if ($try >= self::MAX_RETRIES || !$this->isPassing($result)) {
				return $result;
			}
			$wait = $this->askedWait($result) ?? (2 ** $try) * (1 + mt_rand(0, 250) / 1000);
			if ($wait > self::MAX_WAIT || microtime(true) + $wait + self::MIN_LEFT > $deadline) {
				return $result;
			}
			$this->logger->info('AI-Hub: the AI service was busy or unreachable; asking again', ['status' => $result['status'], 'wait' => $wait]);
			usleep((int)($wait * 1000000));
		}
	}

	/** Whether this failure may be gone a moment later. */
	private function isPassing(array $result): bool {
		$status = $result['status'];
		if ($status >= 200 && $status <= 299) {
			return false;
		}
		if ($this->isSpent($result)) {
			return false;
		}
		$should = strtolower($result['headers']['x-should-retry'] ?? '');
		if ($should === 'true' || $should === 'false') {
			return $should === 'true';
		}
		return $status === 0 || $status === 408 || $status === 409 || $status === 429 || $status >= 500;
	}

	/** Whether a limit on spending or credit was reached, rather than one on the rate of questions. */
	private function isSpent(array $result): bool {
		$error = $result['body']['error'] ?? null;
		if (!is_array($error)) {
			return false;
		}
		$codes = [$error['code'] ?? null, $error['type'] ?? null, is_array($error['details'] ?? null) ? ($error['details']['error_code'] ?? null) : null];
		return array_intersect(array_filter($codes, 'is_string'), self::SPENT) !== [];
	}

	/** The wait the service asks for before the next try, in seconds; null when it names none. */
	private function askedWait(array $result): ?float {
		$ms = $result['headers']['retry-after-ms'] ?? '';
		if (is_numeric($ms) && $ms >= 0) {
			return (float)$ms / 1000;
		}
		$after = trim($result['headers']['retry-after'] ?? '');
		if (is_numeric($after) && $after >= 0) {
			return (float)$after;
		}
		$at = $after === '' ? false : strtotime($after);
		return $at === false ? null : (float)max(0, $at - time());
	}

	/** The outcome of a question the service did not answer with a 2xx. */
	protected function failure(array $result): TurnResult {
		$message = $this->errorMessage($result);
		// OpenRouter answers 403 to a question its moderation flagged as well, and says why in
		// metadata.reasons (openrouter.ai/docs/api-reference/errors): nobody has to sign in again.
		if ($result['status'] === 403 && is_array($result['body']['error']['metadata']['reasons'] ?? null)) {
			return TurnResult::error($message, TurnResult::REASON_REFUSAL);
		}
		if ($this->isAuthFailure($result['status'])) {
			return TurnResult::authError($message);
		}
		if (in_array($result['status'], [429, 503, 529], true) && !$this->isSpent($result)) {
			return TurnResult::error($message, TurnResult::REASON_OVERLOADED);
		}
		if ($result['status'] === 0 && preg_match('/cURL error 28|timed out/i', $result['error'])) {
			return TurnResult::error($message, TurnResult::REASON_TIMEOUT);
		}
		return TurnResult::error($message);
	}

	/**
	 * What the model wrote, once the service said it is through: the words, marked when the
	 * length limit cut them off.
	 */
	protected function answered(string $text, bool $truncated): TurnResult {
		$text = trim($text);
		if ($text !== '') {
			return TurnResult::ok($text, $truncated);
		}
		return $truncated
			? TurnResult::error('The model reached its length limit before it wrote anything.', TurnResult::REASON_CUT_OFF)
			: TurnResult::error('The model returned an empty response.');
	}

	/**
	 * @param array<string, string> $headers
	 * @param int|null $timeout Seconds; the time limit of the settings when null.
	 * @return array{status: int, body: array<mixed>, error: string, raw: string, headers: array<string, string>}
	 */
	protected function request(string $method, string $url, array $headers, ?array $json = null, ?int $timeout = null): array {
		$options = [
			'headers' => $headers,
			'timeout' => $timeout ?? $this->config->getRequestTimeout(),
			'connect_timeout' => 15,
			'nextcloud' => ['allow_local_address' => true],
		];
		if ($json !== null) {
			$options['json'] = $json;
		}

		try {
			$client = $this->clientService->newClient();
			$response = $method === 'GET'
				? $client->get($url, $options)
				: $client->post($url, $options);
			$status = $response->getStatusCode();
			$body = (string)$response->getBody();
		} catch (\Throwable $e) {
			// Guzzle throws on 4xx/5xx; dig the real response out so the admin sees
			// the provider's own error message instead of a generic exception.
			$status = 0;
			$body = '';
			$previous = $e;
			while ($previous !== null) {
				if (method_exists($previous, 'getResponse')) {
					$response = $previous->getResponse();
					if ($response !== null) {
						$status = $response->getStatusCode();
						$body = (string)$response->getBody();
						break;
					}
				}
				$previous = $previous->getPrevious();
			}
			// A 2xx in an exception is an answer whose connection broke before it was all here.
			if ($status === 0 || ($status >= 200 && $status <= 299)) {
				return ['status' => 0, 'body' => [], 'error' => $this->scrub($e->getMessage()), 'raw' => '', 'headers' => []];
			}
		}

		$decoded = json_decode($body, true);
		$kept = [];
		foreach (['retry-after', 'retry-after-ms', 'x-should-retry'] as $name) {
			$value = $response->getHeader($name);
			$kept[$name] = is_array($value) ? (string)($value[0] ?? '') : (string)$value;
		}
		return [
			'status' => $status,
			'body' => is_array($decoded) ? $decoded : [],
			// a 2xx that is not JSON: a gateway's page, or an answer broken off on the way
			'error' => !is_array($decoded) && $status >= 200 && $status <= 299 ? 'The AI service sent an answer that could not be read.' : '',
			'raw' => $body,
			'headers' => $kept,
		];
	}

	/** An error text with every secret taken out (review T1). */
	protected function scrub(string $text): string {
		return Redact::text($text, Redact::keysOf($this->config));
	}

	/** Pull a human readable message out of a provider error body. */
	protected function errorMessage(array $result): string {
		if ($result['error'] !== '') {
			return $this->scrub($result['error']);
		}
		$error = $result['body']['error'] ?? null;
		if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
			return $this->scrub($error['message']);
		}
		if (is_string($error) && $error !== '') {
			return $this->scrub($error);
		}
		return 'HTTP ' . $result['status'];
	}

	protected function isAuthFailure(int $status): bool {
		return $status === 401 || $status === 403;
	}
}
