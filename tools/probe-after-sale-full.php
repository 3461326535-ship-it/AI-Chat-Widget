<?php
// Print the full after-sales LLM answer for quality review (demo1, CLI).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;

$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix . 'lisun_sessions', ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);

function chat2($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return $res->get_data();
}

try {
    chat2('PILS20260654');
    // sleep so the next message is not merged with the PI message
    sleep(9);
    $r = chat2($argv[1] ?? 'The glow wire tester temperature cannot reach the setpoint. What should I check?');
    echo "=== ANSWER ===\n" . ($r['response'] ?? '') . "\n=== END ===\n";
    echo "source=" . ($r['source'] ?? '') . " sources=" . count($r['sources'] ?? []) . "\n";
    foreach (($r['sources'] ?? []) as $s) echo " - " . ($s['nameEn'] ?? '') . "\n";
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $table => $col) {
        $wpdb->delete($wpdb->prefix . $table, [$col => $sid]);
    }
    echo "cleaned {$sid}\n";
}
