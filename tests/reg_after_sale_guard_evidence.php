<?php
require_once __DIR__ . '/_reflect.php';
$GLOBALS['__options'] = [];
function get_option($n, $d = false) { return $GLOBALS['__options'][$n] ?? $d; }
function get_transient($n) { return false; }
function set_transient($n, $v, $t) { return true; }
$root = dirname(__DIR__);
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', $root . '/');
require_once $root . '/includes/class-engine.php';
require_once $root . '/includes/class-after-sale-tool-loop.php';

// No LLM call is needed for this isolated proof: the contact filter passes the
// valid reply through, and the real model-code guard does the rest.
LISUN_Chat_NL_Judge::$classifier = static function () { return ['label' => 'does_not_promise']; };

$evidence_method = lisun_method('LISUN_Chat_After_Sale_Tool_Loop', 'after_sale_guard_evidence');
$evidence = $evidence_method->invoke(null, 'search_manual', [
    'ok' => true, 'tool' => 'search_manual', 'product_code' => 'AA-12',
    'query' => 'XQ-99999-Z power switch', 'has_manual_excerpt' => true,
    'manual_context' => '<manual_excerpt>Check the power switch.</manual_excerpt>',
    'note' => 'Treat these manual excerpts as the troubleshooting evidence.',
]);
if (!is_string($evidence) || str_contains($evidence, 'XQ-99999-Z')) {
    throw new RuntimeException('query echo leaked into after-sale guard evidence');
}
if (!str_contains($evidence, 'Check the power switch.')) {
    throw new RuntimeException('actual manual content missing from guard evidence');
}

LISUN_Chat_NL_Judge::$classifier = static function ($task) {
    return ['label' => $task === 'contact_promise' ? 'does_not_promise' : 'uncertain'];
};
$guard = LISUN_Online_Chat_Engine::guard_tool_answer(
    'For XQ-99999-Z, check the power switch.', $evidence, 'The screen is still black.'
);
if (empty($guard['rejected']) || !in_array('XQ-99999-Z', (array) ($guard['invalid_models'] ?? []), true)
    || str_contains((string) ($guard['response'] ?? ''), 'XQ-99999-Z')) {
    throw new RuntimeException('invented after-sale SKU was not rejected');
}
echo "OK after-sale guard evidence excludes query echo and rejects invented SKU\n";
