<?php
/**
 * The history of Nextcloud's chat task as the Assistant sends it: each message as JSON that says
 * whose it is (nextcloud/assistant, lib/Service/ChatService.php, scheduleMessageGeneration()),
 * the last ten of the chat, so the first is often the assistant's. Nextcloud's own description
 * of the task -- plain texts in turn, the person's first -- still holds for everybody else.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';

use OCA\AIHub\TaskProcessing\TextToTextChatProvider;

$given = static function (array $history): array {
	$config = config();
	$engine = fakeEngine();
	$engines = engines($engine);
	$provider = build(TextToTextChatProvider::class, ['config' => $config, 'engines' => $engines, 'hub' => hub(['config' => $config, 'engines' => $engines])]);
	$provider->process('alice', ['input' => 'and then?', 'history' => $history], static fn () => true);
	return array_map(static fn (array $t): array => [$t['role'], $t['text']], $engine->calls[0]['history']);
};
$said = static fn (string $role, string $content): string => (string)json_encode(['role' => $role, 'content' => $content]);

$got = $given([$said('human', '見積書の書き方は？'), $said('assistant', "まず宛名を書きます。\n次に…")]);
check('the Assistant\'s messages reach the model as they were written', $got === [['user', '見積書の書き方は？'], ['assistant', "まず宛名を書きます。\n次に…"]], json_encode($got));
$got = $given([$said('assistant', 'a1'), $said('human', 'q2'), $said('assistant', 'a2')]);
check('a history that begins with an answer: nobody\'s words are taken for the other\'s', $got === [['user', 'q2'], ['assistant', 'a2']], json_encode($got));
$got = $given([$said('human', 'q1'), $said('human', 'q2'), $said('assistant', 'a2')]);
check('...nor after a question that got no answer', $got === [['user', 'q1'], ['user', 'q2'], ['assistant', 'a2']], json_encode($got));
$got = $given(['q1', 'a1', '{"role": 3}', '42']);
check('plain texts are taken in turn, as before', $got === [['user', 'q1'], ['assistant', 'a1'], ['user', '{"role": 3}'], ['assistant', '42']], json_encode($got));
finish();
