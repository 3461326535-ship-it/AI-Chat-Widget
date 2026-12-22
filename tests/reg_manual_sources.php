<?php
/**
 * 售后“参考资料”显示修复（2026-12-15）
 *
 * - filter_referenced_sources 以前要求型号 code 出现在回答正文，但自然口吻的
 *   售后回答通常不重复 ZRS-3H → 说明书来源被全过滤，后台看不到参考资料。
 * - 闲聊（"ok i get it"）不该触发说明书检索（否则会出现 Back Side 这类乱引用）。
 */
require_once dirname(__DIR__) . '/includes/class-email.php';
require_once dirname(__DIR__) . '/includes/class-after-sale.php';
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task !== 'acknowledgement') return ['label' => 'uncertain'];
    $t = strtolower(trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', (string) $text)));
    $acks = ['ok', 'ok i get it', 'thanks', 'thank you', 'no', '明白了', '好的'];
    return ['label' => in_array($t, $acks, true) ? 'acknowledgement' : 'substantive'];
};

$fail = 0;
function check($l, $ok, $d = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $l, $d !== '' ? " — {$d}" : ''); }

echo "[1] manual sources survive the referenced-source filter\n";
$src = [
    ['code' => 'ZRS-3H', 'nameEn' => 'Manual: Glow-Wire Test Apparatus — 9.2.1 Symptom: The temperature cannot reach the setpoint', 'categoryName' => 'Manual'],
    ['code' => 'ABC-999', 'nameEn' => 'Some Product ABC-999', 'categoryName' => 'Products'],
];
$out = LISUN_Online_Chat_Email::filter_referenced_sources($src, 'Turn the current knob clockwise and watch the temperature.');
check('manual source kept even without code in reply', count($out) === 1 && ($out[0]['categoryName'] ?? '') === 'Manual');
$prod = [$src[1]];
$out2 = LISUN_Online_Chat_Email::filter_referenced_sources($prod, 'The ABC-999 looks right.');
check('non-manual source kept when its code is in reply', count($out2) === 1 && ($out2[0]['code'] ?? '') === 'ABC-999');
$out3 = LISUN_Online_Chat_Email::filter_referenced_sources($prod, 'completely unrelated answer');
check('non-manual source still filtered without code', count($out3) === 0);

echo "\n[2] acknowledgements are not treated as a manual query\n";
$AS = 'LISUN_Online_Chat_After_Sale';
foreach (['ok', 'ok i get it', 'thanks', 'Thank you!', 'no', '明白了', '好的'] as $a) {
    check("ack: {$a}", $AS::is_acknowledgement($a));
}
foreach (['staying low and steady', 'The temperature cannot reach the setpoint', 'how do I set the impact energy?', 'no power on the screen?'] as $q) {
    check("not ack: {$q}", !$AS::is_acknowledgement($q));
}

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
