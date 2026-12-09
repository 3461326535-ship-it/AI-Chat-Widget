<?php
/**
 * 用 ERP 语料直接评测引擎（不经过 HTTP），产出可比对的基线数字。
 *
 * 为什么不用 HTTP：demo1 上插件停用时 REST 路由不存在；启用插件又会引入
 * 会话、邮件通知、WP-Cron 等副作用。评测只需要"给定客户原话，看 AI 怎么答"，
 * 所以直接调 LISUN_Online_Chat_Engine::generate_response() 更干净：
 * 不写会话、不发邮件、不跑 cron，可反复重跑。
 *
 * 与 HTTP 路径的差别：不经过限流、会话恢复和 /lead 表单，属于引擎级评测。
 * 这一点必须写在报告里，不能当成端到端验证。
 *
 * 用法：
 *   php tools/eval-engine.php --wp-load=/www/wwwroot/demo1.lisungroup.com/wp-load.php \
 *        --corpus=/root/corpus_pairs.json --limit=10 --out=/root/eval-baseline.json
 *
 * 退出码：0 跑完 / 1 出错 / 2 参数不合法。
 *
 * @package LISUN_Online_Chat
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$opts = [
    'wp-load' => '',
    'corpus'  => '',
    'limit'   => 0,
    'out'     => '',
    'verbose' => false,
];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0)  $opts['wp-load'] = substr($arg, 10);
    elseif (strpos($arg, '--corpus=') === 0) $opts['corpus'] = substr($arg, 9);
    elseif (strpos($arg, '--limit=') === 0)  $opts['limit'] = max(0, (int) substr($arg, 8));
    elseif (strpos($arg, '--out=') === 0)    $opts['out'] = substr($arg, 6);
    elseif ($arg === '--verbose')            $opts['verbose'] = true;
    else { fwrite(STDERR, "Unknown argument: {$arg}\n"); exit(2); }
}

if ($opts['wp-load'] === '' || !is_file($opts['wp-load'])) {
    fwrite(STDERR, "Specify --wp-load=/absolute/path/to/wp-load.php\n");
    exit(2);
}
if ($opts['corpus'] === '' || !is_file($opts['corpus'])) {
    fwrite(STDERR, "Specify --corpus=/absolute/path/to/corpus_pairs.json\n");
    exit(2);
}

// 作为普通站点请求引导 WordPress（不加载主题），让 options / $wpdb 就绪。
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $opts['wp-load'];

if (!defined('LISUN_ONLINE_CHAT_DIR')) {
    define('LISUN_ONLINE_CHAT_DIR', WP_PLUGIN_DIR . '/lisun-online-chat/');
}
// 插件可能是停用状态，手动按插件自身的顺序加载所需类，避免触发激活钩子。
foreach ([
    'class-validator', 'class-llm', 'class-vector-codec', 'class-session',
    'class-engine', 'class-rag', 'class-image-embedding', 'class-text-embedding',
    'class-product-embedding', 'class-stage-analyzer',
] as $cls) {
    $file = LISUN_ONLINE_CHAT_DIR . 'includes/' . $cls . '.php';
    if (is_file($file)) require_once $file;
}
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-eval-scorer.php';

if (!class_exists('LISUN_Online_Chat_Engine')) {
    fwrite(STDERR, "Engine class not available\n");
    exit(2);
}

$corpus = json_decode((string) file_get_contents($opts['corpus']), true);
if (!is_array($corpus) || empty($corpus['conversations'])) {
    fwrite(STDERR, "Corpus has no conversations\n");
    exit(2);
}

$cases = [];
foreach ($corpus['conversations'] as $conv) {
    foreach (($conv['items'] ?? []) as $item) {
        $q = trim((string) ($item['question'] ?? ''));
        if ($q !== '') $cases[] = ['com_id' => (string) ($conv['com_id'] ?? ''), 'question' => $q];
    }
}
if ($opts['limit'] > 0) $cases = array_slice($cases, 0, $opts['limit']);

$codes  = LISUN_Online_Chat_Eval_Scorer::catalogue_codes(LISUN_ONLINE_CHAT_DIR . 'data/products.json');
$askCfg = json_decode((string) @file_get_contents(LISUN_ONLINE_CHAT_DIR . 'data/ask-fields.json'), true) ?: [];

echo str_repeat('=', 74), "\n";
printf("引擎级语料评测：%d 条真实客户开场，目录 %d 个型号\n", count($cases), count($codes));
printf("站点：%s\n", function_exists('home_url') ? home_url() : '?');
echo "方式：直接调用引擎（不经过 HTTP，不写会话、不发邮件）\n";
echo str_repeat('=', 74), "\n\n";

$results = [];
$errors  = 0;
foreach ($cases as $i => $case) {
    $n = $i + 1;
    try {
        // 每条用例都是全新会话：空 profile、无历史。
        $profile = [
            'name' => '', 'company' => '', 'email' => '', 'phone' => '', 'country' => '',
            'productInterest' => [], 'quantity' => '', 'application' => $case['question'],
            'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0,
        ];
        $out = LISUN_Online_Chat_Engine::generate_response(
            $case['question'], [], '', 'pre_sale', [], [], $profile, null
        );
        $reply   = (string) ($out['response'] ?? '');
        $sources = (array) ($out['sources'] ?? []);
    } catch (Throwable $e) {
        $errors++;
        fwrite(STDERR, sprintf("[%02d] ERROR %s\n", $n, $e->getMessage()));
        continue;
    }

    $expected = LISUN_Online_Chat_Eval_Scorer::expected_category($case['question'], $askCfg);
    $score = LISUN_Online_Chat_Eval_Scorer::score_reply($reply, $sources, $codes, $expected, $case['question']);
    $score['com_id']   = $case['com_id'];
    $score['question'] = $case['question'];
    $score['reply']    = $reply;
    $results[] = $score;

    printf("[%02d] q=%d contact=%-3s grounded=%-3s cat=%-4s fake=%-12s src=%d\n",
        $n,
        $score['questions'],
        $score['asks_contact'] ? 'YES' : 'no',
        $score['grounded'] ? 'yes' : 'NO',
        $expected === '' ? '-' : ($score['category_match'] ? 'hit' : 'miss'),
        $score['hallucinated'] ? implode(',', $score['hallucinated']) : '-',
        count($sources)
    );
    if ($opts['verbose']) {
        echo "     Q: " . mb_substr($case['question'], 0, 100) . "\n";
        echo "     A: " . mb_substr($reply, 0, 160) . "\n";
    }
}

if (empty($results)) {
    fwrite(STDERR, "No results collected\n");
    exit(1);
}

$summary = LISUN_Online_Chat_Eval_Scorer::summarise($results);

echo "\n" . str_repeat('-', 74), "\n";
printf("有效样本 %d（失败 %d）\n", $summary['cases'], $errors);
printf("  有依据推荐（提到真实型号）  %.1f%%\n", $summary['grounded_rate'] * 100);
printf("  编造型号                    %.1f%%\n", $summary['hallucination_rate'] * 100);
printf("  索要联系方式                %.1f%%\n", $summary['asks_contact_rate'] * 100);
printf("  一次问多个问题              %.1f%%\n", $summary['multi_question_rate'] * 100);
if ($summary['category_match_rate'] !== null) {
    printf("  品类命中                    %.1f%%（%d 例可判定）\n",
        $summary['category_match_rate'] * 100, $summary['category_cases']);
}

if ($opts['out'] !== '') {
    file_put_contents($opts['out'], json_encode([
        'generated_at' => date('c'),
        'site'         => function_exists('home_url') ? home_url() : '',
        'mode'         => 'engine (direct call, no HTTP/session/email)',
        'summary'      => $summary,
        'results'      => $results,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "\n报告：{$opts['out']}\n";
}

exit(0);
