<?php
// Chinese after-sale query on an English-only manual (CD-626):
// must retrieve the manual's fault table row (absolute density mode / ink dry),
// not guess "power-on calibration".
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
function chatcn($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : [];
}
try {
    chatcn('PILS20260553');
    $a = chatcn('色密度值明显偏低什么情况');
    echo '  A: ' . str_replace("\n", ' ', $a['response'] ?? '') . "\n";
    check('中文 query now retrieves manual sources', !empty($a['sources']));
    check('top source is the troubleshooting section', strpos($a['sources'][0]['nameEn'] ?? '', 'Troubleshooting') !== false, $a['sources'][0]['nameEn'] ?? '');
    $hay = strtolower($a['response'] ?? '');
    check('answer follows manual (absolute density mode)', strpos($hay, 'absolute density') !== false || strpos($hay, '绝对密度') !== false || strpos($hay, 'absolut') !== false);
    check('no made-up power-on calibration', stripos($a['response'] ?? '', '上电校准') === false);

    $b = chatcn('全部整体偏低');
    echo '  B: ' . str_replace("\n", ' ', $b['response'] ?? '') . "\n";
    check('follow-up still retrieves manual sources', !empty($b['sources']));
    check('follow-up top source is troubleshooting', strpos($b['sources'][0]['nameEn'] ?? '', 'Troubleshooting') !== false);
    $hb = strtolower($b['response'] ?? '');
    check('follow-up answer stays on manual guidance', strpos($hb, 'density') !== false || strpos($hb, '密度') !== false);

    $st = LISUN_Online_Chat_After_Sale::get_state($sid);
    check('still the verified CD-626 single-item order', !empty($st['verified']) && ($st['order']['items'][0]['code'] ?? '') === 'CD-626', (string) ($st['selected_product_code'] ?? ''));
    check('device selection not hijacked', in_array($st['selected_product_code'] ?? '', ['', 'CD-626'], true));
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $table => $col) {
        $wpdb->delete($wpdb->prefix . $table, [$col => $sid]);
    }
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
