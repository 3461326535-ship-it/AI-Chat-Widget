<?php
// End-to-end probe: PI gate → ERP lookup → products → manual retrieval.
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

$S  = 'LISUN_Online_Chat_After_Sale';
$MI = 'LISUN_Online_Chat_Manual_Index';
$ERP = 'LISUN_Online_Chat_ERP';
$sid = 'probe-as-' . substr(md5((string) microtime(true)), 0, 8);
$profile = ['name' => 'Probe'];
$PI = 'PILS20260654';

echo "[1] 未验证 PI 前被硬拦\n";
$r = $S::handle($sid, 'My device does not turn on. Can you tell me how to fix it?', $profile, 'after_sale');
check('返回 gate 提示（不是 LLM 回答）', is_array($r) && stripos($r['response'], 'PI number') !== false);
check('没有排障步骤', is_array($r) && stripos($r['response'], 'check the power') === false);
check('没有写入验证状态', $S::get_state($sid) === null);

echo "\n[2] ERP 真实查询 PI → 订单产品\n";
$res = $ERP::lookup_pi($PI);
check('lookup ok', !empty($res['ok']) && !empty($res['found']), json_encode(array_slice($res, 0, 3)));
if (!empty($res['found'])) {
    $order = $res['order'];
    check('PI 回显', ($order['code'] ?? '') === $PI);
    check('商品数 = 10', count($order['items']) === 10, (string) count($order['items']));
    check('第一个商品 ZRS-3H', ($order['items'][0]['code'] ?? '') === 'ZRS-3H', $order['items'][0]['code'] ?? '');
    check('没有价格字段', !isset($order['items'][0]['price']) && !isset($order['items'][0]['cost_amount']));
    check('未发货 → warranty not_started', ($res['warranty']['state'] ?? '') === 'not_started', $res['warranty']['state'] ?? '');
    echo "   status=" . $order['status'] . " contract=" . $order['contract_date'] . " items=" . implode(',', array_column($order['items'], 'code')) . "\n";
}

echo "\n[3] 无效 PI\n";
$bad = $ERP::lookup_pi('PILS99999999');
check('found = false', !empty($bad['ok']) && empty($bad['found']));

echo "\n[4] 输入 PI → 验证并列出产品\n";
$r2 = $S::handle($sid, 'PI ' . $PI, $profile, 'after_sale');
check('验证成功文案', is_array($r2) && stripos($r2['response'], 'found your order') !== false);
check('列出产品 ZRS-3H', is_array($r2) && strpos($r2['response'], 'ZRS-3H') !== false);
check('询问哪个产品', is_array($r2) && stripos($r2['response'], 'Which one are you having trouble with') !== false);
$state = $S::get_state($sid);
check('状态已落库', is_array($state) && !empty($state['verified']) && $state['pi_number'] === $PI);

echo "\n[5] 验证后放行到引擎（返回 null + 挂 piData）\n";
$r3 = $S::handle($sid, 'IK06: How do I set the impact energy on the spring impact hammer?', $profile, 'after_sale');
check('不再拦截', $r3 === null);
check('profile.piData 挂上', !empty($profile['piData']['verified']));

echo "\n[6] 说明书检索（限定订单产品）\n";
$t = $MI::table();
$rows = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}");
check('索引行数 > 5000', $rows > 5000, (string) $rows);
$hits = $MI::search('how to set the impact energy', ['IK06'], 5);
check('IK06 检索有命中', count($hits) > 0, (string) count($hits));
if ($hits) {
    echo '   top: ' . $hits[0]['manual_title'] . ' | ' . $hits[0]['section'] . ' | len=' . mb_strlen($hits[0]['content']) . "\n";
    echo '   snippet: ' . mb_substr(preg_replace('/\s+/', ' ', $hits[0]['content']), 0, 200) . "\n";
}
$hits2 = $MI::search('safety precautions', ['ZRS-3H'], 3);
check('ZRS-3H 检索有命中', count($hits2) > 0, (string) count($hits2));

echo "\n[7] manual_context 只给订单产品的说明书\n";
$ctx = $S::manual_context($profile, 'How do I set the impact energy on the spring impact hammer?');
check('context 有内容', !empty($ctx['context']), strlen($ctx['context'] ?? '') . ' chars');
check('context 来自 manual', strpos($ctx['context'] ?? '', '<manual_excerpt') !== false);
$ctx2 = $S::manual_context($profile, 'Tell me about EMI-9KC');
check('别的型号不会混进来', !preg_match('/EMI-9KC.{0,200}manual_excerpt/s', $ctx2['context'] ?? ''));

echo "\n[8] prompt_block\n";
$pb = $S::prompt_block($profile);
check('含 PI', strpos($pb, $PI) !== false);
check('含保修规则', stripos($pb, '24-month') !== false);

// Cleanup probe state
$wpdb->delete($S::table(), ['session_id' => $sid]);
echo "\n清理 probe PI 状态: " . ($S::get_state($sid) === null ? 'OK' : 'FAIL') . "\n";

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
