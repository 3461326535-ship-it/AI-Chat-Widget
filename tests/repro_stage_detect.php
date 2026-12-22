<?php
/**
 * 问题复现脚本：验证 stage-analyzer 的信息检测与追问配额缺陷
 * 用法: php tests/repro_stage_detect.php
 *
 * 说明：本脚本通过桩函数模拟 WordPress 环境，只验证算法逻辑，
 * 不需要真实的 WordPress 安装。
 */

// ── WordPress 桩函数 ──
$GLOBALS['__options'] = [];
function get_option($name, $default = false) {
    return array_key_exists($name, $GLOBALS['__options']) ? $GLOBALS['__options'][$name] : $default;
}
function set_test_option($name, $value) { $GLOBALS['__options'][$name] = $value; }

$root = dirname(__DIR__);
require_once $root . '/includes/class-stage-analyzer.php';
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task !== 'stage_collected') return ['label' => 'uncertain'];
    $GLOBALS['stage_seen_text'] = (string) $text;
    $t = (string) $text;
    $fields = [];
    if (str_starts_with($t, 'country:') || str_contains($t, 'We are in Germany')) $fields[] = 'country';
    if (str_contains($t, 'LED luminaires') && str_contains($t, 'IEC 60598')) $fields = ['EUT', 'parameters', 'standards'];
    return ['fields' => $fields];
};

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    echo sprintf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail ? " — {$detail}" : '');
}

echo str_repeat('=', 72), "\n";
echo "LISUN AI Chat — 已复现缺陷登记（真实代码行为）\n";
echo str_repeat('=', 72), "\n\n";

// ── BUG-001：助手消息被计入"客户已提供的信息" ──
echo "[BUG-001] 助手消息被计入客户信息\n";
$history = [
    ['role' => 'user', 'content' => 'What do you recommend?'],
    ['role' => 'assistant', 'content' => 'For LED luminaire testing per IEC 60598, I recommend the LSG-1800B. What is your voltage range?'],
];
$c = LISUN_Online_Chat_Stage_Analyzer::analyze([], $history)['collected'];
echo "  用户原话: What do you recommend?\n";
echo "  检出: " . implode(', ', $c) . "\n";
check('不应把 AI 自述当作客户信息', empty($c), $c ? '实际检出 ' . implode(',', $c) : '');

// ── BUG-002：country 正则匹配任意两字母 ──
echo "\n[BUG-002] country 正则 /\\b([A-Z]{2})\\b/ 误匹配\n";
$probe = ['CE marked', 'UL listed', 'OK', 'PI 12345', 'AI technology', 'MOQ 1 set'];
$falsePos = [];
foreach ($probe as $p) {
    $result = LISUN_Online_Chat_Stage_Analyzer::analyze([], [['role' => 'user', 'content' => $p]]);
    if (in_array('country', $result['collected'], true)) $falsePos[] = $p;
}
echo "  测试样本: " . implode(' | ', $probe) . "\n";
check('不应把非国家代码缩写识别为国家', empty($falsePos), '误判 ' . count($falsePos) . ' 例');

foreach (['US', 'India', 'United Kingdom'] as $country) {
    $result = LISUN_Online_Chat_Stage_Analyzer::analyze(['country' => $country], []);
    check('profile country remains recognized: ' . $country, in_array('country', $result['collected'], true));
}
$result = LISUN_Online_Chat_Stage_Analyzer::analyze([], [['role' => 'user', 'content' => 'We are in Germany']]);
check('explicit user country remains recognized', in_array('country', $result['collected'], true));

// ── BUG-003：核心信息达标后仍可能继续追问 ──
echo "\n[BUG-003] 核心信息齐备时是否停止追问\n";
set_test_option('lisun_online_stage_max_questions', 1);
set_test_option('lisun_online_stage_core_threshold', 2);

$caseA = LISUN_Online_Chat_Stage_Analyzer::analyze([], [
    ['role' => 'user', 'content' => 'I need to test LED luminaires per IEC 60598, 220V 50Hz'],
]);
echo "  输入含 EUT + 标准 + 参数\n";
echo "  → stage={$caseA['stage']} locked=" . ($caseA['locked'] ? 'yes' : 'no') . " core_count={$caseA['core_count']}\n";
check('核心信息齐备应锁定并直接推荐', $caseA['locked'] === true, $caseA['locked'] ? '' : '仍会追问');

// ── BUG-004：配额耗尽后 pending 队列是否清空 ──
echo "\n[BUG-004] 配额耗尽后的 pending 队列\n";
$caseB = LISUN_Online_Chat_Stage_Analyzer::analyze(
    ['conversationStage' => 1, 'stageQuestionsAsked' => 1, 'stagePendingQuestions' => ['parameters']],
    [['role' => 'user', 'content' => 'I need to test something']]
);
echo "  stageQuestionsAsked=1, max=1, pending=[parameters]\n";
echo "  → locked=" . ($caseB['locked'] ? 'yes' : 'no') . " pending=" . json_encode($caseB['pending']) . "\n";
check('配额耗尽时不应继续排队提问', $caseB['locked'] === true || empty($caseB['pending']));

// ── 备注 ──
$long_history = str_repeat('General conversation about requirements. ', 200) . "\nWe are in Germany";
$long_fields = LISUN_Chat_NL_Judge::stage_collected($long_history);
$seen = (string) ($GLOBALS['stage_seen_text'] ?? '');
check('long history preserves recent country answer', in_array('country', $long_fields, true));
check('stage judge input keeps both head and tail', str_contains($seen, 'middle omitted') && str_contains($seen, 'We are in Germany'));

// ── 备注 ──
// 早期版本此处误将"联系方式重复询问"登记为缺陷。
// 表单 19670 为必填，未填不能进入对话，故对话中再问联系方式属设计问题而非独立缺陷；
// 该条已移出本用例，改由 docs/ISSUES.md 的 Q-01 待验证项跟踪。

// ── 汇总 ──
echo "\n" . str_repeat('-', 72), "\n";
echo $fail === 0 ? "全部通过\n" : "复现失败项：{$fail} 个（这些即待修复缺陷）\n";
exit($fail > 0 ? 1 : 0);
