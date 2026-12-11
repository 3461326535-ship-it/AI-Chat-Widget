<?php
/**
 * 端到端复现：只发一张图（无文字），看引擎拿到什么上下文、回了什么。
 *
 * 用法：php tools/probe-image-e2e.php --wp-load=... --img=https://... [--q="Please look at this image."]
 * 只读检索 + 一次 LLM 调用；不写会话、不发邮件。
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'img' => '', 'q' => 'Please look at this image.'];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $opts['wp-load'] = substr($arg, 10);
    elseif (strpos($arg, '--img=') === 0) $opts['img'] = substr($arg, 6);
    elseif (strpos($arg, '--q=') === 0)   $opts['q'] = substr($arg, 4);
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) {
    fwrite(STDERR, "need --wp-load=/path/to/wp-load.php\n"); exit(2);
}
if ($opts['img'] === '') { fwrite(STDERR, "need --img=url\n"); exit(2); }

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $opts['wp-load'];

if (!defined('LISUN_ONLINE_CHAT_DIR')) {
    define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
}
foreach (['class-validator','class-llm','class-vector-codec','class-session','class-engine',
          'class-rag','class-image-embedding','class-text-embedding','class-product-embedding',
          'class-stage-analyzer','class-model-tokens'] as $cls) {
    $f = LISUN_ONLINE_CHAT_DIR . 'includes/' . $cls . '.php';
    if (is_file($f)) require_once $f;
}

$q   = $opts['q'];
$img = $opts['img'];

echo "QUERY TEXT: {$q}\nIMAGE: {$img}\n";
echo str_repeat('=', 78), "\n";

$rr = LISUN_Online_Chat_RAG::search($q);
printf("RAG::search -> %d rows\n", count($rr));
foreach (array_slice($rr, 0, 6) as $i => $r) {
    printf("  #%d score=%.3f type=%-14s title=%s\n", $i + 1, (float) ($r['score'] ?? 0),
        (string) ($r['source_type'] ?? '?'), mb_substr((string) ($r['source_title'] ?? ''), 0, 52));
}
if (!empty($rr)) {
    $ctx = LISUN_Online_Chat_RAG::build_context($rr);
    echo "--- build_context length=" . mb_strlen($ctx) . " ---\n";
    echo mb_substr($ctx, 0, 1200), "\n";
}
echo str_repeat('=', 78), "\n";

$im = LISUN_Online_Chat_Image_Embedding::match_user_image($img, 5);
printf("match_user_image -> %d matches\n", count($im['matches'] ?? []));
foreach (($im['matches'] ?? []) as $i => $x) {
    printf("  #%d score=%.4f code=%-16s name=%s\n", $i + 1, (float) ($x['score'] ?? 0),
        (string) ($x['code'] ?? '?'), mb_substr((string) ($x['nameEn'] ?? $x['name'] ?? ''), 0, 46));
}
echo str_repeat('=', 78), "\n";

$profile = ['name' => '', 'company' => '', 'email' => '', 'phone' => '', 'country' => '',
    'productInterest' => [], 'quantity' => '', 'application' => '',
    'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0];

$t0  = microtime(true);
$out = LISUN_Online_Chat_Engine::generate_response($q, [], '', 'pre_sale', [$img], [], $profile, null);
printf("generate_response in %.1fs\n", microtime(true) - $t0);
echo "--- SOURCES ---\n";
foreach ((array) ($out['sources'] ?? []) as $i => $s) {
    printf("  #%d code=%-16s cat=%-28s score=%.3f\n", $i + 1, (string) ($s['code'] ?? '') ?: '(空)',
        (string) ($s['categoryName'] ?? '') ?: '(空)', (float) ($s['score'] ?? 0));
}
echo "--- REPLY ---\n";
echo (string) ($out['response'] ?? $out['message'] ?? $out['reply'] ?? '(none)'), "\n";
