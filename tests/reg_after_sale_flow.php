<?php
// After-sale state machine (v1): describe → confirm → guide → handoff.
require_once dirname(__DIR__) . '/includes/class-after-sale.php';
require_once dirname(__DIR__) . '/includes/class-erp.php';
require_once dirname(__DIR__) . '/includes/class-after-sale-tool-loop.php';
require_once dirname(__DIR__) . '/includes/class-nl-judge.php';
require_once __DIR__ . '/_reflect.php';
$GLOBALS['judge_labels'] = [
    'manual_reply_without_evidence' => 'clarification',
    'after_sale_reply_with_nonmanual_evidence' => 'supported',
    'unverified_pi_answer' => 'ok',
    'security_review' => 'safe',
    'acknowledgement' => 'substantive',
    'confirmation' => 'not_affirmative',
    'flow_status' => 'unclear',
    'form_description' => 'description',
    'contact_promise' => 'does_not_promise',
    'trivial_query' => 'substantive',
    'profile_inquiry' => 'not_profile',
];
LISUN_Chat_NL_Judge::$classifier = static function ($task, $text, $context) {
    if ($task === 'device_choice') {
        $t = strtolower((string) $text);
        if (str_contains($t, 'second one')) return ['code' => 'AA-12'];
        if (str_contains($t, 'first one')) return ['code' => 'AA-1'];
        return ['code' => null];
    }
    if (!empty($GLOBALS['judge_sequences'][$task])) {
        return ['label' => array_shift($GLOBALS['judge_sequences'][$task])];
    }
    return ['label' => $GLOBALS['judge_labels'][$task] ?? 'uncertain'];
};
function judge_label($label, $task = 'manual_reply_without_evidence') {
    $GLOBALS['judge_labels'][$task] = $label;
}
function judge_sequence($task, array $labels) {
    $GLOBALS['judge_sequences'][$task] = $labels;
}
define('ARRAY_A', 'ARRAY_A');
define('LISUN_ONLINE_CHAT_DIR', dirname(__DIR__) . '/');
$GLOBALS['as_options'] = [
    'lisun_online_erp_url' => 'mock',
    'lisun_online_erp_user' => 'mock',
    'lisun_online_erp_pass' => 'mock',
];
function get_option($key, $default = '') {
    return array_key_exists($key, $GLOBALS['as_options']) ? $GLOBALS['as_options'][$key] : $default;
}
function current_time($type) { return gmdate('Y-m-d H:i:s'); }
function wp_json_encode($v) { return json_encode($v); }
function get_transient($key) { $GLOBALS['get_transient_calls'] = ($GLOBALS['get_transient_calls'] ?? 0) + 1; return $GLOBALS['lookup']; }
function esc_attr($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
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
        if (($this->row['pi_number'] ?? null) !== ($where['pi_number'] ?? null)) return 0;
        $this->row = array_merge($this->row, $data);
        return 1;
    }
};
class LISUN_Online_Chat_Manual_Index {
    public static $hits = [], $software = [], $searchCount = 0, $hitsOnce = false;
    static function search($q, $codes, $limit) {
        self::$searchCount++;
        if (self::$hitsOnce && self::$searchCount > 1) return [];
        return self::$hits;
    }
    static function outline($codes, $limit) { return []; }
    static function software_links($codes) { return self::$software; }
}
class LISUN_Online_Chat_LLM_Failover {
    public static $lastImages = [], $lastUser = '';
    public static $plan = [], $calls = 0;
    public static $toolTurns = [], $lastToolMessages = [], $lastToolPrompt = '', $lastToolDefinitions = [];
    public function has_tool_providers() { return !empty(self::$toolTurns); }
    public function generate_tool_turn($system, $messages, $tools, $images = []) {
        self::$lastToolMessages = $messages;
        self::$lastToolPrompt = $system;
        self::$lastToolDefinitions = $tools;
        if (empty(self::$toolTurns)) return null;
        return array_shift(self::$toolTurns);
    }
    public function generate_plan($system, $messages, $images) {
        self::$calls++;
        self::$lastUser = $messages[0]['content'];
        return ['response' => json_encode(self::$plan)];
    }
    public function has_providers() { return true; }
    public function generate($system, $messages, $images = []) {
        self::$lastImages = $images;
        self::$lastUser = (string) ($messages[0]['content'] ?? '');
        $u = strtolower(self::$lastUser);
        $lp = strpos($u, "customer's latest message:");
        $latest = $lp === false ? $u : substr($u, $lp);
        $rp = strpos($u, 'customer replied:');
        $reply = $rp === false ? $u : substr($u, strrpos($u, 'customer replied:'));
        if (strpos($system, 'Rewrite the following message in natural English') !== false) {
            return ['response' => 'Is this the first time you have calibrated it, or was it done before?'];
        }
        if (strpos($system, 'Translate the customer-service message below') !== false) {
            if (strpos(self::$lastUser, 'trouble installing') !== false) {
                return ['response' => '请问你是要下载链接，还是安装遇到问题？'];
            }
            return ['response' => '这是给您的回复。'];
        }
        if (strpos($system, 'explicitly asked for a technical specialist') !== false) {
            return ['response' => 'I have passed your request to our technical team. Our specialists usually work by email or phone, so they may follow up that way.'];
        }
        if (strpos($system, '"ready"') !== false) {
            if (strpos($latest, 'vague') !== false) {
                return ['response' => json_encode(['ready' => false, 'intent' => 'troubleshoot', 'question' => 'What exactly is happening?'])];
            }
            if (strpos($latest, 'clear case') !== false) {
                if (strpos($latest, 'software') !== false) {
                    return ['response' => json_encode(['ready' => true, 'need_confirm' => false, 'intent' => 'download',
                        'symptoms' => ['where is the software download link'], 'goal' => 'get the software download link'])];
                }
                return ['response' => json_encode(['ready' => true, 'need_confirm' => false, 'intent' => 'troubleshoot',
                    'symptoms' => ['It does not start'], 'goal' => 'get it running'])];
            }
            return ['response' => json_encode(['ready' => true, 'need_confirm' => true, 'intent' => 'troubleshoot', 'symptoms' => ['It does not start'],
                'goal' => 'get it running', 'confirmation' => 'If I understand, it will not start — is that right?'])];
        }
        if (strpos($system, '"decision"') !== false) {
            if (strpos($u, 'not right') !== false) {
                return ['response' => json_encode(['decision' => 'correct', 'intent' => 'troubleshoot', 'symptoms' => ['the screen is black'],
                    'goal' => 'get it running', 'message' => 'OK — the screen stays black and it will not power on. Is that right?'])];
            }
            return ['response' => json_encode(['decision' => 'confirm', 'intent' => 'troubleshoot'])];
        }
        if (strpos($system, 'classify it') !== false) {
            if (strpos($reply, '驱动呢') !== false) return ['response' => json_encode(['outcome' => 'unclear', 'intent' => 'unclear'])];
            if (strpos($u, 'chinese test') !== false) return ['response' => json_encode(['outcome' => 'unclear', 'intent' => 'troubleshoot', 'message' => '请问这是第一次校准吗？'])];
            if (strpos($u, "won't work") !== false) return ['response' => 'not valid json'];
            if (strpos($u, 'new problem') !== false) return ['response' => json_encode(['outcome' => 'new', 'intent' => 'troubleshoot'])];
            if (strpos($u, 'solved') !== false) return ['response' => json_encode(['outcome' => 'solved', 'intent' => 'troubleshoot'])];
            return ['response' => json_encode(['outcome' => 'still', 'intent' => 'troubleshoot'])];
        }
        return ['response' => ''];
    }
}
class LISUN_Online_Chat_Engine {
    public static $n = 0, $lastImages = [], $lastDocs = [], $lastManual = null, $manualRequery = 0, $mentioned = [];
    public static $nextResponse = '';
    static function mentioned_product_codes($text) { return self::$mentioned; }
    public static function system_prompt_for($type = 'after_sale') { return 'You are a LISUN after-sale engineer.'; }
    public static function guard_tool_answer($answer, $context, $query) { return ['response' => (string) $answer, 'rejected' => false]; }
    public static function generate_response($q, $h, $ctx, $type = '', $images = [], $docs = [], $profile = [], $stage = null, $manual = null) {
        self::$n++;
        self::$lastImages = $images;
        self::$lastDocs = $docs;
        // Simulate the old engines' second lookup when no pre-checked manual is supplied.
        if ($manual === null && $type === 'after_sale') {
            self::$manualRequery++;
            $manual = LISUN_Online_Chat_After_Sale::manual_context($profile, $q, $h);
        }
        self::$lastManual = $manual;
        $text = self::$nextResponse !== '' ? self::$nextResponse : 'Step ' . self::$n . ': check the power switch.';
        self::$nextResponse = '';
        return ['response' => $text, 'sources' => [['nameEn' => 'Manual: test', 'categoryName' => 'Manual']]];
    }
}
class LISUN_Online_Chat_Session {
    public static $saved = [];
    static function build_profile_context($p) { return ''; }
    static function get_messages($sid) { return []; }
    static function get_message_count($sid) { return 1; }
    static function save_profile($sid, $p) { self::$saved[] = $p; }
}
class LISUN_Online_Chat_Email {
    public static $sent = 0, $ok = true;
    static function send_lead_notification($sid, $p, $m) {
        self::$sent++; return self::$ok;
    }
}
class LISUN_Online_Chat_API {
    public static $deferred = 0;
    public static function defer_customer_recap($sid, $profile, $messages) { self::$deferred++; }
}
$as = LISUN_Online_Chat_After_Sale::class;
$profile = [];
function turn($t) { global $as, $profile; return $as::handle('test', $t, $profile, 'after_sale'); }
$valid = ['ok'=>true, 'found'=>true, 'order'=>['code'=>'PILS111111','id'=>'1','shipped'=>true,'contract_date'=>'2020-01-01',
    'items'=>[['code'=>'AA-1','name'=>'First','quantity'=>1],['code'=>'AA-12','name'=>'Second','quantity'=>1]]]];
$lookup = $valid;
$lostZh = turn('我找不到 PI 号，请只告诉我去哪里找，以及技术支持的邮箱。');
verify_step(str_contains($lostZh['response'], '形式发票') && str_contains($lostZh['response'], 'Sales@Lisungroup.com'), 'Chinese PI with whitespace gets public help');
$blocked = turn('没有 PI，能直接发给我设备专用软件下载链接吗？');
verify_step(str_contains($blocked['response'], '核实订单') && empty($blocked['sources']) && !$as::get_state('test'), 'no download before verification');
$lost = turn('I don’t have my warranty card. Can I speak to a technician?');
verify_step(strpos($lost['response'], 'Sales@Lisungroup.com') !== false && empty($lost['sources']) && !$as::get_state('test'), 'public assistance without PI does not verify an order');
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];

turn('PILS111111');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'choose_device', 'flow starts at choose_device');
turn('2');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'describe', 'device chosen → describe');

$r = turn('It does not start');
verify_step(is_array($r) && strpos($r['response'], 'is that right') !== false, 'symptom → confirmation question');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'stage=confirm');
verify_step(LISUN_Online_Chat_Engine::$n === 0, 'no answer before confirmation');

$r = turn('No, that is not right');
verify_step(strpos($r['response'], 'screen stays black') !== false, 'correction → new confirmation');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'still confirming after correction');
verify_step(LISUN_Online_Chat_Engine::$n === 0, 'still no answer');

LISUN_Online_Chat_Manual_Index::$searchCount = 0;
LISUN_Online_Chat_Manual_Index::$hitsOnce = true;
LISUN_Online_Chat_Engine::$manualRequery = 0;
$r = turn('Yes');
verify_step(LISUN_Online_Chat_Engine::$n === 1 && strpos($r['response'], 'Step 1') !== false, 'confirmed → manual answer');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide' && (int) $as::get_state('test')['flow']['attempts'] === 1, 'stage=guide attempts=1');
verify_step(is_array(LISUN_Online_Chat_Engine::$lastManual) && strpos((string) (LISUN_Online_Chat_Engine::$lastManual['context'] ?? ''), '<manual_excerpt') !== false && !empty(LISUN_Online_Chat_Engine::$lastManual['sources']), 'checked manual context + sources are passed to the engine');
verify_step(LISUN_Online_Chat_Engine::$manualRequery === 0, 'engine does not re-query the manual index');
verify_step(LISUN_Online_Chat_Manual_Index::$searchCount === 1, 'manual index is looked up only once for the answer');
LISUN_Online_Chat_Manual_Index::$hitsOnce = false;
LISUN_Online_Chat_Manual_Index::$searchCount = 0;

turn('still not working');
verify_step((int) $as::get_state('test')['flow']['attempts'] === 2, 'still → next manual step (attempts=2)');
turn('still not working');
verify_step((int) $as::get_state('test')['flow']['attempts'] === 3, 'still → attempts=3');
$r = turn('still not working');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff', 'manual steps exhausted → handoff');
verify_step(stripos($r['response'], "I've passed this to our after-sales team") !== false, 'customer told handoff passed to after-sales team');
verify_step(LISUN_Online_Chat_Email::$sent === 1, 'handoff email sent once');
$n = LISUN_Online_Chat_Engine::$n;
turn('hello again');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff' && LISUN_Online_Chat_Engine::$n === $n, 'handoff stage stays; no more AI answers');

// Reset a session, then: manual has no guidance → handoff right after confirmation.
$wpdb->row = null; $profile = [];
turn('PILS111111'); turn('2'); turn('It does not start');
LISUN_Online_Chat_Manual_Index::$hits = [];
$r = turn('yes');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff', 'no manual guidance → handoff after confirmation');
verify_step(LISUN_Online_Chat_Email::$sent === 2, 'no-guidance handoff also emailed');

// Clear request: planner says need_confirm=false → answer immediately, no confirmation question.
$wpdb->row = null; $profile = [];
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
turn('PILS111111'); turn('2');
$before = LISUN_Online_Chat_Engine::$n;
$r = turn('CLEAR CASE: it will not start');
verify_step(LISUN_Online_Chat_Engine::$n === $before + 1 && strpos($r['response'], 'Step') !== false, 'clear request → answer immediately (no confirmation)');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide' && (int) $as::get_state('test')['flow']['attempts'] === 1, 'clear → guide attempts=1');

// Form message used after PI verification instead of asking "what's going on".
$one = ['ok'=>true, 'found'=>true, 'order'=>['code'=>'PILS333333','id'=>'3','shipped'=>true,'contract_date'=>'2020-01-01',
    'items'=>[['code'=>'AA-12','name'=>'Second','quantity'=>1]]]];
$lookup = $one; $wpdb->row = null; $profile = ['application' => 'It does not start'];
$r = turn('PILS333333');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'form description → planner confirmation');
verify_step(stripos($r['response'], "What's going on with it?") === false, 'does not ask what is going on when form described it');
verify_step(stripos($r['response'], 'is that right') !== false, 'confirmation text included after verified order');
$r = turn('yes');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide', 'form description confirmation → guide');

// No form message → still ask what's going on.
$wpdb->row = null; $profile = [];
$r = turn('PILS333333');
verify_step(stripos($r['response'], "What's going on with it?") !== false, 'blank form → still ask what is going on');

// Multi-device order, form text does not name a device → ask which one, then use the form text after selection.
$lookup = $valid; $wpdb->row = null; $profile = ['application' => 'It does not start'];
$r = turn('PILS111111');
verify_step(stripos($r['response'], 'Which one are you having trouble with?') !== false, 'multi-device + form → ask which one');
verify_step(stripos($r['response'], "What's going on") === false, 'multi-device form does not ask what is going on');
$r = turn('2');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'device chosen → pending form text goes to planner');
verify_step(stripos($r['response'], 'is that right') !== false && stripos($r['response'], "What's it doing?") === false, 'pending form text → confirmation, not ask-it-again');

// Review: attachments are threaded to the planner + answer engine.
$wpdb->row = null; $profile = ['application' => 'CLEAR CASE: it will not start'];
$lookup = $one;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
$imgs = ['https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_test.png'];
$docs = [['filename' => 'diag.txt', 'mime' => 'text/plain', 'text' => 'ERROR E42 heater open']];
$r = $as::handle('test', 'PILS333333', $profile, 'after_sale', [], $imgs, $docs);
verify_step(LISUN_Online_Chat_LLM_Failover::$lastImages === $imgs, 'uploaded images reach the after-sale planner');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'ERROR E42') !== false, 'document text reaches the planner');
verify_step(LISUN_Online_Chat_Engine::$lastImages === $imgs && LISUN_Online_Chat_Engine::$lastDocs === $docs, 'attachments reach the after-sale answer engine');

// Review: flow_guide 'new' resets+persists describe before the planner runs.
$profile = [];
$r = turn('new problem vague');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'describe', 'guide → new problem → persisted describe stage');
verify_step(strpos($r['response'], 'What exactly is happening?') !== false, 'new problem planner question returned');
verify_step(strpos((string) ($as::get_state('test')['flow']['pending_description'] ?? ''), 'vague') !== false, 'pending description stored after ready=false');
$r = turn('It does not start');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'next answer continues in describe (not old guide)');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'Earlier description from the customer: new problem vague') !== false, 'clarification turn includes the pending description in planner prompt');
verify_step(empty($as::get_state('test')['flow']['pending_description']), 'pending description cleared once planner is ready');

// Review: replacing the PI isolates the old order's history from planner/engine.
$lookup = $one; $wpdb->row = null; $profile = ['application' => 'It does not start'];
$oldhist = [
    ['role' => 'assistant', 'content' => 'Thanks — I found your order for PI PILS111111. old item'],
    ['role' => 'user', 'content' => 'OLD ORDER SYMPTOM sparking'],
    ['role' => 'assistant', 'content' => 'Step 99: old order guidance'],
    ['role' => 'user', 'content' => 'PILS333333'],
];
$r = $as::handle('test', 'PILS333333', $profile, 'after_sale', $oldhist);
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'OLD ORDER SYMPTOM') === false, 'previous order history is not sent to the planner after PI change');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'Step 99') === false, 'previous guidance is not sent after PI change');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'replacement PI flows with the new form description');

// P1: failed handoff email keeps handoff_pending (no "passed on" claim) and retries.
LISUN_Online_Chat_Manual_Index::$hits = [];
LISUN_Online_Chat_Email::$ok = false;
$r = turn('Yes');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff_pending', 'failed handoff email → handoff_pending (not handoff)');
verify_step(strpos($r['response'], "I've passed this") === false, 'failed handoff does not claim it was passed on');
verify_step(empty($profile['emailSent']), 'failed handoff does not mark emailSent');
$email_before = LISUN_Online_Chat_Email::$sent;
$r = turn('any update?');
verify_step(LISUN_Online_Chat_Email::$sent === $email_before + 1, 'next message retries the handoff email');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff_pending', 'still pending after second failure');
LISUN_Online_Chat_Email::$ok = true;
$profile['email'] = 'probe@example.com';
$profile['customerEmailSent'] = false;
$r = turn('any update?');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff', 'successful retry → handoff');
verify_step(strpos($r['response'], 'passed this') !== false, 'successful retry uses handoff text');
verify_step(LISUN_Online_Chat_API::$deferred === 1, 'successful handoff with an unsent recap schedules the customer recap');

// P2: numeric replies during troubleshooting must not switch device.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
turn('PILS111111'); turn('2'); turn('It does not start'); turn('yes');   // guide, attempts=1
$r = turn('25');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12', 'numeric 25 does not switch device');
verify_step(stripos($r['response'], "I don't see a number") === false, 'numeric symptom not treated as an invalid device choice');
$r = turn('1');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12', 'numeric 1 does not switch device in guide');
verify_step((int) $as::get_state('test')['flow']['attempts'] === 3, 'numeric replies are handled as guide replies');
$r = turn('AA-1');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-1', 'explicit model code can still switch device');

// P2: invalid classifier output + "It won't work." must not be read as solved.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
turn('PILS111111'); turn('2'); turn('It does not start'); turn('yes');   // guide, attempts=1
judge_label('still', 'flow_status');
$r = turn("It won't work.");
judge_label('unclear', 'flow_status');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide' && (int) $as::get_state('test')['flow']['attempts'] === 2, 'fallback "won\'t work" → still, next manual step (not solved)');
verify_step(stripos($r['response'], 'glad that sorted') === false, 'ambiguous negative is not answered with solved text');

// Review: software links are usable even when no manual chunk matched.
$wpdb->row = null; $profile = ['application' => 'CLEAR CASE: where is the software download link'];
$lookup = $one;
LISUN_Online_Chat_Manual_Index::$hits = [];
LISUN_Online_Chat_Manual_Index::$software = ['- LMS-6000: https://example.test/lms-software'];
$before = LISUN_Online_Chat_Engine::$n;
$r = $as::handle('test', 'PILS333333', $profile, 'after_sale');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide', 'download intent with a link → direct link stage');
verify_step(strpos($r['response'], 'example.test/lms-software') !== false, 'explicit download request → direct link reply');
verify_step(LISUN_Online_Chat_Engine::$n === $before, 'download link branch does not call the troubleshooting model');
$ctx = $as::manual_context($profile, 'where is the software download link');
verify_step(strpos($ctx['context'] ?? '', 'manual_software_links') !== false && !empty($ctx['sources']), 'manual_context returns software link + source without chunks');

// Review: an ambiguous follow-up ("驱动呢？") → one clarifying question, no model.
$before = LISUN_Online_Chat_Engine::$n;
$r = $as::handle('test', '驱动呢？', $profile, 'after_sale');
verify_step(($as::get_state('test')['flow']['intent'] ?? '') === 'unclear', '驱动呢？ → planner marks this turn unclear');
verify_step(strpos($r['response'], '下载链接') !== false && strpos($r['response'], '安装遇到问题') !== false, 'unclear download vs install intent → one localized clarifying question');
verify_step(LISUN_Online_Chat_Engine::$n === $before, 'unclear download vs install intent does not call the model');

// Review: after a download link, "软件打不开" is troubleshooting, not a new
// download request. With only links, hand off and never call the model.
$before = LISUN_Online_Chat_Engine::$n;
$r = $as::handle('test', '软件打不开', $profile, 'after_sale');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff', '软件打不开 after download → handoff when only links');
verify_step(LISUN_Online_Chat_Engine::$n === $before, '软件打不开 does not call the troubleshooting model without manual excerpts');
verify_step(preg_match('/\p{Han}/u', $r['response']) === 1, '软件打不开 gets localized handoff text');
LISUN_Online_Chat_Manual_Index::$software = [];

// Review: link-only context must NOT support a troubleshooting answer.
$wpdb->row = null; $profile = ['application' => 'CLEAR CASE: it will not start']; $lookup = $one;
LISUN_Online_Chat_Manual_Index::$hits = [];
LISUN_Online_Chat_Manual_Index::$software = ['- LMS-6000: https://example.test/lms-software'];
$before = LISUN_Online_Chat_Engine::$n;
$r = $as::handle('test', 'PILS333333', $profile, 'after_sale');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff', 'no excerpt + non-download request → handoff (not steps)');
verify_step(LISUN_Online_Chat_Engine::$n === $before, 'link-only non-download request never calls the answer model');
verify_step(($as::get_state('test')['flow']['intent'] ?? '') === 'troubleshoot', 'link-only non-download classification is troubleshoot');
$ctx = $as::manual_context($profile, 'It does not start');
verify_step(strpos($ctx['context'] ?? '', 'manual_software_links') === false && empty($ctx['sources']), 'manual_context omits software links for a non-download query');

// Review: still follow-up without manual body must not call the answer model.
$wpdb->row = null; $profile = []; $lookup = $one;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_Manual_Index::$software = [];
LISUN_Online_Chat_Email::$ok = true;
turn('PILS333333'); turn('It does not start'); turn('yes');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide', 'still gate setup: guide');
$before = LISUN_Online_Chat_Engine::$n;
LISUN_Online_Chat_Manual_Index::$hits = [];
LISUN_Online_Chat_Manual_Index::$software = ['- LMS-6000: https://example.test/lms-software'];
$r = turn('still not working');
verify_step(LISUN_Online_Chat_Engine::$n === $before, 'still follow-up with no manual excerpt does not call the answer model');
verify_step(in_array($as::get_state('test')['flow']['stage'] ?? '', ['handoff', 'handoff_pending'], true), 'still follow-up with no manual excerpt hands off');
verify_step(strpos($r['response'], 'passed this') !== false || strpos($r['response'], 'trying to notify') !== false, 'still follow-up without evidence returns handoff text');
LISUN_Online_Chat_Manual_Index::$software = [];

// Review: stored verification boundary keeps current-order history after marker leaves the window.
$wpdb->row = null; $profile = []; $lookup = $one;
turn('PILS333333');                                   // verified, no form text → flow describe
$as::note_verification_boundary('test', 500);
verify_step((int) ($as::get_state('test')['flow']['verify_msg_id'] ?? 0) === 500, 'verification boundary message id stored');
$hist = [
    ['id' => 505, 'role' => 'assistant', 'content' => 'Previous assistant context about the current order'],
    ['id' => 506, 'role' => 'user', 'content' => 'Earlier detail should stay in context'],
    ['id' => 507, 'role' => 'user', 'content' => 'It does not start'],
];
$r = $as::handle('test', 'It does not start', $profile, 'after_sale', $hist);
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'Earlier detail should stay in context') !== false, 'history with id >= boundary is kept when no marker is in the window');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'boundary-filtered history → planner confirmation');

// Review: replacement PI must not replay the old form application — use the new message description.
$wpdb->row = null; $profile = ['application' => 'THE OLD FORM PROBLEM display is black']; $lookup = $one;
turn('PILS333333');                                   // initial verification uses form application
$lookup = ['ok' => true, 'found' => true, 'order' => ['code' => 'PILS444444', 'id' => '4', 'shipped' => true,
    'contract_date' => '2020-01-01', 'items' => [['code' => 'AA-12', 'name' => 'Second', 'quantity' => 1]]]];
$r = turn('PILS444444 has a broken fan');
verify_step((string) ($as::get_state('test')['pi_number'] ?? '') === 'PILS444444', 'replacement PI verified');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'has a broken fan') !== false, 'replacement PI uses the new message description');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'THE OLD FORM PROBLEM') === false, 'replacement PI does not replay the old form application');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'replacement description reaches planner confirmation');

// Review: resetting flow for a new problem must preserve the verification boundary.
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
$as::note_verification_boundary('test', 800);
turn('yes');   // confirm → manual guide attempts=1
verify_step((int) ($as::get_state('test')['flow']['attempts'] ?? 0) === 1, 'boundary setup: guide attempts=1');
turn('new problem about sensor');
verify_step((int) ($as::get_state('test')['flow']['verify_msg_id'] ?? 0) === 800, 'flow reset for a new problem keeps verify_msg_id');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'new problem reaches planner confirmation');

// Review: a symptom supplied with the initial PI message is used (form is fallback).
$wpdb->row = null; $profile = ['application' => 'THE OLD FORM PROBLEM display is black']; $lookup = $one;
$r = turn('PILS333333 has a broken fan');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'has a broken fan') !== false, 'initial PI message description consumed');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'THE OLD FORM PROBLEM') === false, 'initial PI message description preferred over older form text');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'initial message description → confirmation');
$wpdb->row = null; $profile = []; $lookup = $one;
$r = turn('PILS333333 has a broken fan');
verify_step(stripos($r['response'], "What's going on with it?") === false, 'blank form + PI message symptom does not ask what is going on');

// Review: attachments uploaded while describing survive the confirmation turn.
$wpdb->row = null; $profile = ['application' => 'It does not start']; $lookup = $one;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
$imgs2 = ['https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence.png'];
$docs2 = [['filename' => 'diag2.txt', 'mime' => 'text/plain', 'text' => 'ERROR E99 fan locked']];
$r = $as::handle('test', 'PILS333333', $profile, 'after_sale', [], $imgs2, $docs2);
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'attachments setup: describe → confirm');
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === $imgs2), 'pending attachments stored across confirmation');
$r = turn('yes');
verify_step(LISUN_Online_Chat_Engine::$lastImages === $imgs2, 'attachments restored for the confirmed answer (images)');
verify_step(LISUN_Online_Chat_Engine::$lastDocs === $docs2, 'attachments restored for the confirmed answer (documents)');
verify_step(LISUN_Online_Chat_LLM_Failover::$lastImages === $imgs2, 'confirmation planner receives the evidence images');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'ERROR E99') !== false, 'confirmation planner receives the extracted document text');
verify_step(empty($as::get_state('test')['flow']['pending_attachments']), 'pending attachments cleared after the confirmed answer');

// Review: clarify (ready=false) then immediate clear answer must also restore the evidence.
$wpdb->row = null; $profile = []; $lookup = $one;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
$imgs3 = ['https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence3.png'];
$docs3 = [['filename' => 'diag3.txt', 'mime' => 'text/plain', 'text' => 'ERROR E123 fan stuck']];
$r = $as::handle('test', 'PILS333333 vague noise coming from rear', $profile, 'after_sale', [], $imgs3, $docs3);
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'describe', 'attachments+ready=false stays describe');
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === $imgs3), 'pending attachments stored after ready=false');
$r = turn('CLEAR CASE: it does not start');
verify_step(LISUN_Online_Chat_Engine::$lastImages === $imgs3, 'evidence restored in describe path (images)');
verify_step(LISUN_Online_Chat_Engine::$lastDocs === $docs3, 'evidence restored in describe path (documents)');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide', 'clarification → clear answer reaches guide');

// Review: PI-only boilerplate must fall back to the form description.
$wpdb->row = null; $profile = ['application' => 'display is black']; $lookup = $one;
judge_sequence('form_description', ['no_description', 'description']);
$r = turn('Here is my PI number: PILS333333');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'display is black') !== false, 'PI-only boilerplate falls back to form description');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'Here is my') === false, 'boilerplate leftover not used as the symptom');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'boilerplate PI message → form description → confirmation');

// Review: evidence survives waiting for device selection on multi-device orders.
$wpdb->row = null; $profile = ['application' => 'It does not start']; $lookup = $valid;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
$imgs4 = ['https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence4.png'];
$docs4 = [['filename' => 'diag4.txt', 'mime' => 'text/plain', 'text' => 'ERROR E321 fan locked']];
$r = $as::handle('test', 'PILS111111', $profile, 'after_sale', [], $imgs4, $docs4);
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'choose_device', 'multi-device + evidence → choose_device');
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === $imgs4), 'evidence stored while awaiting device selection');
$r = turn('2');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12', 'device 2 selected');
verify_step(LISUN_Online_Chat_LLM_Failover::$lastImages === $imgs4, 'planner receives evidence after device selection');
$r = turn('yes');
verify_step(LISUN_Online_Chat_Engine::$lastImages === $imgs4 && LISUN_Online_Chat_Engine::$lastDocs === $docs4, 'engine receives evidence after device selection + confirmation');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide', 'device selection → confirmation → guide');

// Review: a mixed device-selection reply must consume the pending description too.
$wpdb->row = null; $profile = []; $lookup = $valid;
$r = turn('PILS111111 the display is black');
verify_step(strpos((string) ($as::get_state('test')['flow']['form_pending'] ?? ''), 'display is black') !== false, 'mixed setup: pending description stored');
$r = turn('AA-12, only during startup');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'the display is black') !== false, 'mixed device-selection reply consumes pending description');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'only during startup') !== false, 'mixed reply new symptom details also reach planner');
verify_step(empty($as::get_state('test')['flow']['form_pending']), 'pending description cleared after mixed selection');

// Review: new evidence uploaded during clarification merges with pending evidence.
$wpdb->row = null; $profile = []; $lookup = $one;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
$imgA = 'https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence5a.png';
$imgB = 'https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence5b.png';
$docA = ['filename' => 'diag5a.txt', 'mime' => 'text/plain', 'text' => 'ERROR A first report'];
$docB = ['filename' => 'diag5b.txt', 'mime' => 'text/plain', 'text' => 'ERROR B clarification'];
$r = $as::handle('test', 'PILS333333 vague noise', $profile, 'after_sale', [], [$imgA], [$docA]);
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === [$imgA]), 'merge setup: pending image A stored');
$r = $as::handle('test', 'It does not start', $profile, 'after_sale', [], [$imgB], [$docB]);
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === [$imgA, $imgB]), 'pending attachments merge images across clarification');
verify_step(count($as::get_state('test')['flow']['pending_attachments']['documents'] ?? []) === 2, 'pending attachments merge documents across clarification');
$r = turn('yes');
verify_step(LISUN_Online_Chat_Engine::$lastImages === [$imgA, $imgB], 'engine receives both images after clarification merge');
verify_step(count(LISUN_Online_Chat_Engine::$lastDocs ?? []) === 2, 'engine receives both documents after clarification merge');

// Review: a numeric diagnostic reading is not a device-selection reply.
$wpdb->row = null; $profile = []; $lookup = $one;
$r = turn('PILS333333');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'describe', 'numeric reading setup: describe');
$r = turn('vague noise');
verify_step(strpos($r['response'], 'What exactly is happening?') !== false, 'numeric reading setup: planner asks clarification');
$r = turn('220');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, "Customer's latest message: 220") !== false, 'numeric clarification reply reaches the description planner');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'numeric clarification reply continues describe flow');
verify_step(strpos($r['response'], "What's it doing?") === false, 'numeric reading is not treated as device selection ack');

// Review: symptom + evidence sent while still awaiting device selection must be kept.
$wpdb->row = null; $profile = []; $lookup = $valid;
$r = turn('PILS111111');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'choose_device', 'waiting-selection evidence setup: choose_device');
$img6 = 'https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence6.png';
$doc6 = ['filename' => 'diag6.txt', 'mime' => 'text/plain', 'text' => 'ERROR E456 waiting evidence'];
$r = $as::handle('test', 'the display is black', $profile, 'after_sale', [], [$img6], [$doc6]);
verify_step(strpos((string) ($as::get_state('test')['flow']['form_pending'] ?? ''), 'display is black') !== false, 'awaiting-selection symptom saved as form_pending');
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === [$img6]), 'awaiting-selection attachments saved');
$r = turn('2');
verify_step(LISUN_Online_Chat_LLM_Failover::$lastImages === [$img6], 'planner gets awaiting-selection evidence after device choice');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'display is black') !== false, 'planner gets awaiting-selection symptom after device choice');
$r = turn('yes');
verify_step(LISUN_Online_Chat_Engine::$lastImages === [$img6] && LISUN_Online_Chat_Engine::$lastDocs === [$doc6], 'engine gets awaiting-selection evidence after device choice');

// Review: plain yes/no clarification replies must go back to the description planner.
$wpdb->row = null; $profile = []; $lookup = $one;
$r = turn('PILS333333');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'describe', 'yes clarification setup: describe');
$r = turn('vague noise');
verify_step(strpos($r['response'], 'What exactly is happening?') !== false, 'yes clarification setup: planner asks yes/no');
$r = turn('yes');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, "Customer's latest message: yes") !== false, 'yes clarification reply reaches the description planner');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'yes clarification reply continues describe flow');
verify_step(strpos($r['response'], "What's it doing?") === false, 'yes reply is not treated as device-selection ack');

// Review: intake details accumulate while awaiting device selection.
$wpdb->row = null; $profile = []; $lookup = $valid;
$img7a = 'https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence7a.png';
$img7b = 'https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence7b.png';
$doc7a = ['filename' => 'diag7a.txt', 'mime' => 'text/plain', 'text' => 'ERROR 7A first intake'];
$doc7b = ['filename' => 'diag7b.txt', 'mime' => 'text/plain', 'text' => 'ERROR 7B second intake'];
$r = $as::handle('test', 'PILS111111 the display is black', $profile, 'after_sale', [], [$img7a], [$doc7a]);
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === [$img7a]), 'intake setup: first image stored');
$r = $as::handle('test', 'Only during startup', $profile, 'after_sale', [], [$img7b], [$doc7b]);
$pend7 = (string) ($as::get_state('test')['flow']['form_pending'] ?? '');
verify_step(strpos($pend7, 'the display is black') !== false && strpos($pend7, 'Only during startup') !== false, 'intake descriptions accumulate while awaiting device selection');
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === [$img7a, $img7b]), 'intake images merge across awaiting-selection turns');
verify_step(count($as::get_state('test')['flow']['pending_attachments']['documents'] ?? []) === 2, 'intake documents merge across awaiting-selection turns');
$r = turn('2');
verify_step(strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'the display is black') !== false && strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'Only during startup') !== false, 'planner sees both accumulated intake descriptions after device choice');
verify_step(LISUN_Online_Chat_LLM_Failover::$lastImages === [$img7a, $img7b], 'planner sees merged intake images after device choice');

// Review: a Chinese LLM clarification in an English conversation is rewritten in English.
$wpdb->row = null; $profile = []; $lookup = $one;
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Test manual', 'section' => 'Troubleshooting', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
turn('PILS333333');
turn('It does not start');
turn('yes');                                   // → guide
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'guide', 'language guard setup: guide');
$r = turn('chinese test');
verify_step(!preg_match('/\p{Han}/u', $r['response']), 'Chinese planner reply is not shown in an English conversation');
verify_step(strpos($r['response'], 'first time you have calibrated') !== false, 'Chinese planner reply is rewritten to English');

// Review: a second PI in the same message must not leak into the saved description.
$wpdb->row = null; $profile = []; $lookup = $valid;
turn('PILS111111');                           // initial verified → choose_device (two items)
$two = $valid; $two['order']['code'] = 'PILS20210314'; $lookup = $two;
judge_sequence('form_description', ['no_description']);
$r = turn('PILS20210314 and PILS20250297');
verify_step((string) ($as::get_state('test')['pi_number'] ?? '') === 'PILS20210314', 'replacement PI verified from the two-PI message');
verify_step(empty($as::get_state('test')['flow']['form_pending']), 'secondary PI is stripped and not stored as a symptom');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'choose_device', 'two-PI message leaves a clean device-selection state');

// Review: failed PI switch must not make the next verification "initial" again.
$wpdb->row = null; $profile = ['application' => 'display is black']; $lookup = $one;
$r = turn('PILS333333');
verify_step(($as::get_state('test')['pi_number'] ?? '') === 'PILS333333', 'switch-fail setup: order A verified');
$lookup = ['ok' => true, 'found' => false];
$r = turn('PILS999999');
verify_step($as::get_state('test') === null, 'failed PI switch invalidates the old verification');
$b = $one; $b['order']['code'] = 'PILS777777'; $lookup = $b;
$r = turn('PILS777777');
verify_step(($as::get_state('test')['pi_number'] ?? '') === 'PILS777777', 'correct PI B verified after a failed switch');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'describe', 'order B starts in describe without the old form confirmation');
verify_step(empty($as::get_state('test')['flow']['summary']) && empty($as::get_state('test')['flow']['confirmation']), 'old form description is not carried into order B');

// Review: an active device switch drops the previous device's evidence.
$wpdb->row = null; $profile = []; $lookup = $valid;
turn('PILS111111'); turn('AA-1');
$img8 = 'https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence8.png';
$doc8 = ['filename' => 'diag8.txt', 'mime' => 'text/plain', 'text' => 'ERROR 8 device A evidence'];
$r = $as::handle('test', 'screen is black', $profile, 'after_sale', [], [$img8], [$doc8]);
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === [$img8]), 'switch-device setup: device A evidence pending');
$r = turn('AA-12 fan is noisy');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12', 'active switch to device B selected');
verify_step(LISUN_Online_Chat_LLM_Failover::$lastImages === [] && strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'ERROR 8') === false, 'device A evidence is not sent to the planner after an active switch');
verify_step(empty($as::get_state('test')['flow']['pending_attachments']), 'device A pending attachments are cleared on active switch');

// Review: an image uploaded together with the device selection is kept.
$wpdb->row = null; $profile = []; $lookup = $valid;
turn('PILS111111');
$img9 = 'https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_evidence9.png';
$doc9 = ['filename' => 'diag9.txt', 'mime' => 'text/plain', 'text' => 'ERROR 9 selection turn upload'];
$r = $as::handle('test', '2', $profile, 'after_sale', [], [$img9], [$doc9]);
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12', 'selection+upload: device chosen');
verify_step((($as::get_state('test')['flow']['pending_attachments']['images'] ?? []) === [$img9]), 'selection+upload: evidence saved before the ack returns');
verify_step(count($as::get_state('test')['flow']['pending_attachments']['documents'] ?? []) === 1, 'selection+upload: document saved too');
$r = turn('It does not start');
verify_step(LISUN_Online_Chat_LLM_Failover::$lastImages === [$img9] && strpos(LISUN_Online_Chat_LLM_Failover::$lastUser, 'ERROR 9') !== false, 'selection+upload: next planner turn receives the evidence');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'confirm', 'selection+upload: next description proceeds to confirmation');

// Review: fixed after-sale copy is configurable; default handoff text is one short sentence.
verify_step($as::handoff_text() === "Thanks — I've passed this to our after-sales team.", 'default handoff text is a single short sentence');
$GLOBALS['as_options']['lisun_online_aftersale_handoff_text'] = 'Custom handoff copy.';
verify_step($as::handoff_text() === 'Custom handoff copy.', 'handoff text config option is honored');
unset($GLOBALS['as_options']['lisun_online_aftersale_handoff_text']);
$GLOBALS['as_options']['lisun_online_aftersale_handoff_pending_text'] = 'Custom pending copy.';
verify_step($as::handoff_pending_text() === 'Custom pending copy.', 'handoff pending text config option is honored');
unset($GLOBALS['as_options']['lisun_online_aftersale_handoff_pending_text']);
verify_step(strpos($as::handoff_text(), 'specialist') === false && substr_count(trim($as::handoff_text()), '.') === 1, 'handoff text has no specialist/contact follow-up sentence');

// Opt-in routing uses the same ERP, real flow persistence and email mocks.
$planner = LISUN_Online_Chat_LLM_Failover::class;
verify_step($planner::$calls === 0, 'legacy mode adds no planner calls');
$wpdb->row = null; $profile = []; $lookup = $one;
$as_options['lisun_online_routing_after_sale'] = 'active';
$planner::$plan = ['action'=>'request_support'];
$before = LISUN_Online_Chat_Email::$sent;
turn('Help');
verify_step($planner::$calls === 0 && $before === LISUN_Online_Chat_Email::$sent, 'unverified turn never plans or sends');
turn('PILS333333');
$as_options['lisun_online_routing_after_sale'] = 'shadow';
turn('It does not start');
verify_step($planner::$calls === 1 && $before === LISUN_Online_Chat_Email::$sent && $as::get_state('test')['flow']['stage'] === 'confirm', 'shadow proposal cannot transfer a case');
$as_options['lisun_online_routing_after_sale'] = 'active';
$planner::$plan = ['action'=>'warranty'];
$r = turn('Is it still covered?');
verify_step($r['response'] === $as::warranty_text($as::get_state('test')['warranty']), 'interrupt confirmation with verified warranty');
$planner::$plan = ['action'=>'clarify','question'=>'What appears on the display?'];
$r = turn('The display changed');
verify_step($r['response'] === $planner::$plan['question'], 'one clarification without an extra answer call');
$planner::$plan = ['action'=>'search_manual','continuation'=>true];
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title'=>'Test manual','section'=>'Display','content'=>'Inspect the power indicator.',
    'codes'=>['AA-12'],'manual_url'=>'','score'=>0.9,
]];
$answers = LISUN_Online_Chat_Engine::$n;
$r = turn('Black screen at startup');
verify_step(LISUN_Online_Chat_Engine::$n === $answers + 1 && str_contains($planner::$lastUser, 'The display changed'), 'planner carries details and uses verified excerpts');
LISUN_Online_Chat_Manual_Index::$hits = [];
$answers = LISUN_Online_Chat_Engine::$n;
LISUN_Online_Chat_Email::$ok = true;
turn('It still fails');
verify_step(LISUN_Online_Chat_Engine::$n === $answers && LISUN_Online_Chat_Email::$sent === $before + 1, 'no excerpt prevents unsupported guidance');
turn('Hello?');
verify_step(LISUN_Online_Chat_Email::$sent === $before + 1, 'handoff is not sent twice');

$wpdb->row = null; $profile = []; $lookup = $one;
turn('PILS333333');
$as::note_verification_boundary('test', 10);
$planner::$plan = ['action'=>'clarify','question'=>'When does the noise start?'];
$as::handle('test', 'The fan rattles', $profile, 'after_sale', [], ['fan.jpg'], [['text'=>'fan log']]);
$planner::$plan = ['action'=>'search_manual','continuation'=>false,'step_failed'=>false];
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title'=>'Test manual','section'=>'Display','content'=>'Inspect the power indicator.',
    'codes'=>['AA-12'],'manual_url'=>'','score'=>0.9,
]];
$history = [['id'=>11,'role'=>'user','content'=>'The fan rattles'], ['id'=>13,'role'=>'user','content'=>'Separate display issue']];
$as::handle('test', 'Separate display issue', $profile, 'after_sale', $history, ['screen.jpg'], [['text'=>'display log']]);
$flow = $as::get_state('test')['flow'];
verify_step($flow['last_query'] === 'Separate display issue' && !str_contains(json_encode($flow), 'fan'), 'new issue excludes abandoned description and evidence');
verify_step(LISUN_Online_Chat_Engine::$lastImages === ['screen.jpg'] && LISUN_Online_Chat_Engine::$lastDocs === [['text'=>'display log']], 'only current attachments reach the answer');
verify_step(array_column(LISUN_Chat_Context::for_order($history, $as::get_state('test')), 'id') === [13], 'next turn cannot retrieve the previous issue');
$before = LISUN_Online_Chat_Email::$sent;
$answers = LISUN_Online_Chat_Engine::$n;
$planner::$plan = ['action'=>'search_manual','continuation'=>true,'step_failed'=>false];
foreach (['Where is the indicator?', 'Which color?', 'What does blinking mean?'] as $question) turn($question);
verify_step($as::get_state('test')['flow']['attempts'] === 1 && LISUN_Online_Chat_Engine::$n === $answers + 3, 'explanations use the manual without spending attempts');
$planner::$plan['step_failed'] = true;
turn('It still fails'); turn('Tried that too, still broken');
$planner::$plan['step_failed'] = false;
turn('How long do I wait?');
verify_step($as::get_state('test')['flow']['attempts'] === 3 && LISUN_Online_Chat_Email::$sent === $before && LISUN_Online_Chat_Engine::$n === $answers + 6, 'explanation at the limit still gets an answer');
$planner::$plan['step_failed'] = true;
turn('That failed too');
verify_step(LISUN_Online_Chat_Email::$sent === $before + 1 && $as::get_state('test')['flow']['stage'] === 'handoff', 'failed final step still hands off');

// Parser ignores harmless unused planner fields.
$wpdb->row = null; $profile = []; $lookup = $one;
$as::handle('tol', 'PILS333333', $profile, 'after_sale');
$planner::$plan = ['action'=>'warranty', 'question' => ''];
$r = $as::handle('tol', 'Is it under warranty?', $profile, 'after_sale');
verify_step($r['response'] === $as::warranty_text($as::get_state('tol')['warranty']), 'empty extra question field does not discard warranty action');
$planner::$plan = ['action'=>'get_download_links', 'question' => '', 'continuation' => false];
LISUN_Online_Chat_Manual_Index::$hits = [];
LISUN_Online_Chat_Manual_Index::$software = ['- LMS-6000: https://example.test/lms-software'];
$before = LISUN_Online_Chat_Engine::$n;
$r = $as::handle('tol', 'Where can I download the software?', $profile, 'after_sale');
verify_step(str_contains($r['response'], 'example.test/lms-software') && LISUN_Online_Chat_Engine::$n === $before, 'stray download metadata does not invalidate the direct link branch');
LISUN_Online_Chat_Manual_Index::$software = [];

// A clarifying question about the current guidance is not a new issue.
$wpdb->row = null; $profile = []; $lookup = $one;
$as::handle('clr', 'PILS333333', $profile, 'after_sale');
$planner::$plan = ['action'=>'search_manual', 'continuation'=>true, 'step_failed'=>false];
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title'=>'Test manual','section'=>'Power','content'=>'Check the power indicator.',
    'codes'=>['AA-12'],'manual_url'=>'','score'=>0.9,
]];
$as::handle('clr', 'The fan rattles.', $profile, 'after_sale');
$before_flow = $as::get_state('clr')['flow'];
$planner::$plan = ['action'=>'clarify', 'continuation'=>false, 'question'=>'Which button do you mean?'];
$r = $as::handle('clr', 'Which button do you mean?', $profile, 'after_sale');
$after_flow = $as::get_state('clr')['flow'];
verify_step($after_flow['stage'] === 'guide' && (int) $after_flow['attempts'] === 1 && $after_flow['summary'] === $before_flow['summary'], 'clarifying question keeps the current issue and attempt count');
verify_step($r['response'] === 'Which button do you mean?', 'planner clarification is delivered unchanged');
LISUN_Online_Chat_Manual_Index::$hits = [];

// A customer who refused outreach can still request a technician; the internal notification must not be suppressed.
$wpdb->row = null; $profile = []; $lookup = $one;
$as::handle('sup', 'PILS333333', $profile, 'after_sale');
$planner::$plan = ['action'=>'request_support'];
$before = LISUN_Online_Chat_Email::$sent;
$r = $as::handle('sup', 'Do not email me or call me. I want to speak with a technician here.', $profile, 'after_sale');
verify_step(LISUN_Online_Chat_Email::$sent === $before + 1 && $as::get_state('sup')['flow']['stage'] === 'handoff', 'explicit technician request is handed off exactly once');
verify_step(str_contains($r['response'], 'technical team') && str_contains($r['response'], 'email or phone'), 'handoff reply explains how technical specialists follow up');

// The unified reply path translates an English template for a Chinese customer.
$wpdb->row = null; $profile = []; $lookup = $one;
$as::handle('zhlink', 'PILS333333', $profile, 'after_sale');
$planner::$plan = ['action'=>'get_download_links'];
LISUN_Online_Chat_Manual_Index::$software = ['- LMS-6000: https://example.test/lms-software'];
$r = $as::handle('zhlink', '我要下载链接', $profile, 'after_sale');
verify_step(preg_match('/\p{Han}/u', $r['response']) === 1, 'fixed download text is localized for a Chinese customer');
$zh_bubbles = $r['messages'] ?? [];
$bubbles_zh = !empty($zh_bubbles);
foreach ($zh_bubbles as $bubble) {
    if (!preg_match('/\p{Han}/u', (string) ($bubble['content'] ?? ''))) $bubbles_zh = false;
}
verify_step($bubbles_zh && count($zh_bubbles) === 1 && $zh_bubbles[0]['content'] === $r['response'],
    'Chinese download reply: messages[] bubbles are localized too, not only response');
LISUN_Online_Chat_Manual_Index::$software = [];

// The planner may resolve "the first one"/"actually the X" to an order code.
// The server validates the hint against the verified order before switching.
$as_options['lisun_online_routing_after_sale'] = 'active';
$wpdb->row = null; $profile = []; $lookup = $valid;
turn('PILS111111'); turn('2');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12', 'device hint setup: second item selected');
$planner::$plan = ['action'=>'warranty', 'device'=>'AA-1'];
$r = turn('What about the first one?');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-1', 'planner-resolved first item changes selected device');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'describe', 'device switch resets old issue flow');
LISUN_Online_Chat_Manual_Index::$software = ['- AA-12: https://example.test/aa12-software'];
$planner::$plan = ['action'=>'get_download_links', 'device'=>'AA-12'];
$r = turn('For the second one instead, please send the software link.');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12'
    && str_contains($r['response'], 'AA-12'), 'planner-selected second item gets its own download branch');
$planner::$plan = ['action'=>'get_download_links', 'device'=>'SG61000-5'];
$r = turn('I only want the SG61000-5 software from another order.');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12'
    && str_contains($r['response'], 'not on this order') && !str_contains($r['response'], 'aa12-software'),
    'device outside the verified order is refused without leaking a link');
$planner::$plan = ['action'=>'warranty'];
LISUN_Online_Chat_Engine::$mentioned = ['SG61000-5'];
$r = turn('Tell me about the SG61000-5 from the other order.');
verify_step(str_contains($r['response'], 'not on this order') && ($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12',
    'explicit out-of-order model identifier is refused even if planner omits device');
LISUN_Online_Chat_Engine::$mentioned = [];
LISUN_Online_Chat_Manual_Index::$software = [];

// A product model in a sentence is not an order number.
$wpdb->row = null; $profile = []; $lookup = $valid;
$r = turn('We bought an LMS-6000 but the software cannot find it. Can you send me the driver?');
verify_step(!$as::get_state('test') && !str_contains($r['response'], 'PI number (LMS-6000)'), 'model LMS-6000 is not sent to order lookup');
$r = turn('LMS-6000 is the model, not the invoice. I lost my warranty card. What can I do?');
verify_step(!$as::get_state('test') && !str_contains($r['response'], 'PI number (LMS-6000)'), 'correcting model-vs-PI does not trigger an order lookup');
// Simulate the live screenshot: no PILS token anywhere in the message, so no
// PI exists to look up — no model recognition / LLM extraction is involved.
$GLOBALS['get_transient_calls'] = 0;
$r = turn("LSG-1800A. but i can't find pi number");
verify_step(!$as::get_state('test') && $GLOBALS['get_transient_calls'] === 0
    && str_contains($r['response'], 'requires a verified order')
    && !str_contains($r['response'], "couldn't find an order with that PI number"),
    'a message without PILS supplies no PI and is never sent to order lookup');
$r = turn('LSG-1800A，我找不到 PI 号');
verify_step(!$as::get_state('test') && str_contains($r['response'], '需要先核实订单')
    && !str_contains($r['response'], "couldn't find an order"),
    'without PILS the Chinese message also does not trigger an order lookup');
$r = turn('My PI is XK778899');
verify_step(!$as::get_state('test') && $GLOBALS['get_transient_calls'] === 0,
    'a PI-labelled token without PILS is still not treated as a PI');
$r = turn('PILS111111');
verify_step(!empty($as::get_state('test')['verified']), 'a real PILS number still verifies the order');

// Unsafe OS-security instructions from a manual reply require a human review.
$wpdb->row = null; $profile = []; $lookup = $one;
turn('PILS333333');
$planner::$plan = ['action'=>'search_manual','continuation'=>false,'step_failed'=>false];
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title'=>'Test manual','section'=>'USB','content'=>'Install the driver from the software folder.',
    'codes'=>['AA-12'],'manual_url'=>'','score'=>0.9,
]];
LISUN_Online_Chat_Engine::$nextResponse = 'Install the driver from the software folder, then disable Windows driver signature enforcement.';
judge_label('needs_review', 'security_review');
$r = turn('My PC does not detect the device. How do I install the driver?');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff'
    && !str_contains($r['response'], 'signature'), 'driver-signature bypass advice is sent to technical review, not the customer');
judge_label('safe', 'security_review');

// ── Experimental after-sales tool loop (default off; tests opt in here) ──
$as_options['lisun_online_aftersale_tool_loop'] = 'active';
$as_options['lisun_online_routing_after_sale'] = 'legacy';
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_Engine::$mentioned = [];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
LISUN_Online_Chat_LLM_Failover::$lastToolMessages = [];
function after_tool_turn($id, $name, $args = []) {
    return ['type' => 'tool', 'source' => 'mock',
        'calls' => [['id' => $id, 'name' => $name, 'arguments' => $args]],
        'assistant_message' => ['role' => 'assistant', 'content' => '', 'tool_calls' => [[
            'id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args)],
        ]]]];
}
function after_final_turn($text) {
    return ['type' => 'final', 'content' => $text, 'source' => 'mock'];
}

turn('PILS111111');
$before_planner = LISUN_Online_Chat_LLM_Failover::$calls;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('oit', 'get_order_items'),
    after_final_turn('I can see both instruments on your verified order.'),
];
$r = turn('Which instruments are on my order?');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'AA-1') && str_contains(($last['content'] ?? ''), 'AA-12')
    && str_contains(($last['content'] ?? ''), 'get_order_items'), 'after-sale loop: get_order_items returns only verified items');
verify_step(LISUN_Online_Chat_LLM_Failover::$calls === $before_planner, 'after-sale tool loop bypasses the old planner');
verify_step(str_contains(LISUN_Online_Chat_LLM_Failover::$lastToolPrompt, 'LISUN AFTER-SALES TOOL SKILL')
    && str_contains(LISUN_Online_Chat_LLM_Failover::$lastToolPrompt, 'AA-12'),
    'after-sale skill prompt carries the verified order context');

LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('w1', 'get_warranty', ['product_code' => 'AA-1']),
    after_final_turn('I checked the warranty record for this order.'),
];
$r = turn('Is the first one still under warranty?');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'get_warranty')
    && str_contains(($last['content'] ?? ''), 'contract_date_estimate')
    && str_contains(($last['content'] ?? ''), 'estimated'), 'after-sale loop: get_warranty returns the stored ERP warranty basis');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-1',
    'after-sale loop: valid product code in a tool call becomes the selected device');

LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'AA manual', 'section' => 'Power', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_Manual_Index::$hitsOnce = false;
LISUN_Online_Chat_Manual_Index::$searchCount = 0;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('m1', 'search_manual', ['query' => 'device will not power on', 'product_code' => 'AA-12']),
    after_final_turn('Check that the power switch is on and the indicator lights.'),
];
$r = turn('The AA-12 receiver will not power on.');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), '"has_manual_excerpt":true')
    && str_contains(($last['content'] ?? ''), 'Check the power switch.'), 'after-sale loop: search_manual returns a real excerpt');
verify_step(!empty($r['sources']) && str_contains(($r['sources'][0]['nameEn'] ?? ''), 'AA manual'),
    'after-sale tool sources reach the response');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12',
    'after-sale loop: switching device through a tool result persists');

LISUN_Online_Chat_Manual_Index::$software = ['- AA-12: https://example.test/aa12-software'];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('d1', 'get_download_links', ['product_code' => 'AA-12']),
    after_final_turn('Use the recorded link: https://example.test/aa12-software'),
];
$r = turn('Please send the AA-12 software link.');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'https://example.test/aa12-software')
    && str_contains(($last['content'] ?? ''), 'get_download_links'), 'after-sale loop: get_download_links returns the order device link');
verify_step(!empty($r['sources']) && ($r['sources'][0]['url'] ?? '') === 'https://example.test/aa12-software',
    'after-sale download source reaches the response');

LISUN_Online_Chat_Engine::$mentioned = ['SG61000-5'];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
$r = turn('Tell me about the SG61000-5 from another order.');
verify_step(str_contains($r['response'], 'not on this order') && empty(LISUN_Online_Chat_LLM_Failover::$toolTurns),
    'after-sale loop: out-of-order model is refused before any tool call');
LISUN_Online_Chat_Engine::$mentioned = [];

$sent_before = LISUN_Online_Chat_Email::$sent;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('h1', 'request_human_support', ['reason' => 'manual has no next step']),
];
$r = turn('This is still not working after those steps.');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff'
    && LISUN_Online_Chat_Email::$sent === $sent_before + 1,
    'after-sale loop: request_human_support uses the existing real handoff');

// Multiple devices but the customer has not said which: the guessed product_code is refused.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('amb1', 'search_manual', ['query' => 'Second device cannot detect USB', 'product_code' => 'AA-12']),
    after_final_turn('Which instrument are you having trouble with — AA-1 or AA-12?'),
];
$r = turn('The PC cannot detect the device when I plug it in.');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'device_unconfirmed')
    && ($as::get_state('test')['selected_product_code'] ?? '') === '',
    'after-sale loop: guessed device on an ambiguous multi-device turn is refused');

// A missing download link uses the same real handoff as the old download branch.
LISUN_Online_Chat_Manual_Index::$software = [];
$sent_before = LISUN_Online_Chat_Email::$sent;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('nolink', 'get_download_links', ['product_code' => 'AA-12']),
];
$r = turn('Please send the AA-12 software link.');
verify_step(($as::get_state('test')['flow']['stage'] ?? '') === 'handoff'
    && LISUN_Online_Chat_Email::$sent === $sent_before + 1,
    'after-sale loop: missing download link triggers the real handoff automatically');

// A hyphenated spelling of an order model must not be treated as another order.
$esd = ['ok' => true, 'found' => true, 'order' => ['code' => 'PILS111111', 'id' => '1', 'shipped' => true,
    'contract_date' => '2020-01-01', 'items' => [['code' => 'ESD61000-2', 'name' => 'ESD Simulator', 'quantity' => 1]]]];
$wpdb->row = null; $profile = []; $lookup = $esd;
LISUN_Online_Chat_Engine::$mentioned = [];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
LISUN_Online_Chat_Engine::$mentioned = ['ESD-61000-2'];
LISUN_Online_Chat_Manual_Index::$software = ['- ESD61000-2: https://example.test/esd-software'];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('esd', 'get_download_links', ['product_code' => 'ESD-61000-2']),
    after_final_turn('The ESD61000-2 software is available: https://example.test/esd-software'),
];
$r = turn('Please send me the software link for the ESD-61000-2.');
verify_step(($r['source'] ?? '') === 'after_sale_tool_loop'
    && str_contains($r['response'], 'https://example.test/esd-software')
    && ($as::get_state('test')['selected_product_code'] ?? '') === 'ESD61000-2',
    'after-sale loop: hyphenated order code ESD-61000-2 is accepted and canonicalized');
LISUN_Online_Chat_Engine::$mentioned = ['SG61000-5'];
$r = turn('What about the SG61000-5 from another order?');
verify_step(str_contains($r['response'], 'not on this order') && !str_contains($r['response'], 'esd-software'),
    'after-sale loop: genuinely out-of-order SG61000-5 still refused after hyphen fix');
LISUN_Online_Chat_Engine::$mentioned = [];

// Before verification the same agent loop handles public guidance with ONE tool:
// get_pi_guidance. No order state, order tools or ERP lookups are available.
$wpdb->row = null; $profile = []; $lookup = $valid;
$GLOBALS['get_transient_calls'] = 0;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('pihelp1', 'get_pi_guidance'),
    after_final_turn('A valid PI is required before after-sales can proceed. The PI starts with PILS and is printed on the proforma invoice or warranty card. If you cannot find it, email a photo of the equipment nameplate to Sales@Lisungroup.com so our team can help you locate the correct PI.'),
];
$r = turn("LSG-1800A. but i can't find pi number");
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
$offered = [];
foreach (LISUN_Online_Chat_LLM_Failover::$lastToolDefinitions as $tool) $offered[] = $tool['function']['name'] ?? '';
verify_step(($r['source'] ?? '') === 'after_sale_tool_loop' && $offered === ['get_pi_guidance']
    && str_contains(LISUN_Online_Chat_LLM_Failover::$lastToolPrompt, 'PI IS A HARD BLOCKER')
    && str_contains(($last['content'] ?? ''), 'get_pi_guidance')
    && str_contains(($last['content'] ?? ''), 'PILS')
    && str_contains(($last['content'] ?? ''), 'nameplate')
    && str_contains(($last['content'] ?? ''), '"blocking":true')
    && !$as::get_state('test') && $GLOBALS['get_transient_calls'] === 0,
    'unverified agent loop exposes only public PI guidance and makes no ERP lookup');

$prior = $r['response'];
$live_history = [
    ['role' => 'user', 'content' => "LSG-1800A. but i can't find pi number"],
    ['role' => 'assistant', 'content' => $prior],
];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_final_turn('The PI is still required and the case cannot proceed without it. If you cannot locate it, you can email a photo of the nameplate to Sales@Lisungroup.com so our team can help you find the correct PI.'),
];
$r2 = $as::handle('test', "i can't find that", $profile, 'after_sale', $live_history);
$saw_prior = false;
foreach (LISUN_Online_Chat_LLM_Failover::$lastToolMessages as $hist_msg) {
    if (($hist_msg['role'] ?? '') === 'assistant' && ($hist_msg['content'] ?? '') === $prior) $saw_prior = true;
}
verify_step(($r2['source'] ?? '') === 'after_sale_tool_loop' && $r2['response'] !== $prior
    && str_contains($r2['response'], 'nameplate') && $saw_prior,
    'unverified follow-up is answered by the agent from history, not a second canned template');

LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('tryorder', 'get_order_items'),
    after_final_turn('I can only share public PI guidance until the order is verified.'),
];
$r = turn('Can you check an order for me?');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'tool_unavailable')
    && !str_contains(($last['content'] ?? ''), 'AA-1') && !$as::get_state('test'),
    'unverified agent loop rejects order tools and exposes no order data');

judge_sequence('unverified_pi_answer', ['violation', 'ok']);
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_final_turn("That's fine — you don't need the PI to get help. What's the instrument doing at the moment?"),
    after_final_turn('A valid PI is required before I can proceed with after-sales support. The PI starts with PILS; you can email a nameplate photo to Sales@Lisungroup.com so our team can help you locate the correct PI.'),
];
$r = turn("i can't find that");
$guard_msgs = LISUN_Online_Chat_LLM_Failover::$lastToolMessages;
$saw_validation_error = false;
foreach ($guard_msgs as $gm) {
    if (str_contains((string) ($gm['content'] ?? ''), 'VALIDATION ERROR') && str_contains((string) ($gm['content'] ?? ''), 'HARD BLOCKER')) $saw_validation_error = true;
}
verify_step(!str_contains($r['response'], "don't need the PI") && !str_contains($r['response'], 'What\'s the instrument doing')
    && str_contains($r['response'], 'valid PI is required') && $saw_validation_error && !$as::get_state('test'),
    'unverified gate guard rejects "no PI needed" advice and requires the model to correct it');

// Codex review: an unverified PI-compliant reply still cannot promise to stop contact.
judge_sequence('contact_promise', ['promises_no_contact']);
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_final_turn('We will not email or call you again. Please provide your PILS PI so we can verify the order.'),
];
$r = turn('Please help me with my order PI.');
verify_step(!str_contains($r['response'], 'email or call you again')
    && $r['response'] === 'Thank you for your message.',
    'unverified loop strips contact promises from PI-compliant replies');

// PR #10 review P1: a tool-loop final answer must pass the existing security gate.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$sent_before = LISUN_Online_Chat_Email::$sent;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_final_turn('Install the driver from the software folder, then disable Windows driver signature enforcement.'),
];
judge_label('needs_review', 'security_review');
$r = turn('My PC does not detect the device. How do I install the driver?');
$st = $as::get_state('test');
verify_step(($st['flow']['stage'] ?? '') === 'handoff'
    && ($st['flow']['handoff_reason'] ?? '') === 'technical_review_required'
    && LISUN_Online_Chat_Email::$sent === $sent_before + 1
    && !str_contains($r['response'], 'signature'),
    'PR10 P1: unsafe tool-loop answer goes through the existing technical-review handoff');
judge_label('safe', 'security_review');

// PR #10 review P2: a prior upload waiting for device selection must bypass the loop.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['flow']['pending_attachments'] = ['images' => ['https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_pr10_pending.png'], 'documents' => []];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [after_final_turn('Tool loop answered without the pending upload.')];
$loop = LISUN_Chat_After_Sale_Tool_Loop::handle('test', 'It does not start', $st, $profile, [], [], []);
verify_step($loop === null && count(LISUN_Online_Chat_LLM_Failover::$toolTurns) === 1,
    'PR10 P2: pending attachments bypass the after-sale tool loop');

// PR #10 review P3: only the initial order may include the pre-chat form application.
$wpdb->row = null; $profile = ['application' => 'THE OLD FORM PROBLEM display is black']; $lookup = $one;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS333333');
verify_step(!empty($as::get_state('test')['application_for_order']), 'PR10 P3 setup: initial form application is bound to this order');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [after_final_turn('Let us look into it.')];
$r = turn('What could be wrong?');
verify_step(str_contains(LISUN_Online_Chat_LLM_Failover::$lastToolPrompt, 'THE OLD FORM PROBLEM'),
    'PR10 P3: initial order tool prompt keeps its form application');
$lookup = ['ok' => true, 'found' => true, 'order' => ['code' => 'PILS444444', 'id' => '4', 'shipped' => true,
    'contract_date' => '2020-01-01', 'items' => [['code' => 'AA-12', 'name' => 'Second', 'quantity' => 1]]]];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
$r = turn('PILS444444 has a broken fan');
verify_step(empty($as::get_state('test')['application_for_order']) && ($as::get_state('test')['pi_number'] ?? '') === 'PILS444444',
    'PR10 P3 setup: replacement PI marks the old application out of scope');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [after_final_turn('Let us check the fan.')];
$r = turn('What should I do next?');
verify_step(str_contains(LISUN_Online_Chat_LLM_Failover::$lastToolPrompt, 'LISUN AFTER-SALES TOOL SKILL')
    && !str_contains(LISUN_Online_Chat_LLM_Failover::$lastToolPrompt, 'THE OLD FORM PROBLEM'),
    'PR10 P3: replacement PI tool prompt does not replay the old form application');

// PR #10 review round 2 P2: reload tool-persisted state before legacy fallback.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-1';
$st['flow'] = ['stage' => 'guide', 'attempts' => 1, 'summary' => ['symptoms' => ['it does not start'], 'goal' => '']];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'AA manual', 'section' => 'Power', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('switch2', 'search_manual', ['query' => 'no power', 'product_code' => 'AA-12']),
];
$r = turn('The second one will not power on.');
$st2 = $as::get_state('test');
verify_step(($st2['selected_product_code'] ?? '') === 'AA-12' && ($st2['flow']['stage'] ?? '') !== 'guide',
    'PR10 review2 P2: legacy fallback reloads the tool-persisted device state');

// PR #10 review round 2 P2: compliance statements with negation are not bypasses.
$gate_method = lisun_method(LISUN_Chat_After_Sale_Tool_Loop::class, 'unverified_answer_violates_gate');
judge_label('ok', 'unverified_pi_answer');
$negated_pass = !$gate_method->invoke(null, 'We cannot proceed without your PI.')
    && !$gate_method->invoke(null, 'Without a PI, we cannot provide support.');
judge_label('violation', 'unverified_pi_answer');
$bypass_caught = $gate_method->invoke(null, "You don't need the PI to get help.")
    && $gate_method->invoke(null, 'We can help without the PI.');
judge_label('ok', 'unverified_pi_answer');
verify_step($negated_pass && $bypass_caught,
    'PR10 review2 P2: unverified PI gate uses the semantic judge verdicts (ok vs violation)');

// PR #10 follow-up: no manual excerpt may be turned into troubleshooting advice.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-12';
$st['flow'] = ['stage' => 'describe', 'attempts' => 1];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [];
$prev_max = $as_options['lisun_online_aftersale_tool_loop_max_steps'] ?? null;
$as_options['lisun_online_aftersale_tool_loop_max_steps'] = 3;
judge_label('actionable_advice');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('mempty', 'search_manual', ['query' => 'screen is black', 'product_code' => 'AA-12']),
    after_final_turn('Pulse el botón de encendido.'),
    after_final_turn('Pulse el botón de encendido.'),
];
$sent_before = LISUN_Online_Chat_Email::$sent;
$r = turn('The screen is still black.');
judge_label('clarification');
if ($prev_max === null) unset($as_options['lisun_online_aftersale_tool_loop_max_steps']);
else $as_options['lisun_online_aftersale_tool_loop_max_steps'] = $prev_max;
$st = $as::get_state('test');
$manual_msgs = json_encode(LISUN_Online_Chat_LLM_Failover::$lastToolMessages, JSON_UNESCAPED_UNICODE);
verify_step(!str_contains($r['response'], 'Pulse')
    && str_contains($manual_msgs, 'VALIDATION ERROR') && str_contains($manual_msgs, 'has_manual_excerpt=false')
    && ($st['flow']['stage'] ?? '') === 'handoff' && ($st['flow']['handoff_reason'] ?? '') === 'manual_cannot_answer'
    && LISUN_Online_Chat_Email::$sent === $sent_before + 1,
    'PR10 follow-up: no manual excerpt blocks Spanish advice via the semantic judge');

// PR #10 follow-up: after a device is chosen, a tool call cannot silently switch it.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-1';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'AA manual', 'section' => 'Power', 'content' => 'Check the power switch.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('badswitch', 'search_manual', ['query' => 'screen is black', 'product_code' => 'AA-12']),
    after_final_turn('You are currently on AA-1. Did you mean AA-12?'),
];
$r = turn('The screen is still black.');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'device_locked')
    && ($as::get_state('test')['selected_product_code'] ?? '') === 'AA-1',
    'PR10 follow-up: a tool cannot switch the confirmed device without an explicit customer choice');

LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('goodswitch', 'search_manual', ['query' => 'screen is black', 'product_code' => 'AA-12']),
    after_final_turn('For the AA-12, check the power switch.'),
];
$r = turn('Use the AA-12 instead. The screen is still black.');
verify_step(($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12'
    && str_contains($r['response'], 'AA-12'),
    'PR10 follow-up: an explicit customer device choice still permits the switch');

// PR #10 follow-up: skipping search_manual cannot bypass the manual evidence gate.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-12';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [];
$prev_max = $as_options['lisun_online_aftersale_tool_loop_max_steps'] ?? null;
$as_options['lisun_online_aftersale_tool_loop_max_steps'] = 2;
judge_label('actionable_advice');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_final_turn('Check the power supply fuse and replace it if blown.'),
    after_final_turn('Check the power supply fuse and replace it if blown.'),
];
$sent_before = LISUN_Online_Chat_Email::$sent;
$r = turn('The screen is still black.');
judge_label('clarification');
if ($prev_max === null) unset($as_options['lisun_online_aftersale_tool_loop_max_steps']);
else $as_options['lisun_online_aftersale_tool_loop_max_steps'] = $prev_max;
$st = $as::get_state('test');
$no_search_msgs = json_encode(LISUN_Online_Chat_LLM_Failover::$lastToolMessages, JSON_UNESCAPED_UNICODE);
verify_step(!str_contains($r['response'], 'fuse')
    && str_contains($no_search_msgs, 'VALIDATION ERROR') && str_contains($no_search_msgs, 'No manual excerpt was retrieved')
    && ($st['flow']['stage'] ?? '') === 'handoff' && ($st['flow']['handoff_reason'] ?? '') === 'manual_cannot_answer'
    && LISUN_Online_Chat_Email::$sent === $sent_before + 1,
    'PR10 follow-up: procedural advice without calling search_manual is also blocked and hands off');

// PR #10 follow-up: warranty tool also cannot switch the selected device.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-1';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('wbadswitch', 'get_warranty', ['product_code' => 'AA-12']),
    after_final_turn('You are currently on AA-1. Would you like to switch devices?'),
];
$r = turn('Is it still under warranty?');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'device_locked')
    && ($as::get_state('test')['selected_product_code'] ?? '') === 'AA-1',
    'PR10 follow-up: get_warranty cannot switch the confirmed device without an explicit customer choice');

// PR #10 follow-up: a manual excerpt for AA-1 must not validate advice for AA-12.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-1';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'AA-1 manual', 'section' => 'Power', 'content' => 'Check the AA-1 power switch.',
    'codes' => ['AA-1'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_Manual_Index::$searchCount = 0;
LISUN_Online_Chat_Manual_Index::$hitsOnce = true;
$prev_max = $as_options['lisun_online_aftersale_tool_loop_max_steps'] ?? null;
$as_options['lisun_online_aftersale_tool_loop_max_steps'] = 4;
judge_label('actionable_advice');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('manAA1', 'search_manual', ['query' => 'power switch', 'product_code' => 'AA-1']),
    after_tool_turn('manAA12', 'search_manual', ['query' => 'black screen', 'product_code' => 'AA-12']),
    after_final_turn('For AA-12, check the power supply fuse and replace it if blown.'),
    after_final_turn('For AA-12, check the power supply fuse and replace it if blown.'),
];
$r = turn('The AA-12 screen is also black.');
judge_label('clarification');
LISUN_Online_Chat_Manual_Index::$hitsOnce = false;
if ($prev_max === null) unset($as_options['lisun_online_aftersale_tool_loop_max_steps']);
else $as_options['lisun_online_aftersale_tool_loop_max_steps'] = $prev_max;
$st = $as::get_state('test');
verify_step(!str_contains($r['response'], 'fuse') && ($st['flow']['stage'] ?? '') === 'handoff'
    && ($st['flow']['handoff_reason'] ?? '') === 'manual_cannot_answer',
    'PR10 follow-up: manual evidence is tracked per device (AA-1 excerpt does not cover AA-12)');

// Codex review: the device actually named in the answer needs its own excerpt.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-1';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'AA-1 manual', 'section' => 'Power', 'content' => 'Check the AA-1 power switch.',
    'codes' => ['AA-1'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_Manual_Index::$searchCount = 0;
LISUN_Online_Chat_Manual_Index::$hitsOnce = false;
$prev_max = $as_options['lisun_online_aftersale_tool_loop_max_steps'] ?? null;
$as_options['lisun_online_aftersale_tool_loop_max_steps'] = 3;
judge_label('actionable_advice');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('manAA1wrong', 'search_manual', ['query' => 'power switch', 'product_code' => 'AA-1']),
    after_final_turn('For AA-12, check the power supply fuse and replace it if blown.'),
    after_final_turn('For AA-12, check the power supply fuse and replace it if blown.'),
];
$r = turn('The screen is still black.');
judge_label('clarification');
if ($prev_max === null) unset($as_options['lisun_online_aftersale_tool_loop_max_steps']);
else $as_options['lisun_online_aftersale_tool_loop_max_steps'] = $prev_max;
$st = $as::get_state('test');
verify_step(!str_contains($r['response'], 'fuse') && ($st['flow']['stage'] ?? '') === 'handoff'
    && ($st['flow']['handoff_reason'] ?? '') === 'manual_cannot_answer'
    && ($st['selected_product_code'] ?? '') === 'AA-1',
    'Codex review: answer naming another device needs that device own manual excerpt');

// Codex review: a manual miss must not hide later verified download evidence.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-12';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [];
LISUN_Online_Chat_Manual_Index::$software = ['- AA-12: https://example.test/aa12-software'];
$prev_max = $as_options['lisun_online_aftersale_tool_loop_max_steps'] ?? null;
$as_options['lisun_online_aftersale_tool_loop_max_steps'] = 3;
judge_label('actionable_advice');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('miss_then_dl', 'search_manual', ['query' => 'black screen', 'product_code' => 'AA-12']),
    after_tool_turn('dl_after_miss', 'get_download_links', ['product_code' => 'AA-12']),
    after_final_turn('Open https://example.test/aa12-software to download the software.'),
];
$r = turn('The screen is still black. Where can I download the software?');
judge_label('clarification');
if ($prev_max === null) unset($as_options['lisun_online_aftersale_tool_loop_max_steps']);
else $as_options['lisun_online_aftersale_tool_loop_max_steps'] = $prev_max;
$st = $as::get_state('test');
verify_step(str_contains($r['response'], 'https://example.test/aa12-software')
    && ($st['flow']['stage'] ?? '') !== 'handoff',
    'Codex review: verified download link is usable after a manual-search miss');

// PR #10 follow-up: a grounded download-link sentence is not a procedure requiring manual excerpt.
LISUN_Online_Chat_Manual_Index::$hits = [];
LISUN_Online_Chat_Manual_Index::$software = ['- AA-12: https://example.test/aa12-software'];
$wpdb->row = null; $profile = []; $lookup = $one;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [after_final_turn('not used')];
$r = turn('PILS333333');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('dlopen', 'get_download_links', ['product_code' => 'AA-12']),
    after_final_turn('Open https://example.test/aa12-software to download the software.'),
];
$r = turn('Where can I download the software?');
verify_step(str_contains($r['response'], 'https://example.test/aa12-software')
    && !str_contains($r['response'], 'passed this') && ($as::get_state('test')['flow']['stage'] ?? '') !== 'handoff',
    'PR10 follow-up: a grounded download-link reply is not rejected by the procedure gate');

// PR #10 follow-up: a procedural request phrased as a question is still procedural.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-12';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
$prev_max = $as_options['lisun_online_aftersale_tool_loop_max_steps'] ?? null;
$as_options['lisun_online_aftersale_tool_loop_max_steps'] = 2;
judge_label('actionable_advice');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_final_turn('Could you check the power supply fuse and replace it if blown?'),
    after_final_turn('Could you check the power supply fuse and replace it if blown?'),
];
$r = turn('The screen is still black.');
judge_label('clarification');
if ($prev_max === null) unset($as_options['lisun_online_aftersale_tool_loop_max_steps']);
else $as_options['lisun_online_aftersale_tool_loop_max_steps'] = $prev_max;
verify_step(!str_contains($r['response'], 'fuse') && ($as::get_state('test')['flow']['stage'] ?? '') === 'handoff',
    'PR10 follow-up: a procedural question without manual evidence is blocked');

// PR #10 follow-up: after a miss, a harmless clarification question is still allowed.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-12';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [];
judge_label('clarification');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('mempty_q', 'search_manual', ['query' => 'screen is black', 'product_code' => 'AA-12']),
    after_final_turn('What error message appears on the screen?'),
];
$r = turn('The screen is still black.');
verify_step(str_contains($r['response'], 'What error message appears')
    && ($as::get_state('test')['flow']['stage'] ?? '') !== 'handoff',
    'PR10 follow-up: a nonprocedural clarification question is allowed after a manual-search miss');

// Codex review: nontechnical acknowledgements don't need manual evidence.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
judge_label('nontechnical', 'manual_reply_without_evidence');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [after_final_turn("You're welcome!")];
$r = turn('Thanks!');
judge_label('clarification', 'manual_reply_without_evidence');
verify_step(str_contains($r['response'], 'welcome')
    && ($as::get_state('test')['flow']['stage'] ?? '') !== 'handoff',
    'Codex review: nontechnical acknowledgement is allowed without manual evidence');

// Codex review: order-data evidence cannot launder unrelated repair advice.
$wpdb->row = null; $profile = []; $lookup = $valid;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$prev_max = $as_options['lisun_online_aftersale_tool_loop_max_steps'] ?? null;
$as_options['lisun_online_aftersale_tool_loop_max_steps'] = 2;
judge_label('unsupported_or_advice', 'after_sale_reply_with_nonmanual_evidence');
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('items_for_bad', 'get_order_items'),
    after_final_turn('Check the power supply fuse and replace it if blown.'),
];
$r = turn('The screen is still black.');
if ($prev_max === null) unset($as_options['lisun_online_aftersale_tool_loop_max_steps']);
else $as_options['lisun_online_aftersale_tool_loop_max_steps'] = $prev_max;
judge_label('supported', 'after_sale_reply_with_nonmanual_evidence');
verify_step(!str_contains($r['response'], 'fuse')
    && ($as::get_state('test')['flow']['stage'] ?? '') === 'handoff',
    'Codex review: nonmanual tool evidence cannot validate unrelated troubleshooting advice');

// Codex review: oversized replies fail closed instead of only checking a prefix.
$long_reply = str_repeat('Okay. ', 1400);
$long_verdict = LISUN_Chat_NL_Judge::classify('manual_reply_without_evidence', $long_reply, []);
verify_step(($long_verdict['label'] ?? '') === 'uncertain' && ($long_verdict['source'] ?? '') === 'too_long',
    'Codex review: >5000-char reply is fail-closed (too_long), never a prefix-only verdict');

// Codex review: "first step" must not be treated as an explicit first-device choice.
$named = $valid;
$named['order']['items'][0]['name'] = 'Alpha Tester';
$named['order']['items'][1]['name'] = 'Beta Tester';
$wpdb->row = null; $profile = []; $lookup = $named;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-12';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'AA-1 manual', 'section' => 'Power', 'content' => 'Check the AA-1 switch.',
    'codes' => ['AA-1'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('ordinal_step', 'search_manual', ['query' => 'first step', 'product_code' => 'AA-1']),
    after_final_turn('You are on AA-12. Did you mean AA-1?'),
];
$r = turn('The first step did not work; the screen is still black.');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'device_locked')
    && ($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12',
    'Codex review: "first step" is not an explicit first-device choice');

// Codex review: one symptom word cannot select another instrument by name.
$named['order']['items'][0]['name'] = 'Glow Wire Test Apparatus';
$named['order']['items'][1]['name'] = 'Temperature Test Chamber';
$wpdb->row = null; $profile = []; $lookup = $named;
LISUN_Online_Chat_LLM_Failover::$toolTurns = [];
turn('PILS111111');
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-1';
$st['flow'] = ['stage' => 'describe'];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'Temperature manual', 'section' => 'Temperature', 'content' => 'Check the chamber vent.',
    'codes' => ['AA-12'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('temp_switch', 'search_manual', ['query' => 'temperature not rising', 'product_code' => 'AA-12']),
    after_final_turn('You are on AA-1. Did you mean AA-12?'),
];
$r = turn('The temperature will not rise.');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'device_locked')
    && ($as::get_state('test')['selected_product_code'] ?? '') === 'AA-1',
    'Codex review: one symptom word is not an explicit switch to another named device');

// Codex review: a bare diagnostic reading must not select the first device.
$st = $as::get_state('test');
$st['selected_product_code'] = 'AA-12';
$st['flow'] = ['stage' => 'guide', 'attempts' => 1, 'summary' => ['symptoms' => ['it does not start'], 'goal' => '']];
$wpdb->row['data'] = json_encode($st);
LISUN_Online_Chat_Manual_Index::$hits = [[
    'manual_title' => 'AA-1 manual', 'section' => 'Power', 'content' => 'Check the switch.',
    'codes' => ['AA-1'], 'manual_url' => '', 'score' => 0.9,
]];
LISUN_Online_Chat_LLM_Failover::$toolTurns = [
    after_tool_turn('numeric_switch', 'search_manual', ['query' => '1', 'product_code' => 'AA-1']),
    after_final_turn('You are on AA-12. Could you confirm which device you mean?'),
];
$r = turn('1');
$last = end(LISUN_Online_Chat_LLM_Failover::$lastToolMessages);
verify_step(str_contains(($last['content'] ?? ''), 'device_locked')
    && ($as::get_state('test')['selected_product_code'] ?? '') === 'AA-12',
    'Codex review: bare numeric diagnostic reply cannot switch the selected device');

LISUN_Online_Chat_Manual_Index::$software = [];
LISUN_Online_Chat_Manual_Index::$hits = [];
$as_options['lisun_online_aftersale_tool_loop'] = 'off';

// Multi-bubble replies must preserve their shape while being localized.
$rc = new ReflectionClass($as);
$reply = $rc->getMethod('reply');
if (PHP_VERSION_ID < 80100) $reply->setAccessible(true);
$pq = $rc->getProperty('current_query');
$ph = $rc->getProperty('current_history');
if (PHP_VERSION_ID < 80100) { $pq->setAccessible(true); $ph->setAccessible(true); }
$old_q = $pq->getValue(); $old_h = $ph->getValue();
$pq->setValue(null, '我要下载链接'); $ph->setValue(null, []);
$multi = $reply->invoke(null, "Here is the first bubble.\n\nSecond bubble follows.", [], [
    ['type' => 'status', 'content' => 'One moment — let me pull up your order.'],
    ['type' => 'text', 'content' => 'Here is the first bubble.'],
    ['type' => 'text', 'content' => 'Second bubble follows.'],
]);
$all_zh = count($multi['messages'] ?? []) === 3;
foreach ($multi['messages'] ?? [] as $i => $bubble) {
    if ($i === 0 && ($bubble['type'] ?? '') !== 'status') $all_zh = false;
    if (!preg_match('/\p{Han}/u', (string) ($bubble['content'] ?? ''))) $all_zh = false;
}
verify_step($all_zh, 'multi-bubble reply: translation keeps bubble count/types and localizes every bubble');
$pq->setValue(null, $old_q); $ph->setValue(null, $old_h);
