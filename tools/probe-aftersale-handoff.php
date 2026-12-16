<?php
// No manual guidance → confirmation → handoff (email + "specialist will contact").
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix . 'lisun_sessions', ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
function chatflow($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : [];
}
try {
    chatflow('PILS20260654');
    chatflow('Glow-Wire Test Apparatus');
    $r = chatflow('Do you provide on-site installation service for this instrument?');
    echo '  A: ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 300) . "\n";
    check('first → confirmation', (LISUN_Online_Chat_After_Sale::get_state($sid)['flow']['stage'] ?? '') === 'confirm');
    $r = chatflow('Yes, that is correct.');
    echo '  B: ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 300) . "\n";
    $s = LISUN_Online_Chat_After_Sale::get_state($sid) ?: [];
    check('no manual guidance → handoff', ($s['flow']['stage'] ?? '') === 'handoff', ($s['flow']['stage'] ?? '') . ' / ' . ($s['flow']['handoff_reason'] ?? ''));
    check('customer told specialist will contact', stripos($r['response'] ?? '', 'specialist') !== false);
    $p = LISUN_Online_Chat_Session::get_profile($sid);
    check('handoff email sent', !empty($p['emailSent']));
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $t => $c) $wpdb->delete($wpdb->prefix . $t, [$c => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
