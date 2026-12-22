<?php
/** An app that registers two scenarios is noted once, not twice in every request. */
declare(strict_types=1);
require __DIR__ . '/boot.php';

$stored = [];
$writes = 0;
$appConfig = stub(OCP\IAppConfig::class, [
	'getValueString' => static function ($a, $k, $d = '') use (&$stored) { return $stored[$k] ?? $d; },
	'setValueString' => static function ($a, $k, $v) use (&$stored, &$writes) { $stored[$k] = $v; $writes++; return true; },
]);
$request = static function (array $names) use ($appConfig, &$writes): int {
	$writes = 0;
	$hub = hub(['config' => build(OCA\AIHub\Service\ConfigService::class, ['appConfig' => $appConfig])]);
	foreach ($names as $name) {
		$hub->registerScenario('netbase', $name, []);
	}
	return $writes;
};
$request(['data', 'admin']);
check('two scenarios, the requests after the first: nothing is written', [$request(['data', 'admin']), $request(['data', 'admin'])] === [0, 0], json_encode($stored));
$seen = json_decode($stored['apps_seen'], true)['netbase'] ?? [];
check('both are on the list', ($seen['scenarios'] ?? null) === ['admin', 'data'], $stored['apps_seen']);
check('a new scenario is written, once', $request(['data', 'admin', 'extra']) === 1 && $request(['data', 'admin', 'extra']) === 0, $stored['apps_seen']);
$all = json_decode($stored['apps_seen'], true);
$all['netbase']['seen'] = time() - 4000;
$stored['apps_seen'] = json_encode($all);
check('an hour later: written once', $request(['data', 'admin', 'extra']) === 1, $stored['apps_seen']);
finish();
