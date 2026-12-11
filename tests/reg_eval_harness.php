<?php
/**
 * 回归：语料评测的评分器本身必须判得准。
 *
 * 如果评分逻辑错了，tools/eval-corpus.php 输出的百分比会骗人，
 * 比没有评测更糟。这里用构造样本锁定每个指标的判定。
 */
require_once __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__) . '/includes/class-eval-scorer.php';

$fail = 0;
function check(string $label, bool $ok, string $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

$codes = [
    'GDJS-015B'      => 'Environmental Test Chamber',
    'ESD61000-2'     => 'EMI and EMC Test System',
    'HVR-LS'         => 'Flammability Tester',
];
$S = 'LISUN_Online_Chat_Eval_Scorer';

echo str_repeat('=', 72), "\n";
echo "语料评测评分器\n";
echo str_repeat('=', 72), "\n\n";

echo "[1] 有依据推荐 / 编造型号\n";
$r = $S::score_reply(
    'For your chamber needs the GDJS-015B is a good fit. What size are your samples?',
    [['categoryName' => 'Environmental Test Chamber', 'code' => 'GDJS-015B']],
    $codes,
    'Environmental Test Chamber'
);
check('识别到真实型号', $r['grounded'] && in_array('GDJS-015B', $r['codes_found'], true), implode(',', $r['codes_found']));
check('没有误报编造', $r['hallucinated'] === [], implode(',', $r['hallucinated']));
check('品类命中', $r['category_match'] === true);

$fake = $S::score_reply(
    'We recommend the LSG-5060 for that.', [], $codes, ''
);
check('拦截编造型号', in_array('LSG-5060', $fake['hallucinated'], true), implode(',', $fake['hallucinated']));
check('编造时不算有依据', $fake['grounded'] === false);

echo "\n[2] 索要联系方式\n";
$contact = $S::score_reply('For a quotation, could you share your email and phone number?', [], $codes, '');
check('识别索要邮箱电话', $contact['asks_contact'] === true);
$noContact = $S::score_reply(
    'The sales team will follow up with a formal quotation using the details on file.',
    [], $codes, ''
);
check('正常报价说明不算索要', $noContact['asks_contact'] === false);

echo "\n[3] 提问数量\n";
$one = $S::score_reply('GDJS-015B works. What are the DUT dimensions?', [], $codes, '');
check('单问题计 1', $one['questions'] === 1, (string) $one['questions']);
$two = $S::score_reply('What size? And what temperature range?', [], $codes, '');
check('双问题计 2', $two['questions'] === 2, (string) $two['questions']);

echo "\n[4] 品类判定\n";
$miss = $S::score_reply(
    'Try our ESD61000-2.',
    [['categoryName' => 'Environmental Test Chamber']],
    $codes,
    'EMI and EMC Test System'
);
check('品类不符判 miss', $miss['category_match'] === false, "{$miss['expected_category']} vs {$miss['top_category']}");
$none = $S::score_reply('Hello.', [], $codes, '');
check('无品类线索时不参与判定', $none['expected_category'] === '' && $none['category_match'] === false);

echo "\n[5] 题面品类抽取\n";
$cfg = ['category_keywords' => [
    'Environmental Test Chamber' => ['temperature humidity', 'humidity chamber'],
    'EMI and EMC Test System'    => ['esd', 'surge'],
]];
check('命中环境箱', $S::expected_category('I need a temperature humidity test chamber', $cfg) === 'Environmental Test Chamber');
check('命中 EMC', $S::expected_category('We need a 30kV ESD simulator', $cfg) === 'EMI and EMC Test System');
check('无关键词返回空', $S::expected_category('Please send your catalog', $cfg) === '');

echo "\n[6] 汇总计算\n";
$summary = $S::summarise($r === null ? [] : [
    ['grounded' => true,  'hallucinated' => [],        'asks_contact' => false, 'questions' => 1, 'expected_category' => 'X', 'top_category' => 'X', 'category_match' => true],
    ['grounded' => false, 'hallucinated' => ['FAKE-1'], 'asks_contact' => true,  'questions' => 3, 'expected_category' => '',  'top_category' => '',  'category_match' => false],
]);
check('样本数', $summary['cases'] === 2);
check('有依据率 0.5', $summary['grounded_rate'] === 0.5, (string) $summary['grounded_rate']);
check('编造率 0.5', $summary['hallucination_rate'] === 0.5, (string) $summary['hallucination_rate']);
check('索要率 0.5', $summary['asks_contact_rate'] === 0.5, (string) $summary['asks_contact_rate']);
check('多问题率 0.5', $summary['multi_question_rate'] === 0.5, (string) $summary['multi_question_rate']);
check('品类只按可判定样本算', $summary['category_cases'] === 1 && $summary['category_match_rate'] === 1.0,
    "cases={$summary['category_cases']} rate={$summary['category_match_rate']}");
check('空输入不除零', $S::summarise([])['cases'] === 0);


echo "\n[7] 标准/接口/等级/证书号不算编造型号\n";
$noiseReplies = [
    'We follow IEC 61000-4-2 and IEC 61000-4-5, and IPX5/IPX6 ratings.' => 'IEC 标准与 IP 等级',
    'It uses an RS-485 / RS485 interface and supports TM-30.'            => '接口与指标名',
    'Certificate QTLS20263986 applies.'                                  => '证书号',
    'The GDJS-015B meets UL 94 and ISO 10605.'                           => 'UL/ISO 标准',
    'Measured per IES LM-79 and CIE 121.'                                => 'IES LM 标准',
];
foreach ($noiseReplies as $text => $label) {
    $r = $S::score_reply($text, [], $codes, '', '');
    check("不误报：{$label}", $r['hallucinated'] === [], implode(',', $r['hallucinated']));
}
$real = $S::score_reply('Use the LSG-5060 for that.', [], $codes, '', '');
check('仍然拦得住真正的编造', $real['hallucinated'] !== [], implode(',', $real['hallucinated']));

echo "\n[8] 客户自己提到的编号不算编造\n";
$q = 'Do you still sell the LSG-1800B goniophotometer?';
$r = $S::score_reply('We can supply an equivalent to the LSG-1800B.', [], $codes, '', $q);
check('引用客户提到的型号不算编造', $r['hallucinated'] === [], implode(',', $r['hallucinated']));

echo "\n[9] 语料开场筛选\n";
$cases = [
    ['com_id' => 'a', 'question' => 'We would like to purchase Class A UV-A meters. Could you provide a quote?'],
    ['com_id' => 'a', 'question' => 'Following up: what is the lead time? Please advise.'],
    ['com_id' => 'b', 'question' => 'Missed chat from www.example.com Conversation started on Monday, November 30, 2026 at 08:08 (GMT+0) customer asked about price'],
    ['com_id' => 'c', 'question' => 'Dear Cherry, Thank you for the ESD simulator quotation. We would also like a quotation for automotive transient test equipment.'],
];
$picked = $S::select_openers($cases);
check('每个客户只取第一封', count(array_filter($picked, fn($c) => $c['com_id'] === 'a')) === 1, (string) count($picked));
check('排掉 Missed chat 转录', count(array_filter($picked, fn($c) => $c['com_id'] === 'b')) === 0);
check('保留无问号的真实请求', count(array_filter($picked, fn($c) => $c['com_id'] === 'c')) === 1);

echo "\n" . str_repeat('-', 72) . "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail === 0 ? 0 : 1);
