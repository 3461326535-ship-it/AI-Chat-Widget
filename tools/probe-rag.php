<?php
/**
 * 复现：RAG 召回到的产品行，进到 generate_response 后还剩什么。
 *
 * 用法：php tools/probe-rag.php --wp-load=... --q="查询"
 * 只读，不写会话、不发邮件。
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'q' => '', 'qfile' => ''];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $opts['wp-load'] = substr($arg, 10);
    elseif (strpos($arg, '--q=') === 0)   $opts['q'] = substr($arg, 4);
    elseif (strpos($arg, '--qfile=') === 0) $opts['qfile'] = substr($arg, 8);
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) {
    fwrite(STDERR, "need --wp-load=/path/to/wp-load.php\n"); exit(2);
}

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

$q = $opts['q'] !== '' ? $opts['q'] : (is_file($opts['qfile']) ? trim((string) file_get_contents($opts['qfile'])) : '');
if ($q === '') { fwrite(STDERR, "need --q=query\n"); exit(2); }

echo "QUERY: {$q}\n";
echo str_repeat('=', 78), "\n";

$results = LISUN_Online_Chat_RAG::search($q);
printf("RAG::search 返回 %d 条\n", count($results));
foreach ($results as $i => $r) {
    printf("  #%d score=%.3f type=%-16s title=%s\n",
        $i + 1, (float) ($r['score'] ?? 0), (string) ($r['source_type'] ?? '?'),
        mb_substr((string) ($r['source_title'] ?? ''), 0, 58));
}

echo str_repeat('-', 78), "\n";
$profile = [
    'name' => '', 'company' => '', 'email' => '', 'phone' => '', 'country' => '',
    'productInterest' => [], 'quantity' => '', 'application' => $q,
    'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0,
];
$out = LISUN_Online_Chat_Engine::generate_response($q, [], '', 'pre_sale', [], [], $profile, null);
$sources = (array) ($out['sources'] ?? []);
printf("generate_response 返回 sources=%d\n", count($sources));
foreach ($sources as $i => $s) {
    printf("  #%d code=%-14s category=%-30s score=%.3f\n",
        $i + 1, (string) ($s['code'] ?? '') ?: '(空)', (string) ($s['categoryName'] ?? '') ?: '(空)',
        (float) ($s['score'] ?? 0));
}
echo str_repeat('-', 78), "\n";
echo "ANSWER:\n" . ($out['response'] ?? '') . "\n";
