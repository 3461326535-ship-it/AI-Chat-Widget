<?php
// Verify after-sale schema initializer is on init (before REST), and boundary reset patch present.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
check('after-sale schema initializer hooked to init', has_action('init', 'lisun_online_chat_ensure_after_sale_schema') !== false);
$t = $wpdb->prefix . 'lisun_pi_checks';
$exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t;
check('lisun_pi_checks table exists', (bool) $exists);
$src = file_get_contents('/www/wwwroot/demo1.lisungroup.com/wp-content/plugins/lisun-online-chat/includes/class-after-sale.php');
check('reset_flow_keeping_boundary helper present + used 4x', substr_count($src, 'reset_flow_keeping_boundary') >= 4);
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
