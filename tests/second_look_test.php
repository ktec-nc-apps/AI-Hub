<?php
/**
 * The second look at an answer (checkClaims()): only where something could have been changed,
 * and "OK" keeps the answer whether or not the model adds a remark to it.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';

$write = ['add' => ['description' => 'Add', 'kind' => 'create', 'label' => 'Add', 'run' => static fn () => ['ok' => true, '_report' => 'Added 1']]];
$read = ['look' => ['description' => 'Look', 'kind' => 'read', 'run' => static fn () => 1]];
$ask = static function (array $tools, array $replies): array {
	$engine = scriptedEngine($replies);
	$hub = hub(['engines' => engines($engine)]);
	$hub->registerScenario('myapp', 'helper', ['language' => false, 'tools' => $tools]);
	return [$hub->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'q']])['text'] ?? '', count($engine->calls)];
};
$said = 'I saved the file.';
[$text, $n] = $ask([], [$said, 'I did not save anything.']);
check('no tools (a translation in Talk): the answer stays, and the AI is asked once', $text === $said && $n === 1, "$text / $n");
[$text, $n] = $ask($read, [$said, 'I did not save anything.']);
check('tools that only read: the same', $text === $said && $n === 1, "$text / $n");
foreach (['OK', 'OK.', "OK\n\nThe answer matches the record.", 'OK. The answer is accurate.', 'OK - it matches.', '**OK**', 'OKです。', 'OKです。記録と一致しています。'] as $ok) {
	[$text] = $ask($write, [toolBlock('add'), 'I added 1 row.', $ok]);
	check('after a change, ' . json_encode($ok) . ' keeps the answer', $text === 'I added 1 row.', $text);
}
[$text] = $ask($write, [toolBlock('add'), 'I added 5 rows.', 'I added 1 row.']);
check('after a change, a correction takes its place', $text === 'I added 1 row.', $text);
[$text] = $ask($write, [toolBlock('add'), 'I added 5 rows.', 'OK, so I added 1 row.']);
check('...also one that begins with "OK, so"', $text === 'OK, so I added 1 row.', $text);
[$text, $n] = $ask($write, ['I added the row.', 'I have not added anything yet.']);
check('a change claimed but never made, by an app that can make it: still caught', $text === 'I have not added anything yet.' && $n === 2, "$text / $n");
finish();
