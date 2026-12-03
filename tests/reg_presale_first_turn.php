<?php
/** Regression: first pre-sale reply is generated from the form message, with
 * one category-specific question and without a canned greeting/contact ask. */
require_once __DIR__ . '/_bootstrap.php';
$GLOBALS['__options'] = ['lisun_online_stage_max_questions' => 1];
function get_option($k, $d = false) { return $GLOBALS['__options'][$k] ?? $d; }
function get_transient($n) { return false; }
function set_transient($n, $v, $t) { return true; }
function lisun_online_chat_default_prompt_presale() { return 'You are {agent_name}.'; }
function lisun_online_chat_default_prompt_aftersale() { return 'Ask for PI first.'; }
$root = dirname(__DIR__);
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', $root . '/');
require_once $root . '/includes/class-llm.php';
require_once $root . '/includes/class-stage-analyzer.php';
require_once $root . '/includes/class-engine.php';
$failed = 0;
function check($label, $ok) { global $failed; echo ($ok ? 'PASS' : 'FAIL') . " $label\n"; if (!$ok) $failed++; }

$profile = ['application' => 'I need a temperature humidity test chamber'];
$history = [['role' => 'user', 'content' => $profile['application']]];
$category = new ReflectionProperty('LISUN_Online_Chat_Engine', 'current_category');
$category->setValue(null, 'Environmental Test Chamber');
(new ReflectionProperty('LISUN_Online_Chat_Engine', 'current_profile'))->setValue(null, $profile);
(new ReflectionProperty('LISUN_Online_Chat_Engine', 'current_history'))->setValue(null, $history);
$stage = LISUN_Online_Chat_Stage_Analyzer::analyze($profile, $history);
check('stage would otherwise ask generic EUT', strpos($stage['next_question'], 'product(s)') !== false);
$stagePrompt = (new ReflectionMethod('LISUN_Online_Chat_Engine', 'stage_instruction_for_category'))
    ->invoke(null, $stage, '', 'pre_sale');
check('stage asks chamber dimensions instead', strpos($stagePrompt, 'DUT dimensions and weight') !== false);
check('stage does not ask generic EUT', strpos($stagePrompt, 'product(s) do you need to test') === false);
$prompt = (new ReflectionMethod('LISUN_Online_Chat_Engine', 'build_system_prompt'))
    ->invoke(null, '', '', false, 'pre_sale');
check('first turn announces brief LLM introduction', strpos($prompt, 'This is your FIRST reply') !== false);
check('agent placeholder resolved as Sam', strpos($prompt, 'briefly as Sam at LISUN') !== false);
check('form message available to LLM', strpos($prompt, $profile['application']) !== false);

$profile['conversationStage'] = 1;
$profile['stageQuestionsAsked'] = 1;
$profile['stagePendingQuestions'] = ['parameters', 'standards'];
$next = LISUN_Online_Chat_Stage_Analyzer::analyze($profile, $history);
check('pending queue cannot bypass exhausted quota', $next['locked'] && !$next['next_question']);

$api = file_get_contents($root . '/includes/class-chat-api.php');
$bundle = file_get_contents($root . '/assets/js/lisun-chat.js');
check('server skips canned pre-sale greeting when form has message',
    strpos($api, "\$consult_type === 'pre_sale' && trim(\$message) !== ''") !== false);
check('FAB posts pre-sale form message to LLM chat', strpos($bundle, 'await av(Je)') !== false);
check('FAB does not locally display canned pre-sale greeting',
    strpos($bundle, 'pattern:L==="pre_sale"?"ai:sam_intro"') === false);
check('after-sale still retains PI intro', strpos($bundle, 'pattern:"ai:jacky_intro"') !== false);

echo $failed ? "FAILED $failed\n" : "ALL PASS\n";
exit($failed ? 1 : 0);
