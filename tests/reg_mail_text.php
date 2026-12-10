<?php
/**
 * 回归：邮件正文切分（只留客户本轮内容）。
 *
 * 这些样本取自真实 ERP 邮件语料，锁定的行为是：
 *   · 引用历史（From:/Subject:/原邮件/De:/От: 等）及其后内容必须被切掉
 *   · 原文没有引用标记时原样保留
 *   · 切完只剩客套话的不算客户提问
 */
require_once __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__) . '/includes/class-mail-text.php';

$fail = 0;
function check(string $label, bool $ok, string $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " {$label}" . ($detail !== '' ? " — " . mb_substr($detail, 0, 110) : '') . "\n";
}

$T = 'LISUN_Online_Chat_Mail_Text';

echo str_repeat('=', 72), "\n";
echo "邮件正文切分\n";
echo str_repeat('=', 72), "\n\n";

echo "[1] 英文引用头\n";
$en = "Hello Sam,\nThank you for your fast response.\nWe are planning to measure the conducted and radiated EMI for a SMPS.\nPlease suggest for us the equipments and cost\nSam\n"
    . "From: Sales - Lisun Group <sales@lisungroup.com>\nSubject: Re: LISUN EMI-9KB EMI receiver test system\n"
    . "LISUN is the leader in Lighting and Electrical Test Instruments.";
$clean = $T::latest_content($en);
check('切掉 From:/Subject: 之后的内容', strpos($clean, 'LISUN is the leader') === false);
check('保留客户本轮内容', strpos($clean, 'conducted and radiated EMI') !== false);
check('切分后明显变短', mb_strlen($clean) < mb_strlen($en) / 2, mb_strlen($clean) . ' / ' . mb_strlen($en));

echo "\n[2] 中文引用头\n";
$zh = "你好，我们需要一台恒温恒湿试验箱，样品 500×500×500mm，请报价。\n"
    . "------------------ 原始邮件 ------------------\n发件人: sales\n主题: 报价";
$zhClean = $T::latest_content($zh);
check('切掉中文原始邮件块', strpos($zhClean, '原始邮件') === false);
check('保留中文需求', strpos($zhClean, '恒温恒湿') !== false);

echo "\n[3] 西语 / 德语 / 俄语引用头\n";
foreach ([
    'Email' => "Necesitamos un probador de IPX5. ¿Pueden cotizar?\nDe: ventas@lisungroup.com\nAsunto: Re: prueba",
    'Allemand' => "Wir brauchen eine Klimakammer. Bitte um Angebot.\nVon: sales@lisungroup.com\nBetreff: Re: Kammer",
    'Russe' => "Нужен испытательный шкаф. Пришлите цену.\nОт: sales@lisungroup.com\nТема: Re: шкаф",
] as $label => $text) {
    $c = $T::latest_content($text);
    check("切掉引用头（{$label}）", strpos($c, 'lisungroup.com') === false, $c);
}

echo "\n[4] 无引用标记时原样保留\n";
$plain = 'We would like to purchase Class A and Class L UV-A meters. Could you provide a quote?';
check('原样返回', $T::latest_content($plain) === $plain);
check('空串返回空串', $T::latest_content('   ') === '');

echo "\n[5] 只有下划线的分隔\n";
$under = "Please send your quotation for ZY-3 needle flame tester.\n________________________________\nold thread here";
$uClean = $T::latest_content($under);
check('切掉下划线分隔后的旧线程', strpos($uClean, 'old thread') === false);
check('保留下划线之前的内容', strpos($uClean, 'needle flame') !== false);

echo "\n[6] 是否像客户提问\n";
check('真实询价算提问', $T::looks_like_inquiry('We would like to request a quotation for tracking tester'));
check('中文询价算提问', $T::looks_like_inquiry('我们需要一台恒温恒湿试验箱，请报价'));
check('纯客套不算', !$T::looks_like_inquiry("Thank you.\nBest regards,\nJohn"));
check('空内容不算', !$T::looks_like_inquiry('   '));

echo "\n" . str_repeat('-', 72) . "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail === 0 ? 0 : 1);
