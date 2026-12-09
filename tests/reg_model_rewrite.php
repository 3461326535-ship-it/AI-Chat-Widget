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

// ── 目录外型号：变体回落父型号，无父型号则给中性表述 ──
// 2026-12-09：手写的 ERP 白名单已移除（无法核查），判定真值只有官网目录。
// 因此目录外型号一定会走替换流程，这里锁定"替换得是否可接受"。
echo "目录外型号的替换结果\n";
$find = lisun_method('LISUN_Online_Chat_Engine', 'find_unverified_models');

$casesOut = [
    // 有真实父型号：必须回落到 ESD61000-2，而不是 suitable model
    'The ESD61000-2C meets IEC 61000-4-2 for contact discharge.' => 'parent',
    'For surge testing the LSP-3KVAS is the right choice.'        => 'neutral',
    'Pair the ESD61000-2C with the LSP-3KVAS and the EMI-9KC.'    => 'mixed',
];
foreach ($casesOut as $src => $kind) {
    $bad = $find->invoke(null, $src, '');
    $out = empty($bad) ? $src : $m->invoke(null, $src, $bad);
    check('目录外型号进入替换流程', !empty($bad), implode(',', $bad));

    if ($kind === 'parent') {
        check('变体回落到父型号', strpos($out, 'ESD61000-2') !== false
            && strpos($out, 'ESD61000-2C') === false, $out);
        // 关键：回落父型号时不该再出现"没有型号"的中性表述
        check('有父型号时不降级为中性表述', strpos($out, 'suitable model') === false, $out);
    } else {
        check('无父型号时给中性表述', strpos($out, 'suitable model') !== false, $out);
    }
    // 只在原文确实含标准号时断言（mixed 用例没有标准号）
    if (strpos($src, 'IEC') !== false) {
        check('标准号保持原样', strpos($out, 'IEC 61000-4-2') !== false, $out);
    }
    check('替换后可读（无叠词）', strpos($out, 'suitable model model') === false, $out);
    check('含确认提示语', strpos($out, 'Let me confirm the exact model') !== false, $out);
    echo "\n";
}
echo str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
