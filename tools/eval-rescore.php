<?php
/**
 * 离线复评：用已保存的回复重新打分，不产生任何 API 调用。
 *
 * 用途：评分规则修正后（例如把 IEC 标准号、IPX5、RS485 从"编造型号"里排除），
 * 不需要重跑 88 次 LLM，直接对同一批回复重算，保证前后数字可比。
 *
 * 用法：php tools/eval-rescore.php --report=/path/eval-baseline.json [--out=new.json]
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once dirname(__DIR__) . '/includes/class-eval-scorer.php';

$report = '';
$out = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--report=') === 0) $report = substr($arg, 9);
    elseif (strpos($arg, '--out=') === 0) $out = substr($arg, 6);
    else { fwrite(STDERR, "Unknown argument: {$arg}\n"); exit(2); }
}

if ($report === '' || !is_file($report)) {
    fwrite(STDERR, "Specify --report=/path/to/eval-report.json\n");
    exit(2);
}

$data = json_decode((string) file_get_contents($report), true);
if (!is_array($data) || empty($data['results'])) {
    fwrite(STDERR, "Report has no results\n");
    exit(2);
}

$codes  = LISUN_Online_Chat_Eval_Scorer::catalogue_codes(dirname(__DIR__) . '/data/products.json');
$askCfg = json_decode((string) @file_get_contents(dirname(__DIR__) . '/data/ask-fields.json'), true) ?: [];

$rescored = [];
// 只评每个客户的第一封信，并排掉转录/签名噪声。
$cases = [];
foreach ($data['results'] as $r) {
    $cases[] = ['com_id' => (string) ($r['com_id'] ?? ''), 'question' => (string) ($r['question'] ?? ''), 'row' => $r];
}
$picked = LISUN_Online_Chat_Eval_Scorer::select_openers($cases);
$skipped = count($cases) - count($picked);
foreach ($picked as $pick) {
    $r = $pick['row'];
    $question = $pick['question'];
    $sources  = [];
    if (!empty($r['top_category'])) $sources[] = ['categoryName' => $r['top_category']];
    $expected = LISUN_Online_Chat_Eval_Scorer::expected_category($question, $askCfg);

    $s = LISUN_Online_Chat_Eval_Scorer::score_reply(
        (string) ($r['reply'] ?? ''), $sources, $codes, $expected, $question,
        // 报告里只存了 top_category（没有产品 code），显式作为品类证据传入，
        // 否则复评会把这项指标清零。
        (string) ($r['top_category'] ?? '')
    );
    $s['com_id']   = $r['com_id'] ?? '';
    $s['question'] = $question;
    $s['reply']    = $r['reply'] ?? '';
    $rescored[] = $s;
}

$summary = LISUN_Online_Chat_Eval_Scorer::summarise($rescored);

$old = (array) ($data['summary'] ?? []);
echo "== 复评（评分规则更新后，同一批回复）==\n";
printf("%-22s %10s %10s\n", '指标', '旧', '新');
foreach ([
    'grounded_rate'       => '有依据推荐',
    'hallucination_rate'  => '编造型号',
    'asks_contact_rate'   => '索要联系方式',
    'multi_question_rate' => '一次问多个问题',
    'category_match_rate' => '品类命中',
] as $key => $label) {
    $o = isset($old[$key]) && $old[$key] !== null ? sprintf('%.1f%%', $old[$key] * 100) : '-';
    $n = $summary[$key] !== null ? sprintf('%.1f%%', $summary[$key] * 100) : '-';
    printf("%-22s %10s %10s\n", $label, $o, $n);
}
printf("可用样本 %d（跳过非开场 %d，原始 %d）\n", $summary['cases'], $skipped, count($data['results']));

if ($out !== '') {
    $data['summary'] = $summary;
    $data['results'] = $rescored;
    $data['rescored_at'] = date('c');
    $data['scoring_revision'] = 'exclude standards/IP/interface/metric/cert tokens';
    file_put_contents($out, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "\n已写入 {$out}\n";
}

exit(0);
