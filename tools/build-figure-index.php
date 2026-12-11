<?php
/**
 * 生成 data/figure-index.json —— 产品资料里出现的图号（Figure N）。
 *
 * 用途：客户发产品照片时，视觉模型能读出图上印的图号（如 "Figure 5"），
 * 而图号集合几乎就是该产品规格表的指纹。用它反查比向量/关键词都准：
 * GNGPL-BS1363 的主图读出 12 个图号，覆盖率 11/12（0.92），第二名只有 0.25。
 *
 * 数据源：data/products.json 的 searchText + nameEn。
 * 改了 products.json 之后要重跑本脚本。
 *
 * 用法：php tools/build-figure-index.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$root = dirname(__DIR__);
$src  = $root . '/data/products.json';
$dst  = $root . '/data/figure-index.json';

$data = json_decode((string) file_get_contents($src), true);
if (!is_array($data) || empty($data)) {
    fwrite(STDERR, "FAIL: cannot read {$src}\n");
    exit(2);
}

/** @return string[] 图号集合（大写，去重） */
function lisun_figures_of(string $text): array {
    $out = [];
    if (preg_match_all('/\bFigure\s*([0-9]{1,4}[A-Za-z]?)/i', $text, $m)) {
        foreach ($m[1] as $f) $out[strtoupper($f)] = true;
    }
    return array_keys($out);
}

$index = [];
foreach ($data as $p) {
    $code = strtoupper(trim((string) ($p['code'] ?? '')));
    if ($code === '') continue;

    $blob = (string) ($p['searchText'] ?? '') . ' ' . (string) ($p['nameEn'] ?? '');
    $figs = lisun_figures_of($blob);
    if (empty($figs)) continue;

    if (!isset($index[$code])) {
        $index[$code] = [
            'figures'  => [],
            'name'     => (string) ($p['nameEn'] ?? ''),
            'category' => (string) ($p['categoryName'] ?? ''),
        ];
    }
    $index[$code]['figures'] = array_values(array_unique(array_merge($index[$code]['figures'], $figs)));
}

// 守卫：这份索引本身就是召回的依据，缩水就说明源数据出问题了。
if (count($index) < 150) {
    fwrite(STDERR, 'FAIL: only ' . count($index) . " products with figure numbers; refusing to write\n");
    exit(1);
}

ksort($index);
$payload = [
    'generated_from' => 'data/products.json',
    'generated_at'   => gmdate('c'),
    'product_count'  => count($index),
    'index'          => $index,
];
$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
if ($json === false) { fwrite(STDERR, "FAIL: json_encode\n"); exit(1); }

file_put_contents($dst, $json);

printf("OK  products_with_figures=%d  bytes=%d\n", count($index), strlen($json));
