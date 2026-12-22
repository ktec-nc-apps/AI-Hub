<?php
/**
 * A remembered conversation under two questions at once, and one that is forgotten while its
 * answer is being made: no turn is lost, and nothing comes back.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';

$spec = ['system' => 's', 'language' => false];
$ask = static fn (object $hub, string $text): array => $hub->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => $text]], ['conversation' => 'c1']);
$texts = static fn (object $hub): string => implode(' ', array_column($hub->transcript('alice', 'myapp', 'c1'), 'text'));

foreach (['with a shared cache' => true, 'without one (files)' => false] as $how => $shared) {
	echo "-- $how\n";
	foreach (glob(AH_TMP . '/ai_hub_conv_*') ?: [] as $f) {
		unlink($f);
	}
	$hub = hub(['cacheFactory' => cacheFactory($shared)]);
	$hub->registerScenario('myapp', 'helper', $spec);
	$engine = static fn (array $replies) => poke($hub, 'engines', engines(scriptedEngine($replies)));

	// The second question is asked and answered while the first is still being answered.
	$engine(['a0']);
	$ask($hub, 'q0');
	$engine([function () use ($hub, $ask, $engine) {
		$engine(['a2']);
		$ask($hub, 'q2');
		return 'a1';
	}]);
	$ask($hub, 'q1');
	check('two questions at once: both turns are kept', $texts($hub) === 'q0 a0 q2 a2 q1 a1', $texts($hub));

	// The very first two questions of a conversation at once.
	$hub->forgetConversation('alice', 'myapp', 'c1');
	$engine([function () use ($hub, $ask, $engine) {
		$engine(['a2']);
		$ask($hub, 'q2');
		return 'a1';
	}]);
	$ask($hub, 'q1');
	check('the first two of a conversation at once: both are kept', $texts($hub) === 'q2 a2 q1 a1', $texts($hub));

	// Forgotten while an answer is being made.
	$engine([function () use ($hub) {
		$hub->forgetConversation('alice', 'myapp', 'c1');
		return 'a3';
	}]);
	$ask($hub, 'q3');
	check('forgotten meanwhile: it stays forgotten', $texts($hub) === '', $texts($hub));

	// Forgotten, and begun anew, while an answer is being made.
	$engine(['a4']);
	$ask($hub, 'q4');
	$engine([function () use ($hub, $ask, $engine) {
		$hub->forgetConversation('alice', 'myapp', 'c1');
		$engine(['new answer']);
		$ask($hub, 'new question');
		return 'a5';
	}]);
	$ask($hub, 'q5');
	check('forgotten and begun anew meanwhile: only the new one is there', $texts($hub) === 'new question new answer', $texts($hub));

	// A conversation with nothing in it yet, "new conversation" pressed during its first answer.
	$engine([function () use ($hub) {
		$hub->forgetConversation('alice', 'myapp', 'c2');
		return 'a6';
	}]);
	$hub->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'q6']], ['conversation' => 'c2']);
	check('forgotten during its very first answer: nothing is kept', $hub->transcript('alice', 'myapp', 'c2') === [], json_encode($hub->transcript('alice', 'myapp', 'c2')));
	$engine(['a7']);
	$ask($hub, 'q7');
	check('and the conversation goes on as usual after that', str_ends_with($texts($hub), 'q7 a7'), $texts($hub));
}

echo "-- eight processes at once, on files\n";
$cf = cacheFactory(false);
$pids = [];
for ($i = 0; $i < 8; $i++) {
	$pid = pcntl_fork();
	if ($pid === 0) {
		$hub = hub(['cacheFactory' => $cf, 'engines' => engines(scriptedEngine([static function () use ($i) { usleep(200000); return 'answer' . $i; }]))]);
		$hub->registerScenario('myapp', 'helper', $spec);
		$hub->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'question' . $i]], ['conversation' => 'many']);
		posix_kill(getmypid(), SIGKILL); // leave the files of the test to the parent
	}
	$pids[] = $pid;
}
foreach ($pids as $pid) {
	pcntl_waitpid($pid, $status);
}
$turns = hub(['cacheFactory' => $cf])->transcript('alice', 'myapp', 'many');
$all = implode(' ', array_column($turns, 'text'));
$n = count(array_filter(range(0, 7), static fn ($i) => str_contains($all, "question$i answer$i")));
check('all eight turns are kept, each question with its answer', $n === 8 && count($turns) === 16, "$n of 8, " . count($turns) . ' lines');

// A record kept by the version before this one has no era: it is simply gone on with.
$hub = hub();
call($hub, 'convPut', [call($hub, 'convKey', ['alice', '', 'myapp', 'c1']), ['turns' => [['role' => 'user', 'text' => 'old q'], ['role' => 'assistant', 'text' => 'old a']], 'scenario' => 'helper']]);
$hub->registerScenario('myapp', 'helper', $spec);
$ask($hub, 'next');
check('a conversation kept by an earlier version goes on', $texts($hub) === 'old q old a next fine', $texts($hub));
finish();
