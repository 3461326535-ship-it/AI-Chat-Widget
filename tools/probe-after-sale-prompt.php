<?php
// Verify the real system prompt sent to the LLM after PI verification.
// LLM providers are currently down on demo1, so the HTTP call is intercepted.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';

global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

$sid = 'probe-asp-' . substr(md5((string) microtime(true)), 0, 8);
$profile = ['name' => 'Probe', 'company' => 'Probe Co', 'email' => 'probe@example.com'];
$S = 'LISUN_Online_Chat_After_Sale';

$r = $S::handle($sid, 'PILS20260654', $profile, 'after_sale');
check('PI verified (setup)', is_array($r) && stripos($r['response'], 'found your order') !== false);
check("select ZRS-3H", $S::handle($sid, "ZRS-3H", $profile, "after_sale") === null);
$state = $S::get_state($sid);
$profile['piData'] = $state;
$profile['consultationType'] = 'after_sale';

$captured = null;
add_filter('pre_http_request', function ($pre, $args, $url) use (&$captured) {
    if (strpos($url, 'deepseek.com') === false) return $pre;
    $captured = json_decode($args['body'], true);
    return [
        'response' => ['code' => 200, 'message' => 'OK'],
        'body' => wp_json_encode(['choices' => [[ 'message' => ['content' => 'MOCK reply for prompt inspection.'] ]]]),
        'headers' => [],
        'cookies' => [],
    ];
}, 10, 3);

$query = 'The glow wire tester temperature cannot reach the setpoint. What should I check?';
$res = LISUN_Online_Chat_Engine::generate_response($query, [], '', 'after_sale', [], [], $profile, null);

check('engine returned via intercepted LLM', ($res['response'] ?? '') === 'MOCK reply for prompt inspection.', $res['response'] ?? '');
$sys = '';
if (is_array($captured) && !empty($captured['messages'])) {
    $sys = $captured['messages'][0]['content'] ?? '';
    $user = end($captured['messages'])['content'] ?? '';
}
check('system prompt captured', strlen($sys) > 500, strlen($sys) . ' chars');
check('manual excerpts in prompt', strpos($sys, '<manual_excerpt') !== false);
check('manual context mentions glow-wire', stripos($sys, 'Glow-Wire') !== false);
check('after-sales verified block in prompt', strpos($sys, 'AFTER-SALES — VERIFIED ORDER') !== false);
check('PI in prompt', strpos($sys, 'PILS20260654') !== false);
check('warranty line in prompt', stripos($sys, '24-month warranty') !== false);

// catalogue presale context must not be present next to the manual
check('no presale catalogue context', strpos($sys, '<product>') === false);

if ($sys) {
    // print a small excerpt only (no need to dump the entire prompt)
    $pos = strpos($sys, '<manual_excerpt');
    echo "\n   --- manual excerpt head ---\n   " . str_replace("\n", "\n   ", mb_substr($sys, $pos, 700)) . "\n";
    echo "\n   --- rules tail ---\n   " . str_replace("\n", "\n   ", mb_substr($sys, -1200)) . "\n";
}

// cleanup
$wpdb->delete($S::table(), ['session_id' => $sid]);
echo "\nsource: " . ($res['source'] ?? '') . ", sources: " . count($res['sources'] ?? []) . "\n";
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
