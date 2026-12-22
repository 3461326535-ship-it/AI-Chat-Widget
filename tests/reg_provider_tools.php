<?php
require_once __DIR__ . '/_bootstrap.php';
define('LISUN_ONLINE_CHAT_DIR', dirname(__DIR__) . '/');

$GLOBALS['llm_options'] = [];
foreach (['deepseek', 'openai', 'grok', 'doubao', 'anthropic', 'gemini'] as $id) {
    $p = 'lisun_online_' . $id;
    $GLOBALS['llm_options'][$p . '_api_key'] = 'test-key';
    $GLOBALS['llm_options'][$p . '_temperature'] = '0.2';
    $GLOBALS['llm_options'][$p . '_max_tokens'] = '1024';
}
$GLOBALS['llm_http'] = [];
$GLOBALS['llm_response'] = [];
function get_option($key, $default = false) { return $GLOBALS['llm_options'][$key] ?? $default; }
function is_wp_error($v) { return false; }
function wp_remote_post($url, $args) {
    $GLOBALS['llm_http'][] = ['url' => $url, 'body' => json_decode($args['body'], true), 'headers' => $args['headers'] ?? []];
    return ['status' => 200, 'body' => json_encode($GLOBALS['llm_response'])];
}
function wp_remote_retrieve_response_code($r) { return $r['status']; }
function wp_remote_retrieve_body($r) { return $r['body']; }

require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-llm.php';

function check_provider($ok, $message) { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; }

$tools = [[ 'type' => 'function', 'function' => [
    'name' => 'search_products', 'description' => 'search', 'parameters' => [
        'type' => 'object', 'properties' => ['query' => ['type' => 'string']],
        'required' => ['query'], 'additionalProperties' => false,
    ],
]]];

$openai_family = [
    'deepseek' => ['LISUN_Online_Chat_DeepSeek_Provider', 'api.deepseek.com/chat/completions'],
    'openai' => ['LISUN_Online_Chat_OpenAI_Provider', 'api.openai.com/v1/chat/completions'],
    'grok' => ['LISUN_Online_Chat_Grok_Provider', 'api.x.ai/v1/chat/completions'],
    'doubao' => ['LISUN_Online_Chat_Doubao_Provider', 'ark.cn-beijing.volces.com/api/v3/chat/completions'],
];
foreach ($openai_family as $id => [$class, $endpoint]) {
    $p = new $class();
    check_provider($p->supports_tool_calls(), "$id: supports tool calls");
    $GLOBALS['llm_http'] = [];
    $GLOBALS['llm_response'] = ['choices' => [['message' => ['role' => 'assistant', 'content' => '',
        'tool_calls' => [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'search_products', 'arguments' => '{"query":"IP65"}']]]]]]];
    $turn = $p->call_with_tools('system prompt', [['role' => 'user', 'content' => 'IP65?']], $tools);
    check_provider(is_array($turn) && ($turn['type'] ?? '') === 'tool' && ($turn['calls'][0]['name'] ?? '') === 'search_products'
        && ($turn['calls'][0]['arguments']['query'] ?? '') === 'IP65', "$id: parses native OpenAI-compatible tool_calls");
    $req = $GLOBALS['llm_http'][0]['body'] ?? [];
    check_provider(str_contains($GLOBALS['llm_http'][0]['url'] ?? '', $endpoint)
        && ($req['tools'][0]['function']['name'] ?? '') === 'search_products'
        && ($req['messages'][0]['role'] ?? '') === 'system', "$id: sends tools to its own endpoint");
}

$p = new LISUN_Online_Chat_Anthropic_Provider();
check_provider($p->supports_tool_calls(), 'anthropic: supports tool calls');
$GLOBALS['llm_http'] = [];
$GLOBALS['llm_response'] = ['content' => [
    ['type' => 'text', 'text' => 'Let me check.'],
    ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'search_products', 'input' => ['query' => 'IP65']],
]];
$turn = $p->call_with_tools('system prompt', [['role' => 'user', 'content' => 'IP65?']], $tools);
check_provider(($turn['type'] ?? '') === 'tool' && ($turn['calls'][0]['id'] ?? '') === 'toolu_1', 'anthropic: parses tool_use');
$first = $GLOBALS['llm_http'][0]['body'] ?? [];
check_provider(($first['tools'][0]['input_schema']['properties']['query']['type'] ?? '') === 'string'
    && !isset($first['tools'][0]['function']), 'anthropic: sends input_schema tools');
$messages = [['role' => 'user', 'content' => 'IP65?'], $turn['assistant_message'],
    ['role' => 'tool', 'tool_call_id' => 'toolu_1', 'content' => '{"ok":true,"results":[]}']];
$GLOBALS['llm_response'] = ['content' => [['type' => 'text', 'text' => 'Final anthropic answer']]];
$turn2 = $p->call_with_tools('system prompt', $messages, $tools);
check_provider(($turn2['type'] ?? '') === 'final' && str_contains($turn2['content'], 'Final anthropic'), 'anthropic: final text');
$second = json_encode($GLOBALS['llm_http'][1]['body'] ?? []);
check_provider(str_contains($second, '"type":"tool_use"') && str_contains($second, '"type":"tool_result"')
    && str_contains($second, 'toolu_1'), 'anthropic: converts assistant tool_use and tool_result blocks');

$p = new LISUN_Online_Chat_Gemini_Provider();
check_provider($p->supports_tool_calls(), 'gemini: supports tool calls');
$GLOBALS['llm_http'] = [];
$GLOBALS['llm_response'] = ['candidates' => [['content' => ['parts' => [
    ['text' => 'Checking'],
    ['functionCall' => ['name' => 'search_products', 'args' => ['query' => 'IP65']], 'thoughtSignature' => 'sig-123'],
]]]]];
$turn = $p->call_with_tools('system prompt', [['role' => 'user', 'content' => 'IP65?']], $tools);
check_provider(($turn['type'] ?? '') === 'tool' && ($turn['calls'][0]['name'] ?? '') === 'search_products'
    && ($turn['calls'][0]['arguments']['query'] ?? '') === 'IP65', 'gemini: parses functionCall');
$first = $GLOBALS['llm_http'][0]['body'] ?? [];
$schema_json = json_encode($first['tools'][0]['functionDeclarations'][0]['parameters'] ?? []);
check_provider(isset($first['tools'][0]['functionDeclarations']) && !str_contains($schema_json, 'additionalProperties'),
    'gemini: uses functionDeclarations and removes unsupported additionalProperties');
check_provider(($first['toolConfig']['functionCallingConfig']['mode'] ?? '') === 'AUTO',
    'gemini: requests AUTO function calling');
$messages = [['role' => 'user', 'content' => 'IP65?'], $turn['assistant_message'],
    ['role' => 'tool', 'tool_call_id' => $turn['calls'][0]['id'], 'content' => '{"ok":true,"results":[]}']];
$GLOBALS['llm_response'] = ['candidates' => [['content' => ['parts' => [['text' => 'Final gemini answer']]]]]];
$turn2 = $p->call_with_tools('system prompt', $messages, $tools);
check_provider(($turn2['type'] ?? '') === 'final' && str_contains($turn2['content'], 'Final gemini'), 'gemini: final text');
$second = json_encode($GLOBALS['llm_http'][1]['body'] ?? []);
check_provider(str_contains($second, 'functionCall') && str_contains($second, 'functionResponse')
    && str_contains($second, 'search_products') && str_contains($second, 'thoughtSignature')
    && str_contains($second, 'sig-123'), 'gemini: converts functionCall/functionResponse and replays thoughtSignature');

echo "provider tools regression OK\n";
