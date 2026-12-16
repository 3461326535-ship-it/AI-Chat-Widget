<?php
// Build the manual chunk index used by after-sales answers (demo1 CLI).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';

$limit = isset($argv[1]) ? (int) $argv[1] : 0;
global $wpdb;
$t = LISUN_Online_Chat_Manual_Index::table();

if (($argv[1] ?? '') === 'stats') {
    printf("chunks=%d manuals=%d\n",
        (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}"),
        (int) $wpdb->get_var("SELECT COUNT(DISTINCT manual_id) FROM {$t}"));
    exit(0);
}

$t0 = microtime(true);
$r = LISUN_Online_Chat_Manual_Index::index_all($limit);
printf("indexed manuals=%d chunks=%d in %.1fs\n", $r['manuals'], $r['chunks'], microtime(true) - $t0);
printf("total rows=%d distinct manuals=%d\n",
    (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}"),
    (int) $wpdb->get_var("SELECT COUNT(DISTINCT manual_id) FROM {$t}"));
printf("avg chunk length=%d max=%d\n",
    (int) $wpdb->get_var("SELECT AVG(CHAR_LENGTH(content)) FROM {$t}"),
    (int) $wpdb->get_var("SELECT MAX(CHAR_LENGTH(content)) FROM {$t}"));
