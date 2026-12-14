<?php
// Standalone, using the real session save and consent checks.
require_once dirname(__DIR__) . '/includes/class-session.php';
require_once dirname(__DIR__) . '/includes/class-attribution.php';
define('ARRAY_A', 'ARRAY_A');
function get_option($key, $default) { return $GLOBALS['policy'] ?? $default; }
function apply_filters($key, $default) { return $default; }
function wp_unslash($v) { return $v; }
function current_time($format) { return '2026-12-14 10:00:00'; }
if (!function_exists('mb_substr')) {
    function mb_substr($v, $offset, $limit) { return substr($v, $offset, $limit); }
}
function expect_site($condition) {
    if (!$condition) throw new RuntimeException('Unexpected site or optional tracking data');
}
$wpdb = new class {
    public $prefix = 'wp_', $rows = [];
    function prepare($sql, ...$args) { return $args; }
    function get_row($args) { return $this->rows[$args[0]] ?? null; }
    function get_var($args) { return isset($this->rows[$args[0]]) ? 1 : 0; }
    function insert($table, $data) { $this->rows[$data['session_id']] = $data; }
    function update($table, $data, $where) {
        $id = $where['session_id'];
        $this->rows[$id] = array_merge($this->rows[$id], $data);
    }
    function query($args) {
        [$host, $id] = $args;
        expect_site(empty($this->rows[$id]['site_host']));
        $this->rows[$id]['site_host'] = $host;
    }
};
$session = LISUN_Online_Chat_Session::class;
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$_SERVER['HTTP_USER_AGENT'] = 'must not be recorded';
foreach (['zaraz','off','manual','wp'] as $mode) {
    $policy = ['mode' => $mode];
    foreach (['widget','form'] as $flow) {
        $sid = $mode . $flow;
        $_SERVER['HTTP_HOST'] = 'ru.lisungroup.com';
        if ($flow === 'form') $session::save_profile($sid, ['name'=>'Test']);
        $session::capture_tracking_data($sid);
        if ($flow === 'widget') {
            expect_site(!isset($wpdb->rows[$sid]));
            $session::save_profile($sid, ['name'=>'Test']);
        }
        $_SERVER['HTTP_HOST'] = 'www.lisungroup.com';
        $session::capture_tracking_data($sid);
        $session::save_profile($sid, ['name'=>'Updated']);
        $row = $wpdb->rows[$sid];
        expect_site($row['site_host'] === 'ru.lisungroup.com');
        foreach (['ip_address','user_agent','page_visits','landing_url','utm_source','lead_attribution'] as $field) {
            expect_site(empty($row[$field]));
        }
    }
}
echo "Site capture without tracking passed\n";
