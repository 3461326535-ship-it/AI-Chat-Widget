<?php
// Review round 14: upload ownership options must expire with daily cleanup + session deletion.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
check('daily cleanup hook registered', has_action('lisun_online_daily_cleanup', 'lisun_online_chat_cleanup_upload_ownership') !== false);
$t_s = $wpdb->prefix . 'lisun_sessions';
$created = [];
foreach (['recent', 'old'] as $kind) {
    $sid = wp_generate_uuid4(); $created[] = $sid;
    $wpdb->insert($t_s, ['id' => $sid, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
    $opt = 'lisun_uploads_' . md5($sid);
    update_option($opt, ['https://example.test/probe-' . $kind . '.png' => ($kind === 'recent' ? time() : time() - 8 * DAY_IN_SECONDS)], false);
}
$gone = wp_generate_uuid4();
$opt_gone = 'lisun_uploads_' . md5($gone);
update_option($opt_gone, ['https://example.test/probe-gone.png' => time()], false);

try {
    lisun_online_chat_cleanup_upload_ownership();
    check('recent ownership for an existing session kept', get_option('lisun_uploads_' . md5($created[0]), 'gone') !== 'gone');
    check('expired ownership removed', get_option('lisun_uploads_' . md5($created[1]), 'gone') === 'gone');
    check('orphan ownership for a deleted session removed', get_option($opt_gone, 'gone') === 'gone');
} finally {
    foreach ($created as $i => $sid) {
        delete_option('lisun_uploads_' . md5($sid));
        $wpdb->delete($t_s, ['id' => $sid]);
    }
    delete_option($opt_gone);
    echo "cleaned\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
