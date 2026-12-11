<?php
/**
 * 原型：用产品资料里的图号（Figure N）反查产品。
 *
 * 起因：客户发来 GNGPL-BS1363 的主图（12 个子图拼图）。视觉模型准确读出了
 * "Figure 1, 2, 5, 11, 12, 14, 15, 16, 17, 23, 30, 34"，但把这串文字丢给
 * 语义检索只会命中一堆 "Figure 5" 之类的无关产品。
 *
 * 而图号集合本身几乎就是该产品规格表的指纹：BS1363 的规格表正好列出
 * 3601=Fig1, 3602=Fig2, 3605=Fig5, 3611=Fig11 ... 3634=Fig34。
 * 所以按"覆盖率"打分，比向量和关键词都准，而且可解释、零 API 成本。
 *
 * 用法：php tools/probe-figure-match.php
 */

$json = dirname(__DIR__) . '/data/products.json';
$data = json_decode((string) file_get_contents($json), true);
if (!is_array($data)) { fwrite(STDERR, "cannot read products.json\n"); exit(2); }

/** 抽取文本里出现的图号，返回 ["1"=>true,"5"=>true,...] */
function figures_of(string $text): array {
    $out = [];
    if (preg_match_all('/\bFigure\s*([0-9]{1,4}[A-Za-z]?)/i', $text, $m)) {
        foreach ($m[1] as $f) {
            $out[strtoupper($f)] = true;
        }
    }
    return $out;
}

$catalogue = [];   // code => ['figures'=>set, 'name'=>..., 'category'=>...]
foreach ($data as $p) {
    $code = strtoupper(trim((string) ($p['code'] ?? '')));
    if ($code === '') continue;
    $blob = (string) ($p['searchText'] ?? '') . ' ' . (string) ($p['nameEn'] ?? '');
    $figs = figures_of($blob);
    if (empty($figs)) continue;
    if (!isset($catalogue[$code])) {
        $catalogue[$code] = ['figures' => $figs, 'name' => (string) ($p['nameEn'] ?? ''), 'category' => (string) ($p['categoryName'] ?? '')];
    } else {
        $catalogue[$code]['figures'] += $figs;
    }
}
printf("有图号的产品：%d\n", count($catalogue));

$sizes = array_map(fn($c) => count($c['figures']), $catalogue);
sort($sizes);
printf("图号数量中位数=%d 最大=%d\n", $sizes[intdiv(count($sizes), 2)], end($sizes));

// 客户那张图里读出来的图号
$query = ['1','2','5','11','12','14','15','16','17','23','30','34'];

$scored = [];
foreach ($catalogue as $code => $c) {
    $hit = 0;
    foreach ($query as $f) if (isset($c['figures'][$f])) $hit++;
    if ($hit === 0) continue;
    $scored[] = [
        'code'     => $code,
        'hit'      => $hit,
        'coverage' => $hit / count($query),
        'precision'=> $hit / count($c['figures']),
        'name'     => $c['name'],
        'n'        => count($c['figures']),
    ];
}
usort($scored, fn($a, $b) => $b['coverage'] <=> $a['coverage'] ?: $b['hit'] <=> $a['hit']);

echo "\n查询图号：", implode(', ', $query), "\n";
printf("命中产品数：%d\n\n", count($scored));
printf("%-4s %-16s %-6s %-9s %-10s %-4s %s\n", '#', 'code', 'hit', 'coverage', 'precision', 'n', 'name');
foreach (array_slice($scored, 0, 12) as $i => $r) {
    printf("%-4d %-16s %-6d %-9s %-10s %-4d %s\n", $i + 1, $r['code'], $r['hit'],
        sprintf('%.2f', $r['coverage']), sprintf('%.2f', $r['precision']), $r['n'],
        mb_substr($r['name'], 0, 44));
}

// 关键判定
$top = $scored[0] ?? null;
$target = null;
foreach ($scored as $i => $r) if ($r['code'] === 'GNGPL-BS1363') $target = $r;
echo "\n结论：\n";
if ($top && $top['code'] === 'GNGPL-BS1363') {
    printf("  ✅ 第一名就是 GNGPL-BS1363，覆盖率 %s（%d/%d）\n",
        sprintf('%.2f', $top['coverage']), $top['hit'], count($query));
} else {
    printf("  ❌ 第一名是 %s（coverage %s），目标 GNGPL-BS1363 %s\n",
        $top['code'] ?? '(无)', $top ? sprintf('%.2f', $top['coverage']) : '-',
        $target ? sprintf('第%d名 coverage %.2f', array_search($target, $scored, true) + 1, $target['coverage']) : '未命中');
}
