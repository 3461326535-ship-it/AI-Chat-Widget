<?php
/**
 * 用 ACF 字段（product-image_N_product-image-item = 附件ID）重建图片索引行。
 *
 * 为什么是这个源：
 *   · 旧表 607 行的 image_url 是历史遗留数据，101 个型号共用一张默认图；
 *   · products.json 的 productImg 有 81.9% 文件名对不上型号（LS-PA 系列 10 个
 *     功率共用一张图）；
 *   · ACF 是后台手工维护的真值，748 个产品里有 729 个填了图。
 *
 * URL 一律走 wp_get_attachment_url()：页面上看到的就是它。
 * 注意不要读 wp_posts.guid —— 那是入库时的历史字符串（web1.lisungroup.com），
 * 站点迁移后 WordPress 不会更新它。
 *
 * 用法：
 *   php tools/sync-image-rows-from-acf.php --wp-load=... [--commit] [--limit=20]
 *   不加 --commit 只做 dry-run，打印统计和抽样。
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'commit' => false, 'limit' => 0];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (strpos($a, '--wp-load=') === 0)   $opts['wp-load'] = substr($a, 10);
    elseif ($a === '--commit')            $opts['commit'] = true;
    elseif (strpos($a, '--limit=') === 0) $opts['limit'] = (int) substr($a, 8);
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) {
    fwrite(STDERR, "need --wp-load=/path/to/wp-load.php\n"); exit(2);
}

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $opts['wp-load'];

global $wpdb;
$table = $wpdb->prefix . 'lisun_product_image_descriptions';

/** ACF 图片槽位。0=主图，1..3=副图。 */
const SLOTS = [0, 1, 2, 3];

/* ── 1. 采集：型号 → [(slot, 附件ID, URL)] ─────────────────────── */

$posts = $wpdb->get_results(
    "SELECT p.ID, m_no.meta_value AS code
       FROM {$wpdb->posts} p
       JOIN {$wpdb->postmeta} m_no ON m_no.post_id = p.ID AND m_no.meta_key = 'product-no'
      WHERE p.post_type = 'products' AND p.post_status = 'publish' AND m_no.meta_value <> ''
      ORDER BY p.ID",
    ARRAY_A
);
printf("发布产品 %d 个\n", count($posts));

$rows = [];           // code|slot => ['code','slot','att','url']
$noImage = 0; $noUrl = 0; $dupCode = 0;
$seenCode = [];

foreach ($posts as $p) {
    $code = trim($p['code']);
    if (isset($seenCode[$code])) { $dupCode++; }
    $seenCode[$code] = true;

    $got = 0;
    foreach (SLOTS as $slot) {
        $att = $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta}
              WHERE post_id = %d AND meta_key = %s",
            $p['ID'], 'product-image_' . $slot . '_product-image-item'
        ));
        if ($att === null || trim((string) $att) === '') continue;
        $att = (int) $att;
        if ($att <= 0) continue;

        $url = wp_get_attachment_url($att);
        if (!$url) { $noUrl++; continue; }

        $key = $code . '|' . $slot;
        if (isset($rows[$key])) continue;
        $rows[$key] = ['code' => $code, 'slot' => $slot, 'att' => $att, 'url' => $url];
        $got++;
    }
    if ($got === 0) $noImage++;
}

printf("有图产品行 %d（覆盖 %d 个型号），无图产品 %d，取不到 URL %d，重复型号 %d\n",
    count($rows), count($seenCode) - $noImage, $noImage, $noUrl, $dupCode);

/* ── 2. 质量检查 ──────────────────────────────────────────────── */

$hosts = []; $byUrl = []; $slotCount = [0, 0, 0, 0];
foreach ($rows as $r) {
    $h = parse_url($r['url'], PHP_URL_HOST) ?: '(无)';
    $hosts[$h] = ($hosts[$h] ?? 0) + 1;
    $byUrl[$r['url']][] = $r['code'];
    $slotCount[$r['slot']]++;
}

echo "\n图片域名分布：\n";
arsort($hosts);
foreach ($hosts as $h => $n) printf("  %-32s %d\n", $h, $n);

echo "\n槽位分布（0=主图）：\n";
foreach ($slotCount as $s => $n) printf("  slot %d: %d 行\n", $s, $n);

$shared = array_filter($byUrl, function ($codes) {
    return count(array_unique($codes)) > 1;
});
$sharedCodes = 0;
foreach ($shared as $codes) $sharedCodes += count(array_unique($codes));
printf("\n共用图组 %d 组，涉及 %d 个型号\n", count($shared), $sharedCodes);
printf("→ 可唯一识别：%d / %d = %.1f%%\n",
    count($seenCode) - $noImage - $sharedCodes,
    count($seenCode) - $noImage,
    (count($seenCode) - $noImage - $sharedCodes) / max(1, count($seenCode) - $noImage) * 100);

/* ── 3. 本地磁盘可达性 ────────────────────────────────────────── */

require_once WP_PLUGIN_DIR . '/lisun-online-chat/includes/class-validator.php';
require_once WP_PLUGIN_DIR . '/lisun-online-chat/includes/class-llm.php';
require_once WP_PLUGIN_DIR . '/lisun-online-chat/includes/class-vector-codec.php';
require_once WP_PLUGIN_DIR . '/lisun-online-chat/includes/class-image-embedding.php';

$distinctUrls = array_keys($byUrl);
$localHit = 0; $missUrls = [];
foreach ($distinctUrls as $u) {
    $local = LISUN_Online_Chat_Image_Embedding::url_to_local_path($u);
    if ($local !== null && is_file($local)) $localHit++;
    elseif (count($missUrls) < 6) $missUrls[] = $u;
}
printf("\n去重图片 %d 张，本地磁盘命中 %d (%.1f%%)\n",
    count($distinctUrls), $localHit, $localHit / max(1, count($distinctUrls)) * 100);
foreach ($missUrls as $u) echo "  缺: {$u}\n";

/* ── 4. 抽样 ─────────────────────────────────────────────────── */

echo "\n抽样（每行：型号 | 槽位 | 图片）：\n";
$i = 0;
foreach ($rows as $r) {
    printf("  %-22s slot%d  %s\n", $r['code'], $r['slot'], basename($r['url']));
    if (++$i >= 12) break;
}

if (!empty($shared)) {
    echo "\n共用图组（按大小）：\n";
    uasort($shared, function ($a, $b) { return count(array_unique($b)) <=> count(array_unique($a)); });
    $i = 0;
    foreach ($shared as $u => $codes) {
        $codes = array_values(array_unique($codes));
        printf("  x%-2d %-50s %s\n", count($codes), basename($u), implode(', ', array_slice($codes, 0, 6)));
        if (++$i >= 8) break;
    }
}

/* ── 5. 写库 ─────────────────────────────────────────────────── */

if (!$opts['commit']) {
    echo "\n[dry-run] 未写库。加 --commit 执行。\n";
    exit(0);
}

// 加列
$cols = (array) $wpdb->get_col("SHOW COLUMNS FROM {$table}");
foreach (['image_slot' => 'TINYINT DEFAULT 0', 'attachment_id' => 'INT UNSIGNED DEFAULT NULL'] as $name => $type) {
    if (!in_array($name, $cols, true)) {
        $wpdb->query("ALTER TABLE {$table} ADD COLUMN {$name} {$type}");
        echo "已加列 {$name}\n";
    }
}

// 备份旧表并清空
$backup = $table . '_old_' . date('Ymd_His');
$wpdb->query("CREATE TABLE {$backup} LIKE {$table}");
$wpdb->query("INSERT INTO {$backup} SELECT * FROM {$table}");
$oldCount = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$backup}");
printf("\n旧表已备份到 %s（%d 行）\n", $backup, $oldCount);

$wpdb->query("TRUNCATE TABLE {$table}");
echo "已清空 {$table}\n";

$inserted = 0; $failed = 0;
foreach ($rows as $r) {
    $ok = $wpdb->insert($table, [
        'product_code'      => $r['code'],
        'product_name'      => '',
        'image_url'         => $r['url'],
        'image_description' => '',
        'image_hash'        => null,
        'phash'             => null,
        'dhash'             => null,
        'image_slot'        => $r['slot'],
        'attachment_id'     => $r['att'],
        'created_at'        => current_time('mysql'),
        'updated_at'        => current_time('mysql'),
    ], ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s']);
    if ($ok) $inserted++; else $failed++;
}
printf("写入 %d 行，失败 %d%s\n", $inserted, $failed,
    $failed ? ' — ' . $wpdb->last_error : '');

// 索引
$idx = (array) $wpdb->get_col("SHOW INDEX FROM {$table}");
$wpdb->query("ALTER TABLE {$table} ADD INDEX idx_slot (product_code, image_slot)");
echo "已加 idx_slot\n";

printf("\n完成：%d 行。下一步跑 tools/build-image-index.php 算 pHash/向量。\n", $inserted);
