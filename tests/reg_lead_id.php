<?php
/**
 * 线索 ID 是独立于会话 ID 的正式字段：建 profile 时生成，更新不清掉。
 */
require_once dirname(__DIR__) . '/includes/class-session.php';
define('ARRAY_A', 'ARRAY_A');
$GLOBALS['uu_n'] = 0;
function get_option($k, $d = '') { return $d; }
function current_time($f) { return '2026-12-15 11:00:00'; }
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4() { $GLOBALS['uu_n']++; return '00000000-0000-4000-8000-00000000000' . $GLOBALS['uu_n']; }
}
$wpdb = new class {
    public $prefix = 'wp_', $rows = [];
    function prepare($sql, ...$args) { return $args; }
    function get_var($args) { return isset($this->rows[$args[0]]) ? 1 : 0; }
    function insert($table, $data) { $this->rows[$data['session_id']] = $data; }
    function update($table, $data, $where) { $this->rows[$where['session_id']] = array_merge($this->rows[$where['session_id']], $data); }
};
$S = LISUN_Online_Chat_Session::class;
$fail = 0;
function check($l, $ok, $d = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $l, $d !== '' ? " — {$d}" : ''); }

echo "[1] new profile gets its own lead_id\n";
$S::save_profile('sess-a', ['name' => 'A']);
$lid = $wpdb->rows['sess-a']['lead_id'] ?? '';
check('lead_id generated on insert', $lid !== '', $lid);
check('lead_id != session_id', $lid !== 'sess-a' && strpos($lid, '0000') === 0);
$count = count($wpdb->rows);

echo "\n[2] profile update (without leadId) keeps the lead_id\n";
$S::save_profile('sess-a', ['name' => 'A updated']);
check('same lead_id after update', ($wpdb->rows['sess-a']['lead_id'] ?? '') === $lid);
check('name actually updated', ($wpdb->rows['sess-a']['name'] ?? '') === 'A updated');
check('no extra row', count($wpdb->rows) === $count);

echo "\n[3] different session → different lead_id\n";
$S::save_profile('sess-b', ['name' => 'B']);
check('unique per lead', ($wpdb->rows['sess-b']['lead_id'] ?? '') !== $lid, $wpdb->rows['sess-b']['lead_id'] ?? '');

echo "\n[4] lead_id column is searchable in the lead SQL\n";
$src = file_get_contents(dirname(__DIR__) . '/includes/class-session.php');
check('search WHERE includes lead_id', strpos($src, 'p.phone LIKE %s OR p.lead_id LIKE %s') !== false);
check('SELECT includes p.lead_id', strpos($src, "p.lead_id,\n            p.name") !== false);

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
