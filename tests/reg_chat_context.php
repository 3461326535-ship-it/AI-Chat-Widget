<?php
require_once __DIR__ . '/../includes/class-conversation.php';
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task !== 'contact_promise') return ['label' => 'uncertain'];
    $s = strtolower((string) $text);
    return ['label' => (str_contains($s, "won't reach out") || str_contains($s, '打扰')) ? 'promises_no_contact' : 'does_not_promise'];
};
function expect_chat($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
}
$first = ['role'=>'user','content'=>'A','created_at'=>'2026-12-16 12:00:00'];
$last = ['role'=>'user','content'=>'B'];
$merge = static fn($history, $now) => LISUN_Chat_Context::merge('B', $history, $now, 8000);
expect_chat($merge([$first, $last], '2026-12-16 12:00:04') === "A\n---\nB", 'rapid fragments');
expect_chat($merge([$first, ['role'=>'assistant'], $last], '2026-12-16 12:00:04') === 'B', 'answered turn');
expect_chat($merge([$first, $last], '2026-12-16 11:59:59') === 'B', 'future timestamp');
function do_action($name, $steps) { $GLOBALS['timings'] = $steps; }
LISUN_Chat_Timing::request(static fn() => LISUN_Chat_Tools::read('search_manual', static fn() => ['private']));
expect_chat(array_keys($GLOBALS['timings']) === ['search_manual', 'total'], 'timing fields only');

$clean = [LISUN_Chat_Reply::class, 'without_contact_promises'];
expect_chat($clean("Understood. I won't reach out to you.") === 'Thank you for your message.', 'promise reply falls back to a safe acknowledgement');
expect_chat($clean('好的，不会主动打扰您。ZRS-3H 用于灼热丝试验。') === '好的，感谢您的留言。', 'promise reply falls back in Chinese');
expect_chat($clean('Please contact support.') === 'Please contact support.', 'keep public support guidance');

$saved_classifier = LISUN_Chat_NL_Judge::$classifier;
$judge_calls = 0;
LISUN_Chat_NL_Judge::$classifier = static function () use (&$judge_calls) { $judge_calls++; return ['label' => 'uncertain']; };
$uncertain_out = $clean('Understood. We will not contact you again.');
expect_chat($uncertain_out === 'Thank you for your message.', 'uncertain verdict falls back instead of reaching the customer');
$long_promise = 'Understood. ' . str_repeat('We will not contact you again. ', 220);
$long_out = $clean($long_promise);
expect_chat(!str_contains($long_out, 'will not contact'), 'oversized reply is not returned unchecked');
$judge_calls = 0;
$ten_sentence = trim(str_repeat('This is a sentence. ', 10));
$ten_out = $clean($ten_sentence);
expect_chat($judge_calls === 1 && $ten_out === 'Thank you for your message.', 'ten-sentence reply uses one judge call, not one per sentence');
LISUN_Chat_NL_Judge::$classifier = $saved_classifier;
