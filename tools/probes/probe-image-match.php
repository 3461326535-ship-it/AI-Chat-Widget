<?php
/**
 * 复现：用户上传 GNGPL-BS1363 的产品主图，为什么 AI 回了 GNGPL-SB1889C。
 *
 * 用法：php tools/probe-image-match.php --wp-load=/path/to/wp-load.php [--url=...]
 * 只读，不写会话、不发邮件。
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'url' => '', 'q' => 'Please look at this image.'];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $opts['wp-load'] = substr($arg, 10);
    elseif (strpos($arg, '--url=') === 0) $opts['url'] = substr($arg, 6);
    elseif (strpos($arg, '--q=') === 0)   $opts['q'] = substr($arg, 4);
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

global $wpdb;
$table = LISUN_Online_Chat_Image_Embedding::get_table();

echo "TABLE: {$table}\n";
$total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
echo "ROWS: {$total}\n";
foreach (['GNGPL-BS1363', 'GNGPL-SB1889C', 'GNGPL-UL498'] as $c) {
    $n = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE UPPER(code)=%s", $c));
    printf("  has %-16s : %s\n", $c, $n ? 'YES' : '** NO **');
}
echo str_repeat('=', 78), "\n";

// resolve target image
$url = $opts['url'];
if ($url === '') {
    $d = json_decode((string) file_get_contents(LISUN_ONLINE_CHAT_DIR . 'data/products.json'), true);
    foreach ((array) $d as $p) {
        if (strtoupper((string) ($p['code'] ?? '')) === 'GNGPL-BS1363') {
            $url = (string) ($p['productImg'] ?? '');
        }
    }
}
echo "QUERY IMAGE: {$url}\n";
echo str_repeat('=', 78), "\n";

$vec = LISUN_Online_Chat_Image_Embedding::get_image_embedding($url);
printf("query vector: %s (dim=%d)\n", empty($vec) ? 'EMPTY' : 'ok', is_array($vec) ? count($vec) : 0);
echo str_repeat('-', 78), "\n";

$res = LISUN_Online_Chat_Image_Embedding::match_user_image($url, 8);
$m = $res['matches'] ?? [];
printf("match_user_image -> %d matches\n", count($m));
foreach ($m as $i => $x) {
    printf("  #%d score=%.4f code=%-16s name=%s\n", $i + 1, (float) ($x['score'] ?? 0),
        (string) ($x['code'] ?? '?'), mb_substr((string) ($x['nameEn'] ?? $x['name'] ?? ''), 0, 50));
}
echo str_repeat('=', 78), "\n";

// what text RAG does with the image-only placeholder message
$q = $opts['q'];
echo "TEXT QUERY: {$q}\n";
$rr = LISUN_Online_Chat_RAG::search($q);
printf("RAG::search -> %d rows\n", count($rr));
foreach (array_slice($rr, 0, 8) as $i => $r) {
    printf("  #%d score=%.3f type=%-14s title=%s\n", $i + 1, (float) ($r['score'] ?? 0),
        (string) ($r['source_type'] ?? '?'), mb_substr((string) ($r['source_title'] ?? ''), 0, 52));
}
