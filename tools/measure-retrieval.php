<?php
/**
 * 确定性检索评测：对同一批问题，比较"整封邮件" vs "切分后的客户原话"两种查询。
 *
 * 不调用 LLM，只跑 RAG::search（embedding + 关键词），所以结果可重复、可用于回归。
 *
 * 指标：top-K 里是否出现产品行（source_type=product / product_parent，
 * 或标题能对上官网目录 code）。
 *
 * 用法：
 *   php tools/measure-retrieval.php --wp-load=... --corpus=/root/corpus_pairs.json [--top=5] [--out=...]
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = ['wp-load' => '', 'corpus' => '', 'top' => 5, 'out' => '', 'show' => 0];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $opts['wp-load'] = substr($arg, 10);
    elseif (strpos($arg, '--corpus=') === 0) $opts['corpus'] = substr($arg, 9);
    elseif (strpos($arg, '--top=') === 0)    $opts['top'] = max(1, (int) substr($arg, 6));
    elseif (strpos($arg, '--out=') === 0)    $opts['out'] = substr($arg, 6);
    elseif (strpos($arg, '--show=') === 0)   $opts['show'] = max(0, (int) substr($arg, 7));
    else { fwrite(STDERR, "Unknown argument: {$arg}\n"); exit(2); }
}
if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) {
    fwrite(STDERR, "need --wp-load=/path/to/wp-load.php\n"); exit(2);
}
if ($opts['corpus'] === '' || !is_file($opts['corpus'])) {
    fwrite(STDERR, "need --corpus=/path/to/corpus_pairs.json\n"); exit(2);
}

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $opts['wp-load'];
if (!defined('LISUN_ONLINE_CHAT_DIR')) {
    define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
}
foreach (['class-validator','class-llm','class-vector-codec','class-session','class-engine',
          'class-rag','class-image-embedding','class-text-embedding','class-product-embedding',
          'class-model-tokens','class-mail-text'] as $cls) {
    $f = LISUN_ONLINE_CHAT_DIR . 'includes/' . $cls . '.php';
    if (is_file($f)) require_once $f;
}

/** 这条结果算不算"产品行"？ */
function lisun_is_product_row(array $r) {
    $type = (string) ($r['source_type'] ?? '');
    if ($type === 'product' || $type === 'product_parent') return true;
    // "product" 这个值本身也可能是 products.json 命中
    if ($type === 'product_child') return true;
    return false;
}

$corpus = json_decode((string) file_get_contents($opts['corpus']), true);
$cases = [];
foreach (($corpus['conversations'] ?? []) as $conv) {
    foreach (($conv['items'] ?? []) as $item) {
        $q = trim((string) ($item['question'] ?? ''));
        if ($q !== '') $cases[] = ['com_id' => (string) ($conv['com_id'] ?? ''), 'q' => $q];
    }
}

echo str_repeat('=', 78), "\n";
printf("检索对比：%d 条问题，top-%d 内是否出现产品行\n", count($cases), $opts['top']);
echo str_repeat('=', 78), "\n\n";

$rawHit = 0; $cleanHit = 0; $both = 0; $only = 0; $neither = 0;
$rows = [];

foreach ($cases as $i => $case) {
    $raw = $case['q'];
    $clean = LISUN_Online_Chat_Mail_Text::latest_content($raw);
    if ($clean === '') $clean = $raw;

    // 第三参数跳过 RAG 内部的引用清理：否则两次调用搜的都是清理后的文本，
    // 这个工具想量的"整封 vs 清理后"差异会被抹平。
    $rawRes   = LISUN_Online_Chat_RAG::search($raw, $opts['top'], true);
    $cleanRes = LISUN_Online_Chat_RAG::search($clean, $opts['top'], true);

    $rawProd   = count(array_filter((array) $rawRes, 'lisun_is_product_row')) > 0;
    $cleanProd = count(array_filter((array) $cleanRes, 'lisun_is_product_row')) > 0;

    if ($rawProd) $rawHit++;
    if ($cleanProd) $cleanHit++;
    if ($rawProd && $cleanProd) $both++;
    elseif ($cleanProd && !$rawProd) $only++;
    elseif (!$rawProd && !$cleanProd) $neither++;

    $rows[] = [
        'com_id' => $case['com_id'],
        'len_raw' => mb_strlen($raw),
        'len_clean' => mb_strlen($clean),
        'product_raw' => $rawProd,
        'product_clean' => $cleanProd,
        'question' => $raw,
        'cleaned' => $clean,
        'top_raw' => array_map(function ($r) { return ($r['source_type'] ?? '?'); }, array_slice((array) $rawRes, 0, $opts['top'])),
        'top_clean' => array_map(function ($r) { return ($r['source_type'] ?? '?'); }, array_slice((array) $cleanRes, 0, $opts['top'])),
    ];

    if ($opts['show'] > 0 && $only >= 0 && $i < $opts['show']) {
        printf("#%02d raw=%s clean=%s len %d→%d\n", $i + 1,
            $rawProd ? 'Y' : 'n', $cleanProd ? 'Y' : 'n', mb_strlen($raw), mb_strlen($clean));
    }
}

$n = count($cases);
echo "整封邮件查询     有产品行: {$rawHit}/{$n}\n";
echo "切分后查询       有产品行: {$cleanHit}/{$n}\n";
echo "  两者都有: {$both}   只有切分后: {$only}   两者都无: {$neither}\n";

if ($opts['out'] !== '') {
    file_put_contents($opts['out'], json_encode([
        'generated_at' => date('c'),
        'top_k' => $opts['top'],
        'cases' => $n,
        'product_raw' => $rawHit,
        'product_clean' => $cleanHit,
        'rows' => $rows,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "\n报告：{$opts['out']}\n";
}

exit(0);
