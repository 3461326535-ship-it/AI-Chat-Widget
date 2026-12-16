<?php
// Review round 2: close dedupe must use last customer message id (not total msg count).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix . 'lisun_sessions', ['id'=>$sid,'created_at'=>current_time('mysql'),'last_access'=>current_time('mysql'),'source'=>'chat']);
try {
    LISUN_Online_Chat_Session::add_message($sid, 'user', 'hello');
    LISUN_Online_Chat_Session::add_message($sid, 'assistant', 'hi');
    LISUN_Online_Chat_Session::add_message($sid, 'user', 'still broken');
    $last_user = (int) $wpdb->insert_id;
    LISUN_Online_Chat_Session::add_message($sid, 'assistant', "Thanks for the details — I've passed this to our after-sales team.");
    $before_count = LISUN_Online_Chat_Session::get_message_count($sid);
    LISUN_Online_Chat_Session::save_profile($sid, [
        'name' => 'Probe', 'email' => 'lisun_ally@qq.com', 'consultationType' => 'after_sale',
        'emailSent' => true, 'emailSentAt' => round(microtime(true) * 1000),
        'emailMsgCount' => 1, // deliberately small (old check would NOT dedupe)
        'emailLastUserMsgId' => $last_user,
    ]);
    $p = LISUN_Online_Chat_Session::get_profile($sid);
    check('profile returns emailLastUserMsgId', (int) ($p['emailLastUserMsgId'] ?? 0) === $last_user, (string) ($p['emailLastUserMsgId'] ?? 'missing'));
    $req = new WP_REST_Request('POST', '/lisun/v1/chat/close');
    $req->set_header('content-type', 'application/json');
    $req->set_body('{}');
    $res = LISUN_Online_Chat_API::handle_close($req);
    $data = $res->get_data();
    echo '  response: ' . substr($data['response'] ?? '', 0, 80) . "\n";
    check('close dedupes on last-customer-id even though msg_count is larger', strpos($data['response'] ?? '', 'already been submitted') !== false);
    $p_before = LISUN_Online_Chat_Session::get_profile($sid);
    check('recap not sent yet before shutdown', empty($p_before['customerEmailSent']));
    do_action('shutdown');
    $p_after = LISUN_Online_Chat_Session::get_profile($sid);
    check('deduped close still delivers the customer recap', !empty($p_after['customerEmailSent']));
} finally {
    foreach (['lisun_messages'=>'session_id','lisun_profiles'=>'session_id','lisun_sessions'=>'id'] as $t=>$c) $wpdb->delete($wpdb->prefix.$t, [$c=>$sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
