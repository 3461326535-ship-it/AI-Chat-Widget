<?php
// Review round 11 live probes: inline image session capture + handoff_pending background retry.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }

// ── A. prepare_inline_images must see $session_id in its closure ──
$up = wp_upload_dir();
$dir = rtrim($up['basedir'], '/\\') . '/lisun-chat/probe-review11/';
if (!is_dir($dir)) mkdir($dir, 0755, true);
$file = $dir . 'probe-inline-' . time() . '.png';
copy(rtrim($up['basedir'], '/\\') . '/lisun-chat/pi-location-invoice.png', $file);
$url = rtrim($up['baseurl'], '/') . '/lisun-chat/probe-review11/' . basename($file);
$sid_inline = wp_generate_uuid4();
set_transient('lisun_uploads_' . md5($sid_inline), [$url => time()], HOUR_IN_SECONDS);
$rm_class = 'Reflection' . 'Method';
$rm = new $rm_class('LISUN_Online_Chat_Email', 'prepare_inline_images');
if (PHP_VERSION_ID < 80100) $rm->setAccessible(true);
$res = $rm->invoke(null, '<img src="' . esc_url($url) . '">', $sid_inline);
$embeds = is_array($res) ? ($res[1] ?? []) : [];
check('owned session image embeds as CID inline image', is_array($res) && strpos($res[0], 'cid:') !== false && count($embeds) === 1,
    is_array($res) ? ('embeds=' . count($embeds)) : 'not array');
if ($embeds) check('embed path matches the upload', realpath($embeds[0]['path'] ?? '') === realpath($file));
$res2 = $rm->invoke(null, '<img src="' . esc_url($url) . '">', 'some-other-session');
check('image is not embedded for a different session', is_array($res2) && count($res2[1] ?? []) === 0);
delete_transient('lisun_uploads_' . md5($sid_inline));
@unlink($file); @rmdir($dir);

// ── B. flush_unsent_leads must select handoff_pending even when email_sent=1 ──
$sid = wp_generate_uuid4();
$old = '2020-01-01 00:00:00';
$t_s = $wpdb->prefix . 'lisun_sessions';
$t_m = $wpdb->prefix . 'lisun_messages';
$t_p = $wpdb->prefix . 'lisun_profiles';
$t_c = $wpdb->prefix . 'lisun_pi_checks';
$state = ['verified' => 1, 'pi_number' => 'PILS111111', 'order_id' => '11',
    'order' => ['code' => 'PILS111111', 'items' => [['code' => 'AA-12', 'name' => 'Probe', 'quantity' => 1]]],
    'checked_at' => gmdate('Y-m-d H:i:s'), 'flow' => ['stage' => 'handoff_pending', 'handoff_at_ms' => round(microtime(true) * 1000)]];
try {
    $wpdb->insert($t_s, ['id' => $sid, 'created_at' => $old, 'last_access' => $old, 'source' => 'chat']);
    $wpdb->insert($t_m, ['session_id' => $sid, 'role' => 'user', 'content' => 'probe handoff pending', 'created_at' => $old]);
    $wpdb->insert($t_p, ['session_id' => $sid, 'email_sent' => 1, 'email_sent_at' => $old, 'email_msg_count' => 1,
        'consultation_type' => 'after_sale', 'first_seen' => $old, 'last_seen' => $old]);
    $wpdb->insert($t_c, ['session_id' => $sid, 'pi_number' => 'PILS111111', 'order_id' => '11',
        'data' => wp_json_encode($state), 'verified_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
    $cond = "pc.session_id IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(pc.data, '$.flow.stage')) = 'handoff_pending'";
    $sel = $wpdb->get_row($wpdb->prepare(
        "SELECT s.id, COUNT(m.id) AS msg_cnt, MAX(m.created_at) AS last_msg,
                MAX(CASE WHEN {$cond} THEN 1 ELSE 0 END) AS handoff_pending
         FROM {$t_s} s INNER JOIN {$t_m} m ON m.session_id = s.id
         LEFT JOIN {$t_p} p ON p.session_id = s.id LEFT JOIN {$t_c} pc ON pc.session_id = s.id
         WHERE s.source = 'chat' AND (((p.email_sent = 0 OR p.email_sent IS NULL) OR ({$cond}))) AND s.id = %s
         GROUP BY s.id", $sid), ARRAY_A);
    check('SQL selects handoff_pending even when email_sent=1', !empty($sel) && (int) $sel['handoff_pending'] === 1,
        $wpdb->last_error ?: '');
    $to = get_option('lisun_online_email_recipient_aftersale', '') ?: get_option('lisun_online_email_recipient_to', '');
    echo "  (flush recipient: {$to})\n";
    if (stripos($to, 'qq.com') === false) {
        check('flush recipient is the QQ test address (skipping send)', false, $to);
    } else {
        $sent = LISUN_Online_Chat_Email::flush_unsent_leads(1);
        check('flush_unsent_leads delivered the pending handoff (QQ recipient)', $sent === 1, "sent={$sent}");
        $st = LISUN_Online_Chat_After_Sale::get_state($sid);
        check('state promoted to handoff after background delivery', ($st['flow']['stage'] ?? '') === 'handoff', $st['flow']['stage'] ?? 'none');
        $p2 = LISUN_Online_Chat_Session::get_profile($sid);
        check('profile emailSent true after flush', !empty($p2['emailSent']));
        $sel2 = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t_c} WHERE session_id=%s AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.flow.stage'))='handoff_pending'", $sid));
        check('no longer handoff_pending (will not resend every cron)', (int) $sel2 === 0);
    }
} finally {
    foreach ([$t_c, $t_m, $t_p] as $t) $wpdb->delete($t, ['session_id' => $sid]);
    $wpdb->delete($t_s, ['id' => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
