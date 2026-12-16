<?php
// Review round 16: after-sale close copy + aftersale nudge/close options.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$nudge = "Do you have any other questions? If not, I'll wrap up and send your inquiry to our service team.";
$close = 'Your inquiry has been submitted! Our service team will reach out within 24 hours. Please keep an eye on your inbox. If you have urgent questions, email Sales@Lisungroup.com directly. Have a great day!';
add_option('lisun_online_widget_nudge_msg_aftersale', $nudge);
add_option('lisun_online_widget_close_msg_aftersale', $close);
check('aftersale nudge option seeded with service team', get_option('lisun_online_widget_nudge_msg_aftersale') === $nudge);
check('aftersale close option seeded with service team', get_option('lisun_online_widget_close_msg_aftersale') === $close);

$sid = wp_generate_uuid4();
$_COOKIE[LISUN_ONLINE_CHAT_COOKIE] = $sid;
$wpdb->insert($wpdb->prefix . 'lisun_sessions', ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
$wpdb->insert($wpdb->prefix . 'lisun_profiles', ['session_id' => $sid, 'consultation_type' => 'after_sale', 'first_seen' => current_time('mysql'), 'last_seen' => current_time('mysql')]);
try {
    $req = new WP_REST_Request('POST', '/lisun/v1/chat/close');
    $req->set_header('content-type', 'application/json');
    $req->set_body('{}');
    $res = LISUN_Online_Chat_API::handle_close($req);
    $resp = (string) ($res->get_data()['response'] ?? '');
    echo "response=" . mb_substr($resp, 0, 160) . "\n";
    check('after-sale close says service team', strpos($resp, 'Our service team will reach out') !== false);
    check('after-sale close no longer says sales team', stripos($resp, 'sales team') === false);
} finally {
    foreach (['lisun_messages', 'lisun_profiles'] as $t) $wpdb->delete($wpdb->prefix . $t, ['session_id' => $sid]);
    $wpdb->delete($wpdb->prefix . 'lisun_sessions', ['id' => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
