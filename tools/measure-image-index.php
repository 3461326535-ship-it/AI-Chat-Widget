<?php
/**
 * 量图片索引的质量：覆盖度、区分度（阈值该定多少）、共用图问题、单图复验。
 *
 * 用法：
 *   php tools/measure-image-index.php --wp-load=/path/wp-load.php
 *        [--img=/path/to/test.jpg]   # 复验一张图能不能认出来
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'img' => ''];
foreach (array_slice($argv ?? [], 1) as $a) {
    if (strpos($a, '--wp-load=') === 0) $opts['wp-load'] = substr($a, 10);
    elseif (strpos($a, '--img=') === 0) $opts['img'] = substr($a, 6);
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) { fwrite(STDERR, "need --wp-load\n"); exit(2); }

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $opts['wp-load'];
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
foreach (['class-validator','class-llm','class-vector-codec','class-image-embedding','class-image-phash'] as $cls) {
    $f = LISUN_ONLINE_CHAT_DIR . 'includes/' . $cls . '.php';
    if (is_file($f)) require_once $f;
}

global $wpdb;
$table = LISUN_Online_Chat_Image_Embedding::get_table();

$cols    = (array) $wpdb->get_col("SHOW COLUMNS FROM {$table}");
$has_bin = in_array(LISUN_Online_Chat_Vector_Codec::BIN_COLUMN, (array) $cols, true);
$vec_sql = $has_bin
    ? "(embedding IS NOT NULL OR embedding_bin IS NOT NULL)"
    : "(embedding IS NOT NULL)";

$rows = $wpdb->get_results(
    "SELECT product_code, product_name, image_url, phash, dhash,
            CASE WHEN {$vec_sql} THEN 1 ELSE 0 END AS has_vec
     FROM {$table} ORDER BY product_code",
    ARRAY_A
);

$totalRows = count($rows);
$withPh    = 0; $withVec = 0;
$byUrl     = [];
foreach ($rows as $r) {
    if (!empty($r['phash'])) $withPh++;
    if ((int) $r['has_vec'] === 1) $withVec++;
    $byUrl[$r['image_url']][] = $r['product_code'];
}
$distinct = count($byUrl);

echo str_repeat('=', 78), "\n";
printf("产品行 %d / 去重图片 %d\n", $totalRows, $distinct);
printf("有 pHash %d 行 (%.1f%%)   有向量 %d 行 (%.1f%%)\n",
    $withPh, $totalRows ? $withPh / $totalRows * 100 : 0,
    $withVec, $totalRows ? $withVec / $totalRows * 100 : 0);
echo str_repeat('=', 78), "\n";

// ── 共用一张图的型号（数据问题，不是算法问题）─────────────────────
$shared = array_filter($byUrl, function ($codes) { return count($codes) > 1; });
printf("\n【共用图】%d 张图被多个型号共用，涉及 %d 个型号\n",
    count($shared), array_sum(array_map('count', $shared)));
$bySize = [];
foreach ($shared as $url => $codes) $bySize[count($codes)] = ($bySize[count($codes)] ?? 0) + 1;
ksort($bySize);
foreach ($bySize as $n => $cnt) printf("  %d 个型号共用一张图：%d 组\n", $n, $cnt);
uasort($shared, function ($a, $b) { return count($b) <=> count($a); });
$i = 0;
foreach ($shared as $url => $codes) {
    printf("  x%-3d %s\n", count($codes), implode(', ', array_slice($codes, 0, 8)));
    if (++$i >= 5) break;
}

// ── pHash 区分度：不同图之间的最近距离 ────────────────────────────
$hashes = [];
foreach ($byUrl as $url => $codes) {
    foreach ($rows as $r) {
        if ($r['image_url'] === $url && !empty($r['phash'])) {
            $hashes[$url] = $r['phash'];
            break;
        }
    }
}
$n = count($hashes);
printf("\n【区分度】对 %d 张已哈希的图两两比较\n", $n);
if ($n >= 2) {
    $pairs = [];
    $hist  = array_fill(0, 65, 0);
    $urls  = array_keys($hashes);
    for ($a = 0; $a < $n; $a++) {
        for ($b = $a + 1; $b < $n; $b++) {
            $d = LISUN_Online_Chat_Image_Phash::distance($hashes[$urls[$a]], $hashes[$urls[$b]]);
            $hist[$d]++;
            $pairs[] = [$d, $urls[$a], $urls[$b]];
        }
    }
    $pq = count($pairs);
    printf("  比对对数 %d\n", $pq);
    // 最近的那些 = 误判风险区
    usort($pairs, function ($x, $y) { return $x[0] <=> $y[0]; });
    echo "  最近的 8 对（越小越危险；<=14 会被判成同一张）:\n";
    foreach (array_slice($pairs, 0, 8) as $p) {
        printf("    d=%-2d %s\n         vs %s\n", $p[0], $p[1], $p[2]);
    }
    // 分桶
    $buckets = ['0-4' => 0, '5-8' => 0, '9-14' => 0, '15-20' => 0, '21-28' => 0, '29+' => 0];
    foreach ($hist as $d => $c) {
        if ($d <= 4) $buckets['0-4'] += $c;
        elseif ($d <= 8) $buckets['5-8'] += $c;
        elseif ($d <= 14) $buckets['9-14'] += $c;
        elseif ($d <= 20) $buckets['15-20'] += $c;
        elseif ($d <= 28) $buckets['21-28'] += $c;
        else $buckets['29+'] += $c;
    }
    echo "  分布:\n";
    foreach ($buckets as $k => $c) {
        printf("    %-6s %6d  %5.2f%%\n", $k, $c, $pq ? $c / $pq * 100 : 0);
    }
    printf("  阈值 %d 下，被判成\"同一张图\"的异图对数：%d\n",
        LISUN_Online_Chat_Image_Embedding::PHASH_MAX_DISTANCE,
        $buckets['0-4'] + $buckets['5-8'] + $buckets['9-14']);
}

// ── 单图复验 ──────────────────────────────────────────────────────
if ($opts['img'] !== '') {
    echo "\n", str_repeat('=', 78), "\n";
    echo "复验图片：{$opts['img']}\n";
    $res = LISUN_Online_Chat_Image_Embedding::match_user_image($opts['img'], 3);
    printf("reason=%s  matches=%d\n", $res['reason'] ?? '?', count($res['matches'] ?? []));
    foreach (($res['matches'] ?? []) as $m) {
        printf("  score=%.3f phash_d=%s %-16s %s\n",
            $m['score'] ?? 0, $m['phash_dist'] ?? '-', $m['code'] ?? '?',
            mb_substr((string) ($m['nameEn'] ?? $m['name'] ?? ''), 0, 50));
    }
}

// ── 向量区分度 ────────────────────────────────────────────────────
echo "\n", str_repeat('=', 78), "\n";
$vecRows = [];
foreach ($rows as $r) {
    if ((int) $r['has_vec'] === 1) $vecRows[] = $r;
}
printf("【向量】%d 行有向量\n", count($vecRows));
if (count($vecRows) >= 2 && $opts['img'] !== '' && is_file($opts['img'])) {
    $q = LISUN_Online_Chat_Image_Embedding::get_image_embedding(
        LISUN_Online_Chat_Image_Embedding::ensure_public_copy($opts['img'], 'probe')
    );
    if (!empty($q)) {
        $scores = [];
        foreach ($vecRows as $r) {
            $u = $r['image_url'];
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT " . ($has_bin ? 'embedding_bin, embedding' : 'embedding') . "
                 FROM {$table} WHERE product_code=%s LIMIT 1", $r['product_code']), ARRAY_A);
            if (!$row) continue;
            $v = LISUN_Online_Chat_Vector_Codec::decode_row($row, count($q));
            if (empty($v) || count($v) !== count($q)) continue;
            $scores[] = [LISUN_Online_Chat_Image_Embedding::cosine_similarity($q, $v), $r['product_code']];
        }
        usort($scores, function ($a, $b) { return $b[0] <=> $a[0]; });
        echo "  与探针图的余弦 Top8:\n";
        foreach (array_slice($scores, 0, 8) as $s) {
            printf("    %.4f  %s\n", $s[0], $s[1]);
        }
    }
}
