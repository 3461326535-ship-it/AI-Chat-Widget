<?php
// 触发 profiles 表迁移，并模拟一次"从 ru 站进来"的采集
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
foreach (['class-validator','class-llm','class-vector-codec','class-session'] as $c) {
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

echo "[1] 迁移前\n";
$cols = (array) $wpdb->get_col(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$wpdb->prefix}lisun_profiles'", 0);
printf("  列数 %d，有 site_host=%s，abandoned_at=%s\n",
    count($cols), in_array('site_host', $cols, true) ? 'Y' : 'N',
    in_array('abandoned_at', $cols, true) ? 'Y' : 'N');

echo "\n[2] 触发迁移\n";
delete_transient('lisun_online_columns_verified');
lisun_online_chat_ensure_columns();
$cols = (array) $wpdb->get_col(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$wpdb->prefix}lisun_profiles'", 0);
check('site_host 已加', in_array('site_host', $cols, true));
check('abandoned_at 已加', in_array('abandoned_at', $cols, true));

echo "\n[3] 模拟从 ru 站进来的会话\n";
$S = 'LISUN_Online_Chat_Session';
$_SERVER['HTTP_HOST'] = 'ru.lisungroup.com';
$sid = 'probe-site-' . substr(md5((string) time()), 0, 8);

$S::capture_tracking_data($sid);
$profile = $S::get_profile($sid);
check('session 建出来了', !empty($profile), $sid);
if ($profile) {
    check('siteHost 写入', ($profile['siteHost'] ?? '') === 'ru.lisungroup.com', $profile['siteHost'] ?? '(空)');
    $label = $S::site_label($profile['siteHost'] ?? '');
    check('站点标签', $label === 'RU', $label);
}

echo "\n[4] abandoned_at 能落库\n";
if ($profile) {
    $profile['leadStatus'] = 'abandoned';
    $profile['abandonedAt'] = time();
    $S::save_profile($sid, $profile);
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT lead_status, abandoned_at FROM {$wpdb->prefix}lisun_profiles WHERE session_id=%s", $sid), ARRAY_A);
    check('lead_status', ($row['lead_status'] ?? '') === 'abandoned');
    check('abandoned_at 非空', !empty($row['abandoned_at']), $row['abandoned_at'] ?? '(空)');
}

echo "\n[5] 老记录不受影响\n";
$total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_profiles");
$withSite = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_profiles WHERE site_host IS NOT NULL AND site_host <> ''");
printf("  共 %d 条，有 site_host 的 %d 条\n", $total, $withSite);
check('老数据没被清空', $total >= 75, "{$total} 条");

// 清理探针会话
$wpdb->delete("{$wpdb->prefix}lisun_profiles", ['session_id' => $sid]);
$wpdb->delete("{$wpdb->prefix}lisun_sessions", ['id' => $sid]);
echo "\n探针会话已清理\n";

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
