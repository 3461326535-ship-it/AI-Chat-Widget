<?php
// Review round 12: mark_handoff_delivered must work after the 24h PI-verification TTL expires.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$sid = wp_generate_uuid4();
$t = LISUN_Online_Chat_After_Sale::table();
$old_checked = gmdate('Y-m-d H:i:s', time() - 48 * HOUR_IN_SECONDS);
$state = ['verified' => 1, 'pi_number' => 'PILS111111', 'order_id' => '11',
    'order' => ['code' => 'PILS111111', 'items' => [['code' => 'AA-12', 'name' => 'Probe', 'quantity' => 1]]],
    'checked_at' => $old_checked, 'flow' => ['stage' => 'handoff_pending', 'handoff_at_ms' => round(microtime(true) * 1000)]];
try {
    $wpdb->insert($t, ['session_id' => $sid, 'pi_number' => 'PILS111111', 'order_id' => '11',
        'data' => wp_json_encode($state), 'verified_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
    check('verification is expired: get_state returns null', LISUN_Online_Chat_After_Sale::get_state($sid) === null);
    LISUN_Online_Chat_After_Sale::mark_handoff_delivered($sid);
    $raw = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT data FROM {$t} WHERE session_id=%s", $sid)), true);
    check('mark_handoff_delivered updates stage on an expired verification',
        ($raw['flow']['stage'] ?? '') === 'handoff', $raw['flow']['stage'] ?? 'none');
    check('checked_at expiry is left untouched', ($raw['checked_at'] ?? '') === $old_checked);
    LISUN_Online_Chat_After_Sale::mark_handoff_delivered($sid);
    $raw2 = json_decode((string) $wpdb->get_var($wpdb->prepare("SELECT data FROM {$t} WHERE session_id=%s", $sid)), true);
    check('idempotent: stage stays handoff', ($raw2['flow']['stage'] ?? '') === 'handoff');
} finally {
    $wpdb->delete($t, ['session_id' => $sid]);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
