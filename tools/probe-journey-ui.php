<?php
// 验证后台新增的「来源站」「访问轨迹」列 + 站点筛选
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
foreach (['class-validator','class-llm','class-vector-codec','class-session','class-leads'] as $c) {
    $f = WP_PLUGIN_DIR . '/lisun-online-chat/includes/' . $c . '.php';
    if (is_file($f)) require_once $f;
}

global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

$S = 'LISUN_Online_Chat_Session';
$L = 'LISUN_Online_Chat_Leads';

// ── 造两条测试会话 ──
$now = time() * 1000;
$journey = json_encode([
    ['url' => 'https://ru.lisungroup.com/military-emc-test/cs115.html', 'ts' => $now - 600000],
    ['url' => 'https://ru.lisungroup.com/contact-us.html', 'ts' => $now - 540000],
    ['url' => 'https://ru.lisungroup.com/contact-us.html?submitted=1', 'ts' => $now],
]);

$sidRu  = 'probe-ru-'  . substr(md5((string) $now), 0, 6);
$sidWww = 'probe-www-' . substr(md5((string) ($now + 1)), 0, 6);

// get_all_leads 从 sessions 表 JOIN，所以测试会话必须先有 session 行
foreach ([$sidRu, $sidWww] as $sid) {
    $wpdb->insert($wpdb->prefix . 'lisun_sessions', [
        'id'          => $sid,
        'source'      => 'chat',
        'created_at'  => current_time('mysql'),
        'last_access' => current_time('mysql'),
    ]);
}

$S::capture_tracking_data($sidRu);
$S::capture_tracking_data($sidWww);

$wpdb->update($wpdb->prefix . 'lisun_profiles',
    ['site_host' => 'ru.lisungroup.com', 'page_visits' => $journey, 'name' => 'RU Tester'],
    ['session_id' => $sidRu]);
$wpdb->update($wpdb->prefix . 'lisun_profiles',
    ['site_host' => 'www.lisungroup.com', 'page_visits' => null, 'name' => 'WWW Tester'],
    ['session_id' => $sidWww]);

echo "[1] journey_stats\n";
$st = $L::journey_stats($journey);
check('页数', $st['pages'] === 3, $st['pages']);
check('时长', $st['duration'] === '10 分钟', $st['duration']);
check('summary', strpos($st['summary'], '3 个页面') !== false, $st['summary']);
$empty = $L::journey_stats('');
check('空轨迹返回 0 页', $empty['pages'] === 0);

echo "\n[2] 列表返回新字段\n";
$r = $S::get_all_leads(1, 50, ['search' => 'Tester']);
$found = [];
foreach ((array) $r['items'] as $it) {
    if (in_array($it['name'] ?? '', ['RU Tester', 'WWW Tester'], true)) {
        $found[$it['name']] = $it;
    }
}
check('造的两条都能查到', count($found) === 2, '找到 ' . count($found) . ' 条');
if (isset($found['RU Tester'])) {
    check('返回 site_host', ($found['RU Tester']['site_host'] ?? '') === 'ru.lisungroup.com',
        $found['RU Tester']['site_host'] ?? '(空)');
    check('返回 page_visits', !empty($found['RU Tester']['page_visits']), '有');
}

echo "\n[3] 按站点筛选\n";
$rRu = $S::get_all_leads(1, 50, ['site' => 'ru']);
$onlyRu = true;
foreach ((array) $rRu['items'] as $it) {
    $h = (string) ($it['site_host'] ?? '');
    if ($h !== '' && strpos($h, 'ru.') !== 0) { $onlyRu = false; break; }
}
check('site=ru 只返回 ru 站', $onlyRu, '共 ' . count($rRu['items']) . ' 条');
check('筛出了测试记录', count($rRu['items']) >= 1);

echo "\n[4] render_journey 输出\n";
$html = $L::render_journey($journey);
check('包含时间线容器', strpos($html, 'lisun-journey') !== false);
check('包含页面路径', strpos($html, '/contact-us.html') !== false);
check('包含间隔提示', strpos($html, '分钟后') !== false);
$htmlEmpty = $L::render_journey('');
check('空轨迹有提示', strpos($htmlEmpty, '没有访问轨迹') !== false);

// ── 清理 ──
foreach ([$sidRu, $sidWww] as $sid) {
    $wpdb->delete($wpdb->prefix . 'lisun_profiles', ['session_id' => $sid]);
    $wpdb->delete($wpdb->prefix . 'lisun_sessions', ['id' => $sid]);
    $wpdb->delete($wpdb->prefix . 'lisun_messages', ['session_id' => $sid]);
}
echo "\n测试会话已清理\n";

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
