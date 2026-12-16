<?php
// Review: only the complete untouched legacy after-sale default may be auto-replaced.
$root = dirname(__DIR__);
define('LISUN_ONLINE_CHAT_DIR', $root . '/');
require_once $root . '/includes/class-engine.php';
require_once __DIR__ . '/_reflect.php';

$GLOBALS['opts'] = [];
$GLOBALS['updates'] = 0;
function get_option($k, $d = '') { return array_key_exists($k, $GLOBALS['opts']) ? $GLOBALS['opts'][$k] : $d; }
function update_option($k, $v) { $GLOBALS['opts'][$k] = $v; $GLOBALS['updates']++; return true; }
function lisun_online_chat_default_prompt_aftersale() { return 'NEW DEFAULT'; }
function verify_step($ok, $label) { if (!$ok) throw new RuntimeException($label); echo "OK $label\n"; }

$m = lisun_method('LISUN_Online_Chat_Engine', 'get_system_prompt');

$legacy = file_get_contents(__DIR__ . '/legacy_aftersale_prompt.txt');
$GLOBALS['opts']['lisun_online_system_prompt_aftersale'] = $legacy;
$GLOBALS['updates'] = 0;
$out = $m->invoke(null, 'after_sale');
verify_step($out === 'NEW DEFAULT' && $GLOBALS['updates'] === 1
    && $GLOBALS['opts']['lisun_online_system_prompt_aftersale'] === 'NEW DEFAULT', 'exact legacy default is migrated to the new default');

$custom = "Custom rules: always mention the glow wire.\n\nBe patient and thorough with the customer.\n";
$GLOBALS['opts']['lisun_online_system_prompt_aftersale'] = $custom;
$GLOBALS['updates'] = 0;
$out = $m->invoke(null, 'after_sale');
verify_step($out === $custom && $GLOBALS['updates'] === 0, 'customized prompt containing legacy phrase is preserved');

$custom2 = $legacy . "\nExtra admin rule: Be concise.";
$GLOBALS['opts']['lisun_online_system_prompt_aftersale'] = $custom2;
$GLOBALS['updates'] = 0;
$out = $m->invoke(null, 'after_sale');
verify_step(strpos($out, 'Extra admin rule') !== false && $out !== 'NEW DEFAULT' && $GLOBALS['updates'] === 0, 'modified legacy default is preserved');
