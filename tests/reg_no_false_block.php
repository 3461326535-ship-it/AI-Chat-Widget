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
 * 本用例锁定：真实产品（含复合 SKU 子型号、连字符变体、ERP 独有细分型号）绝不拦截，
 * 标准号/等级/接口名/指标名/证书号绝不当作型号，编造型号必须拦截。
 *
 * 2026-12-09 追加：88 封真实客户邮件复跑时，26 条回复被门禁改写。被拦的令牌里
 * 既有一批"真实存在但没上官网"的 ERP 细分型号（ESD61000-2C、LSP-3KVAS、
 * LSG-1800B……），也有根本不是型号的东西（UV-A、RS485、RS-485、TM-30、
 * QTLS20263986 证书号、NMX-J-417-ANCE 墨西哥标准）。第 7~10 节锁定这两类。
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

// ── 7. 不是型号的令牌：标准/等级/接口/指标/证书号 ──
echo "\n[7] 非型号令牌不应被当成型号\n";
$nonModelCases = [
    'UV-A'             => 'The chamber provides UV-A, UV-B and UV-C exposure.',
    'UV-B'             => 'UV-B ageing is covered by the same chamber.',
    'RS485'            => 'It supports RS485 communication.',
    'RS-485'           => 'The controller uses RS-485 communication.',
    'RS232'            => 'A RS232 port is available.',
    'TM-30'            => 'We report TM-30 and CRI values.',
    'IPX5'             => 'The housing is rated IPX5.',
    'IP67'             => 'The sensor is IP67 protected.',
    'IEC 61000-4-2'    => 'It is tested to IEC 61000-4-2.',
    'EN 55015'         => 'It meets EN 55015.',
    'UL 94'            => 'The housing passes UL 94.',
    'CISPR 11'         => 'Emission is within CISPR 11.',
    'QTLS20263986'     => 'The certificate number is QTLS20263986 for this order.',
    'QTLS20263938'     => 'The quotation is QTLS20263938.',
    'QTLS20263906'     => 'Please refer to QTLS20263906.',
    'NMX-J-417-ANCE'   => 'It complies with NMX-J-417-ANCE for Mexico.',
];
foreach ($nonModelCases as $token => $reply) {
    $got = $extract->invoke(null, $reply);
    $bad = $find->invoke(null, $reply, '');
    check('不当作型号: ' . $token,
        !in_array($token, $got, true) && empty($bad),
        'extract=' . implode(',', $got) . ' bad=' . implode(',', $bad));
}

// 书写变体也要识别；真实型号不能被同一条规则误伤（线上门禁与评分器共用这条规则）
$patternCases = [
    'RS 485'             => true,
    'RS-232'             => true,
    'IP-67'              => true,
    'IK-07'              => true,
    'QTLS 20263986'      => true,
    'LM-80-08'           => true,
    'LMS-7000UV-VIS-NIR' => false,
    'RSB-WC1'            => false,
    'KS-960'             => false,
];
foreach ($patternCases as $token => $expectNonModel) {
    $actual = LISUN_Online_Chat_Model_Tokens::is_non_model($token);
    check(($expectNonModel ? '判为非型号: ' : '判为型号: ') . $token, $actual === $expectNonModel);
}

// ── 8. 真实目录外的型号：仍按"未验证"处理（白名单已移除）──
echo "\n[8] 目录外型号按未验证处理\n";
// 2026-12-09：曾经有一份手写的 ERP 代码白名单，用来放行"真实存在但不在官网"的
// 细分型号。但那些代码无法从任何 ERP 导出核查（仓库里的导出只含与官网相同的
// 100 个代码），等于把猜测当事实，已整体移除。在拿到真实 ERP 代码导出之前，
// 判定真值只有官网目录 —— 下面的断言锁定这个行为，避免又有人悄悄加回白名单。
foreach (['ESD61000-2C', 'LSP-3KVAS', 'LSG-1800B', 'EMI-9KC'] as $outside) {
    $reply = 'We recommend the ' . $outside . ' for your requirement.';
    $bad = $find->invoke(null, $reply, '');
    check('目录外型号仍标为未验证：' . $outside, in_array($outside, $bad, true),
        'bad=' . implode(',', $bad));
}

// 官网目录里真实存在的型号必须放行，不能被误伤（这条是防回归的核心）
foreach (['GDJS-015B', 'HVR-LS', 'ESD61000-2'] as $listed) {
    $reply = 'We recommend the ' . $listed . ' for your requirement.';
    $bad = $find->invoke(null, $reply, '');
    check('官网目录内型号不被拦：' . $listed, empty($bad), 'bad=' . implode(',', $bad));
}

// 已知编造型号必须继续被拦
foreach (['LSG-5060', 'ZRS-3HN', 'D-UV-2', 'XD-80X', 'LSG-6800'] as $fake) {
    $bad = $find->invoke(null, 'We recommend the ' . $fake . '.', '');
    check('编造型号被拦：' . $fake, in_array($fake, $bad, true), 'bad=' . implode(',', $bad));
}

// 同一句里多个目录外型号都要被识别出来（不能只抓第一个）
$multi = 'Pair the ESD61000-2C with the LSP-3KVAS and the EMI-9KC.';
$multiBad = $find->invoke(null, $multi, '');
check('同句多个目录外型号都被识别', count($multiBad) === 3, implode(',', $multiBad));

// ── 9. 标准号与真实型号同句：互不误伤 ──
echo "\n[9] 标准号 + 真实型号同句\n";
$mixed = 'The ESD61000-2C is tested to IEC 61000-4-2 and IEC61000-4-2:2025 '
       . 'with UV-A/UV-B lamps and RS-485 output.';
$mixedGot = $extract->invoke(null, $mixed);
$mixedBad = $find->invoke(null, $mixed, '');
check('只抽出真实型号', $mixedGot === ['ESD61000-2C'], implode(',', $mixedGot));
// 目录外变体 ESD61000-2C 会被标记；标准号和指标名不应出现在这里。
check('标准号不被当成型号', $mixedBad === ['ESD61000-2C'], implode(',', $mixedBad));

// 真正的编造型号仍要被替换，而同句的真实型号和标准号必须原样保留
$mangleSrc = 'The ESD61000-2C meets IEC 61000-4-2; the LSG-5060 would also work.';
$mangleBad = $find->invoke(null, $mangleSrc, '');
check('目录外变体与编造型号都被识别', $mangleBad === ['ESD61000-2C', 'LSG-5060'], implode(',', $mangleBad));
$mangleOut = $san->invoke(null, $mangleSrc, $mangleBad);
// 目录外变体回落到真实父型号 ESD61000-2，而不是笼统的 suitable model
check('变体回落到父型号', strpos($mangleOut, 'ESD61000-2') !== false
    && strpos($mangleOut, 'ESD61000-2C') === false, $mangleOut);
check('标准号未被误改', strpos($mangleOut, 'IEC 61000-4-2') !== false, $mangleOut);
check('编造型号已移除', strpos($mangleOut, 'LSG-5060') === false, $mangleOut);

// ── 10. 评分器与门禁共用同一套判定 ──
echo "\n[10] 评分器口径与线上门禁一致\n";
require_once $root . '/includes/class-eval-scorer.php';
check('评分器不再维护第二份排除清单',
    !defined('LISUN_Online_Chat_Eval_Scorer::NON_MODEL_PATTERN'));

$codes = LISUN_Online_Chat_Eval_Scorer::catalogue_codes($root . '/data/products.json');
$evalReply = 'The ESD61000-2C meets IEC 61000-4-2 with UV-A lamps, RS-485 output, '
           . 'TM-30 data, IPX5 housing and UL 94 rating, certificate QTLS20263986. '
           . 'The ZRS-3HN would also work.';
$scored = LISUN_Online_Chat_Eval_Scorer::score_reply($evalReply, [], $codes, '', '');
$hits = $scored['hallucinated'];
check('评分器仍识别编造型号', in_array('ZRS-3HN', $hits, true), implode(',', $hits));
// ESD61000-2C 不在官网目录，白名单移除后**应当**被标记；标准号/接口/等级/
// 证书号必须继续被排除。
check('评分器标记目录外型号', in_array('ESD61000-2C', $hits, true), implode(',', $hits));
foreach (['IEC 61000-4-2', 'UV-A', 'RS-485', 'TM-30', 'IPX5', 'UL 94', 'QTLS20263986'] as $token) {
    $listed = false;
    foreach ($hits as $h) {
        if (stripos($h, $token) === 0 || stripos($token, $h) === 0) { $listed = true; break; }
    }
    check('评分器不把 ' . $token . ' 算成编造', !$listed, implode(',', $hits));
}

echo "\n" . str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
