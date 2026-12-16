<?php
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$rows = $wpdb->get_results("SELECT option_name, LENGTH(option_value) AS len FROM {$wpdb->options} WHERE option_name LIKE '%cloudflare%' OR option_name LIKE '%cloud_flare%' OR option_name LIKE '%rocket_cloud%' OR option_name LIKE 'cf_%' OR option_name LIKE '%cflare%'");
foreach ($rows as $r) echo $r->option_name . ' len=' . $r->len . "\n";
$dirs = glob('/www/wwwroot/demo1.lisungroup.com/wp-content/plugins/*');
foreach ($dirs as $d) if (stripos(basename($d), 'cloud') !== false || stripos(basename($d), 'flare') !== false) echo "plugin " . basename($d) . "\n";
