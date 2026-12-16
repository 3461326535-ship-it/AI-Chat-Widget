<?php
require_once __DIR__ . '/../includes/class-conversation.php';
require_once __DIR__ . '/../includes/class-email.php';
function expect_chat($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
}
class LISUN_Online_Chat_Session {
    static function set_chat_preference() {}
    static function get_profile($sid) { return ['chatPreference' => 'no_followup']; }
}
[$choice, $text] = LISUN_Chat_Preference::turn('Thanks, that is all. No follow-up, please.');
expect_chat($choice === 'no_followup' && $text && !str_contains($text, 'quote'), 'explicit opt out');
expect_chat(LISUN_Chat_Preference::turn('What is ZRS-3H?', $choice) === ['no_followup', null], 'continue answering without resubscribing');
expect_chat(LISUN_Chat_Preference::turn('不用报价了，谢谢。')[0] === 'no_quote', 'decline quote');
expect_chat(LISUN_Chat_Preference::turn('不用报价了，重量是多少？')[1] === null, 'mixed request');
expect_chat(LISUN_Chat_Preference::turn('No follow-up yet, please contact me.')[0] === '', 'missing follow-up is not refusal');
expect_chat(LISUN_Chat_Preference::turn('No follow-up questions please.')[0] === '', 'style preference');
expect_chat(LISUN_Chat_Preference::turn('Thanks, that is all.')[0] === 'closed', 'goodbye preserves requested outreach');
expect_chat(!LISUN_Online_Chat_Email::send_lead_notification('sid', [], []), 'queued lead');
expect_chat(!LISUN_Online_Chat_Email::send_customer_recap('sid', [], []), 'queued recap');
expect_chat(!LISUN_Online_Chat_Email::send_correction_recap('sid', [], ''), 'queued correction');
$first = ['role'=>'user','content'=>'A','created_at'=>'2026-12-16 12:00:00'];
$last = ['role'=>'user','content'=>'B'];
$merge = static fn($history, $now) => LISUN_Chat_Preference::merge('B', $history, $now, 8000);
expect_chat($merge([$first, $last], '2026-12-16 12:00:04') === "A\n---\nB", 'rapid fragments');
expect_chat($merge([$first, ['role'=>'assistant'], $last], '2026-12-16 12:00:04') === 'B', 'answered turn');
expect_chat($merge([$first, $last], '2026-12-16 11:59:59') === 'B', 'future timestamp');
function do_action($name, $steps) { $GLOBALS['timings'] = $steps; }
LISUN_Chat_Timing::request(static fn() => LISUN_Chat_Tools::read('search_manual', static fn() => ['private']));
expect_chat(array_keys($GLOBALS['timings']) === ['search_manual', 'total'], 'timing fields only');
