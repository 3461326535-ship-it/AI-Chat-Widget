<?php
// After PI verification: use the form's message instead of asking "What's going on with it?"
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
function chatfm($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : [];
}
function cleanupfm($sid) { global $wpdb; foreach (['lisun_messages'=>'session_id','lisun_profiles'=>'session_id','lisun_pi_checks'=>'session_id','lisun_sessions'=>'id'] as $t=>$c) $wpdb->delete($wpdb->prefix.$t, [$c=>$sid]); }

// A) form has a clear problem description
$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix.'lisun_sessions', ['id'=>$sid,'created_at'=>current_time('mysql'),'last_access'=>current_time('mysql'),'source'=>'chat']);
$lreq = new WP_REST_Request('POST', '/lisun/v1/lead');
$lreq->set_header('content-type', 'application/json');
$lreq->set_body(wp_json_encode(['firstName'=>'Probe','lastName'=>'Form','company'=>'TestCo','phone'=>'+8613800138000','email'=>'lisun_ally@qq.com','message'=>'I need the software to install on my PC to export data from my LMS6000 Device ?!','consultType'=>'after_sale']));
try {
    $lead = LISUN_Online_Chat_API::handle_lead($lreq)->get_data();
    check('lead saved after_sale', !empty($lead['messages']));
    $r = chatfm('PILS20260067');
    echo '  REPLY: ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 500) . "\n";
    $st = LISUN_Online_Chat_After_Sale::get_state($sid) ?: [];
    check('no "What is going on?" after PI when form has the problem', stripos($r['response'] ?? '', "What's going on with it?") === false);
    check('form description drives the reply (manual answer/link)', stripos($r['response'] ?? '', 'myqnapcloud') !== false);
    check('flow advanced to guide (direct answer)', ($st['flow']['stage'] ?? '') === 'guide', $st['flow']['stage'] ?? '');
} finally { cleanupfm($sid); }

// B) blank form → still ask what's going on
$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix.'lisun_sessions', ['id'=>$sid,'created_at'=>current_time('mysql'),'last_access'=>current_time('mysql'),'source'=>'chat']);
try {
    $r = chatfm('PILS20260067');
    echo '  REPLY(blank): ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 300) . "\n";
    check('blank form → still asks what is going on', stripos($r['response'] ?? '', "What's going on with it?") !== false);
} finally { cleanupfm($sid); }

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
