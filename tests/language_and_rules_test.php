<?php
/**
 * What the model is told of the language, and of what it may say:
 * - an app that says the language itself ('language' => false) is not contradicted by the hub;
 * - plain conversation, with no tools, may draw on general knowledge.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';

$system = static function (array $spec, string $text, string $context = '', array $config = []): string {
	$engine = fakeEngine();
	$hub = hub(['engines' => engines($engine), 'config' => config($config)]);
	$hub->registerScenario('myapp', 'helper', $spec);
	$hub->askNow('alice', 'myapp', 'helper', [['role' => 'user', 'text' => $text]], ['context' => $context]);
	return $engine->calls[0]['system'];
};
$line = "latest message is written in";
$tool = ['look' => ['description' => 'Look', 'kind' => 'read', 'run' => static fn () => 1]];

echo "-- language\n";
$s = $system(['language' => false], "富士山の高さは？\n\n[Reply to this message in Japanese.]", 'Write your entire reply in Japanese.');
check('a short Japanese question from Talk-Bot is not called English', !str_contains($s, $line), substr($s, -400));
$s = $system(['language' => false], "日本でいちばん高い山はどこですか？教えてください。\n\n[Reply to this message in English.]", 'Write your entire reply in English.');
check('?lang en: a Japanese question is not to be answered in Japanese', !str_contains($s, $line), substr($s, -400));
$s = $system(['language' => null], '日本でいちばん高い山はどこですか？');
check('an app that leaves the language to the hub: the line is there', str_contains($s, $line . ' Japanese'), substr($s, -400));
check('...and leaves room for a translation', str_contains($s, 'unless they ask for another one'), substr($s, -400));
$s = $system(['language' => 'de'], '日本でいちばん高い山はどこですか？');
check('an app that names a language: that one only', !str_contains($s, $line) && str_contains($s, 'code de'), substr($s, -400));

echo "-- general knowledge\n";
$strict = 'Say only what you know: from the question';
$s = $system(['language' => false], 'Why is the sky blue?', 'Write your entire reply in Japanese.');
check('no tools (Talk-Bot): general questions are answered from what the model knows', !str_contains($s, $strict) && str_contains($s, 'from what you know') && !str_contains($s, 'nothing guessed'), $s);
check('...still nothing made up, and nothing claimed as done', str_contains($s, 'never make up a source') && str_contains($s, 'never say you did something'), $s);
$s = $system(['language' => false, 'tools' => $tool], 'Why is the sky blue?');
check('with tools: the strict rule, as before', str_contains($s, $strict) && str_contains($s, 'nothing guessed'), $s);
$s = $system(['language' => false, 'tools' => $tool], 'x', '', ['getAppPerms' => ['read' => false, 'search' => true, 'create' => true, 'update' => true, 'delete' => true, 'admin' => false]]);
check('with tools the administrator switched off: the strict rule too', str_contains($s, $strict), $s);
$hub = hub();
$s = call($hub, 'systemPrompt', [call($hub, 'summarySpec', ['ja']) + ['denied' => []], '', false]);
check('a summary keeps to the conversation it sums up', str_contains($s, $strict), $s);
finish();
