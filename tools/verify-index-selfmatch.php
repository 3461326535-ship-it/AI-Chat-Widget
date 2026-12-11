<?php
/**
 * 索引质量验证：拿目录自己的图去认自己，看认不认得出来。
 *
 * 三种情况要分开看：
 *   · 独占图 → 必须认对（认错是真 bug）
 *   · 共用图 → 必须放弃（认出来才是 bug）
 *   · 认不出但确实独占 → 需要看阈值
 *
 * 纯本地 pHash，不消耗 API。
 *
 * 用法：php tools/verify-index-selfmatch.php --wp-load=... [--sample=40] [--full]
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'sample' => 40, 'full' => false];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (strpos($a, '--wp-load=') === 0)   $opts['wp-load'] = substr($a, 10);
    elseif (strpos($a, '--sample=') === 0) $opts['sample'] = (int) substr($a, 9);
    elseif ($a === '--full')              $opts['full'] = true;
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) {
    fwrite(STDERR, "need --wp-load\n"); exit(2);
}

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
if (!defined('DISABLE_WP_CRON')) define('DISABLE_WP_CRON', true);
require_once $opts['wp-load'];
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
foreach (['class-validator','class-llm','class-vector-codec','class-image-embedding','class-image-phash'] as $c) {
    $f = LISUN_ONLINE_CHAT_DIR . 'includes/' . $c . '.php';
    if (is_file($f)) require_once $f;
}

global $wpdb;
$table = $wpdb->prefix . 'lisun_product_image_descriptions';

// 每个型号只取 slot 0（主图）
$rows = $wpdb->get_results(
    "SELECT product_code, image_url, phash FROM {$table}
      WHERE image_slot = 0 AND phash IS NOT NULL AND phash <> ''
      ORDER BY product_code",
    ARRAY_A
);
if (empty($rows)) { fwrite(STDERR, "没有已索引的主图，先跑 build-image-index\n"); exit(1); }

// 统计每张图被几个型号共用
$byUrl = [];
foreach ($rows as $r) $byUrl[$r['image_url']][] = $r['product_code'];

$limit = $opts['full'] ? count($rows) : min($opts['sample'], count($rows));
printf("主图 %d 行，本次验证 %d 个\n", count($rows), $limit);
echo str_repeat('=', 78), "\n";

$uniqueHit = 0; $uniqueMiss = 0; $uniqueWrong = 0;
$sharedSkip = 0; $sharedHit = 0;
$missList = []; $wrongList = [];

$i = 0;
foreach ($rows as $r) {
    if ($i >= $limit) break;
    $i++;

    $code = (string) $r['product_code'];
    $url  = (string) $r['image_url'];

    $local = LISUN_Online_Chat_Image_Embedding::url_to_local_path($url);
    if ($local === null || !is_file($local)) continue;

    $isUnique = count($byUrl[$url]) === 1;
    $got = LISUN_Online_Chat_Image_Embedding::match_by_phash($local);
    $gotCode = $got[0]['code'] ?? '';

    if ($isUnique) {
        if ($gotCode === $code) {
            $uniqueHit++;
        } elseif ($gotCode === '') {
            $uniqueMiss++;
            if (count($missList) < 10) $missList[] = "{$code}  ->  (未识别)";
        } else {
            $uniqueWrong++;
            if (count($wrongList) < 10) $wrongList[] = "{$code}  ->  {$gotCode}  ❌";
        }
    } else {
        if ($gotCode === '') {
            $sharedSkip++;
        } else {
            $sharedHit++;
        }
    }
}

$unique = $uniqueHit + $uniqueMiss + $uniqueWrong;
printf("\n【独占图】%d 个\n", $unique);
printf("  ✅ 认出自己      : %d (%.1f%%)\n", $uniqueHit, $unique ? $uniqueHit / $unique * 100 : 0);
printf("  ⚠️  放弃识别      : %d\n", $uniqueMiss);
printf("  ❌ 认成别的型号  : %d\n", $uniqueWrong);

printf("\n【共用图】%d 个\n", $sharedSkip + $sharedHit);
printf("  ✅ 正确放弃      : %d\n", $sharedSkip);
printf("  ❌ 错误地硬认    : %d\n", $sharedHit);

if ($wrongList) {
    echo "\n认错的例子（这是必须修的 bug）：\n";
    foreach ($wrongList as $w) echo "  {$w}\n";
}
if ($missList) {
    echo "\n独占但没认出的例子：\n";
    foreach ($missList as $m) echo "  {$m}\n";
}

$fatal = $uniqueWrong + $sharedHit;
echo "\n", str_repeat('-', 78), "\n";
printf("%s 严重错误（认错/硬认共用图）：%d\n", $fatal === 0 ? '✅' : '❌', $fatal);
exit($fatal === 0 ? 0 : 1);
