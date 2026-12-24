<?php
/**
 * Why the AI service stopped, and what is done about it: an answer cut off at the length limit
 * says so, a refusal is not an answer, a paused web search is carried on, a busy service is
 * asked again after the wait it names, and effort goes only to a model that takes it.
 *
 * Against a stand-in for the services on a port of this machine (mock_ai.php), after
 *   https://platform.claude.com/docs/en/build-with-claude/handling-stop-reasons
 *   https://platform.claude.com/docs/en/api/errors  .../api/rate-limits  .../build-with-claude/effort
 *   https://aistudio.google.com/api-reference/generate-content
 *   https://developers.openai.com/api/docs/guides/error-codes
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/mock_ai.php';

use OCA\AIHub\Engine\TurnResult;

/** Ask $kind's engine one question against $answers. @return array{0: ?TurnResult, 1: list<array>, 2: float} */
function askOnce(string $kind, array $answers, array $config = [], array $options = []): array {
	$ai = mockAi($answers);
	$t = microtime(true);
	$r = attempt($kind, fn () => httpEngine($kind, $ai->port, $config)->run([], 'question', 'system', false, $options));
	return [$r, $ai->requests(), microtime(true) - $t];
}
function show(?TurnResult $r): string {
	return $r === null ? 'none' : json_encode([$r->kind, $r->output, $r->detail, $r->truncated ?? null, $r->reason ?? null], JSON_UNESCAPED_UNICODE);
}

echo "-- Claude\n";
[$r, $q] = askOnce('claude', [claudeSays('All of it.')]);
check('a whole answer is an answer, asked for once', $r?->isOk() && $r->output === 'All of it.' && !($r->truncated ?? false) && count($q) === 1, show($r));
[$r] = askOnce('claude', [claudeSays('The first half of', 'max_tokens')]);
check('max_tokens: the words so far, marked as cut off', $r?->isOk() && $r->output === 'The first half of' && ($r->truncated ?? false), show($r));
[$r] = askOnce('claude', [claudeSays('The first half of', 'model_context_window_exceeded')]);
check('model_context_window_exceeded: cut off as well', $r?->isOk() && ($r->truncated ?? false), show($r));
[$r] = askOnce('claude', [claudeSays('', 'max_tokens')]);
check('max_tokens before a word was written: an error that says why', !$r?->isOk() && ($r->reason ?? '') === 'cut-off', show($r));
[$r] = askOnce('claude', [claudeSays('Sure, the first step is', 'refusal', ['stop_details' => ['type' => 'refusal', 'category' => 'cyber', 'explanation' => null]])]);
check('refusal: what was written until then is not an answer', !$r?->isOk() && ($r->reason ?? '') === 'refusal' && $r->output === '', show($r));

$paused = ['json' => ['content' => [['type' => 'text', 'text' => 'Let me look. '], ['type' => 'server_tool_use', 'id' => 'srv_1', 'name' => 'web_search', 'input' => new stdClass()]], 'stop_reason' => 'pause_turn']];
[$r, $q] = askOnce('claude', [$paused, claudeSays('It is 42.')], [], ['search' => true]);
$second = json_decode($q[1]['body'] ?? '{}');
$last = isset($second->messages) ? end($second->messages) : null;
check('pause_turn: the turn is carried on to its end', $r?->isOk() && $r->output === 'Let me look. It is 42.' && count($q) === 2, show($r) . ' requests ' . count($q));
check('...by handing the service its own words back unchanged, last of all', ($last->role ?? '') === 'assistant' && json_encode($last->content ?? null) === json_encode(json_decode(json_encode($paused['json']['content']))), json_encode($last));
check('...with the same tools', json_encode($second->tools ?? 1) === json_encode(json_decode($q[0]['body'] ?? '{}')->tools ?? 2));
[$r, $q] = askOnce('claude', [$paused]);
check('a turn that is paused for ever ends, marked as cut off', $r?->isOk() && ($r->truncated ?? false) && count($q) === 6, show($r) . ' requests ' . count($q));

$busy = claudeError(429, 'rate_limit_error', 'Too many requests', ['retry-after' => '2']);
[$r, $q, $t] = askOnce('claude', [$busy, claudeSays('Here.')]);
check('429: asked again, and answered', $r?->isOk() && $r->output === 'Here.' && count($q) === 2, show($r));
check('...no sooner than the service said (2 s)', count($q) === 2 && $q[1]['at'] - $q[0]['at'] >= 1.9, count($q) === 2 ? (string)($q[1]['at'] - $q[0]['at']) : 'not asked again');
$over = claudeError(529, 'overloaded_error', 'Overloaded', ['retry-after' => '0']);
[$r, $q] = askOnce('claude', [$over, $over, claudeSays('Here.')]);
check('529 twice: the third try answers', $r?->isOk() && count($q) === 3, show($r));
[$r, $q] = askOnce('claude', [$over]);
check('529 without end: given up after three tries, as "overloaded"', !$r?->isOk() && ($r->reason ?? '') === 'overloaded' && count($q) === 3, show($r) . ' requests ' . count($q));
[$r, $q, $t] = askOnce('claude', [claudeError(429, 'rate_limit_error', 'Too many requests', ['retry-after' => '3600'])]);
check('429 with an hour to wait: said at once, not waited for', !$r?->isOk() && ($r->reason ?? '') === 'overloaded' && count($q) === 1 && $t < 5, show($r) . ' ' . round($t, 1) . ' s');
[$r, $q] = askOnce('claude', [claudeError(429, 'rate_limit_error', 'You have reached your API usage limits', [], ['error_code' => 'enforced_spend_limit_reached'])]);
check('429 for a spent budget: not asked again, and the service\'s own words are kept', !$r?->isOk() && count($q) === 1 && ($r->reason ?? null) === '' && str_contains($r->detail, 'usage limits'), show($r));
[$r, $q] = askOnce('claude', [claudeError(500, 'api_error', 'Internal', ['x-should-retry' => 'false']), claudeSays('Here.')]);
check('x-should-retry: false is followed', !$r?->isOk() && count($q) === 1, show($r));
[$r, $q] = askOnce('claude', [claudeError(400, 'invalid_request_error', 'Bad request'), claudeSays('Here.')]);
check('400: not asked again', !$r?->isOk() && count($q) === 1 && $r->detail === 'Bad request', show($r));
[$r, $q] = askOnce('claude', [claudeError(401, 'authentication_error', 'invalid x-api-key')]);
check('401: a sign-in failure, as before', $r?->kind === TurnResult::KIND_AUTH_ERROR && count($q) === 1, show($r));
[$r, $q] = askOnce('claude', [['cut' => 40] + claudeSays('A long answer that never arrives whole.'), claudeSays('Here.')]);
check('the connection breaks in the middle of an answer: asked again', $r?->isOk() && $r->output === 'Here.' && count($q) === 2, show($r));
[$r, $q] = askOnce('claude', [['body' => '{"content": [{"type": "text", "te']]);
check('an answer that is not JSON is an error that says so', !$r?->isOk() && str_contains($r->detail, 'could not be read'), show($r));
[$r, $q, $t] = askOnce('claude', [['delay' => 4] + claudeSays('Late.')], ['getRequestTimeout' => 2]);
check('no answer within the time limit: "timeout", and the limit holds for all tries together', !$r?->isOk() && ($r->reason ?? '') === 'timeout' && $t < 4, show($r) . ' ' . round($t, 1) . ' s');

echo "-- effort\n";
$effort = static function (string $model, string $set): string {
	[, $q] = askOnce('claude', [claudeSays('ok')], ['getModel' => $model, 'getEffort' => $set]);
	return json_decode($q[0]['body'] ?? '{}', true)['output_config']['effort'] ?? '-';
};
foreach ([
	['claude-opus-5-6', 'max', 'max'], ['claude-sonnet-5-6', 'xhigh', 'xhigh'], ['claude-fable-5-2', 'xhigh', 'xhigh'], ['claude-haiku-5-5', 'high', 'high'], ['claude-opus-4-7', 'xhigh', 'xhigh'],
	['claude-opus-4-6', 'xhigh', 'high'], ['claude-sonnet-4-6', 'max', 'max'], ['claude-opus-4-5-20251101', 'max', 'high'],
	['claude-haiku-4-5', 'high', '-'], ['claude-haiku-4-5-20251001', 'low', '-'], ['claude-sonnet-4-5', 'high', '-'], ['claude-opus-4-20250514', 'high', '-'], ['some-other-model', 'high', '-'],
] as [$model, $set, $want]) {
	$got = $effort($model, $set);
	check("$model with \"$set\" set: " . ($want === '-' ? 'no effort sent' : "\"$want\" sent"), $got === $want, $got);
}

echo "-- Gemini\n";
$gemini = static fn (string $text, string $stop) => ['json' => ['candidates' => [['content' => ['parts' => [['text' => 'thinking...', 'thought' => true], ['text' => $text]]], 'finishReason' => $stop]]]];
[$r] = askOnce('gemini', [$gemini('All of it.', 'STOP')]);
check('STOP: the answer, without the model\'s thinking', $r?->isOk() && $r->output === 'All of it.', show($r));
[$r] = askOnce('gemini', [$gemini('Half of', 'MAX_TOKENS')]);
check('MAX_TOKENS: marked as cut off', $r?->isOk() && ($r->truncated ?? false), show($r));
[$r] = askOnce('gemini', [$gemini('Half of', 'SAFETY')]);
check('SAFETY: a refusal, not an answer', !$r?->isOk() && ($r->reason ?? '') === 'refusal', show($r));
[$r] = askOnce('gemini', [['json' => ['promptFeedback' => ['blockReason' => 'PROHIBITED_CONTENT']]]]);
check('a blocked question: a refusal, not "empty"', !$r?->isOk() && ($r->reason ?? '') === 'refusal', show($r));
[$r] = askOnce('gemini', [$gemini('{"x', 'MALFORMED_RESPONSE')]);
check('MALFORMED_RESPONSE: an error', !$r?->isOk(), show($r));
[$r, $q] = askOnce('gemini', [['status' => 503, 'json' => ['error' => ['code' => 503, 'message' => 'The model is overloaded.', 'status' => 'UNAVAILABLE']]], $gemini('Here.', 'STOP')]);
check('503: asked again', $r?->isOk() && $r->output === 'Here.' && count($q) === 2, show($r));

echo "-- OpenAI and compatible\n";
$openai = static fn (?string $text, string $stop, array $more = []) => ['json' => ['choices' => [['message' => ['role' => 'assistant', 'content' => $text] + $more, 'finish_reason' => $stop]]]];
[$r] = askOnce('openai', [$openai('All of it.', 'stop')]);
check('stop: the answer', $r?->isOk() && $r->output === 'All of it.' && !($r->truncated ?? false), show($r));
[$r] = askOnce('openai', [$openai('Half of', 'length')]);
check('length: marked as cut off', $r?->isOk() && ($r->truncated ?? false), show($r));
[$r] = askOnce('openai', [$openai('Half of', 'content_filter')]);
check('content_filter: a refusal', !$r?->isOk() && ($r->reason ?? '') === 'refusal', show($r));
[$r] = askOnce('openai', [$openai(null, 'stop', ['refusal' => 'I cannot help with that.'])]);
check('message.refusal: a refusal, not "empty"', !$r?->isOk() && ($r->reason ?? '') === 'refusal', show($r));
[$r, $q] = askOnce('openai', [['status' => 429, 'headers' => ['retry-after' => gmdate('D, d M Y H:i:s', time() + 2) . ' GMT'], 'json' => ['error' => ['message' => 'Rate limit reached', 'type' => 'rate_limit_error']]], $openai('Here.', 'stop')]);
check('429 with a date to wait for: asked again', $r?->isOk() && count($q) === 2, show($r));
[$r, $q] = askOnce('openai', [['status' => 429, 'json' => ['error' => ['message' => 'You exceeded your current quota', 'code' => 'insufficient_quota']]]]);
check('429 for a spent quota: not asked again', !$r?->isOk() && count($q) === 1 && ($r->reason ?? null) === '', show($r));
[$r] = askOnce('openai', [['json' => ['choices' => [['message' => ['role' => 'assistant', 'content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'Let me add.']]], ['type' => 'text', 'text' => 'It is '], ['type' => 'text', 'text' => '42.']]], 'finish_reason' => 'stop']]]]]);
check('an answer in parts (Mistral\'s reasoning models): its text, without the thinking', $r?->isOk() && $r->output === 'It is 42.', show($r));
[$r] = askOnce('openai', [$openai("<think>\nI could call\n```ai-hub-tool\n{\"tool\": \"delete_all\"}\n```\nbut no.\n</think>\n\nUse <think> with care.", 'stop')]);
check('thinking before the answer (Groq): only the answer', $r?->isOk() && $r->output === 'Use <think> with care.', show($r));
[$r] = askOnce('openai', [$openai("<think>\nFirst I", 'length')]);
check('...cut off while it was still thinking: no answer', !$r?->isOk() && ($r->reason ?? '') === 'cut-off', show($r));
[$r] = askOnce('openai', [$openai('<think> is a tag.', 'stop')]);
check('...an answer about the tag itself: as it is', $r?->isOk() && $r->output === '<think> is a tag.', show($r));
[$r] = askOnce('openai', [['status' => 403, 'json' => ['error' => ['code' => 403, 'message' => 'Your input was flagged', 'metadata' => ['reasons' => ['violence'], 'flagged_input' => 'a…b', 'provider_name' => 'P', 'model_slug' => 'm']]]]]);
check('403 for a flagged question (OpenRouter): a refusal, not "sign in again"', !$r?->isOk() && $r->kind !== OCA\AIHub\Engine\TurnResult::KIND_AUTH_ERROR && ($r->reason ?? '') === 'refusal', show($r));
[$r] = askOnce('openai', [['status' => 403, 'json' => ['error' => ['code' => 403, 'message' => 'Key has no access']]]]);
check('any other 403: not signed in, as before', $r?->kind === OCA\AIHub\Engine\TurnResult::KIND_AUTH_ERROR, show($r));

echo "-- the Assistant (Task Processing)\n";
foreach ([OCA\AIHub\TaskProcessing\TextToTextProvider::class, OCA\AIHub\TaskProcessing\TextToTextChatProvider::class] as $class) {
	$short = substr($class, strrpos($class, '\\') + 1);
	$task = static function (array $answer) use ($class): string {
		$ai = mockAi([$answer]);
		$engines = engines(httpEngine('claude', $ai->port));
		$p = build($class, ['config' => config(), 'engines' => $engines, 'hub' => hub(['engines' => $engines])]);
		try {
			return $p->process('alice', ['input' => 'hello', 'history' => []], static fn () => true)['output'];
		} catch (RuntimeException $e) {
			return 'error: ' . $e->getMessage();
		}
	};
	$got = $task(claudeSays('Half of', 'max_tokens'));
	check("$short: an answer that was cut off says so", str_starts_with($got, 'Half of') && str_contains($got, 'stops here'), $got);
	$got = $task(claudeSays('Sure, first', 'refusal'));
	check("$short: a refusal is an error in words", str_starts_with($got, 'error: ') && str_contains($got, 'declined'), $got);
}
finish();
