<?php
/**
 * 复现 BUG-006：EUT 词表只覆盖照明类，导致真实业务被反复追问
 * 用法: php tests/repro_eut_miss.php
 */
$GLOBALS['__options'] = [
    'lisun_online_stage_max_questions' => 2,
    'lisun_online_stage_core_threshold' => 2,
];
function get_option($n, $d = false) { return $GLOBALS['__options'][$n] ?? $d; }

require_once dirname(__DIR__) . '/includes/class-stage-analyzer.php';
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task !== 'stage_collected') return ['label' => 'uncertain'];
    $t = (string) $text;
    foreach (['BCI test system', 'UV-A meters', 'temperature humidity test chamber', 'spectroradiometer', 'LED luminaires'] as $product) {
        if (str_contains($t, $product)) return ['fields' => ['EUT']];
    }
    return ['fields' => []];
};

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail ? " — {$detail}" : '');
}

echo str_repeat('=', 74), "\n";
echo "复现 BUG-006：非照明业务被反复追问 EUT\n";
echo str_repeat('=', 74), "\n\n";

// 真实 LISUN 询盘场景（来自 ERP 语料）
$cases = [
    [
        'name'  => '汽车电子 BCI',
        'user'  => 'We need a BCI test system for automotive electronics, 20MHz-100MHz, 60mA, per ISO 11452-4',
        'want'  => '应识别 EUT（汽车电子/BCI），并锁定推荐',
    ],
    [
        'name'  => 'UV 计量',
        'user'  => 'We would like to purchase Class A and Class L UV-A meters for calibration',
        'want'  => '应识别 EUT（UV 计量仪）',
    ],
    [
        'name'  => '环境试验箱',
        'user'  => 'Need a temperature humidity test chamber for electronic components',
        'want'  => '应识别 EUT（环境试验箱）',
    ],
    [
        'name'  => '光谱辐射计',
        'user'  => 'Looking for a spectroradiometer to measure UV wavelength 200-400nm',
        'want'  => '应识别 EUT（光谱辐射计）',
    ],
    [
        'name'  => '照明（对照组）',
        'user'  => 'We need to test LED luminaires per IEC 60598',
        'want'  => '应识别 EUT（LED 灯具）',
    ],
];

foreach ($cases as $c) {
    echo "[{$c['name']}]\n";
    echo "  客户: " . substr($c['user'], 0, 66) . "\n";

    $res = LISUN_Online_Chat_Stage_Analyzer::analyze(
        ['conversationStage' => 1, 'stageQuestionsAsked' => 0],
        [['role' => 'user', 'content' => $c['user']]]
    );

    echo "  → stage={$res['stage']} locked=" . ($res['locked'] ? 'yes' : 'no')
       . " core_count={$res['core_count']}\n";
    echo "  → collected: " . (empty($res['collected']) ? '(空)' : implode(', ', $res['collected'])) . "\n";
    echo "  → 下一问: " . ($res['next_question'] ? substr($res['next_question'], 0, 60) : '(不问)' ) . "\n";

    $hasEUT = in_array('EUT', $res['collected']);
    $stillAsks = !$res['locked'] && stripos((string)$res['next_question'], 'What product') !== false;

    if ($c['name'] === '照明（对照组）') {
        check('照明类应被识别（对照）', $hasEUT);
    } else {
        check('应识别 EUT', $hasEUT, $hasEUT ? '' : '未识别');
        if ($stillAsks) {
            echo "  ❌ 典型症状：客户已说明产品，系统仍问 \"What product(s) do you need to test?\"\n";
            $fail++;
        }
    }
    echo "\n";
}

foreach (['What do you recommend?', 'We need a system for our lab', 'Can you send a quote?'] as $unknown) {
    $res = LISUN_Online_Chat_Stage_Analyzer::analyze([], [['role' => 'user', 'content' => $unknown]]);
    check('generic enquiry does not invent EUT', !in_array('EUT', $res['collected'], true));
}

echo str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部场景通过；具体产品意向不再触发通用 EUT 问题。\n" : "仍存在未识别的产品意向，见上方失败项。\n";
echo "失败项：{$fail}\n";
exit($fail > 0 ? 1 : 0);
