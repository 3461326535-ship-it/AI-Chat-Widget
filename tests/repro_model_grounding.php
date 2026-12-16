<?php
require_once __DIR__ . '/_reflect.php';
/**
 * 回归测试：型号幻觉拦截 + 检索分层排序
 * 用法: php tests/repro_model_grounding.php
 *
 * 对应业务反馈 FB-01 ~ FB-06（Cherry Shen / Rachel He 2026-07-31）
 */
$GLOBALS['__options'] = [];
function get_option($n, $d = false) { return $GLOBALS['__options'][$n] ?? $d; }
function get_transient($n) { return false; }
function set_transient($n, $v, $t) { return true; }

$root = dirname(__DIR__);
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', $root . '/');

require_once $root . '/includes/class-llm.php';
require_once $root . '/includes/class-engine.php';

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
echo "型号幻觉拦截（对应业务反馈 FB-01~06）\n";
echo str_repeat('=', 74), "\n\n";

// ── 1. 能从上下文提取真实型号 ──
echo "[1] 从检索上下文提取型号\n";
$context = '<source title="ESD Simulator Guns (ESD61000-2)">'
         . 'Model: ESD61000-2. The ESD61000-2 covers up to 30kV.</source>'
         . '<source title="Needle Flame Tester (HVR-LS)">Model: HVR-LS</source>';
$got = call_private('LISUN_Online_Chat_Engine', 'extract_model_numbers', [$context]);
echo "  提取: " . implode(', ', $got) . "\n";
check('应提取 ESD61000-2', in_array('ESD61000-2', $got));
check('应提取 HVR-LS', in_array('HVR-LS', $got));
check('不应把标准号当型号', !in_array('IEC', array_map('strtoupper', $got)));

// ── 2. 识别回复中的编造型号 ──
echo "\n[2] 识别编造型号（业务反馈的真实错号）\n";
$badCases = [
    'LSG-5060'  => 'We have the LSG-5060 ESD simulator, which covers up to 30kV.',
    'ZRS-3HN'   => 'For the needle flame tester, we have the ZRS-3HN which complies with IEC 60695-11-5.',
    'D-UV-2'    => 'Our D-UV-2 UV aging chamber is suitable.',
    'XD-80X'    => 'The XD-80X xenon lamp aging chamber would work.',
];
foreach ($badCases as $model => $reply) {
    $bad = call_private('LISUN_Online_Chat_Engine', 'find_unverified_models', [$reply, $context]);
    check("应拦下 $model", in_array($model, $bad, true), $bad ? '' : '未识别');
}

// ── 3. 不误伤真实型号 ──
echo "\n[3] 已验证型号不应被拦\n";
$goodReply = 'We have the ESD61000-2 ESD simulator, which covers up to 30kV.';
$bad2 = call_private('LISUN_Online_Chat_Engine', 'find_unverified_models', [$goodReply, $context]);
check('ESD61000-2 在上下文中，不应拦截', empty($bad2), $bad2 ? implode(',', $bad2) : '');

// ── 4. 清洗后不应残留假型号 ──
echo "\n[4] 清洗替换\n";
$dirty = 'We recommend the LSG-5060 for your lab. It handles 30kV.';
$clean = call_private('LISUN_Online_Chat_Engine', 'sanitise_unverified_models', [$dirty, ['LSG-5060']]);
echo "  原文: $dirty\n";
echo "  清洗: " . str_replace("\n", ' ', $clean) . "\n";
check('假型号已移除', strpos($clean, 'LSG-5060') === false);
check('丢弃未核实参数', strpos($clean, '30kV') === false);

// ── 5. 无上下文时不应编造型号 ──
echo "\n[5] 空上下文\n";
$empty = call_private('LISUN_Online_Chat_Engine', 'extract_model_numbers', ['']);
check('空上下文返回空数组', $empty === []);

echo "\n" . str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
