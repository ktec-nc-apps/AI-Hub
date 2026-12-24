<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\AIHub\TaskProcessing;

use OCA\AIHub\AppInfo\Application;
use OCA\AIHub\Service\HubService;
use OCP\TaskProcessing\TaskTypes\TextToTextChat;

/** Nextcloud's "chat" task: a system prompt, a history and the new message. */
class TextToTextChatProvider extends TextToTextProvider {
	public function getId(): string {
		return Application::APP_ID . '-chat';
	}

	public function getTaskTypeId(): string {
		return TextToTextChat::ID;
	}

	public function process(?string $userId, array $input, callable $reportProgress): array {
		$message = is_string($input['input'] ?? null) ? $input['input'] : '';
		if (trim($message) === '') {
			throw new \RuntimeException('Nothing to answer.');
		}
		$status = $this->hub->status('taskprocessing');
		if (!$status['ready']) {
			throw new \RuntimeException('AI-Hub is not ready: ' . $status['reason']);
		}
		$system = is_string($input['system_prompt'] ?? null) && trim($input['system_prompt']) !== ''
			? $input['system_prompt']
			: 'You are a helpful assistant inside Nextcloud. Answer in the language the person writes in.';
		$admin = $this->hub->adminPrompts('taskprocessing');
		if ($admin !== '') {
			$system .= "\n\n" . $admin;
		}
		$history = self::history((array)($input['history'] ?? []));
		$result = $this->runAdmitted($userId, fn () => $this->engines->forApp('taskprocessing')->run($history, $message, $system));
		if (!$result->isOk()) {
			throw new \RuntimeException($this->hub->problem($userId ?? '', $result)['text']);
		}
		return ['output' => $result->truncated ? $this->hub->withCutOffNote($userId ?? '', $result->output) : $result->output];
	}

	/**
	 * The turns of a chat task's history. Nextcloud calls it a list of texts, the person's and
	 * the assistant's in turn, the person's first. The Assistant, whose task this is, sends each
	 * as JSON that says whose it is, {"role": "human", "content": "..."}, and its last ten
	 * messages, which often begin with the assistant's: taken as plain texts in turn, the model
	 * was shown JSON, and every message as the other side's.
	 *
	 * @return list<array{role: string, text: string}>
	 */
	private static function history(array $texts): array {
		$turns = [];
		$role = 'user';
		foreach ($texts as $text) {
			$said = is_string($text) ? json_decode($text, true) : null;
			if (is_array($said) && is_string($said['role'] ?? null) && is_string($said['content'] ?? null)) {
				$role = $said['role'] === 'assistant' ? 'assistant' : 'user';
				$text = $said['content'];
			}
			if (is_string($text) && trim($text) !== '' && ($turns !== [] || $role === 'user')) {
				$turns[] = ['role' => $role, 'text' => $text];
			}
			$role = $role === 'user' ? 'assistant' : 'user';
		}
		return $turns;
	}
}
