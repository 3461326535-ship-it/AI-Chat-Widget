<?php
/**
 * 回归：售前首轮由 LLM 根据表单留言生成，且只问一个品类相关的问题。
 *
 * 历史：本用例最早断言"阶段分析器会问通用 EUT 问题，再由引擎纠正成品类问题"。
 * 现在阶段分析器已经能识别 chamber 这类 EUT，会因核心信息阈值直接锁住，
 * 于是引擎需要在"尚未问过任何问题"时补回那条真正决定型号的品类问题
 * （样品尺寸），而不是静默地不发问。断言按当前设计重写。
 */
require_once __DIR__ . '/_bootstrap.php';
$GLOBALS['__options'] = ['lisun_online_stage_max_questions' => 1];
function get_option($k, $d = false) { return $GLOBALS['__options'][$k] ?? $d; }
function get_transient($n) { return false; }
function set_transient($n, $v, $t) { return true; }
function lisun_online_chat_default_prompt_presale() { return 'You are {agent_name}.'; }
function lisun_online_chat_default_prompt_aftersale() { return 'Ask for PI first.'; }
$root = dirname(__DIR__);
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', $root . '/');
require_once $root . '/includes/class-llm.php';
require_once $root . '/includes/class-stage-analyzer.php';
require_once $root . '/includes/class-engine.php';
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task !== 'stage_collected') return ['label' => 'uncertain'];
    $t = (string) $text;
    if (str_contains($t, 'temperature humidity')) return ['fields' => ['EUT', 'parameters']];
    if (str_contains($t, '30kV ESD simulator')) return ['fields' => ['parameters']];
    return ['fields' => []];
};
$failed = 0;
function check($label, $ok, $detail = '') {
    global $failed;
    if (!$ok) $failed++;
    echo ($ok ? 'PASS' : 'FAIL') . " $label" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

$catProp   = lisun_property('LISUN_Online_Chat_Engine', 'current_category');
$profProp  = lisun_property('LISUN_Online_Chat_Engine', 'current_profile');
$histProp  = lisun_property('LISUN_Online_Chat_Engine', 'current_history');
$stageInstr = lisun_method('LISUN_Online_Chat_Engine', 'stage_instruction_for_category');

$askQuestion = function (string $query, string $category): array {
    global $catProp, $profProp, $histProp, $stageInstr;
    $history = [['role' => 'user', 'content' => $query]];
    $catProp->setValue(null, $category);
    $profProp->setValue(null, ['application' => $query]);
    $histProp->setValue(null, $history);
    $stage = LISUN_Online_Chat_Stage_Analyzer::analyze(['application' => $query], $history);
    return [$stage, $stageInstr->invoke(null, $stage, '', 'pre_sale')];
};

// ── 1. 核心信息已够（EUT + 参数）但还没问过任何问题 → 仍要问决定型号的那一条 ──
echo "[1] 环境箱：核心信息齐备但未提问，应补问样品尺寸\n";
[$stage, $instr] = $askQuestion('I need a temperature humidity test chamber', 'Environmental Test Chamber');
check('阶段说明不假定已留联', !str_contains($instr, 'on file') && !str_contains($instr, 'already captured contact'));
check('阶段分析器按核心阈值锁定', !empty($stage['locked']), "core={$stage['core_count']} asked={$stage['questions_asked']}");
check('引擎补回样品尺寸问题', strpos($instr, 'DUT dimensions and weight') !== false);
check('不问通用 EUT', strpos($instr, 'product(s) do you need to test') === false);

// ── 2. 品类未知时保留通用问题（不能凭空编品类问题）──
echo "\n[2] 品类未知：保留通用问题\n";
[$stage2, $instr2] = $askQuestion('We need a soil moisture probe tester', '');
check('阶段未锁定', empty($stage2['locked']));
check('仍问通用 EUT', strpos($instr2, 'product(s) do you need to test') !== false);

// ── 3. 阶段开放时用品类问题替换通用问题 ──
echo "\n[3] EMC：开放阶段用品类问题替换通用问题\n";
[$stage3, $instr3] = $askQuestion('We need a 30kV ESD simulator', 'EMI and EMC Test System');
check('阶段未锁定', empty($stage3['locked']));
check('替换为 EUT 类型/功率问题', strpos($instr3, 'What EUT will you test') !== false);
check('不再问通用 EUT 列表', strpos($instr3, 'LED luminaires, drivers, ballasts') === false);

// ── 4. 首轮身份与已知信息 ──
echo "\n[4] 首轮身份与已知信息\n";
$profProp->setValue(null, ['application' => 'I need a temperature humidity test chamber']);
$histProp->setValue(null, [['role' => 'user', 'content' => 'I need a temperature humidity test chamber']]);
$catProp->setValue(null, 'Environmental Test Chamber');
$prompt = (lisun_method('LISUN_Online_Chat_Engine', 'build_system_prompt'))
    ->invoke(null, '', '', false, 'pre_sale');
check('首轮由 LLM 简短介绍身份', strpos($prompt, 'This is your FIRST reply') !== false);
check('{agent_name} 已替换为 Sam', strpos($prompt, 'briefly as Sam at LISUN') !== false);
check('表单留言进入提示词', strpos($prompt, 'temperature humidity test chamber') !== false);

// ── 5. 配额耗尽后 pending 队列不得绕过上限 ──
echo "\n[5] 配额耗尽后不再排队提问\n";
$exhausted = [
    'application' => 'I need a temperature humidity test chamber',
    'conversationStage' => 1,
    'stageQuestionsAsked' => 1,
    'stagePendingQuestions' => ['parameters', 'standards'],
];
$next = LISUN_Online_Chat_Stage_Analyzer::analyze($exhausted, [['role' => 'user', 'content' => 'temperature humidity chamber']]);
check('已锁定且无追问', !empty($next['locked']) && empty($next['next_question']));

// ── 6. 首句不再由后端固定模板占位 ──
echo "\n[6] 后端与前端首句入口\n";
$api = file_get_contents($root . '/includes/class-chat-api.php');
$bundle = file_get_contents($root . '/assets/js/lisun-chat.js');
check('售前有留言时后端不发固定问候',
    strpos($api, "\$consult_type === 'pre_sale' && trim(\$message) !== ''") !== false);
check('售后仍保留 PI 开场', strpos($api, 'aftersale') !== false || strpos($api, 'after_sale') !== false);

echo $failed ? "\nFAILED {$failed}\n" : "\nALL PASS\n";
exit($failed ? 1 : 0);
