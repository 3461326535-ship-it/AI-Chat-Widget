<?php
require_once __DIR__ . '/_reflect.php';
/**
 * 回归测试：型号替换后的可读性
 * 用法: php tests/reg_model_rewrite.php
 *
 * 背景：拦截编造型号时，若替换文案不当会产生
 *   "our the appropriate model UV lamp test system"
 * 这类病句。本用例锁定替换输出必须语法通顺。
 */
$GLOBALS['__options'] = [];
function get_option($n, $d = false) { return $GLOBALS['__options'][$n] ?? $d; }
function get_transient($n) { return false; }
function set_transient($n, $v, $t) { return true; }

$root = dirname(__DIR__);
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', $root . '/');
require_once $root . '/includes/class-llm.php';
require_once $root . '/includes/class-engine.php';

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail ? " — {$detail}" : '');
}

$m = lisun_method('LISUN_Online_Chat_Engine', 'sanitise_unverified_models');

echo str_repeat('=', 74), "\n";
echo "型号替换可读性\n";
echo str_repeat('=', 74), "\n\n";

$cases = [
    ['We recommend the LSG-5060 for your lab.',        ['LSG-5060']],
    // 变体回退：ESD61000-2A 无独立 SKU，应落到真实主型号 ESD61000-2
    ['For calibration, our ESD61000-2A works.',        ['ESD61000-2A']],
    ['The ZRS-3HN is a glow wire tester.',             ['ZRS-3HN']],
    ['LSG-6800 would suit you.',                       ['LSG-6800']],
    ['A XD-80X chamber is suitable.',                  ['XD-80X']],
];

foreach ($cases as [$src, $bad]) {
    $out = $m->invoke(null, $src, $bad);
    $out = str_replace("\n", ' ', $out);
    echo "原文: {$src}\n";
    echo "替换: {$out}\n";

    // 病句检查
    $badPatterns = [
        '/\b(our|your|the|a|an)\s+the\s+/i',   // our the ...
        '/\brecommended model\s+model\b/i',    // model model
        '/\bthe\s+the\b/i',
        '/\ba\s+a\b/i',
    ];
    $hasBad = false;
    foreach ($badPatterns as $p) {
        if (preg_match($p, $out)) { $hasBad = true; break; }
    }
    check('语法通顺（无叠词/错冠词）', !$hasBad, $hasBad ? $out : '');

    // 原型号必须消失
    $stillThere = false;
    foreach ($bad as $b) {
        if (stripos($out, $b) !== false) { $stillThere = true; break; }
    }
    check('编造型号已移除', !$stillThere);

    // 必须带确认语
    check('含确认提示语', strpos($out, 'Let me confirm the exact model') !== false);
    echo "\n";
}

// ── ERP 真实型号：识别，不改写 ──
// 白名单由 tools/build-erp-codes.php 从 ERP 导出生成；识别真实细分型号
// 与拦截编造型号是两件事。
echo "ERP 真实型号不改写\n";
$find = lisun_method('LISUN_Online_Chat_Engine', 'find_unverified_models');
$erpCases = [
    'The ESD61000-2C meets IEC 61000-4-2 for contact discharge.',
    'For surge testing the LSP-3KVAS is the right choice.',
    'Pair the ESD61000-2C with the LSP-3KVAS and the EMI-9KC.',
    'Our OSP3202E and SUG255PX-20KV cover this application.',
];
foreach ($erpCases as $src) {
    $bad = $find->invoke(null, $src, '');
    check('不进入替换流程', empty($bad), $bad ? '误判 ' . implode(',', $bad) : '');
    $out = empty($bad) ? $src : $m->invoke(null, $src, $bad);
    check('原文完整保留', $out === $src, $out === $src ? '' : $out);
    echo "\n";
}

// 不在 ERP、也不在官网的，仍要走替换流程且文案可读
$unknownSrc = 'For surge testing the T440V100A is the right choice.';
$unknownBad = $find->invoke(null, $unknownSrc, '');
check('两个清单都没有的进入替换', !empty($unknownBad), implode(',', $unknownBad));
$unknownOut = $m->invoke(null, $unknownSrc, $unknownBad);
check('替换为中性表述', strpos($unknownOut, 'suitable model') !== false, $unknownOut);
check('带确认提示语', strpos($unknownOut, 'Let me confirm the exact model') !== false, $unknownOut);
echo "\n";


echo str_repeat('=', 74), "\n";
echo "型号替换可读性\n";
echo str_repeat('=', 74), "\n\n";

$cases = [
    ['We recommend the LSG-5060 for your lab.',        ['LSG-5060']],
    // 变体回退：ESD61000-2A 无独立 SKU，应落到真实主型号 ESD61000-2
    ['For calibration, our ESD61000-2A works.',        ['ESD61000-2A']],
    ['The ZRS-3HN is a glow wire tester.',             ['ZRS-3HN']],
    ['LSG-6800 would suit you.',                       ['LSG-6800']],
    ['A XD-80X chamber is suitable.',                  ['XD-80X']],
];

foreach ($cases as [$src, $bad]) {
    $out = $m->invoke(null, $src, $bad);
    $out = str_replace("\n", ' ', $out);
    echo "原文: {$src}\n";
    echo "替换: {$out}\n";

    // 病句检查
    $badPatterns = [
        '/\b(our|your|the|a|an)\s+the\s+/i',   // our the ...
        '/\brecommended model\s+model\b/i',    // model model
        '/\bthe\s+the\b/i',
        '/\ba\s+a\b/i',
    ];
    $hasBad = false;
    foreach ($badPatterns as $p) {
        if (preg_match($p, $out)) { $hasBad = true; break; }
    }
    check('语法通顺（无叠词/错冠词）', !$hasBad, $hasBad ? $out : '');

    // 原型号必须消失
    $stillThere = false;
    foreach ($bad as $b) {
        if (stripos($out, $b) !== false) { $stillThere = true; break; }
    }
    check('编造型号已移除', !$stillThere);

    // 必须带确认语
    check('含确认提示语', strpos($out, 'Let me confirm the exact model') !== false);
    echo "\n";
}

echo str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
