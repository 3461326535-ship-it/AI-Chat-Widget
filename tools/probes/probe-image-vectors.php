<?php
/**
 * 诊断：图片向量库到底存了什么 —— 为什么 5 个不相关产品都是 1.0000 分。
 *
 * 用法：php tools/probe-image-vectors.php --wp-load=... --img=https://...
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'img' => ''];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $opts['wp-load'] = substr($arg, 10);
    elseif (strpos($arg, '--img=') === 0) $opts['img'] = substr($arg, 6);
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) { fwrite(STDERR, "need --wp-load\n"); exit(2); }

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $opts['wp-load'];
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
foreach (['class-validator','class-llm','class-vector-codec','class-rag','class-image-embedding'] as $cls) {
    $f = LISUN_ONLINE_CHAT_DIR . 'includes/' . $cls . '.php';
    if (is_file($f)) require_once $f;
}

global $wpdb;
$table = LISUN_Online_Chat_Image_Embedding::get_table();

$cols = $wpdb->get_col("SHOW COLUMNS FROM {$table}");
echo "COLUMNS: " . implode(', ', $cols) . "\n";
$total  = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
$hasEmb = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE embedding IS NOT NULL");
$hasBin = in_array('embedding_bin', $cols, true)
    ? (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE embedding_bin IS NOT NULL") : -1;
printf("ROWS total=%d  embedding!=NULL=%d  embedding_bin!=NULL=%d\n", $total, $hasEmb, $hasBin);
echo str_repeat('=', 78), "\n";

$rows = $wpdb->get_results("SELECT product_code, product_name, image_url, image_description"
    . (in_array('embedding_bin', $cols, true) ? ", embedding_bin" : "")
    . (in_array('embedding', $cols, true) ? ", embedding" : "")
    . " FROM {$table} LIMIT 400", ARRAY_A);
printf("loaded %d rows\n", count($rows));

// hash stored vectors to see if they are all identical
$sigs = [];
$dims = [];
foreach ($rows as $r) {
    $v = LISUN_Online_Chat_Vector_Codec::decode_row($r);
    if (empty($v)) { $sigs['<EMPTY>'] = ($sigs['<EMPTY>'] ?? 0) + 1; continue; }
    $dims[count($v)] = ($dims[count($v)] ?? 0) + 1;
    $s = md5(json_encode(array_map(fn($x) => round($x, 5), array_slice($v, 0, 32))));
    $sigs[$s] = ($sigs[$s] ?? 0) + 1;
}
echo "distinct vector signatures: " . count($sigs) . "\n";
echo "dims: "; print_r($dims);
arsort($sigs);
echo "top signatures:\n";
$n = 0;
foreach ($sigs as $s => $c) { printf("  %s x%d\n", $s, $c); if (++$n >= 5) break; }

// sample 3 rows raw
foreach (array_slice($rows, 0, 3) as $r) {
    $v = LISUN_Online_Chat_Vector_Codec::decode_row($r);
    printf("\n[%s] %s\ndims=%d head=%s\n", $r['product_code'], mb_substr((string) $r['product_name'], 0, 40),
        is_array($v) ? count($v) : 0,
        is_array($v) ? implode(',', array_map(fn($x) => sprintf('%.4f', $x), array_slice($v, 0, 6))) : '-');
}

if ($opts['img'] !== '') {
    echo str_repeat('=', 78), "\n";
    $q = LISUN_Online_Chat_Image_Embedding::get_image_embedding($opts['img']);
    printf("query vector dims=%d head=%s\n", is_array($q) ? count($q) : 0,
        is_array($q) ? implode(',', array_map(fn($x) => sprintf('%.4f', $x), array_slice($q, 0, 6))) : '-');
    $raw = [];
    foreach ($rows as $r) {
        $v = LISUN_Online_Chat_Vector_Codec::decode_row($r, is_array($q) ? count($q) : null);
        if (empty($v) || !is_array($q) || count($v) !== count($q)) continue;
        $raw[] = [LISUN_Online_Chat_Image_Embedding::cosine_similarity($q, $v), $r['product_code'], $r['product_name']];
    }
    usort($raw, fn($a, $b) => $b[0] <=> $a[0]);
    printf("scored %d rows\n", count($raw));
    echo "TOP 10 raw cosine:\n";
    foreach (array_slice($raw, 0, 10) as $i => $x) {
        printf("  #%d %.6f %-16s %s\n", $i + 1, $x[0], $x[1], mb_substr((string) $x[2], 0, 44));
    }
    echo "BOTTOM 3 raw cosine:\n";
    foreach (array_slice($raw, -3) as $x) {
        printf("  %.6f %-16s %s\n", $x[0], $x[1], mb_substr((string) $x[2], 0, 44));
    }
}
