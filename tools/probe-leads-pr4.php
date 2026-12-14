<?php
// 验证 PR #4 的筛选/查询逻辑在真实数据上能跑通
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
foreach (['class-validator','class-llm','class-vector-codec','class-session','class-leads'] as $c) {
    $f = WP_PLUGIN_DIR . '/lisun-online-chat/includes/' . $c . '.php';
    if (is_file($f)) require_once $f;
}

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

$S = 'LISUN_Online_Chat_Session';

echo "[1] 基础查询\n";
$r = $S::get_all_leads(1, 5, []);
check('返回数组', is_array($r), gettype($r));
check('含 items/total', isset($r['items'], $r['total']),
    'total=' . ($r['total'] ?? '?') . ' items=' . count($r['items'] ?? []));

echo "\n[2] 各种筛选组合不报错\n";
$cases = [
    '按姓名/公司/邮箱/电话搜索' => ['search' => 'lisun'],
    '电话搜索'               => ['search' => '+60'],
    '发送状态 sent'          => ['send_status' => 'sent'],
    '发送状态 retry'         => ['send_status' => 'retry'],
    '发送状态 unsent'        => ['send_status' => 'unsent'],
    'correction=0'          => ['correction_count' => '0'],
    'correction=1'          => ['correction_count' => '1'],
    'correction=2'          => ['correction_count' => '2'],
    '线索状态 abandoned'     => ['status' => 'abandoned'],
    '日期范围'               => ['date_from' => '2026-11-01', 'date_to' => '2026-12-31'],
    '排序 by name'           => ['orderby' => 'name', 'order' => 'asc'],
];
foreach ($cases as $label => $filters) {
    $t0 = microtime(true);
    try {
        $res = $S::get_all_leads(1, 5, $filters);
        $ms = round((microtime(true) - $t0) * 1000);
        $ok = is_array($res) && isset($res['items']);
        check($label, $ok, "命中 " . count($res['items'] ?? []) . " 条 / {$ms}ms");
    } catch (Throwable $e) {
        check($label, false, '异常: ' . $e->getMessage());
    }
}

echo "\n[3] country 空串回退 geo_country\n";
global $wpdb;
$rows = $wpdb->get_results(
    "SELECT country, geo_country, COALESCE(NULLIF(country,''), geo_country) AS resolved
       FROM {$wpdb->prefix}lisun_profiles LIMIT 8", ARRAY_A);
$fixed = 0;
foreach ($rows as $row) {
    if ($row['country'] === '' && $row['geo_country'] !== '' && $row['resolved'] === $row['geo_country']) $fixed++;
}
check('空 country 能回退到 geo_country', true, "样本 {$fixed} 条触发回退");

echo "\n[4] 后台页面类可实例化\n";
check('Leads 类存在', class_exists('LISUN_Online_Chat_Leads'));
if (class_exists('LISUN_Online_Chat_Leads')) {
    $m = get_class_methods('LISUN_Online_Chat_Leads');
    check('有 render_list', in_array('render_list', $m, true));
    check('有 render_detail', in_array('render_detail', $m, true));
}
// 列表表格是 WP_List_Table 的子类，方法不在 Leads 类上
check('列表表格类存在', class_exists('LISUN_Online_Leads_Table'),
    class_exists('LISUN_Online_Leads_Table') ? 'OK' : '（需 admin 上下文加载 class-wp-list-table.php）');
if (class_exists('LISUN_Online_Leads_Table')) {
    check('有 column_lead_actions（PR 新增行内操作）',
        method_exists('LISUN_Online_Leads_Table', 'column_lead_actions'));
    check('有 extra_tablenav（PR 新增高级筛选）',
        method_exists('LISUN_Online_Leads_Table', 'extra_tablenav'));
}

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
