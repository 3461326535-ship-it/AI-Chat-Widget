<?php
// Read-only: dump the after-sale state + a few options for the latest lead.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$sid = $argv[1] ?? '';
if ($sid === '') { echo "usage: inspect-state.php <sid>\n"; exit(1); }
$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}lisun_pi_checks WHERE session_id=%s", $sid), ARRAY_A);
if (!$row) { echo "no pi_checks row\n"; } else {
    $data = json_decode($row['data'], true);
    echo "PI={$row['pi_number']} updated={$row['updated_at']}\n";
    echo "flow: " . json_encode($data['flow'] ?? null, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    echo "selected=" . ($data['selected_product_code'] ?? '') . "\n";
    echo "order code=" . ($data['order']['code'] ?? '') . " items=" . count($data['order']['items'] ?? []) . "\n";
    echo "checked_at=" . ($data['checked_at'] ?? '') . "\n";
}
$p = $wpdb->get_row($wpdb->prepare("SELECT session_id,name,email,consultation_type,email_sent,email_msg_count,email_last_user_msg_id,customer_email_sent FROM {$wpdb->prefix}lisun_profiles WHERE session_id=%s", $sid), ARRAY_A);
echo "profile: " . json_encode($p, JSON_UNESCAPED_UNICODE) . "\n";
foreach (['lisun_online_widget_nudge_msg','lisun_online_widget_close_msg','lisun_online_chunk_delay_base','lisun_online_chunk_delay_per_char','lisun_online_chunk_delay_max','lisun_online_message_buffer_ms','lisun_online_aftersale_greeting'] as $o) {
    echo "option {$o} = " . var_export(get_option($o), true) . "\n";
}
