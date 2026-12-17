<?php
// Exercise the real close handler and its deferred worker without sending SMTP.
require_once __DIR__ . '/../includes/class-conversation.php';
require_once __DIR__ . '/../includes/class-chat-api.php';
function get_option($key, $default = '') { return $default; }
function sanitize_text_field($text) { return $text; }
function add_action($name, $fn) {
    if ($name === 'shutdown') $GLOBALS['workers'][] = $fn;
}
class WP_REST_Response {
    public function __construct($data, $status) {}
}
class LISUN_Online_Chat_Session {
    public static $profile, $messages;
    static function get_or_create_session_id($source) { return 'qa'; }
    static function capture_tracking_data($sid) {}
    static function get_profile($sid) { return self::$profile; }
    static function save_profile($sid, $profile) { self::$profile = $profile; }
    static function get_messages($sid) { return self::$messages; }
    static function get_message_count($sid) { return count(self::$messages); }
    static function add_message($sid, $role, $content) { self::$messages[] = compact('role', 'content'); }
}
class LISUN_Online_Chat_Email {
    public static $calls = [];
    static function send_lead_notification($sid, $profile, $messages) { self::$calls[] = 'lead'; return true; }
    static function send_customer_recap($sid, $profile, $messages) { self::$calls[] = 'recap'; return true; }
}
$request = new class {
    function get_json_params() { return ['consultType'=>'pre_sale']; }
};
foreach (['No quote needed. How does this work?', '请不要再跟进了，谢谢。', 'Thanks, bye.'] as $text) {
    LISUN_Online_Chat_Session::$profile = ['email'=>'qa@example.com', 'application'=>'Product information'];
    LISUN_Online_Chat_Session::$messages = [['role'=>'user','content'=>$text,'id'=>3]];
    LISUN_Online_Chat_Email::$calls = [];
    for ($i=0; $i<2; $i++) {
        $workers = [];
        LISUN_Online_Chat_API::handle_close($request);
        foreach ($workers as $worker) $worker();
    }
    if (LISUN_Online_Chat_Email::$calls !== ['lead','recap']) throw new RuntimeException('Incorrect mail count on repeated close');
}
echo "PASS close sends one notification and one recap per conversation\n";

