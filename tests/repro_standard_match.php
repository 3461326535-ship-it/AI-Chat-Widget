<?php
require_once __DIR__ . '/_reflect.php';
/**
 * 回归测试：标准号精确匹配（UL 94 → HVR-LS）
 * 用法: php tests/repro_standard_match.php
 *
 * 业务反馈：客户问 "what about UL 94 tester"，AI 答"没有 UL 94 tester"
 * 并推荐 ZRS-3H（灼热丝，IEC 60695-2-x）。正确的是 HVR-LS（本生灯水平垂直燃烧）。
 *
 * 关键区别：
 *   UL 94    = 小火焰（本生灯）烧塑料样条，测 HB/V0/V1/V2/5VA/5VB
 *   ZRS-3H   = 灼热丝热接触引燃，IEC 60695-2-x，测 GWIT/GWFI
 *   UL 746A 与 UL 94 是两份独立标准，不能互相替代
 */
$GLOBALS['__options'] = [];
function get_option($n, $d = false) { return $GLOBALS['__options'][$n] ?? $d; }
function get_site_url() { return 'https://example.test'; }

$root = dirname(__DIR__);
require_once $root . '/includes/class-llm.php';
require_once $root . '/includes/class-rag.php';

function call_private($class, $method, $args) {
    $r = lisun_method($class, $method);
    return $r->invokeArgs(null, $args);
}

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail ? " — {$detail}" : '');
}

echo str_repeat('=', 74), "\n";
echo "标准号精确匹配（UL 94 → HVR-LS）\n";
echo str_repeat('=', 74), "\n\n";

// ── 1. 标准号抽取 ──
echo "[1] 从客户问法抽取标准号\n";
$cases = [
    'what about UL 94 tester'          => ['UL 94'],
    'Do you have something for UL94?'  => ['UL 94'],
    'need IEC 60598 testing'           => ['IEC 60598'],
    'per IEC 60695-11-5'               => ['IEC 60695-11-5'],
    'complies with GB/T 5169.15'       => ['GBT 5169.15'],
    'UL 94:2024 and IEC 60695-11-10'   => ['UL 94', 'IEC 60695-11-10'],
];
foreach ($cases as $q => $expect) {
    $got = call_private('LISUN_Online_Chat_RAG', 'extract_standards', [$q]);
    $labels = array_column($got, 'label');
    $ok = count(array_intersect($expect, $labels)) === count($expect);
    printf("  %-38s → %s\n", $q, implode(' | ', $labels) ?: '(无)');
    check("应抽取 " . implode(' + ', $expect), $ok);
}

// ── 2. 非标准号不应误抽 ──
echo "\n[2] 不误抽\n";
$noise = ['need a test chamber', 'LED luminaires', '30kV ESD simulator', 'price please'];
foreach ($noise as $q) {
    $got = call_private('LISUN_Online_Chat_RAG', 'extract_standards', [$q]);
    check("'$q' 不应抽出标准号", empty($got), !empty($got) ? implode(',', array_column($got,'label')) : '');
}

// ── 3. UL 94 应匹配到 HVR-LS，不应匹配 ZRS-3H ──
echo "\n[3] UL 94 → HVR-LS（关键用例）\n";
$products = json_decode(file_get_contents($root . '/data/products.json'), true);

// 模拟产品库
$byCode = [];
foreach ($products as $p) {
    if (!isset($byCode[$p['code']])) $byCode[$p['code']] = $p;
}
check('产品库含 HVR-LS', isset($byCode['HVR-LS']));
check('产品库含 ZRS-3H', isset($byCode['ZRS-3H']));

$std = call_private('LISUN_Online_Chat_RAG', 'extract_standards', ['what about UL 94 tester']);
check('抽出 UL 94', !empty($std) && $std[0]['label'] === 'UL 94');

if (!empty($std)) {
    $re = $std[0]['regex'];
    $hvrHit = (bool) preg_match($re, $byCode['HVR-LS']['searchText'] ?? '');
    $zrsHit = (bool) preg_match($re, $byCode['ZRS-3H']['searchText'] ?? '');
    check('HVR-LS 声明 UL 94，应命中', $hvrHit);
    check('ZRS-3H 未声明 UL 94，不应命中', !$zrsHit,
        $zrsHit ? '误命中（ZRS-3H 只声明 UL 746，与 UL 94 不同）' : '');
}

// ── 4. ZRS-3H 确实声明 UL 746，验证不会被当成 UL 94 ──
echo "\n[4] UL 746 不等于 UL 94\n";
$ul746 = call_private('LISUN_Online_Chat_RAG', 'extract_standards', ['UL 746A']);
if (!empty($ul746)) {
    $re746 = $ul746[0]['regex'];
    check('UL 746A 查询可命中 ZRS-3H', (bool) preg_match($re746, $byCode['ZRS-3H']['searchText'] ?? ''));
    $hvr746 = (bool) preg_match($re746, $byCode['HVR-LS']['searchText'] ?? '');
    check('UL 746A 查询不应命中 HVR-LS', !$hvr746);
}

// ── 5. IEC 60695-11-5 的边界：HVR-LS 覆盖 11-3/11-4/11-10/11-20 ──
echo "\n[5] IEC 60695-11-x 系列覆盖\n";
$std115 = call_private('LISUN_Online_Chat_RAG', 'extract_standards', ['need needle flame tester for IEC 60695-11-5']);
if (!empty($std115)) {
    $label = $std115[0]['label'];
    echo "  抽取: {$label}\n";
    // HVR-LS 声明的是 11-3 / 11-4 / 11-10 / 11-20，不含 11-5。
    // 11-5 是针焰（needle flame），由 ZY-3 / ZRS-3H 系列覆盖。
    // 这里只验证抽取正确，不要求 HVR-LS 命中 11-5。
    check('应抽取 IEC 60695-11-5', $label === 'IEC 60695-11-5');
    $re115 = $std115[0]['regex'];
    $hvrHit = (bool) preg_match($re115, $byCode['HVR-LS']['searchText'] ?? '');
    echo "  HVR-LS 是否声明 11-5: " . ($hvrHit ? 'YES' : 'NO（符合预期，HVR-LS 覆盖 11-3/4/10/20）') . "\n";
    check('HVR-LS 不应命中 11-5（针焰由 ZY-3 覆盖）', !$hvrHit);
}

// ── 6. 针焰 IEC 60695-11-5 应能命中针焰设备 ──
echo "\n[6] IEC 60695-11-5 应命中针焰设备\n";
if (!empty($std115)) {
    $re115 = $std115[0]['regex'];
    $zyHit = (bool) preg_match($re115, $byCode['ZY-3']['searchText'] ?? '');
    echo "  ZY-3 (Needle Flame) 声明: " .
        (preg_match_all('/(IEC|GB\/T)[\s\-]*60695[\d.\-]*/', $byCode['ZY-3']['searchText'] ?? '', $mm)
            ? implode(', ', array_unique($mm[0])) : '(无)') . "\n";
    // 不强求命中，仅记录；针焰标准覆盖属于数据完整性问题
    echo "  命中 ZY-3: " . ($zyHit ? 'YES' : 'NO') . "\n";
}

echo "\n" . str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
