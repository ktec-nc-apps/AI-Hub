<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AIHub\Engine;

/** Anthropic Claude through the Messages API (chat; web search on Anthropic's side when asked for). */
class ClaudeApiEngine extends AbstractHttpEngine {

	private const BASE = 'https://api.anthropic.com/v1';
	private const VERSION = '2023-06-01';

	/** Shown when no key is set yet, so the model dropdown is never empty. */
	public const KNOWN_MODELS = [
		'claude-fable-5-2',
		'claude-opus-5-6',
		'claude-sonnet-5-6',
		'claude-fable-5-1',
		'claude-opus-5-5',
		'claude-sonnet-5-5',
		'claude-fable-5',
		'claude-opus-5',
		'claude-sonnet-5',
		'claude-haiku-5-5',
		'claude-haiku-4-5',
	];

	/** How often a turn the service paused (its web search ran long) is carried on. */
	private const MAX_CONTINUE = 5;

	public function getName(): string {
		return 'claude-api';
	}

	/**
	 * The effort to send for a model: the one set, or the highest one below it that the model
	 * takes. '' (send none, the model uses its own default) for a model that takes no effort
	 * -- the API refuses the question then -- and for a name this does not know.
	 *
	 * After https://platform.claude.com/docs/en/build-with-claude/effort (2026-12-23).
	 */
	public static function effortFor(string $model, string $effort): string {
		if ($effort === '') {
			return '';
		}
		if (str_contains($model, 'claude-mythos-preview')) {
			return $effort === 'xhigh' ? 'high' : $effort;
		}
		if (!preg_match('/claude-(fable|mythos|opus|sonnet|haiku)-(\d{1,2})(?:-(\d{1,2}))?(?!\d)/', $model, $m)) {
			return '';
		}
		$version = (int)$m[2] * 100 + (int)($m[3] ?? 0);
		$all = ['fable' => 500, 'mythos' => 500, 'opus' => 407, 'sonnet' => 500, 'haiku' => 505];
		if ($version >= $all[$m[1]]) {
			return $effort;
		}
		if (($m[1] === 'opus' || $m[1] === 'sonnet') && $version === 406) {
			return $effort === 'xhigh' ? 'high' : $effort;
		}
		if ($m[1] === 'opus' && $version === 405) {
			return in_array($effort, ['xhigh', 'max'], true) ? 'high' : $effort;
		}
		return '';
	}

	public function run(array $history, string $message, string $systemPrompt, bool $elevated = false, array $options = []): TurnResult {
		$key = $this->config->getApiKey('claude');
		if ($key === '') {
			return TurnResult::authError('No Claude API key is configured.');
		}

		$messages = [];
		foreach ($history as $turn) {
			$messages[] = [
				'role' => $turn['role'] === 'assistant' ? 'assistant' : 'user',
				'content' => self::content($turn['text'], $turn['images'] ?? []),
			];
		}
		$messages[] = ['role' => 'user', 'content' => self::content($message, $options['images'] ?? [])];

		$body = [
			'model' => $this->model('claude'),
			// Room for a long answer (a document, a shaped JSON reply): at 4096 the
			// answer was cut off and a shaped one then failed its schema.
			'max_tokens' => 16384,
			'system' => $systemPrompt,
			'messages' => $messages,
		];
		if (($effort = self::effortFor($this->model('claude'), $this->config->getEffort())) !== '') {
			// set in the admin settings; left out, the model uses its own default
			$body['output_config'] = ['effort' => $effort];
		}
		if (!empty($options['search'])) {
			// Anthropic's own web search: it runs on their side, so it reaches the
			// internet and never the network this server stands in.
			$body['tools'] = [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5]];
		}
		$deadline = $this->deadline();
		$text = '';
		for ($part = 0; ; $part += 1) {
			$result = $this->ask(self::BASE . '/messages', $this->headers($key), $body, $deadline);
			if ($result['status'] < 200 || $result['status'] > 299 || $result['error'] !== '') {
				return $this->failure($result);
			}
			foreach ($result['body']['content'] ?? [] as $block) {
				if (($block['type'] ?? '') === 'text') {
					$text .= $block['text'] ?? '';
				}
			}
			$stop = $result['body']['stop_reason'] ?? '';
			if ($stop !== 'pause_turn' || $part >= self::MAX_CONTINUE) {
				break;
			}
			// The web search ran long and the service paused the turn. It goes on when it is
			// handed its own words back exactly as they came -- objects kept as objects, so an
			// empty one does not turn into a list -- with no message of the person's after them.
			$content = json_decode($result['raw'])->content ?? null;
			if (!is_array($content) || $content === []) {
				break;
			}
			$body['messages'][] = ['role' => 'assistant', 'content' => $content];
		}

		if ($stop === 'refusal') {
			// A normal 200, whose text (if any) is to be thrown away.
			$category = $result['body']['stop_details']['category'] ?? null;
			$this->logger->info('AI-Hub: Claude declined to answer', ['model' => $this->model('claude'), 'category' => is_string($category) ? $category : '']);
			return TurnResult::error('The model declined to answer.', TurnResult::REASON_REFUSAL);
		}
		$truncated = in_array($stop, ['max_tokens', 'model_context_window_exceeded', 'pause_turn'], true);
		if ($truncated) {
			$this->logger->warning('AI-Hub: the Claude answer was cut off', ['model' => $this->model('claude'), 'stop_reason' => $stop]);
		}
		return $this->answered($text, $truncated);
	}

	/**
	 * A turn's content: the text alone, or with images the image blocks first and then
	 * the text (left out when there is none -- an image may be sent on its own).
	 *
	 * @param list<array{type: string, data: string}> $images
	 * @return string|list<array<string, mixed>>
	 */
	private static function content(string $text, array $images): string|array {
		if ($images === []) {
			return $text;
		}
		$blocks = [];
		foreach ($images as $image) {
			$blocks[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image['type'], 'data' => $image['data']]];
		}
		if (trim($text) !== '') {
			$blocks[] = ['type' => 'text', 'text' => $text];
		}
		return $blocks;
	}

	public function listModels(): array {
		$key = $this->config->getApiKey('claude');
		if ($key === '') {
			return self::KNOWN_MODELS;
		}
		$result = $this->request('GET', self::BASE . '/models?limit=100', $this->headers($key));
		if ($result['status'] < 200 || $result['status'] > 299) {
			return self::KNOWN_MODELS;
		}
		$models = [];
		foreach ($result['body']['data'] ?? [] as $model) {
			if (isset($model['id']) && is_string($model['id'])) {
				$models[] = $model['id'];
			}
		}
		return $models === [] ? self::KNOWN_MODELS : $models;
	}

	/** @return array<string, string> */
	private function headers(string $key): array {
		return [
			'x-api-key' => $key,
			'anthropic-version' => self::VERSION,
			'content-type' => 'application/json',
		];
	}
}
