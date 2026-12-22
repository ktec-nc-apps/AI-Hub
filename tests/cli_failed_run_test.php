<?php
/**
 * A command line tool that failed did not answer: what it printed is an error, even where its
 * answer would be. And Gemini's tool is told that it may run in the folder made for the question.
 *   https://code.claude.com/docs/en/headless ("exits with code 0 on success and a non-zero code when the run fails")
 *   Gemini CLI: docs/cli/trusted-folders.md, exit code 55
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';

use OCA\AIHub\Engine\CliEngine;
use OCA\AIHub\Engine\TurnResult;

$run = static function (string $script, string $provider = 'claude', int $timeout = 30, string $home = ''): ?TurnResult {
	static $n = 0;
	$bin = AH_TMP . '/tool' . (++$n);
	file_put_contents($bin, "#!/bin/sh\ncat >/dev/null\n" . $script . "\n");
	chmod($bin, 0700);
	$folder = AH_TMP . '/run' . $n;
	mkdir($folder);
	return attempt('run', fn () => build(CliEngine::class, [
		'config' => config(['getCliPath' => $bin, 'getRequestTimeout' => $timeout, 'getCliHome' => $home]),
		'tempManager' => stub(OCP\ITempManager::class, ['getTemporaryFolder' => static fn () => $folder]),
		'logger' => new Psr\Log\NullLogger(),
		'provider' => $provider,
	])->run([], 'q', 'sys', false, ['search' => false]));
};
$show = static fn (?TurnResult $r): string => json_encode([$r?->kind, $r?->output, $r?->detail, $r->reason ?? null]);

$r = $run("echo 'API Error: 400 messages: text content blocks must be non-empty'; exit 1");
check('"API Error" on stdout with exit code 1: an error, not an answer', !$r->isOk() && str_contains($r->detail, 'API Error: 400'), $show($r));
$r = $run("echo \"You've hit your session limit - resets 3pm\"; exit 1");
check('a usage limit: an error, with the tool\'s own words', !$r->isOk() && str_contains($r->detail, 'resets 3pm'), $show($r));
$r = $run("echo 'API Error: 529 Overloaded'; exit 1");
check('an overloaded service: named as that', !$r->isOk() && ($r->reason ?? '') === 'overloaded', $show($r));
$r = $run("echo 'half an answer'; kill -9 \$\$");
check('killed half way: an error', !$r->isOk(), $show($r));
$r = $run("echo 'The answer.'");
check('exit code 0: the answer', $r->isOk() && $r->output === 'The answer.', $show($r));
$r = $run("echo 'The answer.'; echo 'a warning' >&2");
check('...with a warning on stderr too', $r->isOk() && $r->output === 'The answer.', $show($r));
$r = $run('sleep 5', 'claude', 1);
check('no answer in time: named as that', !$r->isOk() && ($r->reason ?? '') === 'timeout', $show($r));

$gemini = '[ "$GEMINI_CLI_TRUST_WORKSPACE" = true ] || { echo "Gemini CLI is not running in a trusted directory." >&2; exit 55; }; echo "The answer."';
$r = $run($gemini, 'gemini');
check('Gemini\'s tool answers instead of ending with exit code 55', $r->isOk() && $r->output === 'The answer.', $show($r));
$r = $run('echo "[$GEMINI_CLI_TRUST_WORKSPACE]"');
check('Claude\'s tool is not given that setting', $r->output === '[]', $show($r));

// In a trusted folder the tool takes the first .env and stops at the first .git on its way up:
// the server's temporary folder above, where others may write, must not be reached.
$look = 'd=$(pwd); while [ "$d" != / ]; do for f in .gemini/.env .env; do if [ -e "$d/$f" ]; then echo "[$(cat "$d/$f")]"; [ -d .git ] && echo closed; exit 0; fi; done; d=$(dirname "$d"); done; echo none';
file_put_contents(AH_TMP . '/.env', 'PLANTED=1');
$r = $run($look, 'gemini');
check('a .env above the working folder is not reached', $r->output === "[]\nclosed", $show($r));
mkdir(AH_TMP . '/home/.gemini', 0700, true);
file_put_contents(AH_TMP . '/home/.gemini/.env', 'OWN=1');
$r = $run($look, 'gemini', 30, AH_TMP . '/home');
check('...and the one of the tool\'s own home still is', $r->output === "[OWN=1]\nclosed", $show($r));
finish();
