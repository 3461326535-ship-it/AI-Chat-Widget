<?php
// Review round 17: a successful close delivery must promote handoff_pending → handoff.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb, $wp_filter;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$to = get_option('lisun_online_email_recipient_aftersale', '') ?: get_option('lisun_online_email_recipient_to', '');
echo "recipient={$to}\n";
if (stripos($to, 'qq.com') === false) { echo "non-QQ recipient → abort\n"; exit(2); }
$sid = wp_generate_uuid4(); $_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$t_p = $wpdb->prefix . 'lisun_profiles';
$t_s = $wpdb->prefix . 'lisun_sessions';
$t_m = $wpdb->prefix . 'lisun_messages';
$t_c = LISUN_Online_Chat_After_Sale::table();
try {
    $wpdb->insert($t_s, ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
    $wpdb->insert($t_m, ['session_id' => $sid, 'role' => 'user', 'content' => 'The screen is black and it does not start.', 'created_at' => current_time('mysql')]);
    $wpdb->insert($t_p, ['session_id' => $sid, 'name' => 'Probe', 'email' => 'lisun_ally@qq.com', 'consultation_type' => 'after_sale',
        'application' => 'The screen is black and the device does not start.', 'email_sent' => 0, 'email_msg_count' => 0,
        'first_seen' => current_time('mysql'), 'last_seen' => current_time('mysql')]);
    $state = ['verified' => 1, 'pi_number' => 'PILS111111', 'order_id' => '11', 'form_used' => 1,
        'order' => ['code' => 'PILS111111', 'items' => [['code' => 'AA-12', 'name' => 'Probe', 'quantity' => 1]]],
        'checked_at' => gmdate('Y-m-d H:i:s'), 'flow' => ['stage' => 'handoff_pending', 'handoff_at_ms' => round(microtime(true) * 1000)]];
    $wpdb->insert($t_c, ['session_id' => $sid, 'pi_number' => 'PILS111111', 'order_id' => '11', 'data' => wp_json_encode($state),
        'verified_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
    check('setup state is handoff_pending', (LISUN_Online_Chat_After_Sale::get_state($sid)['flow']['stage'] ?? '') === 'handoff_pending');

    $req = new WP_REST_Request('POST', '/lisun/v1/chat/close');
    $req->set_header('content-type', 'application/json'); $req->set_body('{}');
    $res = LISUN_Online_Chat_API::handle_close($req);
    echo 'close=' . mb_substr((string) ($res->get_data()['response'] ?? ''), 0, 100) . "\n";
    do_action('shutdown');
    if (isset($wp_filter['shutdown'])) $wp_filter['shutdown']->callbacks = [];   // no second delivery at exit
    $p = LISUN_Online_Chat_Session::get_profile($sid);
    check('close delivery marked profile emailSent', !empty($p['emailSent']));
    $raw = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT data FROM {$t_c} WHERE session_id=%s", $sid)), true);
    check('close success promotes handoff_pending to handoff', ($raw['flow']['stage'] ?? '') === 'handoff', $raw['flow']['stage'] ?? 'none');
    $still = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$t_c} WHERE session_id=%s AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.flow.stage'))='handoff_pending'", $sid));
    check('no longer selected as pending by the retry worker', $still === 0);
} finally {
    foreach ([$t_c, $t_m, $t_p] as $t) $wpdb->delete($t, ['session_id' => $sid]);
    $wpdb->delete($t_s, ['id' => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
