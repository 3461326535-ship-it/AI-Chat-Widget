<?php
// Verify /lead (after_sale) returns the semi-fixed greeting + 4 bubbles and stores them.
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
$req = new WP_REST_Request('POST', '/lisun/v1/lead');
$req->set_header('content-type', 'application/json');
$req->set_body(wp_json_encode([
    'firstName' => 'Tester', 'lastName' => 'Flow', 'company' => 'TestCo',
    'phone' => '+8613800138000', 'email' => 'lisun_ally@qq.com', 'message' => 'hi',
    'consultType' => 'after_sale',
]));
try {
    $res = LISUN_Online_Chat_API::handle_lead($req);
    $data = $res->get_data();
    echo '  status=' . $res->get_status() . ' keys=' . implode(',', array_keys((array) $data)) . "\n";
    if (!empty($data['error'])) echo '  error: ' . $data['error'] . "\n";
    check('response includes greeting', !empty($data['greeting']));
    check('response includes messages', !empty($data['messages']) && count($data['messages']) >= 4, (string) count($data['messages'] ?? []));
    $imgs = 0; foreach (($data['messages'] ?? []) as $m) if (strpos($m['content'], '[Image](') === 0) $imgs++;
    check('2 image bubbles', $imgs === 2, (string) $imgs);
    $msgs = LISUN_Online_Chat_Session::get_messages($sid);
    check('greeting stored as 1 assistant message with 4 bubbles', count($msgs) === 1 && count(json_decode($msgs[0]['bubbles'] ?? '[]', true)) >= 4, (string) count($msgs));
    $p = LISUN_Online_Chat_Session::get_profile($sid);
    check('profile name saved', ($p['name'] ?? '') === 'Tester Flow', (string) ($p['name'] ?? ''));
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $t => $c) $wpdb->delete($wpdb->prefix . $t, [$c => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
