<?php
// The widget's client-side intro ("Hi …, this is Jacky…") must be persisted on
// the first after-sale message so the email transcript contains it.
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
function chatx($msg, $type = 'after_sale') {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['message' => $msg, 'consultType' => $type]));
    $res = LISUN_Online_Chat_API::handle_chat($req);
    return is_array($res->get_data()) ? $res->get_data() : [];
}
try {
    $r = chatx('PILS20260654');
    $msgs = LISUN_Online_Chat_Session::get_messages($sid);
    check('first stored message is the intro', count($msgs) > 0 && $msgs[0]['role'] === 'assistant' && strpos($msgs[0]['content'], 'this is Jacky') !== false, substr($msgs[0]['content'] ?? '', 0, 80));
    check('mentions Service Support Engineer', strpos($msgs[0]['content'], 'Service Support Engineer') !== false);
    check('PI message comes after the intro', ($msgs[1]['role'] ?? '') === 'user' && ($msgs[1]['content'] ?? '') === 'PILS20260654');
    $r2 = chatx('What should I do if the temperature fails to reach the set value?');
    $m2 = LISUN_Online_Chat_Session::get_messages($sid);
    $gi = 0; foreach ($m2 as $m) if (strpos($m['content'], 'this is Jacky') !== false) $gi++;
    check('no duplicate intro on later messages', $gi === 1, (string) $gi);
    $rc = new ReflectionClass('LISUN_Online_Chat_Email');
    $rm = $rc->getMethod('format_customer_transcript');
    $rm->setAccessible(true);
    $html = $rm->invoke(null, $m2);
    check('intro appears before the PI question in email', strpos($html, 'this is Jacky') !== false && strpos($html, 'this is Jacky') < strpos($html, 'PILS20260654'));
} finally {
    foreach (['lisun_messages' => 'session_id', 'lisun_profiles' => 'session_id', 'lisun_pi_checks' => 'session_id', 'lisun_sessions' => 'id'] as $t => $c) $wpdb->delete($wpdb->prefix . $t, [$c => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
