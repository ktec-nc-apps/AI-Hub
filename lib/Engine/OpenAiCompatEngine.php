<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AIHub\Engine;

/**
 * Any endpoint that speaks the OpenAI chat completions API.
 *
 * Tested against OpenRouter, DeepSeek, Qwen/DashScope, Mistral, Groq, OpenAI and
 * local servers such as Ollama, vLLM and LM Studio.
 */
class OpenAiCompatEngine extends AbstractHttpEngine {

	public function getName(): string {
		return 'openai-compatible';
	}

	public function run(array $history, string $message, string $systemPrompt, bool $elevated = false, array $options = []): TurnResult {
		$messages = [['role' => 'system', 'content' => $systemPrompt]];
		foreach ($history as $turn) {
			$messages[] = [
				'role' => $turn['role'] === 'assistant' ? 'assistant' : 'user',
				'content' => self::content($turn['text'], $turn['images'] ?? []),
			];
		}
		$messages[] = ['role' => 'user', 'content' => self::content($message, $options['images'] ?? [])];

		$model = $this->model('openai');
		if ($model === '') {
			return TurnResult::error('No model is selected. Pick one in the AI-Hub admin settings.');
		}

		$result = $this->ask(
			$this->config->getOpenAiBaseUrl() . '/chat/completions',
			$this->headers(),
			['model' => $model, 'messages' => $messages],
			$this->deadline(),
		);

		if ($result['status'] < 200 || $result['status'] > 299 || $result['error'] !== '') {
			return $this->failure($result);
		}

		$choice = $result['body']['choices'][0] ?? [];
		$stop = (string)($choice['finish_reason'] ?? '');
		if ($stop === 'content_filter' || (is_string($choice['message']['refusal'] ?? null) && $choice['message']['refusal'] !== '')) {
			$this->logger->info('AI-Hub: the model declined to answer', ['model' => $model]);
			return TurnResult::error('The model declined to answer.', TurnResult::REASON_REFUSAL);
		}
		if ($stop === 'length') {
			$this->logger->warning('AI-Hub: the answer was cut off at the output limit', ['model' => $model]);
		}
		$text = self::words($choice['message']['content'] ?? '');
		// Groq puts the thinking of a reasoning model before the answer, in <think> tags, unless
		// told not to (console.groq.com/docs/reasoning): it is not the answer, and a tool call
		// the model only thought about in there is not one either.
		$text = preg_replace($stop === 'length' ? '~^\s*<think>.*?(</think>|$)~sD' : '~^\s*<think>.*?</think>~s', '', $text, 1) ?? $text;
		return $this->answered($text, $stop === 'length');
	}

	/**
	 * The words of an answer. Mistral's reasoning models send a list of parts, their thinking
	 * apart from the text (docs.mistral.ai/capabilities/reasoning); the others a string.
	 */
	private static function words(mixed $content): string {
		if (!is_array($content)) {
			return (string)$content;
		}
		$text = '';
		foreach ($content as $part) {
			if (is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
				$text .= $part['text'];
			}
		}
		return $text;
	}

	/**
	 * A turn's content: the text alone, or with images the text part (when there is
	 * text) and each image as a data: address, the form vision models take.
	 *
	 * @param list<array{type: string, data: string}> $images
	 * @return string|list<array<string, mixed>>
	 */
	private static function content(string $text, array $images): string|array {
		if ($images === []) {
			return $text;
		}
		$parts = [];
		if (trim($text) !== '') {
			$parts[] = ['type' => 'text', 'text' => $text];
		}
		foreach ($images as $image) {
			$parts[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $image['type'] . ';base64,' . $image['data']]];
		}
		return $parts;
	}

	public function listModels(): array {
		$result = $this->request('GET', $this->config->getOpenAiBaseUrl() . '/models', $this->headers());
		if ($result['status'] < 200 || $result['status'] > 299) {
			return [];
		}
		$models = [];
		foreach ($result['body']['data'] ?? [] as $model) {
			if (isset($model['id']) && is_string($model['id'])) {
				$models[] = $model['id'];
			}
		}
		sort($models);
		return $models;
	}

	/** @return array<string, string> */
	private function headers(): array {
		$headers = ['content-type' => 'application/json'];
		$key = $this->config->getApiKey('openai');
		if ($key !== '') {
			$headers['authorization'] = 'Bearer ' . $key;
		}
		return $headers;
	}
}
