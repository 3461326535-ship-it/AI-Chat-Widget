<?php
require_once __DIR__ . '/_bootstrap.php';
define('LISUN_ONLINE_CHAT_DIR', dirname(__DIR__) . '/');
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-engine.php';
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task === 'trivial_query') return ['label' => 'substantive'];
    if ($task === 'profile_inquiry') return ['label' => 'not_profile'];
    if ($task === 'contact_promise') return ['label' => 'does_not_promise'];
    return ['label' => 'uncertain'];
};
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
$model::$output = '{"action":"search_products"}';
$ctx = LISUN_Chat_Context::turn('No quote needed. ' . $q, [], []);
$plan = $router::decide('pre_sale', $ctx);
verify_live_case($plan['action'] === 'search_products' && $model::$calls === 1, 'one product route for a mixed question');
$mode = 'legacy';
verify_live_case($router::decide('pre_sale', $ctx) === null && $model::$calls === 1, 'no extra classification in legacy mode');
foreach ([$q, 'Tell me more about ZRS-3H.'] as $question) {
    $engine::generate_response($question, [], '', 'pre_sale');
    verify_live_case(in_array($question, LISUN_Online_Chat_RAG::$queries, true)
        && str_contains($model::$prompt, 'Glow-wire Test Apparatus') && str_contains($model::$prompt, '/products/glow-wire/'), 'exact product evidence: ' . $question);
}
foreach (['LMS-6000-ZZ999', 'LISUN LMS-6000-ZZ999', 'lms-6000-zz999'] as $sku) {
    $out = $engine::generate_response("Wavelength range of $sku?", [], '', 'pre_sale');
    verify_live_case(str_contains($out['response'], 'LMS-6000-ZZ999') && !str_contains($out['response'], '380'), 'no parent specs: ' . $sku);
}

// A planner-provided standalone search query reaches retrieval, and the
// exact product record includes the full searchText (not the truncated intro).
LISUN_Online_Chat_RAG::$queries = [];
$out = $engine::generate_response('Does it include flicker?', [], '', 'pre_sale', [], [], [],
    ['route'=>'search_products', 'search_query'=>'LMS-6000 flicker PstLM SVM capabilities']);
verify_live_case(in_array('LMS-6000 flicker PstLM SVM capabilities', LISUN_Online_Chat_RAG::$queries, true),
    'resolved search query drives retrieval');
verify_live_case(str_contains($model::$prompt, 'LMS-6000F') && str_contains($model::$prompt, 'Flicker'),
    'full catalogue specifications reach the answer prompt');
$mentioned = $engine::mentioned_product_codes('Compare ESD61000-2A with LMS-6000, not the ESD-HV30KV1G meter.');
verify_live_case(in_array('ESD61000-2A', $mentioned, true) && in_array('LMS-6000', $mentioned, true),
    'explicit model identifiers are detected for order-scope validation');
$mentioned = $engine::mentioned_product_codes('What is the inside size of GDJS-225?');
verify_live_case(in_array('GDJS-225', $mentioned, true), 'sibling model column in a catalogue table is a known identifier');
