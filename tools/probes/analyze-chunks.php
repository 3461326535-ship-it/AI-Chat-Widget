<?php
/**
 * 只读分析：知识库 chunk 里已有的结构化段落（AI 抽取的结果）。
 *
 * 目的：判断"逐步收敛候选"是否可行。之前的分析用错了数据源
 * （products.json 的 nameEn 只是一句话标题），真正的结构化内容在
 * wp_lisun_knowledge_chunks 的 content 里，段落形如：
 *   ## Product / Model / Summary / Tests-Measures / Key Features /
 *   Applications / Specifications
 *
 * 用法：php tools/analyze-chunks.php --wp-load=...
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
    "SELECT id, source_title, source_url, source_type, content
     FROM {$table}
     WHERE is_active = 1 AND source_type = 'product_parent'
     ORDER BY id", ARRAY_A
);

$sections = ['Summary', 'Tests/Measures', 'Key Features', 'Applications', 'Specifications'];
$have = array_fill_keys($sections, 0);
$specKeys = [];
$titles = 0;
$samples = [];

foreach ($rows as $r) {
    $c = (string) $r['content'];
    if (strpos($c, '##') === false) continue;
    $titles++;
    foreach ($sections as $s) {
        if (preg_match('/^' . preg_quote($s, '/') . ':\s*(.+)$/mi', $c)) $have[$s]++;
    }
    if (preg_match('/^Specifications:\s*(.+)$/mi', $c, $m)) {
        $spec = $m[1];
        foreach (preg_split('/[;；]\s*/', $spec) as $pair) {
            if (strpos($pair, ':') === false) continue;
            list($k, $v) = explode(':', $pair, 2);
            $k = strtolower(trim($k));
            $k = preg_replace('/\s+/', ' ', $k);
            if ($k === '' || strlen($k) > 40) continue;
            $specKeys[$k] = ($specKeys[$k] ?? 0) + 1;
        }
    }
    if (count($samples) < 3 && preg_match('/^Specifications:\s*(.+)$/mi', $c, $mm)) {
        $samples[] = mb_substr($mm[1], 0, 300);
    }
}

$n = count($rows);
echo "product_parent chunks: {$n}\n";
echo "带 ## 结构标题的: {$titles}\n\n";

echo "=== 段落覆盖率 ===\n";
foreach ($sections as $s) {
    printf("  %-16s %4d / %d  (%.0f%%)\n", $s, $have[$s], $n, $n ? $have[$s] / $n * 100 : 0);
}

arsort($specKeys);
echo "\n=== Specifications 里出现的字段名（前 40）===\n";
$i = 0;
foreach ($specKeys as $k => $c) {
    printf("  %-34s %d\n", $k, $c);
    if (++$i >= 40) break;
}
printf("\n不同字段名总数: %d\n", count($specKeys));

echo "\n=== Specifications 样例 ===\n";
foreach ($samples as $s) echo "  - {$s}\n";
