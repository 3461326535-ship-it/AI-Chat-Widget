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
expect_chat($clean("Understood. I won't reach out to you.") === 'Understood.', 'no implied delivery guarantee');
expect_chat($clean('好的，不会主动打扰您。ZRS-3H 用于灼热丝试验。') === 'ZRS-3H 用于灼热丝试验。', 'keep the technical answer');
expect_chat($clean('Please contact support.') === 'Please contact support.', 'keep public support guidance');

$saved_classifier = LISUN_Chat_NL_Judge::$classifier;
LISUN_Chat_NL_Judge::$classifier = static fn() => ['label' => 'uncertain'];
$uncertain_out = $clean('Understood. We will not contact you again.');
expect_chat(!str_contains($uncertain_out, 'will not contact'), 'uncertain contact promise is filtered conservatively');
$long_promise = 'Understood. ' . str_repeat('We will not contact you again. ', 220);
$long_out = $clean($long_promise);
expect_chat(!str_contains($long_out, 'will not contact'), 'oversized reply is not returned unchecked');
LISUN_Chat_NL_Judge::$classifier = $saved_classifier;
