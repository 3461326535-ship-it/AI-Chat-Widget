<?php
/**
 * 试验：能不能让视觉模型从产品图里抽出「可检索的文字线索」，
 * 而不是靠图片向量去猜产品。
 *
 * 用法：php tools/probe-vision-extract.php --wp-load=... --img=https://...
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'img' => ''];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $opts['wp-load'] = substr($arg, 10);
    elseif (strpos($arg, '--img=') === 0) $opts['img'] = substr($arg, 6);
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) { fwrite(STDERR, "need --wp-load\n"); exit(2); }
if ($opts['img'] === '') { fwrite(STDERR, "need --img\n"); exit(2); }

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $opts['wp-load'];
if (!defined('LISUN_ONLINE_CHAT_DIR')) define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
foreach (['class-validator','class-llm','class-vector-codec','class-rag','class-image-embedding','class-model-tokens'] as $cls) {
    $f = LISUN_ONLINE_CHAT_DIR . 'includes/' . $cls . '.php';
    if (is_file($f)) require_once $f;
}

$system = 'You read a photo of industrial test equipment and extract only the identifiers '
    . 'that are literally visible or unmistakably implied. Return plain text, max 6 lines, '
    . 'no greeting, no speculation. Use these lines when known, omit the line when not:'
    . "\nTYPE: <what kind of instrument/gauge this is>"
    . "\nEGRAPH: <caption/figure labels printed under or beside the items, comma separated>"
    . "\nMODEL: <any printed model or part number>"
    . "\nSTANDARD: <any standard number printed>"
    . "\nTEXT: <other visible text>";

$messages = [
    ['role' => 'user', 'content' => 'Extract the identifiers from this image.'],
];

$failover = new LISUN_Online_Chat_LLM_Failover();
if (!$failover->has_providers()) { fwrite(STDERR, "no providers\n"); exit(2); }

$t0 = microtime(true);
$res = $failover->generate($system, $messages, [$opts['img']]);
printf("elapsed %.1fs\n", microtime(true) - $t0);
if ($res === null) { fwrite(STDERR, "generation failed\n"); exit(1); }

$text = (string) $res['response'];
echo "--- PROVIDER: {$res['source']} ---\n";
echo $text, "\n";
echo str_repeat('=', 78), "\n";

// Would that text find the right product?
$rr = LISUN_Online_Chat_RAG::search($text);
printf("RAG::search extracted-text -> %d rows\n", count($rr));
foreach (array_slice($rr, 0, 6) as $i => $r) {
    printf("  #%d score=%.3f type=%-14s title=%s\n", $i + 1, (float) ($r['score'] ?? 0),
        (string) ($r['source_type'] ?? '?'), mb_substr((string) ($r['source_title'] ?? ''), 0, 56));
}
