<?php
// One-off after-sales setup on demo1: store ERP connection settings + create schema.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';

$user = getenv('ERP_USER');
$pass = getenv('ERP_PASS');
$url  = getenv('ERP_URL') ?: 'http://lisungroup.3322.org:6060';

if ($user !== false && $user !== '') update_option('lisun_online_erp_user', $user, false);
if ($pass !== false && $pass !== '') update_option('lisun_online_erp_pass', $pass, false);
update_option('lisun_online_erp_url', $url, false);

LISUN_Online_Chat_After_Sale::ensure_schema();

global $wpdb;
$t1 = $wpdb->prefix . 'lisun_pi_checks';
$t2 = $wpdb->prefix . 'lisun_manual_chunks';
printf("erp_user=%s erp_url=%s\n", get_option('lisun_online_erp_user'), get_option('lisun_online_erp_url'));
printf("pi_checks table: %s\n", $wpdb->get_var("SHOW TABLES LIKE '{$t1}'") ? 'OK' : 'MISSING');
printf("manual_chunks table: %s\n", $wpdb->get_var("SHOW TABLES LIKE '{$t2}'") ? 'OK' : 'MISSING');
