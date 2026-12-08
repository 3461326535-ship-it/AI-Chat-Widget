<?php
require_once __DIR__ . '/_reflect.php';
/**
 * 回归测试：真实型号不应被误拦
 * 用法: php tests/reg_no_false_block.php
 *
 * 背景（线上复现）：
 *   · "XD-WAT-CI3000" 被拆出子串 "CI3000"，短片段不在目录 → 整句被破坏成
 *     "XD-WAT-the recommended model"
 *   · "LMS-9000CUV" 是真实产品，但它藏在复合 SKU "LPCE-2(LMS-9000CUV)" 里
 *     → 目录查不到 → 被误拦
 *   · 模型有时把 "ESD61000-2" 写成 "ESD-61000-2"，连字符差异导致误判
 *
 * 本用例锁定：真实产品（含复合 SKU 子型号、连字符变体）绝不拦截，
 * 编造型号必须拦截。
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
    printf("  %s %s%s\n", $ok ? 'PASS' : 'FAIL', $label, $detail ? " - {$detail}" : '');
}

$extract = lisun_method('LISUN_Online_Chat_Engine', 'extract_model_numbers');
$find    = lisun_method('LISUN_Online_Chat_Engine', 'find_unverified_models');
$known   = lisun_method('LISUN_Online_Chat_Engine', 'known_catalogue_codes');

echo str_repeat('=', 74), "\n";
echo "真实型号不应被误拦\n";
echo str_repeat('=', 74), "\n\n";

// ── 1. 非极大抑制：不产生子串候选 ──
echo "[1] 子串抑制\n";
$got = $extract->invoke(null, 'Our XD-WAT-CI3000 xenon lamp chamber works.');
echo "  提取: " . implode(', ', $got) . "\n";
check('应包含完整 XD-WAT-CI3000', in_array('XD-WAT-CI3000', $got, true));
check('不应包含子串 CI3000', !in_array('CI3000', $got, true));

// ── 2. 复合 SKU 与目录收录 ──
echo "\n[2] 复合 SKU\n";
$got2 = $extract->invoke(null, 'LPCE-2(LMS-9000CUV)');
echo "  提取: " . implode(', ', $got2) . "\n";
check('应提取出子型号 LMS-9000CUV', in_array('LMS-9000CUV', $got2, true));

$codes = $known->invoke(null);
echo "  目录型号总数: " . count($codes) . "\n";
check('目录含 LPCE-2', isset($codes['LPCE-2']));
check('目录含 LMS-9000CUV', isset($codes['LMS-9000CUV']));

// ── 3. 真实型号放行（含连字符变体）──
echo "\n[3] 真实型号放行\n";
$realCases = [
    'Our XD-WAT-CI3000 xenon lamp aging chamber is suitable.'  => 'XD-WAT-CI3000',
    'The ESD61000-2 covers 30kV.'                              => 'ESD61000-2',
    'Our ESD-61000-2 handles 30kV air discharge.'              => 'ESD-61000-2',
    'Our HVR-LS handles UL 94 testing.'                        => 'HVR-LS',
    'The LSG-1890B goniophotometer.'                           => 'LSG-1890B',
    'LMS-9000CUV covers UVA/UVB/UVC.'                          => 'LMS-9000CUV',
    'The XD-WAT-Ci3000 chamber.'                               => 'XD-WAT-Ci3000',
];
foreach ($realCases as $reply => $label) {
    $bad = $find->invoke(null, $reply, '');
    check('不应拦: ' . $label, empty($bad), $bad ? '误拦 ' . implode(',', $bad) : '');
}

// ── 4. 变体回退到真实父型号 ──
echo "\n[4] 变体回退\n";
$resolve = lisun_method('LISUN_Online_Chat_Engine', 'resolve_catalogue_code');
$variantCases = [
    'ESD61000-2A'   => 'ESD61000-2',   // 业务员说 30kV 该推 2A，目录只收了主型号
    'ESD61000-2C'   => 'ESD61000-2',
    'XD-WAT-CI3000' => 'XD-WAT-Ci3000',
    'LPCE-2'        => 'LPCE-2',
];
foreach ($variantCases as $in => $expect) {
    $got = $resolve->invoke(null, $in);
    check("{$in} → {$expect}", $got === $expect, $got === null ? 'null' : $got);
}

// 无法回退的必须留空（宁可不报型号也不报错型号）
foreach (['LSG-5060', 'D-UV-2', 'XD-80X', 'ZRS-3HN'] as $fake) {
    $got = $resolve->invoke(null, $fake);
    check("{$fake} 无父型号可回退", $got === null, $got === null ? '' : '错误回退到 ' . $got);
}

// ── 5. 替换后的文案 ──
echo "\n[5] 替换文案\n";
$san = lisun_method('LISUN_Online_Chat_Engine', 'sanitise_unverified_models');
$out1 = $san->invoke(null, 'The **ESD61000-2A** is our 30kV ESD simulator.', ['ESD61000-2A']);
check('变体替换为真实父型号', strpos($out1, 'ESD61000-2') !== false && strpos($out1, 'ESD61000-2A') === false);

$out2 = $san->invoke(null, 'We have the LSG-5060 ESD simulator.', ['LSG-5060']);
check('无父型号时用中性表述', strpos($out2, 'LSG-5060') === false);
check('保留确认提示语', strpos($out2, 'Let me confirm the exact model') !== false);

// 不应出现叠词
foreach ([$out1, $out2] as $o) {
    $o = str_replace("\n", ' ', $o);
    $badGrammar = (bool) preg_match('/\b(the|a|an)\s+(the|a|an)\b/i', $o)
               || (bool) preg_match('/\bmodel\s+model\b/i', $o);
    check('无叠词病句', !$badGrammar, $badGrammar ? $o : '');
}

// ── 6. 编造型号必须拦 ──
echo "\n[6] 编造型号拦截\n";
$fakeCases = [
    'We have the LSG-5060 ESD simulator.'   => 'LSG-5060',
    'The ZRS-3HN needle flame tester.'      => 'ZRS-3HN',
    'Our D-UV-2 UV chamber.'                => 'D-UV-2',
    'The XD-80X chamber.'                   => 'XD-80X',
    'LSG-6800 would work.'                  => 'LSG-6800',
];
foreach ($fakeCases as $reply => $fake) {
    $bad = $find->invoke(null, $reply, '');
    check('应拦: ' . $fake, in_array($fake, $bad, true), $bad ? '' : '未识别');
}

echo "\n" . str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
