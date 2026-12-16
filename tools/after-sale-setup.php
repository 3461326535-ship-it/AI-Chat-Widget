<?php
// One-off after-sales schema setup on demo1.
//
// ERP connection settings (URL / user / password) live in the admin settings page:
//   聊天插件 → 对话策略 → 「ERP 售后验证」
// This script only creates the tables; it no longer carries any ERP address.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';

LISUN_Online_Chat_After_Sale::ensure_schema();

global $wpdb;
$t1 = $wpdb->prefix . 'lisun_pi_checks';
$t2 = $wpdb->prefix . 'lisun_manual_chunks';
printf("erp configured: %s\n", LISUN_Online_Chat_ERP::is_configured() ? 'yes' : 'no');
printf("pi_checks table: %s\n", $wpdb->get_var("SHOW TABLES LIKE '{$t1}'") ? 'OK' : 'MISSING');
printf("manual_chunks table: %s\n", $wpdb->get_var("SHOW TABLES LIKE '{$t2}'") ? 'OK' : 'MISSING');
