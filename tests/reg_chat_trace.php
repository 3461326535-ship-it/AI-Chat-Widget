<?php
// Lightweight per-turn chat trace: structure, timing, and privacy scrubbing.
$base = sys_get_temp_dir() . '/lisun_chat_trace_reg_' . getmypid();
if (!defined('WP_CONTENT_DIR')) define('WP_CONTENT_DIR', $base);
require_once dirname(__DIR__) . '/includes/class-trace.php';
require_once dirname(__DIR__) . '/includes/class-conversation.php';

function verify_step($value, $name) {
    if (!$value) throw new RuntimeException($name);
    echo "OK $name\n";
}
final class LISUN_Trace_Fake_Response {
    public function get_status() { return 200; }
    public function get_data() {
        return ['source' => 'after_sale_tool_loop', 'sources' => [], 'response' => 'hello',
            'messages' => [['type' => 'text', 'content' => 'hello']]];
    }
}

$turn = LISUN_Chat_Trace::begin('chat');
LISUN_Chat_Trace::context(['session_hash' => 'abc123', 'consult_type' => 'after_sale', 'message_chars' => 42]);
LISUN_Chat_Timing::request(function () {
    return LISUN_Chat_Timing::measure('after_sale_tool_loop_step_1', function () { usleep(1000); return 'x'; });
});
LISUN_Chat_Trace::tool('after_sale_unverified', 1, 'get_pi_guidance', [
    'query' => 'My PI is PILS20260654. Email buyer@example.com or call +86 138 0013 8000.',
    'email' => 'buyer@example.com',
], [
    'ok' => true, 'error' => 'none',
    'sources' => [['code' => 'AA-1', 'body' => 'never-store-this-result-body']],
], 42);
LISUN_Chat_Trace::guard('after_sale_unverified', 1, true, 'unverified_pi_gate');
LISUN_Chat_Trace::outcome(new LISUN_Trace_Fake_Response());
$saved_id = LISUN_Chat_Trace::finish();

$records = LISUN_Chat_Trace::recent(5);
$rec = end($records);
$json = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$types = array_column($rec['events'] ?? [], 'type');
verify_step($turn === $saved_id && count($records) === 1 && ($rec['turn_id'] ?? '') === $turn, 'trace records one turn with a stable turn_id');
verify_step(($rec['context']['session_hash'] ?? '') === 'abc123' && ($rec['context']['consult_type'] ?? '') === 'after_sale'
    && isset($rec['duration_ms']) && $rec['duration_ms'] >= 0, 'trace stores context and duration');
verify_step(($rec['outcome']['http_status'] ?? null) === 200 && ($rec['outcome']['source'] ?? '') === 'after_sale_tool_loop'
    && ($rec['outcome']['sources_count'] ?? null) === 0 && ($rec['outcome']['messages_count'] ?? null) === 1
    && ($rec['outcome']['response_chars'] ?? null) === 5, 'trace records response facts without response text');
verify_step(in_array('timing', $types, true) && in_array('tool_call', $types, true) && in_array('guard', $types, true), 'trace includes timing, tool and guard events');
verify_step(strpos($json, 'PILS20260654') === false && strpos($json, 'buyer@example.com') === false
    && strpos($json, '0013 8000') === false && strpos($json, 'never-store-this-result-body') === false,
    'trace scrubs PI/email/phone and never stores raw result bodies');
$tool_ev = null;
foreach ($rec['events'] as $ev) if (($ev['type'] ?? '') === 'tool_call') $tool_ev = $ev;
verify_step(($tool_ev['flow'] ?? '') === 'after_sale_unverified' && ($tool_ev['args']['email'] ?? '') === '[redacted]',
    'trace tags the loop/step/name and redacts sensitive argument keys');
$dayfile = WP_CONTENT_DIR . '/lisun-chat-traces/trace-' . gmdate('Ymd') . '.php';
verify_step(is_file($dayfile) && strpos((string) file_get_contents($dayfile), '<?php exit; ?>') === 0,
    'trace daily file is .php-protected against direct HTTP reads');

foreach (glob(WP_CONTENT_DIR . '/lisun-chat-traces/*') ?: [] as $f) @unlink($f);
@rmdir(WP_CONTENT_DIR . '/lisun-chat-traces');
@rmdir(WP_CONTENT_DIR);
