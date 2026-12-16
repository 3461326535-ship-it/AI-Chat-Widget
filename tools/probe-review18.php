<?php
// New text options + client-visible transcript sync + close message recorded.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb, $wp_filter;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$defaults = [
    'lisun_online_fallback_msg' => "Sorry, I'm having a temporary connection issue — please try again in a moment.",
    'lisun_online_aftersale_handoff_text' => "Thanks — I've passed this to our after-sales team.",
    'lisun_online_aftersale_handoff_pending_text' => "Thanks — I've saved your case and I'm still trying to notify our after-sales team.",
    'lisun_online_aftersale_ask_pi_text' => "Could you send me the PI number from your Warranty Card?\n\nIt starts with PILS — I'll use it to pull up your order.",
    'lisun_online_aftersale_not_found_text' => "I couldn't find an order with that PI number ({pi}).\n\nCould you check it again on your Warranty Card? It usually starts with PILS.",
    'lisun_online_aftersale_unavailable_text' => "Sorry, I can't reach our order system right now.\n\nPlease try again in a few minutes — if it still doesn't work, email our service team at Sales@Lisungroup.com.",
    'lisun_online_aftersale_no_products_text' => 'I found the order, but there are no products listed on it. Could you double-check the PI number?',
    'lisun_online_aftersale_invalid_number_text' => "I don't see a number like that on your order. Which instrument is it? The model name or a quick description is fine.",
    'lisun_online_aftersale_which_device_text' => 'Which instrument are you having trouble with? You can tell me the model, or just describe what it looks like.',
    'lisun_online_aftersale_clarify_text' => "Could you tell me a little more about what's happening with it?",
    'lisun_online_aftersale_confirm_unclear_text' => 'Sorry — could you confirm whether what I described is right?',
    'lisun_online_aftersale_guide_unclear_text' => 'Sorry — what happened when you tried it? Did it help or not?',
    'lisun_online_aftersale_solved_text' => 'Great — glad that sorted it. If anything else comes up, just message me here.',
    'lisun_online_aftersale_manual_unavailable_text' => "Sorry — the manual lookup isn't available right now.",
];
$added = 0;
foreach ($defaults as $k => $v) if (get_option($k, null) === null) { add_option($k, $v); $added++; }
echo "seeded {$added} options\n";
foreach (array_keys($defaults) as $k) if (get_option($k, '') === '') check("option {$k} present", false);

$sid = wp_generate_uuid4(); $_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$t_s = $wpdb->prefix . 'lisun_sessions'; $t_m = $wpdb->prefix . 'lisun_messages'; $t_p = $wpdb->prefix . 'lisun_profiles';
try {
    $wpdb->insert($t_s, ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
    $req = new WP_REST_Request('POST', '/lisun/v1/chat/transcript');
    $req->set_header('content-type', 'application/json');
    $req->set_body(wp_json_encode(['kind' => 'nudge', 'content' => 'Probe nudge text']));
    $res = LISUN_Online_Chat_API::handle_transcript_note($req);
    check('transcript endpoint accepts a nudge', !empty($res->get_data()['ok']));
    $msgs = LISUN_Online_Chat_Session::get_messages($sid);
    check('nudge text is stored in transcript', (end($msgs)['content'] ?? '') === 'Probe nudge text');
    $n1 = count($msgs);
    $res = LISUN_Online_Chat_API::handle_transcript_note($req);
    check('same nudge is not stored twice', count(LISUN_Online_Chat_Session::get_messages($sid)) === $n1);
    $bad = new WP_REST_Request('POST', '/lisun/v1/chat/transcript');
    $bad->set_header('content-type', 'application/json'); $bad->set_body(wp_json_encode(['kind' => 'user', 'content' => 'forged']));
    $res = LISUN_Online_Chat_API::handle_transcript_note($bad);
    check('invalid transcript kind rejected', $res->get_status() === 400);
} finally {
    foreach ([$t_m, $t_p] as $t) $wpdb->delete($t, ['session_id' => $sid]);
    $wpdb->delete($t_s, ['id' => $sid]);
}
$sid = wp_generate_uuid4(); $_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
try {
    $wpdb->insert($t_s, ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
    $wpdb->insert($t_m, ['session_id' => $sid, 'role' => 'user', 'content' => 'It does not start', 'created_at' => current_time('mysql')]);
    $wpdb->insert($t_p, ['session_id' => $sid, 'name' => 'Probe', 'email' => 'lisun_ally@qq.com', 'consultation_type' => 'after_sale',
        'application' => 'It does not start and the display is black.', 'email_sent' => 0, 'email_msg_count' => 0,
        'first_seen' => current_time('mysql'), 'last_seen' => current_time('mysql')]);
    $req = new WP_REST_Request('POST', '/lisun/v1/chat/close');
    $req->set_header('content-type', 'application/json'); $req->set_body('{}');
    $res = LISUN_Online_Chat_API::handle_close($req);
    $text = (string) ($res->get_data()['response'] ?? '');
    $msgs = LISUN_Online_Chat_Session::get_messages($sid);
    check('after-sale close reply is stored in the transcript', (end($msgs)['content'] ?? '') === $text, mb_substr($text, 0, 60));
    $p = LISUN_Online_Chat_Session::get_profile($sid);
    check('email msg count includes the stored close reply', (int) ($p['emailMsgCount'] ?? 0) === LISUN_Online_Chat_Session::get_message_count($sid));
    if (isset($wp_filter['shutdown'])) $wp_filter['shutdown']->callbacks = [];   // don't send SMTP in this probe
} finally {
    foreach ([$t_m, $t_p] as $t) $wpdb->delete($t, ['session_id' => $sid]);
    $wpdb->delete($t_s, ['id' => $sid]);
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
