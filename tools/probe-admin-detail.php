<?php
// Verify admin lead detail: per-bubble render, clickable URLs, product-source link, lightbox.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$sid = '723a056c-e0dc-40d3-9e53-149ac1be66a5';
$msgs = LISUN_Online_Chat_Session::get_messages($sid);
$expected = 0;
foreach ($msgs as $m) { $b = !empty($m['bubbles']) ? json_decode($m['bubbles'], true) : []; $expected += (is_array($b) && $b) ? count($b) : 1; }
echo "messages=" . count($msgs) . " expected bubbles={$expected}\n";
ob_start(); LISUN_Online_Chat_Leads::render_detail($sid); $html = ob_get_clean();
@file_put_contents('/tmp/admin-detail-723.html', $html);
echo "detail html length=" . strlen($html) . " bubble divs=" . substr_count($html, 'class="ld-bubble"') . "\n";
check('admin detail splits bubbles (count matches stored bubbles)', substr_count($html, 'class="ld-bubble"') === $expected, (string) substr_count($html, 'class="ld-bubble"'));
check('admin lightbox CSS+JS present', strpos($html, 'ld-img-lightbox') !== false);
check('software URL clickable in reply text', strpos($html, 'href="https://lisungroup.myqnapcloud.com:5001/share.cgi') !== false);
check('order-item source has a product link', strpos($html, 'href="https://demo1.lisungroup.com/products/integrating-sphere/portable-ccd-spectroradiometer.html"') !== false);
$state = LISUN_Online_Chat_After_Sale::get_state($sid);
$as = 'LISUN_Online_Chat_After_Sale';
$rm = (new ReflectionClass($as))->getMethod('order_sources');
$rm->setAccessible(true);
$src = $rm->invoke(null, $state);
echo '  first source url: ' . ($src[0]['url'] ?? '(none)') . "\n";
check('order_sources() returns product URL', strpos($src[0]['url'] ?? '', '/products/') !== false);
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
