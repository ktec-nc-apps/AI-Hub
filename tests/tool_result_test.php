<?php
/**
 * What a tool gives back reaches the model as it is, or with a word on what is missing: a byte
 * that is no UTF-8 does not empty the result, and a result cut for its length says so.
 *
 * The AI is a stand-in on a port of this machine (mock_ai.php), asked by the real Claude engine.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/mock_ai.php';

/** Ask as an app does, and return [the result, what the model was told in its second call]. */
function askWith(callable $tool, string $kind = 'read'): array {
	$ai = mockAi([claudeSays(toolBlock('look')), claudeSays('Seen.'), claudeSays('OK')]);
	$hub = hub(['engines' => engines(httpEngine('claude', $ai->port))]);
	$hub->registerScenario('myapp', 'helper', ['system' => 'x', 'language' => false, 'tools' => ['look' => ['description' => 'Look', 'kind' => $kind, 'run' => $tool]]]);
	$x = answered($hub);
	$body = $ai->requests()[1]['body'] ?? '';
	$sent = is_string($body) ? json_decode($body, true) : $body;
	$last = end($sent['messages']);
	return [$x, is_string($last['content']) ? $last['content'] : (string)json_encode($last['content'])];
}
function answered(object $hub): array {
	$handed = null;
	poke($hub, 'async', stub(OCA\AIHub\Service\AsyncService::class, ['handOff' => function (array $p) use (&$handed) { $handed = $p; return true; }]));
	$ticket = $hub->ask('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'go']]);
	$hub->answer($handed);
	return $hub->result('alice', $ticket['id']);
}
$sjis = "\x90\xbf\x8b\x81\x8f\x91"; // Shift_JIS

attempt('bytes', function () use ($sjis) {
	[, $told] = askWith(static fn () => ['subject' => "Invoice $sjis", 'total' => 1200]);
	check('a value that is no UTF-8 does not empty the result', str_contains($told, 'Invoice') && str_contains($told, '1200'), $told);
	[, $told] = askWith(static fn () => ['rate' => NAN]);
	check('a result that cannot be written at all: the model is told that the tool ran', str_contains($told, 'the tool ran'), $told);
	$hub = hub(['engines' => engines(scriptedEngine([static fn () => throw new RuntimeException("Broken $sjis")]))]);
	$hub->registerScenario('myapp', 'helper', ['system' => 'x', 'language' => false]);
	$x = answered($hub);
	check('an error text that is no UTF-8 still reaches the person', ($x['state'] ?? '') === 'error' && str_starts_with($x['error'], 'Broken'), json_encode($x, JSON_PARTIAL_OUTPUT_ON_ERROR));
});
finish();
