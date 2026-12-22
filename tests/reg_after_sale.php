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
check('PI label without PILS is not a PI', $AS::extract_pi('PI: ABC12345') === '');
check('generic token without PILS is not a PI', $AS::extract_pi('The number is XK778899') === '');
check('no digits → no PI', $AS::extract_pi('please help me with my device') === '');
check('plain date is not a PI', $AS::extract_pi('20261214') === '');
check('model without PILS is not a PI', $AS::extract_pi('model ZRS-3H') === '');
check('PILS still matched in a sentence', $AS::extract_pi('new PI PILS20260001') === 'PILS20260001');
check('known product model is not a PI', $AS::extract_pi('The model is LSG-1800A') === '');
check('mixed sentence still finds the PILS token', $AS::extract_pi('LSG-1800A model, send PI PILS20260654') === 'PILS20260654');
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

echo "\n[9] match by product name (customers don't type ERP codes)\n";
$named = [
    ['code' => 'ZRS-3H', 'name' => 'Glow-wire Test Apparatus'],
    ['code' => 'ZY-3', 'name' => 'Needle Flame Test'],
    ['code' => 'TTC-1', 'name' => 'Tracking Test Chamber'],
    ['code' => 'SMT-335F7', 'name' => 'Test Finger Nail of IEC 60335-1 Figure 7'],
    ['code' => 'SG61000-5', 'name' => 'Surge Generator'],
    ['code' => 'ITUS-SP2K', 'name' => 'Isolation Transformer'],
    ['code' => 'WB2673C', 'name' => 'AC Withstand Voltage Tester'],
    ['code' => 'TMP-8', 'name' => 'Multiplex Temperature Tester'],
    ['code' => 'IK04', 'name' => 'Spring Impact Hammer (IK04)'],
    ['code' => 'IK06', 'name' => 'Spring Impact Hammer (IK06)'],
];
check('glow-wire tester (the screenshot case)', $AS::focus_codes('Glow-Wire Test Apparatus. What should I do if the temperature fails to reach the set value?', $named) === ['ZRS-3H']);
check('needle flame tester', $AS::focus_codes('the needle flame tester is not lighting', $named) === ['ZY-3']);
check('tracking chamber', $AS::focus_codes('tracking chamber problem', $named) === ['TTC-1']);
check('surge generator', $AS::focus_codes('my surge generator trips', $named) === ['SG61000-5']);
check('withstand voltage tester', $AS::focus_codes('AC withstand voltage tester fails', $named) === ['WB2673C']);
$amb = $AS::focus_codes('the spring impact hammer is stuck', $named); sort($amb);
check('ambiguous name → two codes', $amb === ['IK04', 'IK06'], implode(',', $amb));
check('generic words do not select', $AS::focus_codes('it will not power on', $named) === []);

echo "\n[10] verified message sounds human\n";
$state = ['pi_number' => 'PILS20260654', 'order' => ['code' => 'PILS20260654', 'items' => $named],
          'warranty' => $ERP::warranty_for(['ship_date' => '', 'shipped' => false])];
$txt = $AS::verified_text($state);
check('starts with the marker prefix', strpos($txt, $AS::verification_marker('PILS20260654')) === 0);
check('no numbered product list', !preg_match('/(^|\n)\s*\d+\.\s/', $txt) && strpos($txt, '(qty 1)') === false);
check('says how many there are', strpos($txt, 'There are 10 instruments on it') !== false);
check('mentions first example naturally', strpos($txt, 'Glow-wire Test Apparatus (ZRS-3H)') !== false);
check('does not dump all 10 names', strpos($txt, 'Multiplex Temperature Tester') === false);
check('asks which one', strpos($txt, 'Which one are you having trouble with?') !== false);
check('no warranty chatter in verified reply', stripos($txt, 'warranty') === false);
$one = $AS::verified_text(['pi_number' => 'PILS1', 'order' => ['code' => 'PILS1', 'items' => [$named[0]]],
         'warranty' => $ERP::warranty_for(['ship_date' => '2026-12-01', 'shipped' => true])]);
check('single item asks what it is doing', strpos($one, "What's going on with it?") !== false);
check('single item no warranty chatter', stripos($one, 'warranty') === false);

echo "\n[11] one API response → several bubbles (messages[])\n";
$msgs = $AS::verified_messages($state);
check('3 bubbles for verified reply', count($msgs) === 3, (string) count($msgs));
check('first is status type', ($msgs[0]['type'] ?? '') === 'status');
check('status says one moment', stripos($msgs[0]['content'] ?? '', 'moment') !== false);
check('second is the order info', ($msgs[1]['type'] ?? '') === 'text' && strpos($msgs[1]['content'] ?? '', 'Glow-wire') !== false);
check('third asks which one', stripos($msgs[2]['content'] ?? '', 'Which one') !== false);
check('stored response skips the status bubble', strpos($AS::verified_text($state), 'One moment') === false);
$t3 = $AS::text_to_messages("First paragraph is long enough to stand as its own chat bubble here.\n\nSecond paragraph is also long enough to be a separate bubble in the chat.\n\nThird paragraph is also long enough to be a separate chat bubble too.");
check('text split on blank lines', count($t3) === 3 && ($t3[0]['type'] ?? '') === 'text', (string) count($t3));
check('short leading piece glued to next', count($AS::text_to_messages("Hi\n\nThis is a longer paragraph with plenty of words so that it reads as a real sentence.")) === 1);
check('single paragraph → one bubble', count($AS::text_to_messages('Just one line.')) === 1);

echo "\n[12] naming a device only → short ack, no troubleshooting\n";
check('device name only is selection-only', $AS::is_device_selection_only('Glow-Wire Test Apparatus', $named, ['ZRS-3H']));
check('code only is selection-only', $AS::is_device_selection_only('ZRS-3H', $named, ['ZRS-3H']));
check('"the glow wire tester" is selection-only', $AS::is_device_selection_only('the glow wire tester', $named, ['ZRS-3H']));
check('"the first one" is selection-only', $AS::is_device_selection_only('the first one', $named, ['ZRS-3H']));
check('"2" is selection-only', $AS::is_device_selection_only('2', $named, ['IK06']));
check('device + symptom is NOT selection-only', !$AS::is_device_selection_only('Glow-Wire Test Apparatus. What should I do if the temperature fails to reach the set value?', $named, ['ZRS-3H']));
check('symptom only is NOT selection-only', !$AS::is_device_selection_only('temperature fails to reach the set value', $named, ['ZRS-3H']));

echo "\n[13] one generic word must not switch the selected device\n";
$q = 'What should I do if the temperature fails to reach the set value?';
check('old behaviour: single word "temperature" matched TMP-8', $AS::focus_codes($q, $named, 1) === ['TMP-8']);
check('with min 2 hits: no switch', $AS::focus_codes($q, $named, 2) === []);
check('multi-word device name still switches', $AS::focus_codes('the needle flame tester', $named, 2) === ['ZY-3']);
check('explicit code still switches', $AS::focus_codes('ZRS-3H', $named, 2) === ['ZRS-3H']);

echo "\n[14] device name stripped from the manual search query\n";
$sq = 'About Glow-Wire Test Apparatus. What should I do if the temperature fails to reach the set value?';
$clean = $AS::strip_device_terms($sq, $named, ['ZRS-3H']);
check('device name removed', stripos($clean, 'glow') === false && stripos($clean, 'apparatus') === false, $clean);
check('symptom kept', stripos($clean, 'temperature') !== false && stripos($clean, 'set value') !== false);
check('code removed too', stripos($AS::strip_device_terms('ZRS-3H temperature is low', $named, ['ZRS-3H']), 'ZRS') === false);
check('non-device query unchanged', $AS::strip_device_terms('staying low and steady', $named, ['ZRS-3H']) === 'staying low and steady');

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
