<?php
// Verify ERP connection settings live in the admin settings page (no hard-coded config).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

echo "[1] ERP class has no hard-coded address\n";
$src = file_get_contents(WP_PLUGIN_DIR . '/lisun-online-chat/includes/class-erp.php');
check('no 3322.org address in class-erp.php', strpos($src, '3322.org') === false);
check('no DEFAULT_URL constant', strpos($src, 'DEFAULT_URL') === false);
check('base_url comes from option', strpos($src, "get_option('lisun_online_erp_url'") !== false);

echo "\n[2] Option values are set (configured via admin settings)\n";
check('url set', LISUN_Online_Chat_ERP::base_url() !== '', LISUN_Online_Chat_ERP::base_url());
check('user set', (string) get_option('lisun_online_erp_user') !== '', (string) get_option('lisun_online_erp_user'));
check('pass set', strlen((string) get_option('lisun_online_erp_pass')) > 0, 'len=' . strlen((string) get_option('lisun_online_erp_pass')));
check('is_configured', LISUN_Online_Chat_ERP::is_configured());

echo "\n[3] Settings page renders the ERP card\n";
require_once ABSPATH . 'wp-admin/includes/template.php';
LISUN_Online_Chat_Settings::register_settings();
global $wp_settings_fields;
$fields = $wp_settings_fields['lisun-online-chat']['lisun_online_erp'] ?? [];
check('3 ERP fields registered', count($fields) === 3, implode(',', array_keys($fields)));
$fn = Closure::bind(static function () { self::render_tab_conversation(); }, null, 'LISUN_Online_Chat_Settings');
ob_start(); $fn(); $html = ob_get_clean();
check('renders ERP URL input', strpos($html, 'name="lisun_online_erp_url"') !== false);
check('renders ERP user input', strpos($html, 'name="lisun_online_erp_user"') !== false);
check('renders ERP password input', strpos($html, 'name="lisun_online_erp_pass"') !== false);

echo "\n[4] Empty URL = not configured (no fallback)\n";
$saved = get_option('lisun_online_erp_url');
update_option('lisun_online_erp_url', '');
check('is_configured false without URL', !LISUN_Online_Chat_ERP::is_configured());
$res = LISUN_Online_Chat_ERP::lookup_pi('PILS20260654');
check('lookup returns not_configured', ($res['ok'] ?? true) === false && ($res['error'] ?? '') === 'not_configured', json_encode($res));
update_option('lisun_online_erp_url', $saved);
check('restored URL', LISUN_Online_Chat_ERP::is_configured());

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
