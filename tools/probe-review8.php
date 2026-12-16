<?php
// Review round 8: image cleanup must exempt the permanent PI help images.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$up = wp_upload_dir();
$base = rtrim($up['basedir'], '/') . '/lisun-chat/';
$real1 = $base . 'pi-location-invoice.png';
$real2 = $base . 'pi-location-warranty.png';
check('pi help images exist before cleanup', is_file($real1) && is_file($real2));
$dir = $base . 'probe-review8/';
if (!is_dir($dir)) mkdir($dir, 0755, true);
$keep_copy = $dir . 'pi-location-invoice.png';
$old_temp = $dir . 'old-temp.png';
file_put_contents($keep_copy, 'x');
file_put_contents($old_temp, 'x');
touch($keep_copy, time() - 8 * DAY_IN_SECONDS);
touch($old_temp, time() - 8 * DAY_IN_SECONDS);
lisun_online_cleanup_images();
check('permanent pi help image kept after cleanup', is_file($real1) && is_file($real2));
check('same-named old file in subdir kept (exempt by filename)', is_file($keep_copy));
check('ordinary old temp file deleted', !is_file($old_temp));
@unlink($keep_copy);
@rmdir($dir);
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
