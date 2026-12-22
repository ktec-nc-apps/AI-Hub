<?php
/** The list of apps that can use AI-Hub, on Nextcloud 30 and 31, whose app manager has fewer methods. */
declare(strict_types=1);
require __DIR__ . '/boot.php';

mkdir(AH_TMP . '/regibase/appinfo', 0700, true);
file_put_contents(AH_TMP . '/regibase/appinfo/ai-hub.json', '{"ai-hub": 1, "scenarios": ["helper"]}');
// OCP\App\IAppManager as each version has it: the methods it lacks are not there at all.
$common = 'public function getAppPath(string $id) { return AH_TMP . "/" . $id; } public function getAppInfo(string $id) { return ["name" => "RegiBase"]; }
	public function isInstalled($id) { return $id === "regibase"; } public function getInstalledApps() { return ["files"]; }';
eval("class Manager30 { $common }");
eval("class Manager31 { $common public function getAllAppsInAppsFolders(): array { return ['files', 'regibase']; } }");
eval("class Manager32 { public function getAppPath(string \$id) { return AH_TMP . '/' . \$id; } public function getAppInfo(string \$id) { return ['name' => 'RegiBase']; }
	public function getAllAppsInAppsFolders(): array { return ['files', 'regibase']; } public function isEnabledForAnyone(\$id): bool { return \$id === 'regibase'; } }");
class OC_App {
	public static function getAllApps(): array {
		return ['files', 'regibase'];
	}
}
$service = file_get_contents(AH_LIB . '/Service/MarkerService.php');
// The property's type is Nextcloud 35's interface, which these are not: the same code, untyped.
eval('?>' . str_replace(['private IAppManager $appManager', 'class MarkerService', 'declare(strict_types=1);'], ['private $appManager', 'class MarkerServiceUntyped', ''], $service));
foreach ([30, 31, 32] as $v) {
	$m = 'Manager' . $v;
	$got = attempt("Nextcloud $v", fn () => (new OCA\AIHub\Service\MarkerServiceUntyped(new $m()))->compatibleApps());
	check("Nextcloud $v: the app is listed, as enabled", ($got['regibase']['enabled'] ?? null) === true && count($got ?? []) === 1, json_encode($got));
}
@unlink(AH_TMP . '/regibase/appinfo/ai-hub.json');
@rmdir(AH_TMP . '/regibase/appinfo');
@rmdir(AH_TMP . '/regibase');
finish();
