<?php
/**
 * Every run of the Claude command line tool denies reading files, and loads no MCP servers
 * unless the administrator named one (2026-12-22).
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';

use OCA\AIHub\Engine\CliEngine;

$bin = AH_TMP . '/fake-claude-args';
file_put_contents($bin, "#!/bin/sh\ncat >/dev/null\nprintf '%s\\n' \"\$@\"\n");
chmod($bin, 0700);
$make = fn (array $o) => build(CliEngine::class, [
	'config' => config($o + ['getCliPath' => $bin, 'getRequestTimeout' => 30]),
	'tempManager' => stub(OCP\ITempManager::class, ['getTemporaryFolder' => static fn () => AH_TMP]),
	'logger' => new Psr\Log\NullLogger(),
	'provider' => 'claude',
]);
$deny = "--settings\n" . CliEngine::DENY_FILES;
foreach ([
	'an app asks, no search' => [[], ['search' => false]],
	'an app asks, with search' => [[], ['search' => true]],
	'Task Processing, no tools' => [[], []],
	'Task Processing, an administrator allowed Read' => [['getUserTools' => 'Read'], []],
] as $name => [$conf, $opts]) {
	$r = attempt($name, fn () => $make($conf)->run([], 'q', 'sys', false, $opts));
	if ($r !== null) {
		$out = $r->output;
		check("$name: reading files is denied", str_contains($out, $deny), $out);
		check("$name: no MCP servers", str_contains($out, '--strict-mcp-config'), $out);
	}
}
finish();
