<?php
/**
 * 售后闭环：PI 提取 / ERP 响应解析 / 24 个月保修 / 说明书分块与检索词
 *
 * 纯逻辑测试，不需要 WordPress。
 */
require_once dirname(__DIR__) . '/includes/class-erp.php';
require_once dirname(__DIR__) . '/includes/class-manual-index.php';
require_once dirname(__DIR__) . '/includes/class-after-sale.php';

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

$ERP = 'LISUN_Online_Chat_ERP';
$AS  = 'LISUN_Online_Chat_After_Sale';
$MI  = 'LISUN_Online_Chat_Manual_Index';

echo "[1] PI extraction\n";
check('PILS prefix', $AS::extract_pi('My PI number is PILS20260654') === 'PILS20260654');
check('lower case', $AS::extract_pi('pils20260654') === 'PILS20260654');
check('with PI label', $AS::extract_pi('PI: ABC12345') === 'ABC12345');
check('generic token', $AS::extract_pi('The number is XK778899') === 'XK778899');
check('no digits → no PI', $AS::extract_pi('please help me with my device') === '');
check('plain date is not a PI', $AS::extract_pi('20261214') === '');
check('no generic when already verified', $AS::extract_pi('model ZRS-3H', false) === '');
check('PILS still matched when verified', $AS::extract_pi('new PI PILS20260001', false) === 'PILS20260001');
check('normalize trims/spaces', $ERP::normalize_pi('  pils 2026 ') === 'PILS2026');

echo "\n[2] ERP loose-JS envelope\n";
$env = $ERP::decode_envelope('{root:[[{"columnName":"code","columnValues":["ZRS-3H"]}]]}');
check('root decoded', is_array($env) && isset($env['root']));
$env2 = $ERP::decode_envelope('{root:{"orderCode":"PILS20260654","status":1544}}');
check('object root decoded', ($env2['root']['orderCode'] ?? '') === 'PILS20260654');
check('garbage returns null', $ERP::decode_envelope('hello') === null);

echo "\n[3] item extraction keeps only whitelisted columns\n";
$rows = [[
    ['columnName' => 'code', 'columnValues' => ['ZRS-3H']],
    ['columnName' => 'name_en', 'columnValues' => ['Testing machine']],
    ['columnName' => 'quantity', 'columnValues' => ['2.000000']],
    ['columnName' => 'shipment_quantity', 'columnValues' => ['0.000000']],
    ['columnName' => 'unit', 'columnValues' => ['10014', 'SET']],
    ['columnName' => 'price', 'columnValues' => ['285.000000']],
    ['columnName' => 'cost_amount', 'columnValues' => ['900.00']],
], [
    ['columnName' => 'code', 'columnValues' => ['ZRS-3H']],
    ['columnName' => 'name_en', 'columnValues' => ['Testing machine']],
    ['columnName' => 'quantity', 'columnValues' => ['3']],
    ['columnName' => 'shipment_quantity', 'columnValues' => ['1']],
]];
$items = $ERP::extract_items($rows);
check('one aggregated item', count($items) === 1);
check('quantities aggregated', abs($items[0]['quantity'] - 5.0) < 0.001, (string) $items[0]['quantity']);
check('shipped quantity', abs($items[0]['shipped_quantity'] - 1.0) < 0.001);
check('unit label', ($items[0]['unit'] ?? '') === 'SET');
check('no price / cost leaked', !isset($items[0]['price']) && !isset($items[0]['cost_amount']));

echo "\n[4] 24 month warranty\n";
$now = strtotime('2026-12-15 00:00:00 UTC');
$w = $ERP::warranty_for(['ship_date' => '', 'shipped' => false, 'contract_date' => '2026-12-11'], $now);
check('not shipped → not_started', ($w['state'] ?? '') === 'not_started');
$w = $ERP::warranty_for(['ship_date' => '2026-12-01', 'shipped' => true, 'contract_date' => '2026-11-20'], $now);
check('shipped → active', ($w['state'] ?? '') === 'active', $w['state']);
check('until = ship date + 24m', ($w['until'] ?? '') === '2028-12-01', $w['until'] ?? '');
$w = $ERP::warranty_for(['ship_date' => '2023-01-10', 'shipped' => true], $now);
check('past → expired', ($w['state'] ?? '') === 'expired', $w['state']);
$w = $ERP::warranty_for(['ship_date' => '', 'shipped' => true, 'contract_date' => '2026-06-01'], $now);
check('shipped without date → contract estimate', ($w['basis'] ?? '') === 'contract_date_estimate');
check('estimate until', ($w['until'] ?? '') === '2028-06-01', $w['until'] ?? '');
check('months = 24', ($w['months'] ?? 0) === 24);

echo "\n[5] manual section splitting\n";
$html = '<style>.x{color:red}</style><h2>2. Safety</h2><p>Wear gloves.</p><h3>2.1 Environment</h3><p>Keep dry.</p><h2>3. Operation</h2><table><tr><td>Power</td><td>ON</td></tr></table>';
$secs = $MI::split_sections($html);
check('3 sections', count($secs) === 3, (string) count($secs));
check('h2 path', ($secs[0]['section'] ?? '') === '2. Safety', $secs[0]['section'] ?? '');
check('h3 keeps parent', strpos($secs[1]['section'] ?? '', '2. Safety') !== false && strpos($secs[1]['section'] ?? '', '2.1 Environment') !== false, $secs[1]['section'] ?? '');
check('next h2 clears h3', ($secs[2]['section'] ?? '') === '3. Operation', $secs[2]['section'] ?? '');
check('style removed', strpos($secs[0]['text'], 'color:red') === false);
check('table text kept', strpos($secs[2]['text'], 'Power') !== false && strpos($secs[2]['text'], 'ON') !== false);

echo "\n[6] chunking\n";
$long = str_repeat("A sentence about the device. ", 120);
$chunks = $MI::chunk_text($long, 500);
check('chunks created', count($chunks) > 1);
$maxlen = 0; foreach ($chunks as $c) $maxlen = max($maxlen, mb_strlen($c));
check('chunks respect max', $maxlen <= 500, (string) $maxlen);
check('content preserved', strpos(implode(' ', $chunks), 'device') !== false);

echo "\n[7] query terms\n";
$t = $MI::query_terms('How do I calibrate the ZRS-3H power reading?');
check('stopwords removed', !in_array('how', $t, true) && !in_array('the', $t, true), implode(',', $t));
check('keeps model tokens', in_array('zrs', $t, true) && in_array('3h', $t, true), implode(',', $t));
$t2 = $MI::query_terms('仪器无法开机怎么办');
check('CJK term kept', in_array('仪器无法开机怎么办', $t2, true), implode(',', $t2));

echo "\n[8] focus codes from the order products\n";
$items = [['code' => 'ZRS-3H'], ['code' => 'IK06'], ['code' => 'TMP-8']];
check('code mention', $AS::focus_codes('my ZRS-3H makes a noise', $items) === ['ZRS-3H']);
check('numeric choice 2', $AS::focus_codes('2', $items) === ['IK06']);
check('first one', $AS::focus_codes('the first one', $items) === ['ZRS-3H']);
check('no focus → all', $AS::focus_codes('it will not power on', $items) === []);
check('unknown code → none', $AS::focus_codes('EMI-9KC', $items) === []);

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
