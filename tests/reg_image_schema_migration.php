<?php
/**
 * 验证：create_table() 在"老版本结构 + 已有历史数据"的表上能否平滑升级。
 *
 * 做法：临时把 $wpdb->prefix 换成一个测试前缀，造一张老结构的表，
 * 灌几行数据，然后跑 create_table()，检查列与索引是否补齐、数据是否还在。
 * 全程在独立表里进行，不碰真实表。
 *
 * 这个用例必须有真实 WordPress + MySQL（要用 dbDelta 和 information_schema），
 * 本地没有 WP 环境时自动跳过，不算失败。
 * 服务器上运行：
 *   LISUN_WP_LOAD=/www/wwwroot/demo1.lisungroup.com/wp-load.php php tests/reg_image_schema_migration.php
 */
$wpLoad = getenv('LISUN_WP_LOAD');
if ($wpLoad === false || $wpLoad === '') {
    $wpLoad = '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
}
if (!is_file($wpLoad)) {
    echo "SKIP: 需要真实 WordPress 环境（设置 LISUN_WP_LOAD 指向 wp-load.php）\n";
    exit(0);
}

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once $wpLoad;
foreach (['class-validator','class-llm','class-vector-codec','class-image-embedding','class-image-phash'] as $c) {
    $f = WP_PLUGIN_DIR . '/lisun-online-chat/includes/' . $c . '.php';
    if (is_file($f)) require_once $f;
}

global $wpdb;
$realPrefix = $wpdb->prefix;
$testPrefix = 'migtest_';
$table = $testPrefix . 'lisun_product_image_descriptions';

// 清理上一次的残留
$wpdb->query("DROP TABLE IF EXISTS {$table}");

// 1. 造"老版本"结构：只有最早那批列，没有 phash/dhash/index_url/image_slot/attachment_id
$charset = $wpdb->get_charset_collate();
$wpdb->query("CREATE TABLE {$table} (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    product_code VARCHAR(80) NOT NULL,
    product_name VARCHAR(255) DEFAULT NULL,
    image_url VARCHAR(512) NOT NULL,
    image_description TEXT NOT NULL,
    embedding JSON DEFAULT NULL,
    image_hash VARCHAR(64) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_code (product_code),
    INDEX idx_hash (image_hash),
    FULLTEXT idx_description (image_description)
) {$charset};");

// 2. 灌历史数据
for ($i = 1; $i <= 5; $i++) {
    $wpdb->insert($table, [
        'product_code' => "OLD-{$i}",
        'product_name' => "Legacy product {$i}",
        'image_url'    => "https://demo1.lisungroup.com/wp-content/uploads/old{$i}.jpg",
        'image_description' => 'legacy row',
        'embedding'    => json_encode([0.1, 0.2]),
        'image_hash'   => md5("old{$i}"),
    ]);
}
$before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
printf("老结构表已建成，写入 %d 行\n", $before);

$colsBefore = (array) $wpdb->get_col("SHOW COLUMNS FROM {$table}");
printf("升级前列数：%d\n", count($colsBefore));

// 3. 切到测试前缀，跑真实的 create_table()
$wpdb->prefix = $testPrefix;
LISUN_Online_Chat_Image_Embedding::reset_column_cache();

$err = '';
$ok = true;
try {
    LISUN_Online_Chat_Image_Embedding::create_table();
} catch (Throwable $e) {
    $ok = false;
    $err = $e->getMessage();
}

// 4. 检查
$colsAfter = (array) $wpdb->get_col("SHOW COLUMNS FROM {$table}");
$after = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
// SHOW INDEX 的第一列是表名，Key_name 要从 information_schema 取
$idx = (array) $wpdb->get_col($wpdb->prepare(
    "SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s", $table));

$needCols = ['phash','dhash','index_url','image_slot','attachment_id','embedding_bin'];
$needIdx  = ['idx_phash','idx_slot','idx_description','idx_code'];

printf("\n=== 结果 ===\n");
printf("create_table 执行：%s%s\n", $ok ? 'OK' : 'FAIL', $err ? " ({$err})" : '');
printf("升级后列数：%d（新增 %d）\n", count($colsAfter), count($colsAfter) - count($colsBefore));
printf("数据行数：%d -> %d %s\n", $before, $after, $before === $after ? '✅ 未丢数据' : '❌ 数据丢失');

echo "\n列检查：\n";
$missCol = 0;
foreach ($needCols as $c) {
    $has = in_array($c, $colsAfter, true);
    if (!$has) $missCol++;
    printf("  %-16s %s\n", $c, $has ? '✅' : '❌ 缺失');
}

echo "\n索引检查：\n";
$missIdx = 0;
foreach ($needIdx as $i) {
    $has = in_array($i, $idx, true);
    if (!$has) $missIdx++;
    printf("  %-16s %s\n", $i, $has ? '✅' : '❌ 缺失');
}

// 再跑一次，验证幂等（线上每次 admin_init 都会调）
LISUN_Online_Chat_Image_Embedding::create_table();
$after2 = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
printf("\n重复执行（幂等性）：数据 %d -> %d %s\n", $after, $after2,
    $after === $after2 ? '✅' : '❌');

// 3. 槽位回收：产品从 4 张图减到 2 张后，slot 2/3 必须被删掉
$wpdb->query("DELETE FROM {$table}");
foreach ([0, 1, 2, 3] as $slot) {
    $wpdb->insert($table, [
        'product_code' => 'SHRINK-1',
        'image_url'    => "https://example.com/shrink{$slot}.jpg",
        'image_description' => '',
        'image_slot'   => $slot,
    ]);
}
$wpdb->insert($table, [
    'product_code' => 'KEEP-2', 'image_url' => 'https://example.com/keep.jpg',
    'image_description' => '', 'image_slot' => 0,
]);
$beforePrune = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");

// 后台把 SHRINK-1 的图删到只剩 slot0/1
$removed = LISUN_Online_Chat_Image_Embedding::prune_stale_slots(['SHRINK-1' => 1]);
$shrinkLeft = (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM {$table} WHERE product_code = 'SHRINK-1'");
$keepLeft = (int) $wpdb->get_var(
    "SELECT COUNT(*) FROM {$table} WHERE product_code = 'KEEP-2'");
$maxSlotLeft = (int) $wpdb->get_var(
    "SELECT MAX(image_slot) FROM {$table} WHERE product_code = 'SHRINK-1'");

printf("\n槽位回收：删掉 %d 行\n", $removed);
printf("  SHRINK-1 剩 %d 行（最大 slot %d）%s\n", $shrinkLeft, $maxSlotLeft,
    ($shrinkLeft === 2 && $maxSlotLeft === 1) ? '✅' : '❌');
printf("  KEEP-2   剩 %d 行 %s\n", $keepLeft, $keepLeft === 1 ? '✅ 未误删' : '❌ 误删');

// 5. 清理
$wpdb->query("DROP TABLE IF EXISTS {$table}");
$wpdb->prefix = $realPrefix;
LISUN_Online_Chat_Image_Embedding::reset_column_cache();
echo "\n测试表已删除，前缀已还原\n";

$fatal = (!$ok) + ($before !== $after) + $missCol + $missIdx + ($after !== $after2)
       + ($shrinkLeft === 2 && $maxSlotLeft === 1 ? 0 : 1)
       + ($keepLeft === 1 ? 0 : 1);
exit($fatal === 0 ? 0 : 1);
