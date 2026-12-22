<?php
/**
 * A stand-in for an AI company's API, for the tests here: a real HTTP server on a port of this
 * machine, asked through a real HTTP client, answering what the test put in its list. No
 * request leaves the machine.
 *
 *     $ai = mockAi([['json' => [...]], ['status' => 529, 'json' => [...], 'headers' => ['retry-after' => '1']]]);
 *     $engine = httpEngine('claude', $ai->port);
 *     ...
 *     $ai->requests();   // what was asked, in order: ['path' =>, 'headers' =>, 'body' =>, 'at' =>]
 *
 * An answer: 'status' (200), 'headers', 'json' or 'body' (as it is), 'delay' in seconds before
 * it, 'cut' to break the connection after that many bytes of the body. The last one repeats.
 */
declare(strict_types=1);

if (PHP_SAPI === 'cli' && isset($argv[1]) && $argv[1] === '--serve') {
	$dir = $argv[2];
	$server = stream_socket_server('tcp://127.0.0.1:0', $no, $why);
	file_put_contents($dir . '/port.tmp', (string)parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT));
	rename($dir . '/port.tmp', $dir . '/port');
	$answers = json_decode((string)file_get_contents($dir . '/answers'), true);
	$parent = posix_getppid();
	for ($n = 0; ; ) {
		$conn = @stream_socket_accept($server, 1);
		if (posix_getppid() !== $parent) {
			exit(0); // the test is gone
		}
		if ($conn === false) {
			continue;
		}
		$head = '';
		while (!str_contains($head, "\r\n\r\n") && ($chunk = fread($conn, 8192)) !== false && $chunk !== '') {
			$head .= $chunk;
		}
		[$head, $body] = explode("\r\n\r\n", $head, 2) + ['', ''];
		$length = preg_match('/^content-length:\s*(\d+)/mi', $head, $m) ? (int)$m[1] : 0;
		if (preg_match('/^expect:\s*100/mi', $head)) {
			fwrite($conn, "HTTP/1.1 100 Continue\r\n\r\n");
		}
		while (strlen($body) < $length && ($chunk = fread($conn, 65536)) !== false && $chunk !== '') {
			$body .= $chunk;
		}
		file_put_contents($dir . '/requests', json_encode(['path' => explode(' ', $head)[1] ?? '', 'headers' => $head, 'body' => $body, 'at' => microtime(true)]) . "\n", FILE_APPEND);
		$a = $answers[min($n, count($answers) - 1)];
		$n++;
		if (isset($a['delay'])) {
			usleep((int)($a['delay'] * 1000000));
		}
		$out = $a['body'];
		$h = 'HTTP/1.1 ' . ($a['status'] ?? 200) . " Mock\r\ncontent-type: application/json\r\nconnection: close\r\ncontent-length: " . strlen($out) . "\r\n";
		foreach ($a['headers'] ?? [] as $k => $v) {
			$h .= $k . ': ' . $v . "\r\n";
		}
		@fwrite($conn, $h . "\r\n" . (isset($a['cut']) ? substr($out, 0, $a['cut']) : $out));
		fclose($conn);
	}
}

function mockAi(array $answers): object {
	static $n = 0;
	$dir = AH_TMP . '/mock' . (++$n);
	mkdir($dir, 0700);
	foreach ($answers as &$a) {
		$a['body'] ??= json_encode($a['json'] ?? new stdClass(), JSON_UNESCAPED_UNICODE);
		unset($a['json']);
	}
	unset($a);
	file_put_contents($dir . '/answers', json_encode($answers));
	$process = proc_open([PHP_BINARY, __FILE__, '--serve', $dir], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
	$until = microtime(true) + 10;
	while (!is_file($dir . '/port') && microtime(true) < $until) {
		usleep(10000);
	}
	return new class($dir, $process, (int)@file_get_contents($dir . '/port')) {
		public function __construct(private string $dir, private $process, public int $port) {
		}
		public function requests(): array {
			return array_map(static fn ($l) => json_decode($l, true), @file($this->dir . '/requests') ?: []);
		}
		public function __destruct() {
			proc_terminate($this->process, 9);
			proc_close($this->process);
			array_map('unlink', glob($this->dir . '/*') ?: []);
			@rmdir($this->dir);
		}
	};
}

/**
 * One of AI-Hub's own HTTP engines ('claude', 'gemini' or 'openai'), whose every request goes
 * to the stand-in at $port over Guzzle, the client Nextcloud's own is made of.
 */
function httpEngine(string $kind, int $port, array $config = []): OCA\AIHub\Engine\IEngine {
	$send = static function (string $method, string $url, array $o) use ($port) {
		$path = parse_url($url, PHP_URL_PATH) . (parse_url($url, PHP_URL_QUERY) !== null ? '?' . parse_url($url, PHP_URL_QUERY) : '');
		unset($o['nextcloud']);
		return new OC\Http\Client\Response((new GuzzleHttp\Client(['proxy' => '']))->request($method, 'http://127.0.0.1:' . $port . $path, $o));
	};
	$client = stub(OCP\Http\Client\IClient::class, [
		'get' => static fn (string $u, array $o = []) => $send('GET', $u, $o),
		'post' => static fn (string $u, array $o = []) => $send('POST', $u, $o),
	]);
	$class = ['claude' => OCA\AIHub\Engine\ClaudeApiEngine::class, 'gemini' => OCA\AIHub\Engine\GeminiApiEngine::class, 'openai' => OCA\AIHub\Engine\OpenAiCompatEngine::class][$kind];
	return new $class(
		config($config + ['getRequestTimeout' => 20, 'getOpenAiBaseUrl' => 'http://ai.invalid/v1']),
		stub(OCP\Http\Client\IClientService::class, ['newClient' => static fn () => $client]),
		new Psr\Log\NullLogger(),
	);
}

/** A Claude answer holding $text, as the Messages API gives it. */
function claudeSays(string $text, string $stop = 'end_turn', array $more = []): array {
	return ['json' => $more + ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test', 'content' => $text === '' ? [] : [['type' => 'text', 'text' => $text]], 'stop_reason' => $stop, 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]];
}

/** The Messages API's error answer. */
function claudeError(int $status, string $type, string $message, array $headers = [], array $details = []): array {
	return ['status' => $status, 'headers' => $headers, 'json' => ['type' => 'error', 'error' => ['type' => $type, 'message' => $message] + ($details === [] ? [] : ['details' => $details])]];
}
