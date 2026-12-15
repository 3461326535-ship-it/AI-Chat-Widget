<?php
// demo1: lead_id column migration + backfill + search + display checks.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';

global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}
$t = $wpdb->prefix . 'lisun_profiles';

echo "[1] migration\n";
delete_transient('lisun_online_columns_verified_attribution');
lisun_online_chat_ensure_columns();
$cols = $wpdb->get_col("SHOW COLUMNS FROM {$t} LIKE 'lead_id'");
check('lead_id column exists', !empty($cols));
$total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}");
$missing = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE lead_id IS NULL OR lead_id = ''");
$distinct = (int) $wpdb->get_var("SELECT COUNT(DISTINCT lead_id) FROM {$t}");
check('all profiles have lead_id', $missing === 0, "missing={$missing}");
check('lead_ids distinct', $distinct === $total, "distinct={$distinct} total={$total}");

echo "\n[2] the lead 06c89ff7… maps to its profile\n";
$row = $wpdb->get_row("SELECT session_id, lead_id, name FROM {$t} WHERE lead_id='06c89ff7-8d3f-46fe-90f1-98d174e63af2'", ARRAY_A);
check('found by lead_id', is_array($row) && ($row['session_id'] ?? '') === '90c57256-1b91-4dab-b0d7-16623e4de38b', json_encode($row));
check('name is lili wu', ($row['name'] ?? '') === 'lili wu');

echo "\n[3] list search by lead id\n";
$res = LISUN_Online_Chat_Session::get_all_leads(1, 20, ['search' => '06c89ff7-8d3f-46fe-90f1-98d174e63af2']);
$hit = $res['items'][0] ?? [];
check('search returns the lead', ($hit['session_id'] ?? '') === '90c57256-1b91-4dab-b0d7-16623e4de38b', (string) ($res['total'] ?? ''));
check('item carries lead_id', ($hit['lead_id'] ?? '') === '06c89ff7-8d3f-46fe-90f1-98d174e63af2');
$res2 = LISUN_Online_Chat_Session::get_all_leads(1, 20, ['search' => '06c89ff7']);
check('partial lead id works', ($res2['items'][0]['session_id'] ?? '') === '90c57256-1b91-4dab-b0d7-16623e4de38b');

echo "\n[4] profile detail carries leadId\n";
$p = LISUN_Online_Chat_Session::get_profile('90c57256-1b91-4dab-b0d7-16623e4de38b');
check('profile leadId equals lead id', ($p['leadId'] ?? '') === '06c89ff7-8d3f-46fe-90f1-98d174e63af2');

echo "\n[5] old lead value preserved for existing attribution row\n";
$attr = json_decode((string) $wpdb->get_var("SELECT lead_attribution FROM {$t} WHERE session_id='90c57256-1b91-4dab-b0d7-16623e4de38b'"), true);
check('json lead == column lead', ($attr['lead'] ?? '') === ($row['lead_id'] ?? ''));

echo "\n[6] new profile gets a lead_id automatically\n";
$probe = 'probe-lid-' . substr(md5((string) microtime(true)), 0, 8);
$wpdb->insert($wpdb->prefix . 'lisun_sessions', ['id' => $probe, 'created_at' => current_time('mysql'), 'last_access' => current_time('mysql'), 'source' => 'chat']);
LISUN_Online_Chat_Session::save_profile($probe, ['name' => 'Probe Lead']);
$newlid = $wpdb->get_var($wpdb->prepare("SELECT lead_id FROM {$t} WHERE session_id=%s", $probe));
check('new lead_id generated', is_string($newlid) && strlen($newlid) === 36, (string) $newlid);
check('new lead_id != session_id', $newlid !== $probe);
// cleanup
$wpdb->delete($wpdb->prefix . 'lisun_profiles', ['session_id' => $probe]);
$wpdb->delete($wpdb->prefix . 'lisun_sessions', ['id' => $probe]);

echo "\n[7] attribution data still intact after migration\n";
$cnt = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE lead_attribution IS NOT NULL AND lead_attribution <> ''");
check('attribution rows intact', $cnt > 0, (string) $cnt);

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
