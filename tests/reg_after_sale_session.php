<?php
// Offline test: real session handler, cached ERP responses and an in-memory DB.
require_once dirname(__DIR__) . '/includes/class-after-sale.php';
require_once dirname(__DIR__) . '/includes/class-erp.php';
define('ARRAY_A', 'ARRAY_A');
define('LISUN_ONLINE_CHAT_DIR', dirname(__DIR__) . '/');
function get_option($key, $default = '') { return 'mock'; }
function current_time($type) { return gmdate('Y-m-d H:i:s'); }
function wp_json_encode($v) { return json_encode($v); }
function get_transient($key) { return $GLOBALS['lookup']; }
function verify_step($value, $name) {
    if (!$value) throw new RuntimeException($name);
    echo "OK $name\n";
}
$wpdb = new class {
    public $prefix = 'test_', $row = null;
    function prepare($sql, ...$args) { return $args; }
    function get_row($args) { return $this->row; }
    function replace($table, $data) { $this->row = $data; return 1; }
    function delete($table, $where) { $this->row = null; return 1; }
    function update($table, $data, $where) {
        if ($this->row['pi_number'] !== $where['pi_number']) return 0;
        $this->row = array_merge($this->row, $data);
        return 1;
    }
};
class LISUN_Online_Chat_Manual_Index {
    public static $searched;
    static function search($q, $codes, $limit) { self::$searched = $codes; return []; }
    static function outline($codes, $limit) { return []; }
}
$as = LISUN_Online_Chat_After_Sale::class;
$erp = LISUN_Online_Chat_ERP::class;
$profile = [];
function turn($text) {
    global $as, $profile;
    return $as::handle('test', $text, $profile, 'after_sale');
}
$valid = ['ok'=>true, 'found'=>true, 'order'=>[
    'code'=>'PILS111111','id'=>'1','shipped'=>true,'contract_date'=>'2020-01-01',
    'items'=>[['code'=>'AA-1','name'=>'First','quantity'=>1],['code'=>'AA-12','name'=>'Second','quantity'=>1]]
]];
$lookup = $valid;
$reply = turn('PILS111111');
verify_step(stripos($reply['response'], 'warranty') === false, 'no warranty date in customer reply');
verify_step(stripos($as::prompt_block($profile), '24-month') === false && stripos($as::prompt_block($profile), 'Never mention warranty') !== false, 'prompt drops warranty dates and forbids warranty talk');
verify_step(is_array(turn('Help')), 'ask which device');
$sel = turn('2');
verify_step(is_array($sel) && stripos($sel['response'], "What's it doing") !== false, 'choose second item → short ack + ask symptom');
$conf = turn('It does not start');
verify_step(is_array($conf) && $as::get_state('test')['flow']['stage'] === 'confirm', 'symptom → confirmation question (not an answer)');
$as::manual_context($profile, 'It does not start');
verify_step(LISUN_Online_Chat_Manual_Index::$searched === ['AA-12'], 'only selected manual');
verify_step(is_array(turn('9')), 'invalid choice does not retrieve previous device');
verify_step(is_array(turn('What is my PI number?')) && $as::get_state('test')['flow']['stage'] === 'confirm', 'unclear reply stays in confirm');
verify_step(is_array(turn('AA-12')) && $as::get_state('test')['selected_product_code'] === 'AA-12', 'same device by name → ack');
verify_step(is_array(turn('AA-1')) && $as::get_state('test')['selected_product_code'] === 'AA-1', 'switch device → ack');
foreach ([['ok'=>true,'found'=>false], ['ok'=>false,'error'=>'unavailable'], ['ok'=>true,'found'=>true,'order'=>['items'=>[]]]] as $failure) {
    $lookup = $failure;
    verify_step(is_array(turn('PILS222222')) && !$as::get_state('test'), 'failed replacement clears selection');
    verify_step(is_array(turn('Warranty?')) && empty($profile['piData']), 'no silent fallback');
    $lookup = $valid;
    turn('PILS111111');
}
$data = json_decode($wpdb->row['data'], true);
$data['warranty']['state'] = 'active';
$wpdb->row['data'] = json_encode($data);
verify_step($as::get_state('test')['warranty']['state'] === 'expired', 'recompute warranty');
$data['checked_at'] = gmdate('Y-m-d H:i:s', time() - 86401);
$wpdb->row['data'] = json_encode($data);
verify_step(!$as::get_state('test') && is_array(turn('Help')), 'expired verification');
verify_step($erp::decode_items('{root:[]}') === [], 'real empty list');
foreach (['', 'not JSON', '{"root":{}}', '{"root":[[]]}','{"root":[[{"columnName":"code","columnValues":[{}]}]]}'] as $bad) {
    verify_step($erp::decode_items($bad) === null, 'malformed response');
}
$items = $erp::decode_items('{root:[[{"columnName":"code","columnValues":["AA-1"]}]]}');
verify_step($items[0]['code'] === 'AA-1', 'valid ERP row');

// Run the actual image branch without any catalogue matcher or network calls.
require_once dirname(__DIR__) . '/includes/class-engine.php';
class LISUN_Online_Chat_LLM_Failover {
    public function has_providers() { return true; }
    public function generate($prompt, $messages, $images) {
        verify_step($images === ['sample.jpg'], 'uploaded image reaches vision provider');
        verify_step(strpos($prompt, 'image_match') === false, 'no global catalogue image context');
        throw new LogicException('intercepted');
    }
}
turn('PILS111111');
turn('2');
try {
    LISUN_Online_Chat_Engine::generate_response('See attached', [], '', 'after_sale', ['sample.jpg'], [], $profile);
    throw new RuntimeException('Did not reach mocked provider');
} catch (LogicException $e) {
    if ($e->getMessage() !== 'intercepted') throw $e;
}
