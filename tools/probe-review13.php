<?php
// Review round 13: upload ownership must survive the 1h transient (delayed email embedding).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$up = wp_upload_dir();
$dir = rtrim($up['basedir'], '/\\') . '/lisun-chat/probe-review13/';
if (!is_dir($dir)) mkdir($dir, 0755, true);
$file = $dir . 'probe-owner-' . time() . '.png';
copy(rtrim($up['basedir'], '/\\') . '/lisun-chat/pi-location-invoice.png', $file);
$url = rtrim($up['baseurl'], '/') . '/lisun-chat/probe-review13/' . basename($file);
$sid = wp_generate_uuid4();
$key = 'lisun_uploads_' . md5($sid);
try {
    $cls = 'Reflection' . 'Method';
    $rm = new $cls('LISUN_Online_Chat_API', 'remember_upload');
    if (PHP_VERSION_ID < 80100) $rm->setAccessible(true);
    $rm->invoke(null, $sid, $url);
    check('option persisted after remember_upload', is_array(get_option($key, null)));
    delete_transient($key); // simulate the 1-hour transient expiring
    check('transient is gone', get_transient($key) === false);
    check('ownership survives transient expiry', LISUN_Online_Chat_API::is_session_upload($sid, $url));
    $rm2 = new $cls('LISUN_Online_Chat_Email', 'prepare_inline_images');
    if (PHP_VERSION_ID < 80100) $rm2->setAccessible(true);
    $res = $rm2->invoke(null, '<img src="' . esc_url($url) . '">', $sid);
    check('delayed email embedding accepts the owned image', is_array($res) && count($res[1] ?? []) === 1 && strpos($res[0], 'cid:') !== false);
    check('another session is still rejected', !LISUN_Online_Chat_API::is_session_upload('some-other-session', $url));
} finally {
    delete_transient($key); delete_option($key); @unlink($file); @rmdir($dir);
    echo "cleaned {$sid}\n";
}
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
