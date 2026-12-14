<?php
// Standalone regression using a fake wpdb. No outbound requests.
require_once dirname(__DIR__) . '/includes/class-attribution.php';
define('DAY_IN_SECONDS', 86400);
function absint($v) { return abs((int)$v); }
function wp_json_encode($v) { return json_encode($v); }
function wp_generate_uuid4() { return 'test-uuid'; }
function apply_filters($name, $default) { return $default; }
function wp_unslash($v) { return $v; }
function esc_url_raw($v) { return $v; }
function sanitize_text_field($v) { return trim(strip_tags($v)); }
if (!function_exists('mb_substr')) {
    function mb_substr($v, $start, $len) { return substr($v, $start, $len); }
}
function verify($v) { if (!$v) throw new RuntimeException('Failed assertion'); }
$wpdb = new class {
    public $prefix = 'test_', $row = null;
    function prepare($sql, ...$args) { return $args; }
    function get_var($args) { return $this->row; }
    function query($args) {
        if ($this->row !== ($args[2] ?? null)) return 0;
        $this->row = $args[0];
        return 1;
    }
};
$hit = ['url'=>'https://test.example/product?token=private','ts'=>time()*1000,
    'ids'=>['gclid'=>'test','gbraid'=>'invalid space'],'utm'=>['utm_term'=>'A+B']];
$_COOKIE['lisun_landing'] = json_encode(['first'=>$hit,'last'=>'first','paid'=>'last']);
$_COOKIE['lisun_visits'] = json_encode([$hit,'malformed']);
$a = LISUN_Lead_Attribution::class;
verify(!$a::touches() && !$a::visits());
$_COOKIE['cf_consent'] = '{"Encx":false,"uzbE":true}';
$a::record('sid','wpforms',[['name'=>'gclid','value'=>'forbidden']],123,[]);
verify($wpdb->row === null && !$a::touches() && count($a::visits()) === 1);
$_COOKIE['cf_consent'] = '{"Encx":true,"uzbE":false}';
verify(!$a::visits() && !empty($a::touches()));
$_COOKIE['cf_consent'] = '{"Encx":true,"uzbE":true}';
verify(count($a::visits()) === 1);
verify($a::visits()[0]['url'] === 'https://test.example/product');
verify($a::touches()['paid']['ids'] === ['gclid'=>'test']);
verify($a::touches()['last']['utm']['utm_term'] === 'A+B');
$a::record('sid', 'chat');
unset($_COOKIE['lisun_landing'], $_COOKIE['lisun_visits']);
$a::record('sid', 'wpforms', [['name'=>'GCLID','value'=>'wp-click']], 123, ['id'=>9600]);
$a::record('sid', 'wpforms', [], 123, ['id'=>9600]);
$data = $a::load('sid');
verify($data['via'] === 'chat');
verify($data['entries'][123]['ids']['gclid'] === 'wp-click');
verify($data['touches']['first']['ids']['gclid'] === 'test');
verify($a::channel($data['touches']['last']) === 'Google Ads');
echo "attribution tests passed\n";

function get_option($key, $default) { return $GLOBALS['policy'] ?? $default; }
verify($a::policy()['mode'] === 'zaraz');
$policy = ['mode'=>'manual'];
verify(!$a::enabled() && !$a::enabled('analytics'));
$policy['ads'] = '1';
verify($a::enabled() && !$a::enabled('analytics'));
$policy = ['mode'=>'manual','analytics'=>'1'];
verify(!$a::enabled() && $a::enabled('analytics'));
$policy = ['mode'=>'off','analytics'=>'1','ads'=>'1'];
verify(!$a::enabled() && !$a::enabled('analytics'));
$policy = ['mode'=>'wp'];
verify(!$a::enabled() && !$a::enabled('analytics'));
$policy = ['mode'=>'zaraz','cookie'=>'custom','ads_id'=>'A','analytics_id'=>'B'];
$_COOKIE['custom'] = '{"A":false,"B":true}';
verify(!$a::enabled() && $a::enabled('analytics'));
$policy['ads_id'] = 'B';
verify($a::policy()['mode'] === 'off');
verify($a::sanitize_policy(['mode'=>'bad'])['mode'] === 'off');
echo "server mode tests passed\n";
