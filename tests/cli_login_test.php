<?php
/**
 * Signing the command line tool in from the settings page, with a stand-in for the tool: a
 * whole sign-in, and one that was left waiting and is long over. Its process number may belong
 * to some other process by then, which is nobody's business here.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';

use OCA\AIHub\Service\CliLoginService;

$home = AH_TMP . '/home';
mkdir($home);
file_put_contents($home . '/claude', <<<'SH'
#!/bin/sh
if [ "$2" = status ]; then
	[ -f "$HOME/in" ] && echo '{"loggedIn": true, "email": "a@example.org"}' || echo '{"loggedIn": false}'
	exit 0
fi
echo 'Open https://claude.example/oauth/authorize?code=true&state=x to sign in'
read code
[ "$code" = 'good#code' ] && touch "$HOME/in" || echo 'Invalid code'
SH);
chmod($home . '/claude', 0755);
$login = new CliLoginService(config(['getCliPath' => $home . '/claude', 'getCliHome' => $home]), stub(Psr\Log\LoggerInterface::class));

$r = $login->start();
check('the link is there', $r['ok'] && str_contains($r['url'], 'oauth/authorize'), json_encode($r));
check('...and the sign-in waits for the code', $login->status()['waiting'] === true);
$r = $login->finish('bad');
check('a wrong code is refused', !$r['ok'] && $r['detail'] === 'bad code', json_encode($r));
$login->start();
$r = $login->finish('good#code');
check('the right one signs in', $r['ok'] && $r['status']['loggedIn'], json_encode($r));
unlink($home . '/in');

// What an abandoned sign-in leaves behind, its number since given to another process.
$leftOver = static function (int $pid) use ($home): void {
	@mkdir($home . '/.aihub-login', 0700);
	posix_mkfifo($home . '/.aihub-login/in', 0600);
	file_put_contents($home . '/.aihub-login/out', '');
	file_put_contents($home . '/.aihub-login/pid', $pid . "\n");
	touch($home . '/.aihub-login/pid', time() - 7200);
};
$other = proc_open(['sleep', '60'], [], $pipes);
$pid = proc_get_status($other)['pid'];
$leftOver($pid);
check('one left behind two hours ago does not wait any more', $login->status()['waiting'] === false);
$r = $login->start();
usleep(200000);
check('a new sign-in starts', $r['ok'], json_encode($r));
check('...and leaves the other process alone', proc_get_status($other)['running']);
$login->cancel();
if (!proc_get_status($other)['running']) {
	$other = proc_open(['sleep', '60'], [], $pipes);
	$pid = proc_get_status($other)['pid'];
}
$leftOver($pid);
pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): void {
	check('a code for it is answered at once', false, 'it hangs');
	finish();
});
pcntl_alarm(5);
$r = $login->finish('good#code');
pcntl_alarm(0);
check('a code for it is answered at once: too late', $r['detail'] === 'expired', json_encode($r));
check('...and the other process is still there', proc_get_status($other)['running']);
proc_terminate($other);
array_map('unlink', glob($home . '/*'));
rmdir($home);
finish();
