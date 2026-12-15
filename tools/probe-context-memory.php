<?php
// Verify multi-turn context still works after the messages[] / reference changes.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}
$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix . 'lisun_sessions', ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
function chat($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : [];
}
try {
    $a = chat('PILS20260654');
    check('verified', strpos($a['response'] ?? '', 'found your order') !== false);
    $b = chat('About Glow-Wire Test Apparatus. What should I do if the temperature fails to reach the set value?');
    echo '   A: ' . mb_substr(str_replace("\n", ' ', $b['response'] ?? ''), 0, 200) . "\n";
    $c = chat('staying low and steady');
    echo '   B: ' . mb_substr(str_replace("\n", ' ', $c['response'] ?? ''), 0, 250) . "\n";
    check('follow-up remembers the temperature topic (turn 2)', stripos($c['response'] ?? '', 'thermocouple') !== false || stripos($c['response'] ?? '', 'glow-wire') !== false || stripos($c['response'] ?? '', 'temperature') !== false || stripos($c['response'] ?? '', 'heating') !== false);
    check('follow-up has manual sources (history fallback)', !empty($c['sources']));
    $d = chat('ok i get it');
    echo '   C: ' . mb_substr(str_replace("\n", ' ', $d['response'] ?? ''), 0, 200) . "\n";
    check('ack reply is not the PI gate', stripos($d['response'] ?? '', 'PI number from your Warranty Card') === false);
    // Verify server history contains previous turns
    $h = LISUN_Online_Chat_Session::get_recent_history($sid, 20);
    check('db history has all turns', count($h) >= 6, (string) count($h));
    echo '   history roles: ' . implode(',', array_map(fn($x) => $x['role'] ?? '?', $h)) . "\n";
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $table => $col) {
        $wpdb->delete($wpdb->prefix . $table, [$col => $sid]);
    }
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
