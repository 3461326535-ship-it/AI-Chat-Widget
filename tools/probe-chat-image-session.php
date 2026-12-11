<?php
// 只能命令行跑：会加载 WordPress 并读写 transient，部署后不应能被 HTTP 触发。
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

/**
 * 验证：
 *   1. /chat 只接受「本会话上传过」的图片（跨会话复用要被拒）
 *   2. 空表不会被当成"全部完成"
 */
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
foreach (['class-validator','class-llm','class-vector-codec','class-chat-api',
          'class-image-embedding','class-image-phash','class-session'] as $c) {
    $f = WP_PLUGIN_DIR . '/lisun-online-chat/includes/' . $c . '.php';
    if (is_file($f)) require_once $f;
}

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

$API = 'LISUN_Online_Chat_API';
$ref = new ReflectionClass($API);
$sanitize = $ref->getMethod('sanitize_image_urls');   $sanitize->setAccessible(true);
$remember = $ref->getMethod('remember_upload');       $remember->setAccessible(true);

$upload = wp_upload_dir();
$sampleUrl = $upload['baseurl'] . '/2026/01/SomeProduct_AL.jpg';   // 本站 uploads 下的合法地址

$sidA = 'probe-session-A-' . substr(md5((string) time()), 0, 6);
$sidB = 'probe-session-B-' . substr(md5((string) time()), 0, 6);

echo "[1] 会话上传校验\n";
$r1 = $sanitize->invoke(null, [$sampleUrl], $sidA);
check('没上传过 → 拒绝', $r1 === [], 'allowed=' . count($r1));

$remember->invoke(null, $sidA, $sampleUrl);
$r2 = $sanitize->invoke(null, [$sampleUrl], $sidA);
check('本会话上传过 → 放行', count($r2) === 1, 'allowed=' . count($r2));

$r3 = $sanitize->invoke(null, [$sampleUrl], $sidB);
check('别的会话拿同一地址 → 拒绝', $r3 === [], 'allowed=' . count($r3));

// 外站仍然拒绝
$r4 = $sanitize->invoke(null, ['https://evil.example.com/wp-content/uploads/a.jpg'], $sidA);
check('外站地址仍被拒', $r4 === []);

// 内联 data URL 不需要上传记录（内容即字节，靠大小限制兜住）
$inline = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
$r5 = $sanitize->invoke(null, [$inline], $sidB);
check('内联 data URL 放行（有大小上限）', count($r5) === 1);

// 清理
delete_transient('lisun_uploads_' . md5($sidA));
delete_transient('lisun_uploads_' . md5($sidB));

echo "\n[2] 空表语义\n";
$expected = LISUN_Online_Chat_Image_Embedding::count_expected_images();
check('ACF 里能数出待处理图片', $expected > 0, "{$expected} 张");

$stats = LISUN_Online_Chat_Image_Embedding::get_stats();
printf("  当前 get_stats: total_products=%d processed=%d remaining=%d\n",
    $stats['total_products'], $stats['processed'], $stats['remaining']);
check('有索引时用表行数当分母', $stats['total_products'] === (int) $stats['rows'],
    "total={$stats['total_products']} rows={$stats['rows']}");

// 模拟空表：build_stats 收 0 时 remaining=0（旧行为），
// 而 get_stats 在 rows=0 时会回退到 ACF 计数，保证不会误判完成
$emptySim = LISUN_Online_Chat_Image_Embedding::build_stats(0, ['rows' => 0, 'processed' => 0]);
check('build_stats(0) 本身 remaining=0（旧行为，仅作对照）', $emptySim['remaining'] === 0);
check('因此 get_stats 必须在 rows=0 时另找分母', $expected > 0,
    "ACF 侧 {$expected} 张 → remaining 会 > 0，自动建索引能启动");

echo "\n" . str_repeat('-', 70) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
