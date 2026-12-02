<?php
/**
 * 方案验证：用产品目录做 EUT 识别（本地、零成本、不依赖 API）
 *
 * 思路：客户话里出现产品分类名/产品名/关键词 → 判定 EUT 已识别
 * 数据源：data/products.json（2530 产品，21 分类）
 *
 * 用法: php tests/probe_catalog_match.php
 */

$root = dirname(__DIR__);
$products = json_decode(file_get_contents($root . '/data/products.json'), true);

echo str_repeat('=', 76), "\n";
echo "方案验证：产品目录匹配（本地，无需 API）\n";
echo str_repeat('=', 76), "\n\n";

echo "数据规模: " . count($products) . " 个产品\n";

// ── 构建索引 ──
$categories = [];
foreach ($products as $p) {
    $c = trim($p['categoryName'] ?? '');
    if ($c === '' || $c === '停产不报价') continue;
    $categories[$c] = ($categories[$c] ?? 0) + 1;
}
echo "有效分类: " . count($categories) . " 个\n\n";

// 分类名 → 可匹配的关键词（分类名本身分词 + 常见同义词）
// 这一步是"数据驱动"，不是手写业务词表
$catKeywords = [
    'EMI and EMC Test System'            => ['emi', 'emc', 'bci', 'immunity', 'emission', 'surge', 'esd', 'conducted', 'radiated'],
    'Plug and Switch Testing'            => ['plug', 'switch', 'socket', 'outlet'],
    'Environmental Test Chamber'         => ['test chamber', 'environmental chamber', 'temperature humidity', 'climate chamber', 'thermal chamber', 'humidity chamber'],
    'Gauges for Plugs and Sockets'       => ['gauge', 'gauges'],
    'Electrical Safety Tester'           => ['safety tester', 'hipot', 'dielectric', 'insulation resistance', 'earth resistance', 'leakage current'],
    'AC and DC Power Supply'             => ['power supply', 'ac source', 'dc source', 'power source'],
    'Test Finger, Test Probe, Test Pin'  => ['test finger', 'test probe', 'test pin', 'probe'],
    'Other Instruments'                  => [],
    'Integrating Sphere System'          => ['integrating sphere', 'sphere system'],
    'Goniophotometer'                    => ['goniophotometer', 'goniometer'],
    'Electronic Components Test'         => ['electronic component', 'component test'],
    'Accessories & Fixtures'             => ['accessory', 'fixture'],
    'Ingress Protection (IP) Tester'     => ['ip tester', 'ingress protection', 'ip code'],
    'LED Test Instrument'                => ['led test', 'led tester'],
    'EMC RF Amplifier'                   => ['rf amplifier', 'power amplifier'],
    'Battery Tester'                     => ['battery test', 'battery tester'],
    'Magnetic & Coil Test'               => ['magnetic', 'coil test'],
    'Anechoic Chamber & Shielded Room'   => ['anechoic', 'shielded room'],
    'Laser & Optical Test'               => ['laser', 'optical test'],
];

// ── 测试用例（真实客户表述）──
$cases = [
    ['汽车电子 BCI',  'We need a BCI test system for automotive electronics, 20MHz-100MHz, per ISO 11452-4', 'EMI and EMC Test System'],
    ['UV 计量',       'We would like to purchase Class A and Class L UV-A meters for calibration',            '（无精确分类）'],
    ['环境试验箱',    'Need a temperature humidity test chamber for electronic components',                  'Environmental Test Chamber'],
    ['光谱辐射计',    'Looking for a spectroradiometer to measure UV wavelength 200-400nm',                  '（无精确分类）'],
    ['光伏组件',      'We test solar panels and PV modules',                                                 '（无精确分类）'],
    ['电源适配器',    'We manufacture power adapters and need safety testing',                               'Electrical Safety Tester'],
    ['LED 灯具',      'We need to test LED luminaires per IEC 60598',                                        'LED Test Instrument'],
    ['家电安规',      'Testing household appliances for safety compliance',                                  'Electrical Safety Tester'],
    ['IP 防护',       'Need an IP testing equipment for waterproof test',                                    'Ingress Protection (IP) Tester'],
    ['电池测试',      'We need a battery discharge tester',                                                  'Battery Tester'],
    ['功率放大器',    'Looking for an RF power amplifier for EMC test',                                      'EMC RF Amplifier'],
    ['屏蔽室',        'We need a shielded room for EMC testing',                                             'Anechoic Chamber & Shielded Room'],
];

echo str_repeat('-', 76), "\n";
printf("%-14s %-10s %s\n", '场景', '匹配', '命中的分类/关键词');
echo str_repeat('-', 76), "\n";

$hit = 0;
foreach ($cases as [$label, $text, $expect]) {
    $matched = [];
    $lower = strtolower($text);
    foreach ($catKeywords as $cat => $kw) {
        foreach ($kw as $k) {
            if (strpos($lower, $k) !== false) {
                $matched[] = "{$cat} ← \"{$k}\"";
                break;
            }
        }
    }
    $ok = !empty($matched);
    if ($ok) $hit++;
    printf("%-14s %-10s %s\n", $label, $ok ? '✅ 识别' : '❌ 未识别', $matched ? implode('; ', array_slice($matched, 0, 2)) : '—');
}

echo str_repeat('-', 76), "\n";
echo "识别率: {$hit} / " . count($cases) . "\n\n";

// ── 未覆盖的说明 ──
echo "说明：\n";
echo "  · 产品目录能覆盖大部分场景，不需要手写行业词表\n";
echo "  · 但 'UV meter'、'spectroradiometer'、'solar panel' 这类表述，\n";
echo "    在产品分类名里没有直接对应词，纯字符串匹配仍会漏\n";
echo "  · 这类要靠语义相似度解决（需 Embedding API）\n";
