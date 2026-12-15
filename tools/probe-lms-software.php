<?php
// Clear LMS-6000 request: skip confirmation → answer from manual → must include software link.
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
function chatlms($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : [];
}
try {
    $r = chatlms('PILS20260067');
    check('PI verified', strpos($r['response'] ?? '', 'found your order') !== false);
    check('no warranty date / warranty talk in verified reply', stripos($r['response'] ?? '', 'warranty') === false);
    $st = LISUN_Online_Chat_After_Sale::get_state($sid);
    check('single-item order auto-selected (describe)', ($st['flow']['stage'] ?? '') === 'describe' && ($st['selected_product_code'] ?? '') === 'LMS-6000', json_encode([$st['flow']['stage'] ?? null, $st['selected_product_code'] ?? null]));

    $r = chatlms('I need the software to install on my PC to export data from my LMS6000 Device !?');
    echo '  REPLY: ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 800) . "\n";
    $st = LISUN_Online_Chat_After_Sale::get_state($sid);
    check('clear request → no confirmation question', ($st['flow']['stage'] ?? '') === 'guide' && (int) ($st['flow']['attempts'] ?? 0) === 1, ($st['flow']['stage'] ?? '') . ' / ' . ($st['flow']['attempts'] ?? ''));
    check('answer includes the manual software link', strpos($r['response'] ?? '', 'myqnapcloud') !== false);
    check('answer has manual sources', !empty($r['sources']));
    check('not a confirmation-only reply', stripos($r['response'] ?? '', 'Did I understand') === false && stripos($r['response'] ?? '', 'Just to confirm') === false);
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $t => $c) $wpdb->delete($wpdb->prefix . $t, [$c => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
