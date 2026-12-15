<?php
// Review round 2 verification: migration v4, new column, manual embedding reuse, cron hook.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }

check('migration transient v4 set', (bool) get_transient('lisun_online_columns_verified_v4'));
$pcols = $wpdb->get_col("DESCRIBE {$wpdb->prefix}lisun_profiles");
check('email_last_user_msg_id column exists', in_array('email_last_user_msg_id', $pcols));
check('manual embed cron hook registered', has_action('lisun_manual_embed_cron') !== false);

// Manual vector reuse: re-index a fully embedded manual; embeddings must survive.
$t = $wpdb->prefix . 'lisun_manual_chunks';
$mid = (int) $wpdb->get_var("SELECT manual_id FROM {$t} GROUP BY manual_id HAVING COUNT(*)>0 AND SUM(embedding_bin IS NOT NULL)=COUNT(*) ORDER BY COUNT(*) ASC LIMIT 1");
echo "manual_id={$mid}\n";
if ($mid) {
    $before = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE manual_id=%d AND embedding_bin IS NOT NULL", $mid));
    $beforeTotal = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE manual_id=%d", $mid));
    $n = LISUN_Online_Chat_Manual_Index::index_manual($mid);
    $after = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE manual_id=%d AND embedding_bin IS NOT NULL", $mid));
    $afterTotal = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE manual_id=%d", $mid));
    echo "before={$before}/{$beforeTotal} after={$after}/{$afterTotal} chunks_written={$n}\n";
    check('unchanged manual keeps all embeddings after re-index', $after === $afterTotal && $after === $before && $afterTotal === $beforeTotal);
    check('no embedding cron pending after clean re-index', !wp_next_scheduled('lisun_manual_embed_cron'));
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
