<?php
/**
 * 门槛：插件在普通后台请求（admin_init）上的开销不得超标。
 *
 * 背景：2026-11 有一次 502，根因是插件在普通后台请求里反复扫全站产品图，
 * 把 120 个 PHP 工人占满、机器内存耗尽、MySQL 被系统杀掉。
 * 2026-12-11 又发现同类形态：get_stats() 挂在 admin_init 上，却去调
 * collect_product_images()（748 个产品 × 4 次 ACF meta ≈ 6000 次查询）。
 *
 * 这个用例锁住的是"数量级"，不是精确值 —— 阈值留了 10 倍以上余量，
 * 正常重构不会误报；一旦有人又在 admin_init 上加了个扫全表/扫 meta 的活，
 * 查询数会立刻从个位数跳到几千，直接红。
 *
 * 需要真实 WordPress（要触发插件自己的 admin_init 钩子）。
 * 本地没有 WP 环境时自动跳过：
 *   LISUN_WP_LOAD=/www/wwwroot/demo1.lisungroup.com/wp-load.php php tests/reg_admin_init_cost.php
 *
 * 诊断版（打印每个钩子的明细）在 tools/probe-admin-init-cost.php。
 */

// ── 门槛 ──────────────────────────────────────────────────────────
const MAX_QUERIES_STATS   = 50;    // get_stats()：实测 5
const MAX_QUERIES_HOOK    = 50;    // 单个钩子热态：实测 0，冷态 8
const MAX_QUERIES_HOOK_COLD = 200; // 单个钩子冷态：实测 6~8
const MAX_MS_STATS        = 200;   // get_stats()：实测 7.7ms

$wpLoad = getenv('LISUN_WP_LOAD');
if ($wpLoad === false || $wpLoad === '') {
    $wpLoad = '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
}
if (!is_file($wpLoad)) {
    echo "SKIP: 需要真实 WordPress 环境（设置 LISUN_WP_LOAD 指向 wp-load.php）\n";
    exit(0);
}

if (!defined('SAVEQUERIES')) define('SAVEQUERIES', true);
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
if (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);
require_once $wpLoad;

global $wpdb;

$fail = 0;
function check(string $label, bool $ok, string $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail !== '' ? " — {$detail}" : '');
}

echo str_repeat('=', 72), "\n";
echo "后台请求开销门槛（admin_init）\n";
echo str_repeat('=', 72), "\n\n";

// 需要管理员身份，否则 cron starter 会直接 return，测不到真实开销
$admins = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
if (empty($admins)) {
    echo "SKIP: 站点没有管理员用户，无法模拟后台请求\n";
    exit(0);
}
wp_set_current_user((int) $admins[0]);
if (!current_user_can('manage_options')) {
    echo "SKIP: 无法获得 manage_options 权限\n";
    exit(0);
}

$hooks = [
    'image_cron_starter' => function () {
        if (class_exists('LISUN_Online_Chat_Image_Embedding')) {
            LISUN_Online_Chat_Image_Embedding::maybe_start_cron();
        }
    },
    'product_cron_starter' => function () {
        if (class_exists('LISUN_Online_Chat_Product_Embedding')) {
            LISUN_Online_Chat_Product_Embedding::maybe_start_cron();
        }
    },
    'text_cron_starter' => function () {
        if (class_exists('LISUN_Online_Chat_Text_Embedding')) {
            LISUN_Online_Chat_Text_Embedding::maybe_start_cron();
        }
    },
    'ensure_columns' => function () {
        if (function_exists('lisun_online_chat_ensure_columns')) {
            lisun_online_chat_ensure_columns();
        }
    },
];

/* ── 1. 冷态：清掉各类节流，测最坏情况 ── */
echo "[1] 冷态（节流已清空）\n";
foreach (['lisun_image_embed_schedule_check', 'lisun_product_embed_stats', 'lisun_online_columns_verified'] as $t) {
    delete_transient($t);
}
if (class_exists('LISUN_Online_Chat_Image_Embedding')) {
    LISUN_Online_Chat_Image_Embedding::reset_column_cache();
}

foreach ($hooks as $name => $fn) {
    $before = $wpdb->num_queries;
    $t0 = microtime(true);
    try { $fn(); } catch (Throwable $e) { /* 记下来但不让用例崩 */ }
    $q = $wpdb->num_queries - $before;
    $ms = (microtime(true) - $t0) * 1000;
    check("{$name} 冷态查询数", $q <= MAX_QUERIES_HOOK_COLD, "{$q} 次 / " . round($ms) . 'ms');
}

/* ── 2. 热态：模拟管理员连续翻页 ── */
echo "\n[2] 热态（缓存命中，模拟翻页）\n";
foreach ($hooks as $name => $fn) {
    $before = $wpdb->num_queries;
    $t0 = microtime(true);
    try { $fn(); } catch (Throwable $e) { /* ignore */ }
    $q = $wpdb->num_queries - $before;
    $ms = (microtime(true) - $t0) * 1000;
    check("{$name} 热态查询数", $q <= MAX_QUERIES_HOOK, "{$q} 次 / " . round($ms) . 'ms');
}

/* ── 3. 单点：图片统计（历史事故的重灾区） ── */
echo "\n[3] 图片 get_stats()\n";
if (class_exists('LISUN_Online_Chat_Image_Embedding')) {
    delete_transient('lisun_image_embed_schedule_check');
    LISUN_Online_Chat_Image_Embedding::reset_column_cache();
    $before = $wpdb->num_queries;
    $t0 = microtime(true);
    $stats = LISUN_Online_Chat_Image_Embedding::get_stats();
    $q3 = $wpdb->num_queries - $before;
    $ms3 = (microtime(true) - $t0) * 1000;

    check('查询数不超门槛', $q3 <= MAX_QUERIES_STATS,
        "{$q3} 次（上限 " . MAX_QUERIES_STATS . '，实测基线 5）');
    check('耗时合理', $ms3 <= MAX_MS_STATS, round($ms3, 1) . "ms（上限 " . MAX_MS_STATS . '）');
    check('返回结构完整',
        isset($stats['total_products'], $stats['processed'], $stats['remaining']),
        'total_products=' . ($stats['total_products'] ?? '?')
        . ' processed=' . ($stats['processed'] ?? '?')
        . ' remaining=' . ($stats['remaining'] ?? '?'));

    // 分母必须是 ACF 里登记的图片数，不是索引表行数 —— 否则新装跑完第一批
    // 就会 remaining=0 自我停掉，后台新加的图也永远触发不了重建。
    $expected = LISUN_Online_Chat_Image_Embedding::count_expected_images();
    check('分母取 ACF 图片数，不取表行数',
        $expected === 0 || (int) $stats['total_products'] === $expected,
        "total={$stats['total_products']} acf={$expected} rows={$stats['rows']}");
    check('未处理的图不会被"已完成"掩盖',
        $expected === 0 || (int) $stats['remaining'] === max(0, $expected - (int) $stats['processed']),
        "remaining={$stats['remaining']} 预期=" . max(0, $expected - (int) $stats['processed']));

    // 新装最危险的时刻：第一批刚跑完。表里有 N 行且都有向量，
    // 旧逻辑拿 N 当分母 → remaining=0 → cron_process_batch() 把自己停掉，
    // 剩下的目录永远不处理。用 build_stats 直接模拟这个时刻。
    if ($expected > 10) {
        $sim = LISUN_Online_Chat_Image_Embedding::build_stats($expected, ['rows' => 10, 'processed' => 10]);
        check('第一批跑完不会自我停止',
            (int) $sim['remaining'] === $expected - 10,
            "remaining={$sim['remaining']} 预期=" . ($expected - 10));
    }
} else {
    echo "  SKIP: 图片向量类未加载\n";
}

/* ── 4. 明确禁止的形态：admin_init 路径上不得出现扫全站的函数 ── */
echo "\n[4] 静态检查：admin_init 路径不得依赖扫描函数\n";
$root = WP_PLUGIN_DIR . '/lisun-online-chat/includes/class-image-embedding.php';
if (is_file($root)) {
    $src = (string) file_get_contents($root);
    // get_stats() 里不许再出现 collect_product_images()
    $hasBadCall = preg_match(
        '/function\s+get_stats\s*\([^)]*\)\s*\{[^}]*collect_product_images/s',
        $src
    );
    check('get_stats() 不再调用 collect_product_images()', $hasBadCall === 0);

    check('已删除递归扫 uploads 的 build_uploads_index()',
        strpos($src, 'build_uploads_index') === false);
} else {
    echo "  SKIP: 找不到插件源文件\n";
}

echo "\n" . str_repeat('-', 72) . "\n";
echo $fail === 0 ? "全部通过\n" : "失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
