<?php
/**
 * 端到端验证：带图片调引擎，确认图片真的被送到模型并被理解。
 *
 * 生成一张红底蓝方块的 PNG，上传后拿 URL 走 generate_response，
 * 看回复有没有提到颜色。若回复说"看不到图/请分享链接"，说明图片仍被丢弃。
 *
 * 用法：php tools/probe-vision-e2e.php --wp-load=...
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$wpLoad = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $wpLoad = substr($arg, 10);
}
if ($wpLoad === '' || !is_file($wpLoad)) { fwrite(STDERR, "need --wp-load=\n"); exit(2); }

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $wpLoad;

if (!defined('LISUN_ONLINE_CHAT_DIR')) {
    define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
}
foreach (['class-validator','class-llm','class-vector-codec','class-session','class-engine',
          'class-rag','class-image-embedding','class-text-embedding','class-product-embedding',
          'class-stage-analyzer','class-model-tokens'] as $cls) {
    $f = LISUN_ONLINE_CHAT_DIR . 'includes/' . $cls . '.php';
    if (is_file($f)) require_once $f;
}

/* 1) 造图并保存到 uploads，拿到真实 URL（和前端上传后的形态一致） */
if (!function_exists('imagecreatetruecolor')) { fwrite(STDERR, "GD missing\n"); exit(2); }
$im = imagecreatetruecolor(160, 160);
$red  = imagecolorallocate($im, 220, 30, 30);
$blue = imagecolorallocate($im, 30, 60, 220);
imagefilledrectangle($im, 0, 0, 159, 159, $red);
imagefilledrectangle($im, 50, 50, 110, 110, $blue);
$up = wp_upload_dir();
$dir = $up['basedir'] . '/lisun-chat/vision-test';
if (!is_dir($dir)) wp_mkdir_p($dir);
$file = $dir . '/probe-' . time() . '.png';
imagepng($im, $file);
imagedestroy($im);
$url = $up['baseurl'] . '/lisun-chat/vision-test/' . basename($file);
echo "image: {$url}\n";
echo "（红底 + 中央蓝色方块，160x160）\n\n";

/* 2) 检查 provider 的 vision 能力与 provider 顺序 */
$failover = new LISUN_Online_Chat_LLM_Failover();
$ref = new ReflectionClass($failover);
$prop = $ref->getProperty('providers');
$prop->setAccessible(true);
$providers = $prop->getValue($failover);
echo "=== provider 视觉能力 ===\n";
foreach ($providers as $p) {
    printf("  %-10s vision=%s\n", $p->get_id(), $p->supports_vision() ? 'YES' : 'no');
}
echo "\n";

/* 3) 走完整引擎，带图片提问 */
$profile = [
    'name' => '', 'company' => '', 'email' => '', 'phone' => '', 'country' => '',
    'productInterest' => [], 'quantity' => '', 'application' => '',
    'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0,
];
$q = 'What is in this image? Describe the colors and shapes briefly.';
$out = LISUN_Online_Chat_Engine::generate_response($q, [], '', 'pre_sale', [$url], [], $profile, null);
$reply = (string) ($out['response'] ?? '');
echo "=== 引擎回复（source={$out['source']}）===\n";
echo $reply . "\n\n";

$lower = strtolower($reply);
$mentionsColor = (strpos($lower, 'red') !== false || strpos($lower, 'blue') !== false);
$deflects = (strpos($lower, 'share the link') !== false || strpos($lower, 'could you share') !== false
          || strpos($lower, "can't see") !== false || strpos($lower, 'cannot see') !== false);

echo "=== 判定 ===\n";
printf("  提到红/蓝: %s\n", $mentionsColor ? 'YES' : 'NO');
printf("  推脱要链接: %s\n", $deflects ? 'YES（图片没送到模型）' : 'no');
echo ($mentionsColor && !$deflects)
    ? "  ✅ 通过：图片被模型看到了\n"
    : "  ❌ 失败：图片没有被理解\n";
