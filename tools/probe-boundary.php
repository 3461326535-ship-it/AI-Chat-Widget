<?php
// Live: after a real handle_chat verification, the message boundary is stored.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix . 'lisun_sessions', ['id'=>$sid,'created_at'=>current_time('mysql'),'last_access'=>current_time('mysql'),'source'=>'chat']);
try {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => 'PILS20260067', 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    $st = LISUN_Online_Chat_After_Sale::get_state($sid);
    $boundary = (int) ($st['flow']['verify_msg_id'] ?? 0);
    $last = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(id) FROM {$wpdb->prefix}lisun_messages WHERE session_id=%s", $sid));
    echo "verify_msg_id={$boundary} last_msg_id={$last}\n";
    check('real handle_chat verification stores verify_msg_id = latest assistant msg id', $boundary > 0 && $boundary === $last);
} finally {
    foreach (['lisun_messages'=>'session_id','lisun_profiles'=>'session_id','lisun_pi_checks'=>'session_id','lisun_sessions'=>'id'] as $t=>$c) $wpdb->delete($wpdb->prefix.$t, [$c=>$sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
