<?php
// Live probe: new after-sale state machine on demo1.
// PI → device → describe → confirm → manual answer → still → next step → handoff.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix . 'lisun_sessions', ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
function chatflow($msg) {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => 'after_sale']));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : [];
}
function st($sid) { $s = LISUN_Online_Chat_After_Sale::get_state($sid); return $s ?: []; }
try {
    $r = chatflow('PILS20260654');
    check('PI verified', strpos($r['response'] ?? '', 'found your order') !== false);
    check('flow starts at choose_device', (st($sid)['flow']['stage'] ?? '') === 'choose_device', st($sid)['flow']['stage'] ?? '');
    $r = chatflow('Glow-Wire Test Apparatus');
    echo '  device pick: ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 130) . "\n";
    check('device pick → ack + ask what it is doing', stripos($r['response'] ?? '', "What's it doing") !== false);
    check('flow now describe', (st($sid)['flow']['stage'] ?? '') === 'describe');

    $r = chatflow('The temperature cannot reach the set value.');
    echo '  A (symptom): ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 300) . "\n";
    $st = st($sid);
    check('symptom → confirmation, NOT an answer (stage=confirm)', ($st['flow']['stage'] ?? '') === 'confirm');
    check('no advice yet', stripos($r['response'] ?? '', 'knob') === false && stripos($r['response'] ?? '', 'thermocouple') === false);
    check('summary saved', !empty($st['flow']['summary']['symptoms']));
    echo '  summary=' . json_encode($st['flow']['summary'] ?? null) . "\n";

    $r = chatflow('Yes, that is correct.');
    echo '  B (confirm): ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 400) . "\n";
    $st = st($sid);
    check('confirmed → answer stage=guide attempts=1', ($st['flow']['stage'] ?? '') === 'guide' && (int) ($st['flow']['attempts'] ?? 0) === 1, json_encode($st['flow'] ?? null));
    check('answer has manual sources', !empty($r['sources']));

    $r = chatflow('I tried that, it did not work.');
    echo '  C (still): ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 300) . "\n";
    $st = st($sid);
    check('still → continues manual, attempts=2', ($st['flow']['stage'] ?? '') === 'guide' && (int) ($st['flow']['attempts'] ?? 0) === 2, (string) ($st['flow']['attempts'] ?? ''));
    check('not handoff yet', ($st['flow']['stage'] ?? '') !== 'handoff');

    $r = chatflow('Still not working.');
    echo '  D (still 2): ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 220) . "\n";
    $st = st($sid);
    check('still → attempts=3', (int) ($st['flow']['attempts'] ?? 0) === 3, (string) ($st['flow']['attempts'] ?? ''));

    $r = chatflow('Still not working after that.');
    echo '  E (handoff): ' . substr(str_replace("\n", ' ', $r['response'] ?? ''), 0, 300) . "\n";
    $st = st($sid);
    check('manual steps exhausted → handoff', ($st['flow']['stage'] ?? '') === 'handoff');
    check('customer told a specialist will contact', stripos($r['response'] ?? '', 'specialist') !== false);
    $p = LISUN_Online_Chat_Session::get_profile($sid);
    check('handoff email marked sent', !empty($p['emailSent']));
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $t => $c) $wpdb->delete($wpdb->prefix . $t, [$c => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
