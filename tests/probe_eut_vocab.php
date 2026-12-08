<?php
/**
 * 探查 EUT 识别词表覆盖范围
 * 用法: php tests/probe_eut_vocab.php
 */
$root = dirname(__DIR__);
require_once $root . '/includes/class-stage-analyzer.php';

$ref = new ReflectionClass('LISUN_Online_Chat_Stage_Analyzer');
$patterns = $ref->getConstant('STAGE_PATTERNS');

echo "EUT 识别规则（共 " . count($patterns['EUT']) . " 条正则）:\n";
foreach ($patterns['EUT'] as $i => $p) {
    echo "  [{$i}] {$p}\n";
}
echo "\n";

// 从 LISUN 真实询盘里取典型客户表述
$samples = [
    '汽车电子' => 'We need a BCI test system for automotive electronics, 20MHz-100MHz, 60mA, per ISO 11452-4',
    'UV 计量'  => 'We would like to purchase Class A and Class L UV-A meters for calibration',
    '灯具照明' => 'We need to test LED luminaires per IEC 60598',
    '环境试验' => 'Need a temperature humidity test chamber for electronic components',
    '光谱辐射' => 'Looking for a spectroradiometer to measure UV wavelength 200-400nm',
    '光伏组件' => 'We test solar panels and PV modules',
    '家电安规' => 'Testing household appliances for safety compliance',
    '电源适配器' => 'We manufacture power adapters and need safety testing',
];

echo "客户真实表述 → EUT 是否识别:\n";
echo str_repeat('-', 78), "\n";
$miss = 0;
foreach ($samples as $label => $text) {
    $hit = false;
    foreach ($patterns['EUT'] as $p) {
        if (@preg_match($p, $text)) { $hit = true; break; }
    }
    if (!$hit) $miss++;
    printf("  %-10s %s  %s\n", $label, $hit ? '✅ 识别' : '❌ 未识别', substr($text, 0, 52));
}
echo str_repeat('-', 78), "\n";
echo "未识别: {$miss} / " . count($samples) . "\n\n";

// 逐个 token 验证
echo "关键行业词是否在词表内:\n";
$tokens = ['automotive', 'ECU', 'BCI', 'solar', 'PV', 'photovoltaic', 'spectroradiometer',
           'UV meter', 'test chamber', 'temperature chamber', 'EMC', 'immunity', 'calibration'];
foreach ($tokens as $t) {
    $hit = false;
    foreach ($patterns['EUT'] as $p) {
        if (@preg_match($p, $t)) { $hit = true; break; }
    }
    printf("  %-22s %s\n", $t, $hit ? '✅ 命中' : '❌ 缺失');
}

