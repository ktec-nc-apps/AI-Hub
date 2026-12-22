<?php
/**
 * A question can fail after a tool has already changed something. What was done is then said --
 * in the error itself, which every app's page shows, and in 'actions' -- and it is not done a
 * second time: not when the AI repeats its call, and not when the person asks again.
 *
 * The AI is a stand-in on a port of this machine (mock_ai.php), asked by the real Claude engine.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/mock_ai.php';

use OCA\AIHub\Engine\TurnResult;

/** An app with one collection: add_row, set_value and count_rows. $rows is what is in it. */
function app(array &$rows, array &$value = []): array {
	return ['system' => 'You keep a list.', 'language' => false, 'tools' => [
		'add_row' => ['description' => 'Add a row', 'kind' => 'create', 'label' => 'Add rows', 'input' => ['type' => 'object'], 'run' => function (string $uid, array $a) use (&$rows) {
			$rows[] = $a['name'] ?? '';
			return ['ok' => true, '_report' => 'Added 1: ' . ($a['name'] ?? '')];
		}],
		'set_value' => ['description' => 'Set', 'kind' => 'update', 'label' => 'Set', 'run' => function (string $uid, array $a) use (&$value) {
			$value[] = $a['v'];
			return ['ok' => true];
		}],
		'count_rows' => ['description' => 'Count', 'kind' => 'read', 'label' => 'Count', 'run' => function () use (&$rows) {
			return ['count' => count($rows)];
		}],
		'shell' => ['description' => 'Run', 'kind' => 'create', 'label' => 'Shell', 'run' => static fn () => "NOT RUN. The administrator must approve this exact command before it runs.\ncommand: ls"],
	]];
}
/** Ask as an app does -- ask(), the answering request, result() -- and return the result. */
function ask(object $hub, string $text, ?string $conversation = null): array {
	$handed = null;
	poke($hub, 'async', stub(OCA\AIHub\Service\AsyncService::class, ['handOff' => function (array $p) use (&$handed) { $handed = $p; return true; }]));
	$ticket = $hub->ask('alice', 'myapp', 'helper', [['role' => 'user', 'text' => $text]], $conversation === null ? [] : ['conversation' => $conversation]);
	$hub->answer($handed);
	return $hub->result('alice', $ticket['id']);
}
/** What today's pages of the five apps put on the screen for a result (their aiError()). */
function page(array $x): string {
	return ($x['state'] ?? '') === 'done' ? $x['text'] : 'The assistant could not answer: ' . (($x['error'] ?? '') ?: ($x['state'] ?? ''));
}
function hubWith(object $engine, array $spec, ?object $cf = null): object {
	$hub = hub(['engines' => engines($engine)] + ($cf === null ? [] : ['cacheFactory' => $cf]));
	$hub->registerScenario('myapp', 'helper', $spec);
	return $hub;
}
$add = toolBlock('add_row', ['name' => 'Tokyo']);
$over = claudeError(529, 'overloaded_error', 'Overloaded', ['retry-after' => '0']);

echo "-- the service fails after the row was added\n";
foreach (['529 without end' => $over, 'the connection breaks every time' => ['cut' => 30] + claudeSays('The row was added to your list.')] as $how => $broken) {
	$rows = [];
	$ai = mockAi([claudeSays($add), $broken]);
	$x = ask(hubWith(httpEngine('claude', $ai->port), app($rows)), 'Add Tokyo');
	check("$how: still an error, and the row is there once", ($x['state'] ?? '') === 'error' && $rows === ['Tokyo'], json_encode([$x, $rows]));
	check('...the page says what was done', str_contains(page($x), 'Added 1: Tokyo') && str_contains(page($x), 'already done'), page($x));
	check('...and the record of it comes along', ($x['actions'][0]['report'] ?? '') === 'Added 1: Tokyo' && ($x['tools'] ?? null) === ['add_row'], json_encode($x));
}

echo "-- one busy moment after the row was added\n";
$rows = [];
$ai = mockAi([claudeSays($add), $over, claudeSays('Added Tokyo.'), claudeSays('OK')]);
$x = ask(hubWith(httpEngine('claude', $ai->port), app($rows)), 'Add Tokyo');
check('the question goes on to its answer, the row is there once', ($x['state'] ?? '') === 'done' && $rows === ['Tokyo'], json_encode([$x, $rows]));

echo "-- the other ways a question can end badly after a change\n";
$cases = [
	'too many tools' => [$add, ...array_fill(0, 12, toolBlock('count_rows'))],
	'a refusal' => [$add, static fn () => TurnResult::error('declined')],
	'the engine crashes' => [$add, static fn () => throw new RuntimeException('boom')],
	'no answer in the end' => [$add, toolBlock('nothing_of_the_sort')],
];
foreach ($cases as $how => $replies) {
	$rows = [];
	$x = ask(hubWith(scriptedEngine($replies), app($rows)), 'Add Tokyo');
	check("$how: the page says what was done", ($x['state'] ?? '') === 'error' && str_contains(page($x), 'Added 1: Tokyo') && ($x['actions'][0]['tool'] ?? '') === 'add_row', json_encode($x));
}
$rows = [];
$x = ask(hubWith(scriptedEngine([$add, 'words, not the shape']), ['answer' => ['type' => 'object', 'required' => ['a']]] + app($rows)), 'Add Tokyo');
check('an answer that never fits the shape: the page says what was done', ($x['state'] ?? '') === 'error' && str_contains(page($x), 'Added 1: Tokyo'), json_encode($x));
$rows = [];
$hub = hubWith(scriptedEngine([$add, static fn () => TurnResult::error('declined')]), app($rows));
$x = $hub->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'Add Tokyo']]);
check('askNow() says it as well', str_contains($x['error'] ?? '', 'Added 1: Tokyo') && isset($x['actions'][0]), json_encode($x));

echo "-- nothing was changed: the error is the plain one\n";
$rows = [];
$x = ask(hubWith(scriptedEngine([toolBlock('count_rows'), static fn () => TurnResult::error('plain words')]), app($rows)), 'How many?');
check('after a reading only', ($x['error'] ?? '') === 'plain words', json_encode($x));
$x = ask(hubWith(scriptedEngine([toolBlock('shell', ['c' => 'ls']), static fn () => TurnResult::error('plain words')]), app($rows)), 'Run ls');
check('after a command that still waits for approval', ($x['error'] ?? '') === 'plain words', json_encode($x));

echo "-- the AI repeats its call\n";
$rows = [];
$engine = scriptedEngine([$add, $add, 'Added Tokyo.', 'OK']);
$x = ask(hubWith($engine, app($rows)), 'Add Tokyo');
check('the same call again: the row is there once', $rows === ['Tokyo'] && ($x['state'] ?? '') === 'done', json_encode([$x, $rows]));
check('...and the AI is told so', str_contains($engine->calls[2]['message'] ?? '', 'not run again'), $engine->calls[2]['message'] ?? '');
$rows = [];
$x = ask(hubWith(scriptedEngine([toolBlock('add_row', ['name' => 'Tokyo', 'n' => 1]), toolBlock('add_row', ['n' => 1, 'name' => 'Tokyo']), 'Added.', 'OK']), app($rows)), 'Add Tokyo');
check('the arguments in another order are the same call', $rows === ['Tokyo'], json_encode($rows));
$rows = [];
$again = toolBlock('add_row', [], ['again' => true]);
$x = ask(hubWith(scriptedEngine([toolBlock('add_row'), toolBlock('add_row'), $again, $again, 'Three empty rows added.', 'OK']), app($rows)), 'Add three empty rows');
check('three empty rows, when that is what was asked: three rows', count($rows) === 3 && ($x['state'] ?? '') === 'done', json_encode([$x, $rows]));
$rows = $values = [];
$x = ask(hubWith(scriptedEngine([toolBlock('set_value', ['v' => 1]), toolBlock('set_value', ['v' => 2]), toolBlock('set_value', ['v' => 1]), 'Set.', 'OK']), app($rows, $values)), 'Set 1, then 2, then 1');
check('a value set, changed and set back: every step runs', $values === [1, 2, 1], json_encode($values));

echo "-- the person asks again\n";
foreach (['in a remembered conversation' => 'c1', 'by an app without one' => null] as $how => $conversation) {
	$rows = [];
	$engine = scriptedEngine([$add, static fn () => TurnResult::error('Overloaded'), $add, 'Tokyo is in the list.', $add, 'Added.', 'OK']);
	$hub = hubWith($engine, app($rows));
	ask($hub, 'Add Tokyo', $conversation);
	$x = ask($hub, 'Add Tokyo', $conversation);
	check("$how: the row is there once", $rows === ['Tokyo'] && ($x['state'] ?? '') === 'done', json_encode([$x, $rows]));
	check('...the AI is told that it was done already', str_contains($engine->calls[3]['message'] ?? '', 'already carried out'), $engine->calls[3]['message'] ?? '');
	if ($conversation !== null) {
		check('...and it is in the conversation', str_contains(json_encode($engine->calls[2]['history'] ?? []), 'Added 1: Tokyo'), json_encode($engine->calls[2]['history'] ?? []));
	}
	ask($hub, 'Add Tokyo once more', $conversation);
	check('...once that is answered, the same request is an ordinary one again', $rows === ['Tokyo', 'Tokyo'], json_encode($rows));
}
$rows = [];
$engine = scriptedEngine([$add, static fn () => TurnResult::error('Overloaded'), $add, 'Added.', 'OK']);
$hub = hubWith($engine, app($rows));
ask($hub, 'Add Tokyo');
$handed = null;
$bob = $hub->askNow('bob', 'myapp', 'helper', [['role' => 'user', 'text' => 'Add Tokyo']]);
check('another person\'s same request is not held back', $rows === ['Tokyo', 'Tokyo'] && $bob['state'] === 'done', json_encode($rows));

echo "-- the answering request is killed right after the row was added\n";
$file = AH_TMP . '/rows';
$spec = ['language' => false, 'tools' => ['add_row' => ['kind' => 'create', 'run' => static function (string $u, array $a) use ($file) {
	file_put_contents($file, $a['name'] . "\n", FILE_APPEND);
	return ['ok' => true, '_report' => 'Added 1: ' . $a['name']];
}]]];
$cf = cacheFactory(false); // files, which outlive the process as Redis does
$pid = pcntl_fork();
if ($pid === 0) {
	hubWith(scriptedEngine([$add, static function () { posix_kill(getmypid(), SIGKILL); }]), $spec, $cf)->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'Add Tokyo']]);
	exit(0);
}
pcntl_waitpid($pid, $status);
$x = hubWith(scriptedEngine([$add, 'Tokyo is in the list.', 'OK']), $spec, $cf)->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'Add Tokyo']]);
check('asked again: the row is there once', file_get_contents($file) === "Tokyo\n" && $x['state'] === 'done', json_encode([file_get_contents($file), $x]));

echo "-- ...and what the page then says\n";
$rows = [];
$handed = $ticket = null;
$hub = hubWith(scriptedEngine(['x']), app($rows));
poke($hub, 'async', stub(OCA\AIHub\Service\AsyncService::class, ['handOff' => function (array $p) use (&$handed) { $handed = $p; return true; }]));
$ticket = $hub->ask('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'Add Tokyo']]);
$during = [];
$late = static function () use ($hub, &$ticket, &$during) {
	$during[] = $hub->result('alice', $ticket['id']); // the page asks while it still runs
	$job = call($hub, 'get', [$ticket['id']]);
	$job['at'] = time() - 180 - 121; // and this is how it looks when nothing came for five minutes
	call($hub, 'store')?->set($ticket['id'], json_encode($job), 1000);
	$during[] = $hub->result('alice', $ticket['id']);
	return 'x';
};
poke($hub, 'engines', engines(scriptedEngine([$add, $late])));
$hub->answer($handed);
check('while it runs: still running', ($during[0] ?? null) === ['state' => 'running'], json_encode($during));
check('silent for longer than an answer may take: an error that says what was done', ($during[1]['state'] ?? '') === 'error' && str_contains(page($during[1]), 'Added 1: Tokyo') && isset($during[1]['actions'][0]), json_encode($during));

echo "-- the page was closed before the answer came\n";
$rows = [];
$hub = hubWith(scriptedEngine([$add, 'Added.', 'OK', $add, 'Tokyo is in the list.', 'OK']), app($rows));
poke($hub, 'async', stub(OCA\AIHub\Service\AsyncService::class, ['handOff' => function (array $p) use (&$handed) { $handed = $p; return true; }]));
$hub->ask('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'Add Tokyo']]);
$hub->answer($handed); // nobody fetches it
$x = ask($hub, 'Add Tokyo');
check('asked again: the row is there once', $rows === ['Tokyo'] && ($x['state'] ?? '') === 'done' && !isset($x['calls']), json_encode([$rows, $x]));

echo "-- a call that did not arrive whole\n";
$rows = [];
$ai = mockAi([claudeSays("I will add it.\n```ai-hub-tool\n{\"tool\": \"add_row\", \"args\": {\"name\": \"Tok", 'max_tokens'), claudeSays($add), claudeSays('Added.'), claudeSays('OK')]);
$x = ask(hubWith(httpEngine('claude', $ai->port), app($rows)), 'Add Tokyo');
check('cut off at the length limit: not run, asked for again, then run once', $rows === ['Tokyo'] && ($x['text'] ?? '') === 'Added.', json_encode([$x, $rows]));
$rows = [];
$ai = mockAi([claudeSays("```ai-hub-tool\n{\"tool\": \"add_row\", \"args\": {\"name\": \"Tok", 'max_tokens')]);
$x = ask(hubWith(httpEngine('claude', $ai->port), app($rows)), 'Add Tokyo');
check('cut off every time: an error, and never the raw block', $rows === [] && ($x['state'] ?? '') === 'error' && !str_contains(page($x), 'ai-hub-tool'), json_encode($x));
$rows = [];
$x = ask(hubWith(scriptedEngine(["```ai-hub-tool\n{\"tool\": \"add_row\", \"args\": {name: Tokyo}}\n```", $add, 'Added.', 'OK']), app($rows)), 'Add Tokyo');
check('not JSON: asked for again, then run once', $rows === ['Tokyo'] && ($x['text'] ?? '') === 'Added.', json_encode([$x, $rows]));
$rows = [];
$ai = mockAi([claudeSays('A long answer that is not all', 'max_tokens')]);
$x = ask(hubWith(httpEngine('claude', $ai->port), app($rows)), 'Tell me everything');
check('an answer in words that was cut off says so', ($x['state'] ?? '') === 'done' && str_starts_with($x['text'], 'A long answer that is not all') && str_contains($x['text'], 'stops here'), json_encode($x));

echo "-- in the person's language\n";
if (!class_exists('OC', false)) {
	class OC {
		public static mixed $server = null;
	}
}
OC::$server = new class {
	public function get(string $id): mixed {
		return stub(OCP\L10N\IFactory::class, ['get' => static fn ($app, $lang = null) => stub(OCP\IL10N::class, ['t' => static function ($text, $p = []) use ($lang) {
			$all = json_decode((string)file_get_contents(AH_LIB . '/../l10n/' . $lang . '.json'), true)['translations'];
			return vsprintf($all[$text] ?? $text, (array)$p);
		}])]);
	}
};
$rows = [];
$hub = hubWith(scriptedEngine([$add, static fn () => TurnResult::error('Overloaded', TurnResult::REASON_OVERLOADED)]), app($rows));
poke($hub, 'serverConfig', stub(OCP\IConfig::class, ['getUserValue' => static fn () => 'ja']));
$x = attempt('ja', fn () => ask($hub, '東京を追加して')) ?? [];
check('in Japanese for a person who uses Nextcloud in Japanese', str_contains($x['error'] ?? '', '実行済み') && str_contains($x['error'] ?? '', 'Added 1: Tokyo'), $x['error'] ?? '');
echo '      ' . ($x['error'] ?? '') . "\n";
finish();
