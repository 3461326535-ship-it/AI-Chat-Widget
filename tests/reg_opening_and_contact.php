<?php
/**
 * 回归测试：开场必须回应客户留言，且不得再要联系方式
 * 用法: php tests/reg_opening_and_contact.php
 *
 * 背景（2026-12-03 线上截图）：
 *   1. 客户在表单里写了 "I need a temperature humidity test chamber"，
 *      进入对话后 AI 第一句却是 "What kind of test instruments are you
 *      looking for?" —— 留言被完全忽略。
 *   2. 客户问 "how much"，AI 回答 "Could you share your email and phone
 *      number?" —— 表单早已必填收集，等于白问。
 *
 *   根因在默认 system prompt：规则 3 让问价格就要邮箱电话，规则 5 让收集
 *   lead info，且没有任何一条要求先回应留言。用户可覆盖该 prompt，
 *   所以修复做成 build_system_prompt 里的硬规则，不依赖默认值。
 */
require_once __DIR__ . '/_bootstrap.php';

$GLOBALS['__options'] = [];
function get_option($n, $d = false) { return $GLOBALS['__options'][$n] ?? $d; }
function get_transient($n) { return false; }
function set_transient($n, $v, $t) { return true; }
if (!function_exists('lisun_online_chat_default_prompt_presale')) {
    // 故意保留旧的、有问题的规则，验证硬规则能覆盖它
    function lisun_online_chat_default_prompt_presale() {
        return "You are {agent_name}. NEVER disclose pricing directly. "
             . "Redirect: \"Could you share your email and phone number?\" "
             . "Collect lead info naturally: name, company, email, phone. "
             . "Ask about their testing requirements and what products they need to test.";
    }
}
if (!function_exists('lisun_online_chat_default_prompt_aftersale')) {
    function lisun_online_chat_default_prompt_aftersale() {
        return "You are {agent_name}, a service engineer. Always ask for the PI number first.";
    }
}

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

$profileProp = new ReflectionProperty('LISUN_Online_Chat_Engine', 'current_profile');
$catProp     = new ReflectionProperty('LISUN_Online_Chat_Engine', 'current_category');
$buildPrompt = new ReflectionMethod('LISUN_Online_Chat_Engine', 'build_system_prompt');

echo str_repeat('=', 74), "\n";
echo "开场回应留言 + 不再索要联系方式\n";
echo str_repeat('=', 74), "\n\n";

$formMsg = 'I need a temperature humidity test chamber';
$profileProp->setValue(null, [
    'application' => $formMsg,
    'company'     => 'ACME Testing Ltd',
    'country'     => 'Spain',
]);
$catProp->setValue(null, 'Environmental Test Chamber');

$prompt = $buildPrompt->invoke(null, '', '', false, 'pre_sale');

// ── 1. 已知留言进入 prompt ──
echo "[1] 已知信息注入\n";
check('prompt 包含表单留言', strpos($prompt, $formMsg) !== false);
check('prompt 包含公司名', strpos($prompt, 'ACME Testing Ltd') !== false);
check('prompt 含 ALREADY KNOWN 段', strpos($prompt, 'ALREADY KNOWN') !== false);

// ── 2. 禁止再问联系方式 ──
echo "\n[2] 禁止重复索要联系方式\n";
check('明确禁止问邮箱电话', preg_match('/NEVER ask for them again/i', $prompt) === 1);
check('问价格时不得索要邮箱', preg_match('/Do NOT ask for email or phone/i', $prompt) === 1);
check('禁止用开场问句忽略留言',
    preg_match('/Do NOT open with .what kind of test instruments/i', $prompt) === 1);

// ── 3. 禁止重复自我介绍 ──
echo "\n[3] 禁止重复自我介绍\n";
check('已有 greeting 则不再自我介绍', preg_match('/do NOT introduce yourself again/i', $prompt) === 1);

// ── 4. 硬规则必须排在旧规则之后（覆盖语义）──
echo "\n[4] 硬规则位置\n";
$posOld = strpos($prompt, 'Could you share your email and phone number');
$posNew = strpos($prompt, 'HARD RULES');
check('旧规则出现在前面（作为被覆盖对象）', $posOld !== false && $posNew !== false);
check('硬规则在旧规则之后', $posNew > $posOld, "old={$posOld} new={$posNew}");

// ── 5. 售后不受影响 ──
echo "\n[5] 售后不注入售前硬规则\n";
$afterPrompt = $buildPrompt->invoke(null, '', '', false, 'after_sale');
check('售后无 HARD RULES 段', strpos($afterPrompt, 'HARD RULES') === false);

// ── 6. 无留言时不出现空段 ──
echo "\n[6] 无表单留言时不注入\n";
$profileProp->setValue(null, []);
$p2 = $buildPrompt->invoke(null, '', '', false, 'pre_sale');
check('无留言则不含 ALREADY KNOWN', strpos($p2, 'ALREADY KNOWN') === false);
check('硬规则仍在', strpos($p2, 'HARD RULES') !== false);

echo "\n" . str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
