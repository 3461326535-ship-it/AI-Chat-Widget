<?php
/**
 * 只读验证：从 chunk 的 Specifications 里抽"适用标准"，看它能收敛到什么程度。
 *
 * 问题：客户说"我要测 XX，符合标准 YY"，能不能定位到少数几个产品？
 * 方法：把每个产品的 standard(s) 抽出来归一化，统计每个标准对应多少产品。
 *
 * 用法：php tools/analyze-standards.php --wp-load=...
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$wpLoad = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $wpLoad = substr($arg, 10);
}
if ($wpLoad === '' || !is_file($wpLoad)) { fwrite(STDERR, "need --wp-load=\n"); exit(2); }

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $wpLoad;
global $wpdb;
$table = $wpdb->prefix . 'lisun_knowledge_chunks';

$rows = $wpdb->get_results(
    "SELECT source_url, source_title, content FROM {$table}
     WHERE is_active = 1 AND source_type = 'product_parent'", ARRAY_A);

/** 从 Specifications 段抽出 standard 相关字段的值 */
function lisun_extract_standards_spec($content) {
    if (!preg_match('/^Specifications:\s*(.+)$/mi', $content, $m)) return [];
    $spec = $m[1];
    $out = [];
    foreach (preg_split('/[;；]\s*/', $spec) as $part) {
        if (strpos($part, ':') === false) {
            // 有些写成 "low thermal expansion coefficient" 这种无冒号短语，跳过
            continue;
        }
        list($k, $v) = explode(':', $part, 2);
        $k = strtolower(trim($k));
        if (!preg_match('/\bstandard(s)?\b|compliance standard|test (method|procedure)/', $k)) continue;
        $out[] = trim($v);
    }
    return $out;
}

/** 从 Tests/Measures 段也找标准（有时标准只写在这里） */
function lisun_extract_standards_tests($content) {
    $out = [];
    if (preg_match('/^Tests\/Measures:\s*(.+)$/mi', $content, $m)) {
        if (preg_match_all('/\b((?:IEC|EN|UL|GB|BS|DIN|ASTM|CISPR|ISO|ANSI|JIS)\s?\d[\dA-Za-z.\-]*(?:[:\-]\d{2,4})?)/',
                $m[1], $mm)) {
            $out = $mm[1];
        }
    }
    return $out;
}

/** 归一化标准号：IEC 60529 / IEC60529 / IEC 60529:2013 → IEC60529 */
function lisun_norm_standard($s) {
    $s = strtoupper(trim((string) $s));
    if (!preg_match('/^((?:IEC|EN|UL|GB|BS|DIN|ASTM|CISPR|ISO|ANSI|JIS)[\s\-]?\d+)/', $s, $m)) return '';
    $base = preg_replace('/[^A-Z0-9]/', '', $m[1]);
    return $base;
}

$perProduct = [];   // url => ['title'=>, 'standards'=>[]]
foreach ($rows as $r) {
    $specs = array_merge(
        lisun_extract_standards_spec($r['content']),
        lisun_extract_standards_tests($r['content'])
    );
    $norm = [];
    foreach ($specs as $s) {
        // 一条值里可能含多个标准
        if (preg_match_all('/\b(?:IEC|EN|UL|GB|BS|DIN|ASTM|CISPR|ISO|ANSI|JIS)[\s\-]?\d[\dA-Za-z.\-]*(?:[:\-]\d{2,4})?/',
                strtoupper($s), $mm)) {
            foreach ($mm[0] as $one) {
                $n = lisun_norm_standard($one);
                if ($n !== '') $norm[$n] = true;
            }
        }
    }
    $perProduct[$r['source_url']] = [
        'title' => $r['source_title'],
        'standards' => array_keys($norm),
    ];
}

$total = count($perProduct);
$withStd = array_filter($perProduct, fn($p) => count($p['standards']) > 0);

echo "产品总数: {$total}\n";
echo "抽出至少一个标准的: " . count($withStd) . " (" . round(count($withStd) / max(1, $total) * 100) . "%)\n\n";

// 标准 → 产品数
$byStd = [];
foreach ($perProduct as $url => $p) {
    foreach ($p['standards'] as $s) $byStd[$s][] = $url;
}
arsort($byStd);
echo "不同标准数: " . count($byStd) . "\n\n";

echo "=== 覆盖产品最多的 25 个标准 ===\n";
$i = 0;
foreach ($byStd as $s => $urls) {
    printf("  %-16s %4d 个产品\n", $s, count($urls));
    if (++$i >= 25) break;
}

// 收敛能力：只看"一个标准能定位到多少产品"
$sizes = array_map('count', $byStd);
sort($sizes);
$n = count($sizes);
$median = $sizes[(int) ($n / 2)] ?? 0;
echo "\n=== 单个标准对应的产品数分布 ===\n";
echo "  最小 {$sizes[0]}，中位 {$median}，最大 " . end($sizes) . "\n";
$small = count(array_filter($sizes, fn($x) => $x <= 5));
$mid   = count(array_filter($sizes, fn($x) => $x > 5 && $x <= 20));
$big   = count(array_filter($sizes, fn($x) => $x > 20));
echo "  ≤5 个产品: {$small} 个标准\n";
echo "  6-20 个: {$mid} 个标准\n";
echo "  >20 个: {$big} 个标准\n";
