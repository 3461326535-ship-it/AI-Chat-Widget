<?php
class LISUN_Chat_Timing {
    public static function measure($name, $fn) { return $fn(); }
}
class LISUN_Online_Chat_LLM_Failover {
    public static $next = '{}';
    public static $payload = null;
    public function has_providers() { return true; }
    public function generate($system, $messages, $images = []) {
        self::$payload = json_decode($messages[0]['content'], true);
        return ['response' => self::$next, 'source' => 'mock'];
    }
}
require_once dirname(__DIR__) . '/includes/class-nl-judge.php';

LISUN_Online_Chat_LLM_Failover::$next = '{"label":"affirmative"}';
$v = LISUN_Chat_NL_Judge::classify('confirmation', 'Yes, that is correct.', ['previous_assistant_message' => 'Please confirm the issue.']);
if (($v['label'] ?? '') !== 'affirmative') throw new RuntimeException('confirmation label');
if (LISUN_Online_Chat_LLM_Failover::$payload['customer_message'] !== 'Yes, that is correct.') throw new RuntimeException('customer_message not populated');
if (LISUN_Online_Chat_LLM_Failover::$payload['candidate_reply'] !== null) throw new RuntimeException('customer task should not use candidate_reply');
if (LISUN_Online_Chat_LLM_Failover::$payload['previous_assistant_message'] !== 'Please confirm the issue.') throw new RuntimeException('previous assistant context lost');

LISUN_Online_Chat_LLM_Failover::$next = '{"label":"safe"}';
$v = LISUN_Chat_NL_Judge::classify('security_review', 'Install the driver normally.');
if (($v['label'] ?? '') !== 'safe') throw new RuntimeException('security label');
if (LISUN_Online_Chat_LLM_Failover::$payload['candidate_reply'] !== 'Install the driver normally.') throw new RuntimeException('reply task candidate_reply lost');
if (LISUN_Online_Chat_LLM_Failover::$payload['customer_message'] !== '') throw new RuntimeException('reply task customer_message should come from context, not candidate');

echo "OK nl judge payload separates customer-message tasks from candidate-reply tasks\n";
