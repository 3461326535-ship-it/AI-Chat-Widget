<?php
require_once __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__) . '/includes/class-conversation.php';
require_once dirname(__DIR__) . '/includes/class-engine.php';
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task !== 'trivial_query') return ['label' => 'uncertain'];
    return ['label' => in_array(trim($text), ['Hello!', 'Thanks.'], true) ? 'trivial' : 'substantive'];
};
function get_option($key, $default = '') { return $GLOBALS['opts'][$key] ?? $default; }
function check($value, $name) {
    if (!$value) throw new RuntimeException($name);
    echo "OK $name\n";
}
class LISUN_Online_Chat_LLM_Failover {
    public function has_providers() { return true; }
    public function generate_plan($system, $messages, $images) {
        return ['response' => $GLOBALS['response']];
    }
}
$o = LISUN_Chat_Orchestrator::class;
$state = ['verified'=>1, 'selected_product_code'=>'X', 'order'=>['items'=>[['code'=>'X']]]];
$ctx = LISUN_Chat_Context::turn('Thanks', [['role'=>'user','content'=>'Thanks']], $state);
check(!$ctx['conversation'], 'current turn appears once');
check(!LISUN_Chat_Context::for_order([['id'=>1,'content'=>'old']], $state), 'no text fallback for order identity');
$state['flow']['verify_msg_id'] = 12;
check(array_column(LISUN_Chat_Context::for_order([['id'=>2],['id'=>12],['id'=>13]], $state), 'id') === [12,13], 'message ID order isolation');
check(!$o::actions(['verified'=>1,'selected_product_code'=>'Y'] + $state), 'no out-of-order device');
check(!$o::actions(['verified'=>0] + $state), 'no unverified device');
$opts = ['lisun_online_routing_pre_sale'=>'active'];
foreach (['not json','{"action":"request_support"}'] as $response) {
    check($o::decide('pre_sale', $ctx) === null, 'invalid or unauthorized decision falls back');
}
$response = '{"action":"search_products","pi":"123"}';
$sp = $o::decide('pre_sale', $ctx);
check($sp['action'] === 'search_products' && !array_key_exists('pi', $sp), 'privileged planner annotations are discarded');
$response = '{"action":"search_products","device":"X","search_query":"LMS-6000 flicker PstLM SVM"}';
$sp = $o::decide('pre_sale', $ctx);
check(($sp['device'] ?? '') === 'X' && ($sp['search_query'] ?? '') === 'LMS-6000 flicker PstLM SVM', 'model-provided device/search query survive normalization for server handling');
$response = '{"action":"search_products"}';
check($o::decide('pre_sale', $ctx)['action'] === 'search_products', 'valid presales route');
check(!$o::parse('{"action":"clarify","question":"https://example.org?"}', ['clarify']), 'no planner-supplied link');
check(!$o::parse('{"action":"search_manual","step_failed":"false"}', ['search_manual']), 'failure flag must be boolean');
check(!$o::parse('{"action":"search_manual","continuation":false,"step_failed":true}', ['search_manual']), 'new issue cannot fail a previous step');
check($o::parse('{"action":"warranty","question":"","step_failed":true}', ['warranty'])['action'] === 'warranty', 'irrelevant optional fields are ignored');
check($o::parse('{"action":"get_download_links","continuation":false,"question":""}', ['get_download_links'])['continuation'] === true, 'download cannot reset the issue state');
check($o::parse('{"action":"search_manual","continuation":true,"step_failed":false,"question":"Which button?"}', ['search_manual'])['action'] === 'search_manual', 'stray planner question does not invalidate manual search');
check($o::parse('{"action":"clarify","continuation":false,"question":"What changed?"}', ['clarify'])['continuation'] === true, 'clarification never resets the current issue on a model hint');
check(!LISUN_Online_Chat_Engine::is_trivial_query('Hello, what is the power supply of ZRS-3H?'), 'greeting plus a technical question is not trivial');
check(!LISUN_Online_Chat_Engine::is_trivial_query('Thanks, which IEC standards apply to ZRS-3H?'), 'thanks plus a technical question is not trivial');
check(!LISUN_Online_Chat_Engine::is_trivial_query('No, but which model measures luminous flux?'), 'no plus a question is not trivial');
check(LISUN_Online_Chat_Engine::is_trivial_query('Hello!') && LISUN_Online_Chat_Engine::is_trivial_query('Thanks.'), 'plain greetings remain trivial');
$opts['lisun_online_routing_pre_sale'] = 'shadow';
check($o::decide('pre_sale', $ctx) === null, 'shadow does not replace stage selection');
check(LISUN_Chat_Tools::read('send_email', function () { throw new Exception(); })['status'] === 'denied', 'write excluded from reads');
check(LISUN_Chat_Tools::read('verify_order', function () { throw new Exception('private'); }) === ['status'=>'unavailable','data'=>null], 'no exception details');
$opts['lisun_online_public_email'] = 'public@example.org';
$opts['lisun_online_aftersale_manual_unavailable_text'] = "Sorry — the manual lookup isn't available right now.";
check(str_contains(LISUN_Chat_Reply::message('aftersale_manual_unavailable_text'), 'public@example.org'), 'old copy uses public contact');
$opts['lisun_online_aftersale_manual_unavailable_text'] = 'Custom response';
check(LISUN_Chat_Reply::message('aftersale_manual_unavailable_text') === 'Custom response', 'preserve custom copy');
$probes = require __DIR__ . '/conversation-cases.php';
$count = 0;
foreach ($probes as $action => $groups) {
    check(in_array($action, array_merge($o::actions([]), $o::actions($state)), true), 'supported probe action ' . $action);
    foreach ($groups as $group) $count += count($group);
}
check($count === 96, 'synthetic fixture count (not a model evaluation)');
$response = '{"action":"request_support"}';
check($o::preview('after_sale', 'Please call me')['action'] === 'request_support', 'preview only proposes a handoff with no session, ERP or email service');
check($o::preview('pre_sale', 'Please call me') === null, 'preview enforces channel policy');
check($o::decide('after_sale', $ctx, $state) === null, 'preview leaves actual routing disabled');
