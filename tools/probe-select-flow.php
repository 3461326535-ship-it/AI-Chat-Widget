<?php
// Verify: device name only → short ack (no LLM dump); then symptom → right manual, stays on ZRS-3H.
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
function chatx($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : [];
}
try {
    chatx('PILS20260654');
    $a = chatx('Glow-Wire Test Apparatus');
    echo '  A: ' . str_replace("\n", ' ', $a['response'] ?? '') . "\n";
    check('device name only → short ack', ($a['response'] ?? '') === "Got it — the Glow-wire Test Apparatus (ZRS-3H). What's it doing?");
    check('not a Manual-answer dump', empty($a['sources']));
    check('messages is one bubble', count($a['messages'] ?? []) === 1);
    $st = LISUN_Online_Chat_After_Sale::get_state($sid);
    check('selected = ZRS-3H', ($st['selected_product_code'] ?? '') === 'ZRS-3H');

    $b = chatx('What should I do if the temperature fails to reach the set value?');
    echo '  B: ' . str_replace("\n", ' ', $b['response'] ?? '') . "\n";
    check('answer comes from ZRS-3H manual after question', !empty($b['sources']) && ($b['sources'][0]['code'] ?? '') === 'ZRS-3H');
    check('9.2.1 is top source now', strpos($b['sources'][0]['nameEn'] ?? '', '9.2.1') !== false, $b['sources'][0]['nameEn'] ?? '');
    check('only 3 sources (context diet)', count($b['sources'] ?? []) === 3, (string) count($b['sources'] ?? []));
    $st = LISUN_Online_Chat_After_Sale::get_state($sid);
    check('selection did NOT switch to TMP-8', ($st['selected_product_code'] ?? '') === 'ZRS-3H', $st['selected_product_code'] ?? '');
    $words = str_word_count(strip_tags($b['response'] ?? ''));
    echo "  B word count: {$words}\n";
    check('reply is short (<= 80 words)', $words <= 80, (string) $words);
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $table => $col) {
        $wpdb->delete($wpdb->prefix . $table, [$col => $sid]);
    }
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
