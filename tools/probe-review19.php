<?php
// Intent-driven download branch: seed config options + verify old keyword helper is gone.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
$fail = 0;
function check($label, $ok) { global $fail; if (!$ok) $fail++; echo ($ok ? '✅ ' : '❌ ') . $label . "\n"; }
$defaults = [
    'lisun_online_aftersale_download_text' => "Here is the software download link for {code}:\n{links}",
    'lisun_online_aftersale_download_clarify_text' => 'Just to check — are you asking for the download link, or are you having trouble installing it?',
];
foreach ($defaults as $k => $v) {
    if (get_option($k, null) === null) add_option($k, $v);
    check("option {$k} present", get_option($k, '') === $v);
}
check('keyword intent helper removed', !method_exists('LISUN_Online_Chat_After_Sale', 'is_software_download_request'));
check('normalize_intent exists', method_exists('LISUN_Online_Chat_After_Sale', 'normalize_intent'));
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
