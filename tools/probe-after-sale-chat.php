<?php
// Full after-sales chat flow through the real REST handler (incl. LLM).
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
$wpdb->insert($wpdb->prefix . 'lisun_sessions', [
    'id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat',
]);

function chat($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : ['raw' => $res->get_data()];
}

try {
    echo "[1] 售后首问（无 PI）\n";
    $r1 = chat('My glow wire tester will not heat up properly. What should I check?');
    echo '   → ' . mb_substr($r1['response'] ?? '', 0, 220) . "\n";
    check('被 gate 拦截，问 PI', stripos($r1['response'] ?? '', 'PI number') !== false);
    check('source = after_sale', ($r1['source'] ?? '') === 'after_sale');

    echo "\n[2] 提交 PI\n";
    $r2 = chat('PILS20260654');
    echo '   → ' . mb_substr(str_replace("\n", ' | ', $r2['response'] ?? ''), 0, 500) . "\n";
    check('已验证并列出产品', stripos($r2['response'] ?? '', 'found your order') !== false && strpos($r2['response'] ?? '', 'ZRS-3H') !== false);
    $m2 = $r2['messages'] ?? [];
    check('一条响应带 3 个气泡 messages[]', count($m2) === 3, (string) count($m2));
    check('气泡 1 是 status', ($m2[0]['type'] ?? '') === 'status');
    check('气泡 2 是订单信息 text', ($m2[1]['type'] ?? '') === 'text' && strpos($m2[1]['content'] ?? '', 'Glow-wire') !== false);
    check('气泡 3 追问设备', strpos($m2[2]['content'] ?? '', 'Which one') !== false);
    echo '   bubbles: ' . implode(' | ', array_map(fn($m) => '[' . $m['type'] . '] ' . mb_substr($m['content'], 0, 70), $m2)) . "\n";

    echo "\n[3] 验证后问故障（走 LLM + 说明书）\n";
    $t0 = microtime(true);
    // Screenshot wording: device name only, no ERP code — name matching must pick it.
    $r3 = chat('Glow-Wire Test Apparatus. What should I do if the temperature fails to reach the set value?');
    printf("   (%.1fs) → %s\n", microtime(true) - $t0, str_replace("\n", ' | ', mb_substr($r3['response'] ?? '', 0, 900)));
    check('有回答', !empty($r3['response']));
    check('source 不是 fallback', ($r3['source'] ?? '') !== 'fallback', $r3['source'] ?? '');
    $src = $r3['sources'] ?? [];
    $manual = array_values(array_filter($src, fn($s) => ($s['categoryName'] ?? '') === 'Manual'));
    check('sources 有 Manual', count($manual) > 0, (string) count($manual));
    if ($manual) echo '   source: ' . ($manual[0]['nameEn'] ?? '') . "\n";

    echo "\n[4] 状态\n";
    $st = LISUN_Online_Chat_After_Sale::get_state($sid);
    check('pi_checks 状态', !empty($st['verified']) && ($st['pi_number'] ?? '') === 'PILS20260654');
    check('设备已按名字选中 ZRS-3H', ($st['selected_product_code'] ?? '') === 'ZRS-3H', $st['selected_product_code'] ?? '');
    $msgcount = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_messages WHERE session_id=%s", $sid));
    check('对话已落消息表', $msgcount >= 6, (string) $msgcount);
} finally {
    // cleanup test conversation + PI state
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $table => $col) {
        $wpdb->delete($wpdb->prefix . $table, [$col => $sid]);
    }
    echo "\n清理测试会话 {$sid}: OK\n";
}

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
