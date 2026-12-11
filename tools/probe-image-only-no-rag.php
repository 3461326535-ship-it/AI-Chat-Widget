<?php
// 只能命令行跑：这个脚本会加载 WordPress、调图片匹配和 Engine::generate_response()，
// 用的是站点真实 API 凭据，并且绕过了 /chat 的会话限流。部署后若能通过 HTTP 访问，
// 反复请求就会持续消耗付费 API 和 PHP 工人。
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

/**
 * 验证「只发图 + 图片无命中 + 不走文本检索」。
 *
 * 复现客户端真实形态：/chat 先存消息再取历史，8 秒窗口内会把消息合成
 * "占位句\n---\n占位句"。这里直接把这种拼接形态喂给引擎，确认：
 *   1. 图片匹配不出结果
 *   2. 检索上下文里没有知识库/产品行（即没有拿占位句去检索）
 */
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
foreach (['class-validator','class-llm','class-vector-codec','class-session','class-engine',
          'class-rag','class-image-embedding','class-text-embedding','class-product-embedding',
          'class-stage-analyzer','class-model-tokens','class-image-phash'] as $c) {
    $f = WP_PLUGIN_DIR . '/lisun-online-chat/includes/' . $c . '.php';
    if (is_file($f)) require_once $f;
}

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

// 造一张"不在目录里"的图：纯色 PNG（phash 与任何产品图都不接近）
$upload = wp_upload_dir();
$dir = trailingslashit($upload['basedir']) . 'lisun-image-index';
if (!is_dir($dir)) wp_mkdir_p($dir);
$probe = $dir . '/probe-unrelated-' . substr(md5((string) time()), 0, 8) . '.png';
$img = imagecreatetruecolor(600, 600);
imagefill($img, 0, 0, imagecolorallocate($img, 17, 139, 211));
imagepng($img, $probe);
$probeUrl = trailingslashit($upload['baseurl']) . 'lisun-image-index/' . basename($probe);
printf("探针图片: %s (%d bytes)\n\n", basename($probe), filesize($probe));

$placeholder = 'please look at this image.';
// 前端真实形态：lisun-upload.js:172 会把附件标记追加在占位句后面
$asSent = $placeholder . "\n\n[Image](" . $probeUrl . ')';
// 再加上 /chat 的快速消息合并形态
$merged = $asSent . "\n---\n" . $asSent;

echo "[1] 占位句判定\n";
check('原始单句被认作占位', LISUN_Online_Chat_Engine::is_image_placeholder_query($placeholder));
check('前端真实形态（占位句 + [Image] 标记）被认作占位',
    LISUN_Online_Chat_Engine::is_image_placeholder_query($asSent), mb_substr($asSent, 0, 80));
check('再叠加合并分隔符仍被认作占位',
    LISUN_Online_Chat_Engine::is_image_placeholder_query($merged));

echo "\n[2] 图片匹配（应当无命中）\n";
$m = LISUN_Online_Chat_Image_Embedding::match_user_image($probeUrl, 3);
printf("  match_user_image: reason=%s, %d 个匹配\n",
    $m['reason'] ?? '?', count($m['matches'] ?? []));
check('无命中的图不返回产品', empty($m['matches']));

echo "\n[3] 引擎端到端（占位句 + 无命中图）\n";
$profile = ['name'=>'','company'=>'','email'=>'','phone'=>'','country'=>'',
    'productInterest'=>[], 'quantity'=>'','application'=>'',
    'emailSent'=>false,'emailSentAt'=>0,'emailMsgCount'=>0];

$t0 = microtime(true);
$out = LISUN_Online_Chat_Engine::generate_response($merged, [], '', 'pre_sale', [$probeUrl], [], $profile, null);
$elapsed = microtime(true) - $t0;
$sources = (array) ($out['sources'] ?? []);
printf("  耗时 %.1fs，sources %d 条\n", $elapsed, count($sources));
foreach (array_slice($sources, 0, 5) as $i => $s) {
    printf("    #%d code=%s type=%s score=%.3f\n", $i + 1,
        (string) ($s['code'] ?? '(空)'), (string) ($s['source_type'] ?? '?'), (float) ($s['score'] ?? 0));
}
check('没有检索出知识/产品', empty($sources), count($sources) . ' 条');

$reply = (string) ($out['response'] ?? '');
printf("\n  回复：%s\n", mb_substr(str_replace("\n", ' ', $reply), 0, 240));
check('回复不为空', $reply !== '');
// 占位句不该被当成问题去回答；回复里不应出现"根据知识库/资料"式的检索口吻
check('回复没有把占位句当产品问题', stripos($reply, 'integrating sphere') === false);

@unlink($probe);
echo "\n探针图片已删除\n";

echo "\n" . str_repeat('-', 70) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
