<?php
require_once __DIR__ . '/_bootstrap.php';
define('LISUN_ONLINE_CHAT_DIR', dirname(__DIR__) . '/');

$GLOBALS['opts'] = [
    'lisun_online_presale_tool_loop' => 'active',
    'lisun_online_system_prompt_presale' => 'You are a test sales assistant for LISUN.',
    'lisun_online_routing_pre_sale' => 'active',
];
$GLOBALS['cache'] = [];
$GLOBALS['events'] = [];
$GLOBALS['rag_results'] = [];

function get_option($key, $default = false) {
    return array_key_exists($key, $GLOBALS['opts']) ? $GLOBALS['opts'][$key] : $default;
}
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $val, $ttl) { $GLOBALS['cache'][$key] = $val; return true; }
function delete_transient($key) { unset($GLOBALS['cache'][$key]); }
function apply_filters($tag, $value) { return $value; }
function do_action($tag, ...$args) { $GLOBALS['events'][] = [$tag, $args]; }

require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-engine.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-tool-loop.php';
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task === 'trivial_query') return ['label' => 'substantive'];
    if ($task === 'profile_inquiry') return ['label' => 'not_profile'];
    if ($task === 'contact_promise') return ['label' => 'does_not_promise'];
    return ['label' => 'uncertain'];
};

class LISUN_Online_Chat_LLM_Failover {
    public static $queue = [];
    public static $calls = [];
    public static $native_turns = [];
    public static $native_calls = [];
    public function has_providers() { return true; }
    public function has_tool_providers() { return !empty(self::$native_turns); }
    public function generate_tool_turn($system_prompt, $messages, $tools, $images = []) {
        self::$native_calls[] = ['system' => $system_prompt, 'messages' => $messages, 'tools' => $tools, 'images' => $images];
        return array_shift(self::$native_turns);
    }
    public function generate($system_prompt, $messages, $images = []) {
        self::$calls[] = ['system' => $system_prompt, 'messages' => $messages, 'images' => $images];
        $next = array_shift(self::$queue);
        return $next === null ? null : ['response' => $next, 'source' => 'mock'];
    }
    public function generate_plan($system_prompt, $messages, $images = []) {
        self::$calls[] = ['system' => $system_prompt, 'messages' => $messages, 'images' => $images, 'plan' => true];
        $next = array_shift(self::$queue);
        return $next === null ? null : ['response' => $next, 'source' => 'mock'];
    }
}

class LISUN_Online_Chat_RAG {
    public static $queries = [];
    public static function search($q) { self::$queries[] = (string) $q; return $GLOBALS['rag_results']; }
    public static function exact_product_url($code) { return 'https://example.test/product/' . strtolower($code); }
}

function check_tool($cond, $label) {
    if (!$cond) throw new RuntimeException($label);
    echo "PASS $label\n";
}
function reset_loop($queue, $opt = []) {
    LISUN_Online_Chat_LLM_Failover::$queue = $queue;
    LISUN_Online_Chat_LLM_Failover::$calls = [];
    LISUN_Online_Chat_LLM_Failover::$native_turns = [];
    LISUN_Online_Chat_LLM_Failover::$native_calls = [];
    $GLOBALS['events'] = [];
    $GLOBALS['rag_results'] = [];
    $GLOBALS['opts'] = [
        'lisun_online_presale_tool_loop' => 'active',
        'lisun_online_system_prompt_presale' => 'You are a test sales assistant for LISUN.',
    ] + $opt;
}

// 1. A real loop: search_products -> get_product_details -> final answer.
reset_loop([
    '{"type":"tool","name":"search_products","arguments":{"query":"SC-015"}}',
    '{"type":"tool","name":"get_product_details","arguments":{"code":"SC-015"}}',
    '{"type":"final","answer":"The SC-015 is the dustproof test chamber for IP6X testing. Confirm the sample size before selecting its size."}',
]);
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('We need a dust test chamber.', [], 'Customer profile: laboratory buyer', [], []);
check_tool(is_array($r) && str_contains($r['response'], 'SC-015'), 'loop returns the final answer');
check_tool(count(LISUN_Online_Chat_LLM_Failover::$calls) === 3, 'loop makes one model call per tool step plus final');
$call1 = LISUN_Online_Chat_LLM_Failover::$calls[0];
check_tool(str_contains($call1['system'], 'PRE-SALE TOOL SKILL') && str_contains($call1['system'], 'get_product_details')
    && str_contains($call1['system'], 'search_knowledge'), 'skill prompt exposes all tools');
$call2 = LISUN_Online_Chat_LLM_Failover::$calls[1];
$second_last = end($call2['messages']);
check_tool($second_last['role'] === 'user' && str_contains($second_last['content'], 'TOOL RESULT search_products')
    && str_contains($second_last['content'], 'SC-015'), 'tool result is fed back to the model');
$call3 = LISUN_Online_Chat_LLM_Failover::$calls[2];
check_tool(str_contains(json_encode($call3['messages']), 'Dustproof') || str_contains(json_encode($call3['messages']), 'dustproof'),
    'product detail record reaches the next model step');
$codes = array_column($r['sources'], 'code');
check_tool(in_array('SC-015', $codes, true), 'tools contribute public sources to the result');
check_tool(empty(LISUN_Online_Chat_RAG::$queries), 'a direct product lookup does not run the old RAG path');
$names = array_map(static fn($e) => $e[1][0]['name'] ?? '', $GLOBALS['events']);
check_tool(in_array('search_products', $names, true) && in_array('get_product_details', $names, true), 'tool calls emit telemetry events');

// 2. Knowledge tool results also become sources.
reset_loop([
    '{"type":"tool","name":"search_knowledge","arguments":{"query":"IEC 60529 IP67 IP65 independent tests"}}',
    '{"type":"final","answer":"Under IEC 60529, IPX5 jet and IPX7 immersion are separate tests; IP67 does not automatically prove IP65."}',
]);
$GLOBALS['rag_results'] = [[
    'content' => 'IEC 60529 treats water jet (IPX5) and temporary immersion (IPX7) as separate tests. IP67 does not automatically prove IP65.',
    'source_title' => 'IEC 60529 ingress protection', 'source_url' => 'https://example.test/kb/ip-codes',
    'source_type' => 'knowledge', 'score' => 0.91,
]];
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Is IP67 automatically IP65?', [], '', [], []);
check_tool(is_array($r) && str_contains($r['response'], 'IPX5'), 'knowledge-backed final answer is returned');
check_tool(str_contains($r['sources'][0]['nameEn'] ?? '', 'IEC 60529'), 'knowledge tool reports its source');
check_tool(LISUN_Online_Chat_RAG::$queries === ['IEC 60529 IP67 IP65 independent tests'], 'knowledge query reaches the existing RAG search');
$kmsgs = LISUN_Online_Chat_LLM_Failover::$calls[1]['messages'];
$klast = end($kmsgs);
check_tool(str_contains($klast['content'], 'IP67 does not automatically prove IP65'), 'knowledge excerpt is returned to the model');

// 3. Malformed tool JSON gets one correction chance without crashing.
reset_loop([
    '{"type":"tool","name":',
    '{"type":"final","answer":"I can help with that product question."}',
]);
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Hello there', [], '', [], []);
$fixMsgs = LISUN_Online_Chat_LLM_Failover::$calls[1]['messages'];
$fixLast = end($fixMsgs);
check_tool(is_array($r) && str_contains($r['response'], 'help')
    && str_contains((string) $fixLast['content'], 'FORMAT ERROR'),
    'malformed model output can recover on the next loop step');

// 4. Tool loop is capped; after the cap it returns null for the caller to use old path.
reset_loop(array_fill(0, 5, '{"type":"tool","name":"search_products","arguments":{"query":"SC-015"}}'));
$GLOBALS['opts']['lisun_online_presale_tool_loop_max_steps'] = 3;
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Loop forever', [], '', [], []);
check_tool($r === null && count(LISUN_Online_Chat_LLM_Failover::$calls) === 3, 'tool loop has a hard step cap and falls back');

// 5. A fabricated model in a tool-backed answer is still rejected by the guard.
reset_loop([
    '{"type":"tool","name":"search_products","arguments":{"query":"SC-015"}}',
    '{"type":"final","answer":"Use the SC-015, or choose model XQ-99999-Z."}',
    '{"type":"final","answer":"Use the SC-015 dustproof test chamber for IP6X testing."}',
]);
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Dust test chamber?', [], '', [], []);
check_tool(is_array($r) && !str_contains($r['response'], 'XQ-99999-Z') && str_contains($r['response'], 'SC-015'),
    'unverified model code triggers a corrected final answer in the same loop');
$retryMsgs = LISUN_Online_Chat_LLM_Failover::$calls[2]['messages'];
$retryLast = end($retryMsgs);
check_tool(str_contains($retryLast['content'], 'VALIDATION ERROR')
    && str_contains($retryLast['content'], 'XQ-99999-Z'), 'validation feedback names the unverified code');
check_tool(in_array('SC-015', array_column($r['sources'], 'code'), true), 'corrected answer keeps valid tool sources');

reset_loop([
    '{"type":"tool","name":"search_products","arguments":{"query":"SC-015"}}',
    '{"type":"final","answer":"Use the SC-015, or choose model XQ-99999-Z."}',
]);
$GLOBALS['opts']['lisun_online_presale_tool_loop_max_steps'] = 2;
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Dust test chamber?', [], '', [], []);
check_tool(is_array($r) && !str_contains($r['response'], 'XQ-99999-Z') && empty($r['sources']),
    'guard falls back to a safe replacement when no step remains for correction');

// 6. Native tool_calls: two parallel calls come back with matching role=tool messages.
reset_loop([]);
LISUN_Online_Chat_LLM_Failover::$native_turns = [
    ['type' => 'tool', 'source' => 'mock', 'calls' => [
        ['id' => 'call_a', 'name' => 'search_products', 'arguments' => ['query' => 'SC-015']],
        ['id' => 'call_b', 'name' => 'search_products', 'arguments' => ['query' => 'SC-010']],
    ], 'assistant_message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [
        ['id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '{"query":"SC-015"}']],
        ['id' => 'call_b', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '{"query":"SC-010"}']],
    ]]],
    ['type' => 'final', 'content' => 'For IP65 dust testing, use the SC-015 dustproof test chamber.', 'source' => 'mock'],
];
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Which dust chamber?', [], '', [], []);
check_tool(is_array($r) && str_contains($r['response'], 'SC-015') && ($r['source'] ?? '') === 'tool_loop',
    'native tool_calls loop returns final text');
check_tool(count(LISUN_Online_Chat_LLM_Failover::$native_calls) === 2, 'native loop follows tool turn with a final turn');
$n1 = LISUN_Online_Chat_LLM_Failover::$native_calls[0];
check_tool(($n1['tools'][0]['type'] ?? '') === 'function' && ($n1['tools'][0]['function']['name'] ?? '') === 'search_products'
    && !str_contains($n1['system'], 'OUTPUT PROTOCOL (strict JSON'), 'native request sends real tool schemas, not JSON protocol');
$nm = LISUN_Online_Chat_LLM_Failover::$native_calls[1]['messages'];
$roles = array_column($nm, 'role');
check_tool(in_array('tool', $roles, true) && count(array_keys($roles, 'tool')) === 2, 'one role=tool message per parallel call');
$tools_msgs = array_values(array_filter($nm, static fn($m) => ($m['role'] ?? '') === 'tool'));
check_tool(($tools_msgs[0]['tool_call_id'] ?? '') === 'call_a' && ($tools_msgs[1]['tool_call_id'] ?? '') === 'call_b',
    'parallel tool result ids match the assistant tool_calls');
check_tool(str_contains($tools_msgs[0]['content'], 'SC-015') && str_contains($tools_msgs[1]['content'], 'SC-010'),
    'parallel tool results both reach the model');
check_tool(in_array('SC-015', array_column($r['sources'], 'code'), true), 'native loop still collects sources');

// 6b. An echoed search query is not authoritative evidence for inventing a SKU.
reset_loop([
    '{"type":"tool","name":"search_products","arguments":{"query":"XQ-99999-Z"}}',
    '{"type":"final","answer":"Use the XQ-99999-Z for this application."}',
    '{"type":"final","answer":"I could not find a matching product record for that code."}',
]);
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Do you have a suitable model?', [], '', [], []);
$retryLast = end(LISUN_Online_Chat_LLM_Failover::$calls[2]['messages']);
check_tool(is_array($r) && !str_contains($r['response'], 'XQ-99999-Z') && str_contains($r['response'], 'could not find')
    && str_contains((string) ($retryLast['content'] ?? ''), 'VALIDATION ERROR'),
    'JSON loop: search query echo cannot ground an invented SKU');

reset_loop([]);
LISUN_Online_Chat_LLM_Failover::$native_turns = [
    ['type' => 'tool', 'source' => 'mock', 'calls' => [['id' => 'xq1', 'name' => 'search_products', 'arguments' => ['query' => 'XQ-99999-Z']]],
        'assistant_message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
            'id' => 'xq1', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '{"query":"XQ-99999-Z"}'],
        ]]]],
    ['type' => 'final', 'content' => 'Use the XQ-99999-Z for this application.', 'source' => 'mock'],
    ['type' => 'final', 'content' => 'I could not find a matching product record for that code.', 'source' => 'mock'],
];
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Do you have a suitable model?', [], '', [], []);
check_tool(is_array($r) && !str_contains($r['response'], 'XQ-99999-Z') && str_contains($r['response'], 'could not find'),
    'native loop: search query echo cannot ground an invented SKU');

// 6c. The saved form application/requirements reach the pre-sale tool loop.
reset_loop([]);
LISUN_Online_Chat_LLM_Failover::$native_turns = [
    ['type' => 'final', 'content' => 'What are the exact chamber dimensions?', 'source' => 'mock'],
];
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Which chamber fits?', [], '', [], [], [
    'application' => 'Need a test chamber for samples 900 x 800 x 1000 mm.',
]);
$sys = LISUN_Online_Chat_LLM_Failover::$native_calls[0]['system'] ?? '';
check_tool(str_contains($sys, 'SAVED PRE-CHAT FORM REQUIREMENTS') && str_contains($sys, '900 x 800 x 1000 mm'),
    'saved application reaches the pre-sale tool loop prompt');

// 7. Mode defaults off and leaves the current path alone.
$GLOBALS['opts']['lisun_online_presale_tool_loop'] = 'off';
reset_loop(['{"type":"final","answer":"should not be called"}']);
$GLOBALS['opts']['lisun_online_presale_tool_loop'] = 'off';
$r = LISUN_Chat_Tool_Loop::handle_pre_sale('Hello', [], '', [], []);
check_tool($r === null && count(LISUN_Online_Chat_LLM_Failover::$calls) === 0, 'tool loop is opt-in only');

echo "tool loop regression OK\n";
