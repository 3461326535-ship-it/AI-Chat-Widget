<?php
require_once __DIR__ . '/_bootstrap.php';
define('LISUN_ONLINE_CHAT_DIR', dirname(__DIR__) . '/');
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-engine.php';
function get_option($key, $default = false) {
    return $key === 'lisun_online_routing_pre_sale' ? $GLOBALS['mode'] : $default;
}
function get_transient($key) { return $GLOBALS['cache'][$key] ?? false; }
function set_transient($key, $val, $ttl) { $GLOBALS['cache'][$key] = $val; }
function delete_transient($key) { unset($GLOBALS['cache'][$key]); }
function lisun_online_chat_default_prompt_presale() { return 'You are {agent_name}.'; }
function verify_live_case($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
class LISUN_Online_Chat_LLM_Failover {
    public static $calls = 0, $output, $prompt = '';
    public function has_providers() { return true; }
    public function generate_plan($system, $messages, $images) {
        self::$calls++;
        return ['response'=>self::$output];
    }
    public function generate($system, $messages, $images) {
        self::$prompt = $system;
        return ['response'=>'The LMS-6000 covers 380-780 nm.', 'source'=>'mock'];
    }
}
class LISUN_Online_Chat_RAG {
    public static $queries = [];
    public static function search($q) { self::$queries[] = $q; return []; }
    public static function exact_product_url($code) { return 'https://example.org/products/glow-wire/'; }
}
$mode = 'active';
$model = LISUN_Online_Chat_LLM_Failover::class;
$router = LISUN_Chat_Orchestrator::class;
$engine = LISUN_Online_Chat_Engine::class;
$q = 'Can you tell me what ZRS-3H tests?';
$model::$output = '{"action":"search_products","choice":"no_quote","end":false}';
$first = $router::presale('a', $q, [], [], false, true);
$replay = $router::presale('a', $q, ['chatPreference'=>'no_quote'], [], false);
verify_live_case($first === $replay && $first[0] === 'no_quote' && $first[2]['action'] === 'search_products'
    && $model::$calls === 1, 'form and chat share one preference and routing decision');
$router::presale('b', $q, [], [], false);
verify_live_case($model::$calls === 2, 'cache does not cross sessions');
$mode = 'shadow';
verify_live_case($router::presale('b', $q, [], [], false)[2] === null, 'shadow never executes a proposal');
$model::$output = 'invalid';
foreach (['Do not contact me again.', '请不要再给我发邮件或打电话，也不要跟进。谢谢。'] as $stop) {
    [$choice,$closing] = $router::presale('b', $stop, [], [], false);
    verify_live_case($choice === 'no_followup' && $closing, 'opt-out survives malformed decision: ' . $stop);
}
verify_live_case(LISUN_Chat_Preference::turn('Do not email me. What does ZRS-3H test?') === ['no_followup',null], 'mixed question stays open');
foreach (['No follow-up questions please.', 'No follow-up yet, please contact me.'] as $msg) {
    verify_live_case(LISUN_Chat_Preference::turn($msg)[0] === '', 'avoid false refusal: ' . $msg);
}
foreach ([$q, 'Tell me more about ZRS-3H.'] as $question) {
    $engine::generate_response($question, [], '', 'pre_sale');
    verify_live_case(in_array($question, LISUN_Online_Chat_RAG::$queries, true)
        && str_contains($model::$prompt, 'Glow-wire Test Apparatus') && str_contains($model::$prompt, '/products/glow-wire/'), 'exact product evidence: ' . $question);
}
foreach (['LMS-6000-ZZ999', 'LISUN LMS-6000-ZZ999', 'lms-6000-zz999'] as $sku) {
    $out = $engine::generate_response("Wavelength range of $sku?", [], '', 'pre_sale');
    verify_live_case(str_contains($out['response'], 'LMS-6000-ZZ999') && !str_contains($out['response'], '380'), 'no parent specs: ' . $sku);
}

