<?php
/**
 * 回归测试：按品类给出选型必问字段
 * 用法: php tests/reg_selection_questions.php
 *
 * 背景：
 *   业务抱怨「一直提问，问不到点」。ERP 邮件语料（38 客户 / 88 组问答）
 *   显示业务员其实是在一条消息里问 2–3 个关键问题就进入报价。
 *
 *   实现：data/ask-fields.json 按品类定义必问字段，
 *   build_system_prompt 注入并强制「一次问齐、最多 3 个、不重复问、不问联系方式」。
 *
 * 本用例锁定品类识别与字段选取。
 */
require_once __DIR__ . '/_bootstrap.php';

$GLOBALS['__options'] = [];
function get_option($n, $d = false) { return $GLOBALS['__options'][$n] ?? $d; }
function get_transient($n) { return false; }
function set_transient($n, $v, $t) { return true; }

$root = dirname(__DIR__);
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', $root . '/');
require_once $root . '/includes/class-llm.php';
require_once $root . '/includes/class-engine.php';

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail ? " — {$detail}" : '');
}

$sel = new ReflectionMethod('LISUN_Online_Chat_Engine', 'selection_questions');

echo str_repeat('=', 74), "\n";
echo "按品类给出选型必问字段\n";
echo str_repeat('=', 74), "\n\n";

// ── 1. 配置文件存在且结构完整 ──
echo "[1] 配置文件\n";
$cfgPath = $root . '/data/ask-fields.json';
check('存在 ask-fields.json', file_exists($cfgPath));
$cfg = json_decode(file_get_contents($cfgPath), true);
check('JSON 合法', is_array($cfg));
check('有 default.must_ask', !empty($cfg['default']['must_ask']));
check('有 by_category', !empty($cfg['by_category']));
check('有 flame_and_fire', !empty($cfg['flame_and_fire']['must_ask']));
check('max_questions_per_message 在 1-5 之间',
    isset($cfg['ask_policy']['max_questions_per_message'])
    && $cfg['ask_policy']['max_questions_per_message'] >= 1
    && $cfg['ask_policy']['max_questions_per_message'] <= 5);

// ── 2. 按 Category 行识别品类 ──
echo "\n[2] 品类识别\n";
$ctxEmc = "<product>\nModel: ESD61000-2\nName: ESD Simulator\nCategory: EMI and EMC Test System\nDescription: ...\n</product>";
$r = $sel->invoke(null, $ctxEmc);
check('EMC 品类被识别', ($r['category'] ?? '') === 'EMI and EMC Test System', $r['category'] ?? 'null');
$maxQ = (int) $cfg['ask_policy']['max_questions_per_message'];
check('问题数等于上限', count($r['questions'] ?? []) === $maxQ, count($r['questions'] ?? []) . " / {$maxQ}");
check('带典型需求（客户不答时用）', !empty($r['typical']), $r['typical'] ?? '空');
check('问题含 standard 或 test level',
    stripos(implode(' ', $r['questions']), 'standard') !== false
    || stripos(implode(' ', $r['questions']), 'test level') !== false);

$ctxEnv = "<product>\nModel: GDJS-015B\nCategory: Environmental Test Chamber\n</product>";
$r2 = $sel->invoke(null, $ctxEnv);
check('环境箱品类被识别', ($r2['category'] ?? '') === 'Environmental Test Chamber');
check('环境箱问尺寸/温湿度',
    stripos(implode(' ', $r2['questions']), 'dimension') !== false
    || stripos(implode(' ', $r2['questions']), 'temperature') !== false);

$ctxIp = "<product>\nModel: JL-56CP\nCategory: Ingress Protection (IP) Tester\n</product>";
$r3 = $sel->invoke(null, $ctxIp);
check('IP 品类被识别', ($r3['category'] ?? '') === 'Ingress Protection (IP) Tester');
check('IP 问 IP 等级', stripos(implode(' ', $r3['questions']), 'IP level') !== false);

// ── 3. 火焰类走关键词兜底 ──
echo "\n[3] 火焰类关键词兜底\n";
$ctxFlame = "Horizontal Vertical Flame Test Chamber, UL 94 flammability testing.";
$r4 = $sel->invoke(null, $ctxFlame);
check('命中 flame 规则', ($r4['category'] ?? '') === 'flame & fire resistance', $r4['category'] ?? 'null');
check('问 UL 94 / IEC 60695', stripos(implode(' ', $r4['questions'] ?? []), 'UL 94') !== false);

// ── 4. 无上下文时用 default ──
echo "\n[4] 无上下文兜底\n";
$r5 = $sel->invoke(null, '');
check('返回 default 问题', !empty($r5['questions']));
check('default 也是 3 个以内', count($r5['questions']) <= 3);

// ── 5. 数量上限 ──
echo "\n[5] 数量上限\n";
$max = (int) $cfg['ask_policy']['max_questions_per_message'];
foreach ([$ctxEmc, $ctxEnv, $ctxIp, $ctxFlame, ''] as $i => $c) {
    $rr = $sel->invoke(null, $c);
    check("场景 {$i} 不超过 {$max} 个", count($rr['questions'] ?? []) <= $max, count($rr['questions'] ?? []) . ' 个');
}

// ── 6. 不询问联系方式 ──
echo "\n[6] 不询问联系方式\n";$allQ = [];
foreach ($cfg['by_category'] as $cat) { $allQ = array_merge($allQ, $cat['must_ask'] ?? []); }
$allQ = array_merge($allQ, $cfg['default']['must_ask'] ?? [], $cfg['flame_and_fire']['must_ask'] ?? []);
$bad = [];
foreach ($allQ as $q) {
    if (preg_match('/\b(your (name|email|phone)|company name|company address|contact (info|detail))\b/i', $q)) {
        $bad[] = $q;
    }
}
check('必问字段里没有联系方式', empty($bad), implode(' | ', $bad));

echo "\n" . str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
