<?php
/**
 * 建图片索引：每个"去重后的目录图片" → 感知哈希 + 视觉 embedding。
 *
 * 现实情况（2026-12-10 demo1 实测）：
 *   · 607 个型号只有 387 张不同图片（220 个型号跟别人共用一张缩略图）
 *   · 387 张里 387 张的 URL 都能在本地 uploads 找到文件（100%）
 *   · 但其中 552 行指向 web.lisungroup.com —— 那个域名已经不解析了
 *   · 所以：哈希直接读盘（离线、零成本），embedding 先把图发布到本站
 *     uploads/lisun-image-index/ 再交给 API 去抓
 *
 * 可重跑：已有 phash 且有向量的 URL 跳过。
 *
 * 用法：
 *   php tools/build-image-index.php --wp-load=/path/wp-load.php
 *        [--limit=50] [--sleep=0] [--retry] [--phash-only] [--no-embed]
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'limit' => 0, 'sleep' => 0, 'retry' => false,
         'phash-only' => false, 'no-embed' => false];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (strpos($a, '--wp-load=') === 0)   $opts['wp-load'] = substr($a, 10);
    elseif (strpos($a, '--limit=') === 0) $opts['limit'] = (int) substr($a, 8);
    elseif (strpos($a, '--sleep=') === 0) $opts['sleep'] = (int) substr($a, 6);
    elseif ($a === '--retry')             $opts['retry'] = true;
    elseif ($a === '--phash-only')        $opts['phash-only'] = true;
    elseif ($a === '--no-embed')          $opts['no-embed'] = true;
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) {
    fwrite(STDERR, "need --wp-load=/path/to/wp-load.php\n"); exit(2);
}

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
// 批量任务不要顺带触发站点 cron：几分钟内重复拉起会堆积 php-fpm，
// 2026-12-11 就是因此把 demo1 的内存压到只剩 1.9G、MySQL 崩了 5 次。
if (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);
require_once $opts['wp-load'];

if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
foreach (['class-validator','class-llm','class-vector-codec','class-image-embedding','class-image-phash'] as $cls) {
    $f = LISUN_ONLINE_CHAT_DIR . 'includes/' . $cls . '.php';
    if (is_file($f)) require_once $f;
}
if (!class_exists('LISUN_Online_Chat_Image_Phash')) { fwrite(STDERR, "phash class missing\n"); exit(2); }

global $wpdb;
$table = LISUN_Online_Chat_Image_Embedding::get_table();
LISUN_Online_Chat_Image_Embedding::create_table();

$cols    = (array) $wpdb->get_col("SHOW COLUMNS FROM {$table}");
$has_bin = in_array(LISUN_Online_Chat_Vector_Codec::BIN_COLUMN, (array) $cols, true);
$vec_sql = $has_bin
    ? "SUM(CASE WHEN embedding IS NOT NULL OR embedding_bin IS NOT NULL THEN 1 ELSE 0 END)"
    : "SUM(CASE WHEN embedding IS NOT NULL THEN 1 ELSE 0 END)";

$groups = $wpdb->get_results(
    "SELECT image_url, COUNT(*) AS codes, {$vec_sql} AS with_vec,
            SUM(CASE WHEN phash IS NOT NULL AND phash <> '' THEN 1 ELSE 0 END) AS with_phash
     FROM {$table}
     GROUP BY image_url
     ORDER BY image_url",
    ARRAY_A
);
if (empty($groups)) { fwrite(STDERR, "no rows in {$table}\n"); exit(1); }

$todo = [];
foreach ($groups as $g) {
    if (!$opts['retry'] && (int) $g['with_phash'] === (int) $g['codes']
        && (int) $g['with_vec'] === (int) $g['codes']) continue;
    $todo[] = $g;
}
if ($opts['limit'] > 0) $todo = array_slice($todo, 0, $opts['limit']);

printf("TABLE %s\n", $table);
printf("去重图片 %d 张 / 产品行 %d 个；本次处理 %d 张\n",
    count($groups), array_sum(array_column($groups, 'codes')), count($todo));
echo str_repeat('=', 78), "\n";

$t0 = microtime(true);
$ok = 0; $fail = 0; $emb = 0;

foreach ($todo as $i => $g) {
    $url = (string) $g['image_url'];
    $n   = (int) $g['codes'];
    $ts  = microtime(true);

    // 1) 本地文件（死域名的 URL 也能映射到真实文件）
    $local = LISUN_Online_Chat_Image_Embedding::url_to_local_path($url);
    if ($local === null || !is_file($local)) {
        printf("[%d/%d] NO-LOCAL-FILE (%d codes) %s\n", $i + 1, count($todo), $n, $url);
        $fail++;
        continue;
    }

    $binary = @file_get_contents($local);
    if ($binary === false) { $fail++; continue; }

    // 2) 感知哈希（纯本地）
    $hashes = LISUN_Online_Chat_Image_Phash::hashes_from_binary($binary);
    if (empty($hashes['phash'])) {
        printf("[%d/%d] PHASH-FAIL (%d codes) %s\n", $i + 1, count($todo), $n, $url);
        $fail++;
        continue;
    }

    $fields = [
        'phash'      => $hashes['phash'],
        'dhash'      => $hashes['dhash'],
        'updated_at' => current_time('mysql'),
    ];

    // 3) 视觉 embedding：直接把缩放后的字节转 data URL 交给接口，
    //    不依赖任何 URL 公网可达（死域名 / Cloudflare 超时都绕开了）
    $vector = null;
    if (!$opts['phash-only'] && !$opts['no-embed']) {
        $vector = LISUN_Online_Chat_Image_Embedding::embed_image_binary($binary);
        if (empty($vector)) {
            $vector = LISUN_Online_Chat_Image_Embedding::get_image_embedding($url);
        }
        if (!empty($vector)) {
            $emb++;
            $fields['embedding'] = json_encode($vector);
            if ($has_bin) {
                $fields[LISUN_Online_Chat_Vector_Codec::BIN_COLUMN] =
                    LISUN_Online_Chat_Vector_Codec::encode($vector);
            }
            if (($wpdb->get_var($wpdb->prepare(
                    "SELECT image_description FROM {$table} WHERE image_url=%s LIMIT 1", $url)) ?? '') === '[SKIPPED] Multimodal embedding API failed') {
                $fields['image_description'] = '';
            }
        }
    }

    $res = $wpdb->update($table, $fields, ['image_url' => $url]);
    if ($res === false) {
        printf("[%d/%d] DB-FAIL %s (%s)\n", $i + 1, count($todo), $url, $wpdb->last_error);
        $fail++;
        continue;
    }

    $ok++;
    printf("[%d/%d] %d codes phash=%s dhash=%s vec=%s %.1fs\n",
        $i + 1, count($todo), $n, $hashes['phash'], $hashes['dhash'],
        empty($vector) ? 'NO' : count($vector) . 'd', microtime(true) - $ts);

    if ($opts['sleep'] > 0) usleep($opts['sleep'] * 1000);
}

printf("\n完成：%d 张成功 / %d 失败，拿到向量 %d 张；用时 %.1fs\n",
    $ok, $fail, $emb, microtime(true) - $t0);

$stats = LISUN_Online_Chat_Image_Embedding::get_stats();
printf("现状：vectors=%d rows=%d skipped=%d percent=%.1f%%\n",
    $stats['processed'], $stats['rows'], $stats['skipped_rows'], $stats['percent']);
