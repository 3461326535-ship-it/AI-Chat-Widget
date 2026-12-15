<?php
// Review P1: the new schema revision must invalidate the old migration transient.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
echo 'old transient: ' . (get_transient('lisun_online_columns_verified_attribution') ? 'yes' : 'no') . "\n";
echo 'new transient: ' . (get_transient('lisun_online_columns_verified_v3') ? 'yes' : 'no') . "\n";
$cols = $wpdb->get_col("DESCRIBE {$wpdb->prefix}lisun_messages");
echo 'bubbles column: ' . (in_array('bubbles', $cols) ? 'yes' : 'no') . "\n";
$pcols = $wpdb->get_col("DESCRIBE {$wpdb->prefix}lisun_profiles");
echo 'customer_email_opened column: ' . (in_array('customer_email_opened', $pcols) ? 'yes' : 'no') . "\n";
echo "hooks: init ensure_columns = " . (has_action('init', 'lisun_online_chat_ensure_columns') ? 'yes' : 'no') . "\n";
