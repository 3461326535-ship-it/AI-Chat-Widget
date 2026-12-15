<?php
// After-sale greeting: fixed intro + LLM line based on form + PI request + 2 PI-help image bubbles.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$profile = ['name' => 'jhibon smith', 'company' => 'qsx ltd', 'application' => 'hi', 'productInterest' => ['ZRS-3H']];
$msgs = LISUN_Online_Chat_After_Sale::greeting_messages($profile);
foreach ($msgs as $i => $m) echo "  [$i] " . substr(str_replace("\n", ' ', $m['content']), 0, 200) . "\n";
$txt = implode("\n", array_map(fn($m) => $m['content'], $msgs));
check('fixed intro present', strpos($txt, 'this is Jacky, the Service Support Engineer here.') !== false);
check('acknowledges form info (llm)', strpos($txt, 'qsx ltd') !== false || stripos($txt, 'reaching out') !== false);
check('asks for PI', stripos($txt, 'PI number') !== false);
$imgs = array_values(array_filter($msgs, fn($m) => strpos($m['content'], '[Image](') === 0));
check('2 image bubbles', count($imgs) === 2, (string) count($imgs));
$up = wp_upload_dir();
foreach ($imgs as $m) {
    preg_match('/\[Image\]\(([^)]+)\)/', $m['content'], $mm);
    $url = $mm[1] ?? '';
    $local = $up['basedir'] . '/lisun-chat/' . basename($url);
    // Server-side loopback HTTP to its own domain fails (0); check the file directly.
    check('image file exists: ' . basename($url), is_file($local) && filesize($local) > 1000, $local);
}
// no form info → ack line optional but intro + ask still there
$q = LISUN_Online_Chat_After_Sale::greeting_messages(['name' => 'Alice']);
check('minimal profile still greets', strpos(implode("\n", array_column($q, 'content')), 'Hi Alice, this is Jacky') !== false);
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
