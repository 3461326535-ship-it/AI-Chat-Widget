<?php
$d = json_decode(file_get_contents(__DIR__ . '/../data/products.json'), true);
$n = 0; $img = 0; $first = ''; $byCat = [];
foreach ($d as $p) {
    $n++;
    if (!empty($p['productImg'])) {
        $img++;
        if ($first === '') $first = $p['productImg'];
        $c = $p['categoryName'] ?? '?';
        $byCat[$c] = ($byCat[$c] ?? 0) + 1;
    }
}
echo "products={$n} withImage={$img}\nfirst={$first}\n";
arsort($byCat);
$i = 0;
foreach ($byCat as $c => $k) { echo "  {$c}: {$k}\n"; if (++$i >= 8) break; }
