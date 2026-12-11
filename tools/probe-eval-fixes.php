<?php
// 验证 Codex review 指出的评测两条（#4 编造提取、#5 复评品类证据）
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
foreach (['class-model-tokens','class-eval-scorer'] as $c) {
    $f = WP_PLUGIN_DIR . '/lisun-online-chat/includes/' . $c . '.php';
    if (is_file($f)) require_once $f;
}

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

echo "[1] 编造型号提取（#4）\n";
$S = 'LISUN_Online_Chat_Eval_Scorer';
$codes = ['EMI-9KB' => 'EMI/EMC Tester'];

foreach ([
    'D-UV-2' => '首段只有 1 个字母',
    'HVR-FAKE' => '整段没有数字',
    'XYZ-999' => '常规形态',
] as $fake => $why) {
    $r = $S::score_reply('We recommend ' . $fake . '.', [], $codes);
    $hit = in_array($fake, $r['hallucinated'], true);
    check("识别编造 {$fake}（{$why}）", $hit, 'hallucinated=' . implode(',', $r['hallucinated']));
}

// 真实型号不能被误判
$r = $S::score_reply('We recommend EMI-9KB.', [], $codes);
check('真实型号不算编造', !in_array('EMI-9KB', $r['hallucinated'], true),
    'hallucinated=' . implode(',', $r['hallucinated']));

echo "\n[2] 复评保留品类证据（#5）\n";
// 场景：保存的报告里只有 top_category，没有产品 code
$sources = [['categoryName' => 'EMI/EMC Tester']];   // 无 code
$r1 = $S::score_reply('We suggest EMI-9KB.', $sources, $codes, 'EMI/EMC Tester');
check('无 code 的 source 不算数（原有语义保留）', $r1['top_category'] === '', 'top=' . $r1['top_category']);

$r2 = $S::score_reply('We suggest EMI-9KB.', $sources, $codes, 'EMI/EMC Tester', '', 'EMI/EMC Tester');
check('显式传入已保存品类 → 指标保住', $r2['top_category'] === 'EMI/EMC Tester',
    'top=' . $r2['top_category']);
check('品类命中判定成立', $r2['category_match'] === true);

echo "\n[3] RAG 可跳过引用清理（#8）\n";
// 参数个数由 tests/reg_php_compat.php 的静态规则保障（这里不做反射，
// 工具目录不允许直接 new ReflectionMethod —— 见 PHP 8.0 兼容约定）。
check('measure-retrieval 已经传了 skip_clean',
    strpos((string) @file_get_contents(dirname(__DIR__) . '/tools/measure-retrieval.php'),
        'search($raw, $opts[\'top\'], true)') !== false);

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
