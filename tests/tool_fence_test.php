<?php
/** A tool call or an answer whose text holds ``` of its own (an example of code) is read whole. */
declare(strict_types=1);
require __DIR__ . '/boot.php';

use OCA\AIHub\Service\HubService;

$code = "Run this:\n```bash\nls -la\n```\nand then:\n```\nexit\n```";
foreach (['pretty' => JSON_PRETTY_PRINT, 'on one line' => 0] as $how => $flags) {
	$json = json_encode(['tool' => 'write', 'args' => ['text' => $code, 'n' => [1, 2]]], $flags | JSON_UNESCAPED_SLASHES);
	$p = HubService::parse("I will write it.\n```ai-hub-tool\n$json\n```\nDone, I wrote it.");
	check("a call with code in its text, $how: read whole", ($p['tool']['args']['text'] ?? '') === $code, json_encode($p));
	check('...the words before it, and nothing after it', $p['text'] === 'I will write it.' && !str_contains($p['kept'] ?? 'Done', 'Done') && str_ends_with($p['kept'] ?? '', '```'), json_encode($p));
}
$p = HubService::parse("```ai-hub-tool\n" . json_encode(['tool' => 'write', 'args' => ['text' => $code]]) . '```');
check('the closing fence on the same line', ($p['tool']['args']['text'] ?? '') === $code, json_encode($p));
$p = HubService::parse("```ai-hub-tool\n{\"tool\": \"a\", \"args\": {}}\n```\n```ai-hub-tool\n{\"tool\": \"b\", \"args\": {}}\n```");
check('two calls: the first', ($p['tool']['tool'] ?? '') === 'a', json_encode($p));
$p = HubService::parse("Here it is.\n```ai-hub-answer\n" . json_encode(['body' => $code]) . "\n```\nBye.");
check('an answer in the app\'s shape, with code in it', ($p['answer']['body'] ?? '') === $code && $p['text'] === "Here it is.\n\nBye.", json_encode($p));
$p = HubService::parse("```ai-hub-answer\nnot json\n```\nWords.");
check('an answer block that is not JSON', $p['answer'] === null && $p['text'] === 'Words.', json_encode($p));
$p = HubService::parse("An example:\n$code\nThat is all.");
check('code in a plain answer is left alone', $p['tool'] === null && $p['text'] === "An example:\n$code\nThat is all.", json_encode($p));

$got = null;
$hub = hub(['engines' => engines(scriptedEngine([toolBlock('write', ['text' => $code]), 'Written.', 'OK']))]);
$hub->registerScenario('myapp', 'helper', ['language' => false, 'tools' => ['write' => ['kind' => 'create', 'run' => function ($u, $a) use (&$got) { $got = $a['text']; return 'ok'; }]]]);
$x = $hub->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => 'Write the example']]);
check('the tool gets the text whole, and the person never sees the block', $got === $code && $x['text'] === 'Written.', json_encode([$got, $x]));
finish();
