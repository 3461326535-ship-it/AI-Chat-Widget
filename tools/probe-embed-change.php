<?php
// Review round 2: a changed/lost vector is queued and the async worker embeds it.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$t = $wpdb->prefix . 'lisun_manual_chunks';
$mid = 24097;
$row = $wpdb->get_row("SELECT id, content_hash, embedding_bin FROM {$t} WHERE manual_id={$mid} ORDER BY id LIMIT 1", ARRAY_A);
if (!$row) { echo "no row\n"; exit(1); }
$wpdb->update($t, ['embedding_bin' => null], ['id' => $row['id']]);
LISUN_Online_Chat_Manual_Index::index_manual($mid);
$scheduled = (bool) wp_next_scheduled('lisun_manual_embed_cron');
check('changed/missing vector schedules background embed cron', $scheduled);
$pending = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE manual_id={$mid} AND embedding_bin IS NULL");
echo "pending after reindex={$pending}\n";
check('exactly one chunk pending', $pending === 1);
LISUN_Online_Chat_Manual_Index::cron_embed_pending();
$left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE manual_id={$mid} AND embedding_bin IS NULL");
echo "pending after cron={$left}\n";
check('cron worker embedded the pending chunk', $left === 0);
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
