<?php
/**
 * 只读验证：把"标准号"的抽取范围从 Specifications 扩到全部来源，看覆盖率提升到多少。
 *
 * 三个来源合并：
 *   1. chunk 的 Specifications 段里的 standard 字段
 *   2. chunk 的全部段落（Summary / Tests/Measures / Key Features / Applications）
 *   3. products.json 的 nameEn / descriptionCn / searchText
 *
 * 不调用任何 API，纯正则。chunk 与产品 code 的关联用 URL + 标题两种方式。
 *
 * 用法：php tools/analyze-standards2.php --wp-load=... [--products=/path/products.json]
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$wpLoad = '';
$productsPath = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0)  $wpLoad = substr($arg, 10);
    elseif (strpos($arg, '--products=') === 0) $productsPath = substr($arg, 11);
}
if ($wpLoad === '' || !is_file($wpLoad)) { fwrite(STDERR, "need --wp-load=\n"); exit(2); }
if ($productsPath === '') $productsPath = dirname(__DIR__) . '/data/products.json';

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $wpLoad;
global $wpdb;
$table = $wpdb->prefix . 'lisun_knowledge_chunks';

const STD_RE = '/\b((?:IEC|EN|UL|GB|BS|DIN|ASTM|CISPR|ISO|ANSI|JIS|CSA|NZS|SASO|GOST)[\s\-]?\d[\dA-Za-z.\-]*(?:[:\-]\d{2,4})?)/';

/** 归一化成 前缀+主编号（去年份、去分册） */
function norm_std($s) {
    $s = strtoupper(trim((string) $s));
    if (!preg_match('/^((?:IEC|EN|UL|GB|BS|DIN|ASTM|CISPR|ISO|ANSI|JIS|CSA|NZS|SASO|GOST)[\s\-]?\d+)/', $s, $m)) return '';
    return preg_replace('/[^A-Z0-9]/', '', $m[1]);
}

/** 文本 → 归一化标准号数组 */
function extract_stds($text) {
    $out = [];
    if (preg_match_all(STD_RE, strtoupper((string) $text), $mm)) {
        foreach ($mm[1] as $one) {
            $n = norm_std($one);
            if ($n !== '') $out[$n] = true;
        }
    }
    return array_keys($out);
}

/** 归一化用于匹配的 key */
function nkey($s) {
    return preg_replace('/[^a-z0-9]/', '', strtolower((string) $s));
}

/* ═══ 产品目录 ═══ */
$prods = json_decode((string) file_get_contents($productsPath), true) ?: [];
$prodStd    = [];   // code => [std => true]
$allCodes   = [];   // code => true
$catOf      = [];   // code => category
$nameToCode = [];   // nkey(nameEn) => code

foreach ($prods as $p) {
    $code = strtoupper(trim((string) ($p['code'] ?? '')));
    if ($code === '') continue;
    $allCodes[$code] = true;
    if (!isset($catOf[$code])) $catOf[$code] = (string) ($p['categoryName'] ?? '');

    $blob = ($p['nameEn'] ?? '') . ' ' . ($p['descriptionCn'] ?? '') . ' ' . ($p['searchText'] ?? '');
    $set = extract_stds($blob);
    if ($set) $prodStd[$code] = array_fill_keys($set, true);

    $nk = nkey($p['nameEn'] ?? '');
    if ($nk !== '' && !isset($nameToCode[$nk])) $nameToCode[$nk] = $code;
}
$totalCodes = count($allCodes);

/* ═══ chunk ═══ */
$rows = $wpdb->get_results(
    "SELECT source_url, source_title, content FROM {$table}
     WHERE is_active = 1 AND source_type = 'product_parent'", ARRAY_A);

$chunkStd   = [];   // url => [std => true]
$titleByUrl = [];   // url => title

foreach ($rows as $r) {
    $url = (string) $r['source_url'];
    $titleByUrl[$url] = (string) ($r['source_title'] ?? '');
    $chunkStd[$url] = $chunkStd[$url] ?? [];

    // 1) Specifications 里的 standard 字段
    if (preg_match('/^Specifications:\s*(.+)$/mi', $r['content'], $m)) {
        foreach (preg_split('/[;；]\s*/', $m[1]) as $part) {
            if (strpos($part, ':') === false) continue;
            list($k, $v) = explode(':', $part, 2);
            if (!preg_match('/standard|compliance|test (method|procedure)/i', $k)) continue;
            foreach (extract_stds($v) as $s) $chunkStd[$url][$s] = true;
        }
    }
    // 2) 全文扫一遍（覆盖 Summary / Tests / Key Features 等）
    foreach (extract_stds($r['content']) as $s) $chunkStd[$url][$s] = true;
}

/* ═══ chunk → code 匹配 ═══ */
$urlToCode = [];
foreach (array_keys($chunkStd) as $url) {
    $nurl = nkey($url);
    // a) URL 里含 code
    foreach (array_keys($allCodes) as $code) {
        $bare = nkey($code);
        if ($bare !== '' && strlen($bare) >= 4 && strpos($nurl, $bare) !== false) {
            $urlToCode[$url] = $code;
            break;
        }
    }
    if (isset($urlToCode[$url])) continue;
    // b) 标题匹配
    $tn = nkey($titleByUrl[$url] ?? '');
    if ($tn === '') continue;
    if (isset($nameToCode[$tn])) { $urlToCode[$url] = $nameToCode[$tn]; continue; }
    foreach ($nameToCode as $nk => $code) {
        if ($nk !== '' && (strpos($tn, $nk) !== false || strpos($nk, $tn) !== false)) {
            $urlToCode[$url] = $code;
            break;
        }
    }
}

$codeChunkStd = [];   // code => [std => true]
foreach ($urlToCode as $url => $code) {
    foreach (array_keys($chunkStd[$url] ?? []) as $st) $codeChunkStd[$code][$st] = true;
}

/* ═══ 合并统计 ═══ */
$codesWithStd = [];
$viaChunk = $viaProd = $viaBoth = 0;
foreach (array_keys($allCodes) as $code) {
    $h1 = !empty($codeChunkStd[$code]);
    $h2 = !empty($prodStd[$code]);
    if ($h1 && $h2)      { $viaBoth++;  $codesWithStd[$code] = true; }
    elseif ($h1)         { $viaChunk++; $codesWithStd[$code] = true; }
    elseif ($h2)         { $viaProd++;  $codesWithStd[$code] = true; }
}

echo "产品总数: {$totalCodes}\n";
echo "chunk 产品行: " . count($chunkStd) . "，其中匹配到 code: " . count($urlToCode) . "\n\n";

echo "=== 标准号来源 ===\n";
printf("  仅 chunk:        %d\n", $viaChunk);
printf("  仅 products.json:%d\n", $viaProd);
printf("  两者都有:        %d\n", $viaBoth);
printf("  ────────────────────\n");
printf("  有标准:          %d / %d (%.0f%%)\n\n",
    count($codesWithStd), $totalCodes, count($codesWithStd) / max(1, $totalCodes) * 100);

/* ═══ 标准 → 产品 ═══ */
$byStd = [];
foreach (array_keys($codesWithStd) as $code) {
    $set = [];
    foreach (array_keys($codeChunkStd[$code] ?? []) as $s) $set[$s] = true;
    foreach (array_keys($prodStd[$code] ?? []) as $s) $set[$s] = true;
    foreach (array_keys($set) as $s) $byStd[$s][] = $code;
}
arsort($byStd);

echo "不同标准数: " . count($byStd) . "\n\n";
echo "=== 覆盖产品最多的 20 个标准 ===\n";
$i = 0;
foreach ($byStd as $s => $codes) {
    printf("  %-16s %4d\n", $s, count($codes));
    if (++$i >= 20) break;
}

$sizes = array_map('count', $byStd);
sort($sizes);
$n = count($sizes);
if ($n) {
    echo "\n=== 单个标准对应的产品数 ===\n";
    printf("  最小 %d，中位 %d，最大 %d\n", $sizes[0], $sizes[(int) ($n / 2)], end($sizes));
    $le5  = count(array_filter($sizes, fn($x) => $x <= 5));
    $le20 = count(array_filter($sizes, fn($x) => $x > 5 && $x <= 20));
    $gt20 = count(array_filter($sizes, fn($x) => $x > 20));
    printf("  ≤5: %d (%.0f%%)   6-20: %d   >20: %d\n", $le5, $le5 / $n * 100, $le20, $gt20);
}

/* ═══ 没有标准的产品是哪些 ═══ */
$noStd = array_diff(array_keys($allCodes), array_keys($codesWithStd));
echo "\n=== 无标准的产品: " . count($noStd) . " ===\n";
$byCat = [];
foreach ($noStd as $c) $byCat[$catOf[$c] ?? '?'] = ($byCat[$catOf[$c] ?? '?'] ?? 0) + 1;
arsort($byCat);
foreach ($byCat as $cat => $cnt) printf("  %-34s %d\n", $cat, $cnt);
