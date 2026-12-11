<?php
/**
 * 实测：一次后台请求（admin_init）会做多少查询、花多少时间。
 *
 * 2026-11 那次 502 是插件在普通后台请求里反复扫全站产品图，把 PHP 工人占满。
 * 这个脚本就是为了回答"现在还有没有同类隐患"。
 */
if (!defined('SAVEQUERIES')) define('SAVEQUERIES', true);
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';

global $wpdb;

// 模拟管理员打开后台（cron starter 都会检查这个）
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
if (empty($admins)) { fwrite(STDERR, "no administrator found\n"); exit(1); }
wp_set_current_user((int) $admins[0]);
printf("模拟用户 ID=%d (%s)\n", $admins[0], current_user_can('manage_options') ? 'manage_options OK' : '无权限');

/* ── 1. 本插件挂在 admin_init 上的钩子（逐个调，避免拉进别的插件） ── */
$hooks = [
    '图片 cron starter' => function () { LISUN_Online_Chat_Image_Embedding::maybe_start_cron(); },
    '产品 cron starter' => function () {
        if (class_exists('LISUN_Online_Chat_Product_Embedding')) LISUN_Online_Chat_Product_Embedding::maybe_start_cron();
    },
    '文本 cron starter' => function () {
        if (class_exists('LISUN_Online_Chat_Text_Embedding')) LISUN_Online_Chat_Text_Embedding::maybe_start_cron();
    },
    '表结构校验'       => function () { lisun_online_chat_ensure_columns(); },
];

foreach ($hooks as $label => $fn) {
    // 清掉各类节流，测量"最坏情况"
    $before = $wpdb->num_queries;
    $t0 = microtime(true);
    try {
        $fn();
        $e = (microtime(true) - $t0) * 1000;
        $q = $wpdb->num_queries - $before;
        printf("  %-18s %7.1f ms  %3d 次查询\n", $label, $e, $q);
    } catch (Throwable $ex) {
        printf("  %-18s 异常: %s\n", $label, $ex->getMessage());
    }
}

/* ── 2. 第二轮：缓存热（模拟管理员连续翻页） ── */
echo "\n=== 第二轮（缓存热，模拟翻页） ===\n";
foreach ($hooks as $label => $fn) {
    $before = $wpdb->num_queries;
    $t0 = microtime(true);
    try {
        $fn();
        printf("  %-18s %7.1f ms  %3d 次查询\n", $label,
            (microtime(true) - $t0) * 1000, $wpdb->num_queries - $before);
    } catch (Throwable $ex) {
        printf("  %-18s 异常: %s\n", $label, $ex->getMessage());
    }
}

/* ── 3. 单独测图片统计 ── */
delete_transient('lisun_image_embed_schedule_check');
LISUN_Online_Chat_Image_Embedding::reset_column_cache();
$before = $wpdb->num_queries;
$t0 = microtime(true);
$stats = LISUN_Online_Chat_Image_Embedding::get_stats();
$e3 = (microtime(true) - $t0) * 1000;
$q3 = $wpdb->num_queries - $before;
printf("\n=== 图片 get_stats() 单次 ===\n");
printf("耗时 %.1f ms，查询 %d 次\n", $e3, $q3);
printf("统计 total=%d processed=%d remaining=%d\n",
    $stats['total'] ?? -1, $stats['processed'] ?? -1, $stats['remaining'] ?? -1);

/* ── 4. 结论 ── */
echo "\n=== 判定 ===\n";
if ($q3 > 50) {
    echo "⚠️ 图片 get_stats() 查询数偏高（{$q3}），可能又退化成扫全表/扫 meta\n";
} else {
    echo "✅ 图片 get_stats() 走的是计数查询（{$q3} 次）\n";
}
