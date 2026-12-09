<?php
/**
 * 用 ERP 邮件语料评测线上售前 AI（显式运行，会产生真实 LLM 调用）。
 *
 * 为什么要它：此前所有验证都是"提示词注入了""单元测试过了"，但没有一个数字
 * 回答"AI 到底有没有变好"。ERPs 语料里有 38 个客户、88 组真实问答，
 * 拿客户原话当输入，就能定期量出回归。
 *
 * 五个指标都是可判定的，不依赖人工主观打分：
 *   1. hallucinated_model  回复里出现的型号不在 730 个目录 code 内（编造）
 *   2. asks_contact        回复索要邮箱/电话/姓名/公司（表单已收集，属硬伤）
 *   3. questions           回复里问号数量（在线节奏应为 1）
 *   4. grounded            回复至少提到 1 个真实存在的型号
 *   5. category_match      题面品类与首个召回结果的品类一致
 *
 * 用法：
 *   php tools/eval-corpus.php --corpus=/path/corpus_pairs.json --offline
 *   php tools/eval-corpus.php --corpus=... --endpoint=https://web1.../chat --limit=20
 *
 * 退出码：0 = 跑完（是否有问题看报告）/ 1 = 运行错误 / 2 = 参数不合法。
 *
 * @package LISUN_Online_Chat
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$opts = [
    'corpus'   => dirname(__DIR__) . '/corpus-out/corpus_pairs.json',
    'endpoint' => 'https://web1.lisungroup.com/wp-json/lisun/v1/chat',
    'limit'    => 0,
    'offline'  => false,
    'out'      => '',
    'timeout'  => 60,
    'openers'  => false,   // 只评每个客户的第一封有效开场，与 eval-engine 对齐
    'insecure' => false,   // 仅用于本机没有 CA 证书时对接测试站
    'cainfo'   => '',      // 指定 CA bundle 路径（更安全）
];

foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--corpus=') === 0)       $opts['corpus'] = substr($arg, 9);
    elseif (strpos($arg, '--endpoint=') === 0) $opts['endpoint'] = substr($arg, 11);
    elseif (strpos($arg, '--limit=') === 0)    $opts['limit'] = max(0, (int) substr($arg, 8));
    elseif (strpos($arg, '--out=') === 0)      $opts['out'] = substr($arg, 6);
    elseif (strpos($arg, '--timeout=') === 0)  $opts['timeout'] = max(10, (int) substr($arg, 10));
    elseif ($arg === '--offline')              $opts['offline'] = true;
    elseif ($arg === '--insecure')             $opts['insecure'] = true;
    elseif ($arg === '--openers-only')         $opts['openers'] = true;
    elseif (strpos($arg, '--cainfo=') === 0)   $opts['cainfo'] = substr($arg, 9);
    elseif ($arg === '--help')                 { echo "see file header\n"; exit(0); }
    else { fwrite(STDERR, "Unknown argument: {$arg}\n"); exit(2); }
}

if (!is_file($opts['corpus'])) {
    fwrite(STDERR, "Corpus not found: {$opts['corpus']}\n");
    exit(2);
}

require_once dirname(__DIR__) . '/includes/class-eval-scorer.php';

function lisun_catalogue_codes(): array {
    return LISUN_Online_Chat_Eval_Scorer::catalogue_codes();
}

function lisun_expected_category($question, $cfg): string {
    return LISUN_Online_Chat_Eval_Scorer::expected_category($question, (array) $cfg);
}

/** POST 到聊天接口，返回 [reply, sources]；不发送 cookie，保证每个用例是独立会话。 */
function lisun_call_chat(string $endpoint, string $message, int $timeout, bool $insecure = false, string $cainfo = ''): array {
    $body = json_encode(['message' => $message, 'consultType' => 'pre_sale'], JSON_UNESCAPED_UNICODE);

    if (!function_exists('curl_init')) {
        $ctx = stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($endpoint, false, $ctx);
    } else {
        $ch = curl_init($endpoint);
        $curl_opts = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
        ];
        if ($cainfo !== '') {
            $curl_opts[CURLOPT_CAINFO] = $cainfo;
        } elseif ($insecure) {
            // 本机 PHP 常常没有 CA bundle；只对测试站用，生产评测请传 --cainfo
            $curl_opts[CURLOPT_SSL_VERIFYPEER] = false;
            $curl_opts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        curl_setopt_array($ch, $curl_opts);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            throw new RuntimeException('curl: ' . $err);
        }
        // curl_close() 自 PHP 8.0 起无作用，8.5 起被标记废弃。
        if (PHP_VERSION_ID < 80500) curl_close($ch);
    }

    if ($raw === false || $raw === null || $raw === '') {
        throw new RuntimeException('empty response');
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['response'])) {
        throw new RuntimeException('unexpected payload: ' . substr((string) $raw, 0, 160));
    }
    return [(string) $data['response'], (array) ($data['sources'] ?? [])];
}

/* ── 载入语料 ── */
$corpus = json_decode(file_get_contents($opts['corpus']), true);
if (!is_array($corpus) || empty($corpus['conversations'])) {
    fwrite(STDERR, "Corpus has no conversations\n");
    exit(2);
}

$cases = [];
foreach ($corpus['conversations'] as $conv) {
    foreach (($conv['items'] ?? []) as $item) {
        $q = trim((string) ($item['question'] ?? ''));
        if ($q === '') continue;
        $cases[] = [
            'com_id'   => (string) ($conv['com_id'] ?? ''),
            'question' => $q,
        ];
    }
}
if ($opts['openers']) {
    $cases = LISUN_Online_Chat_Eval_Scorer::select_openers($cases);
}
if ($opts['limit'] > 0) $cases = array_slice($cases, 0, $opts['limit']);

$codes = lisun_catalogue_codes();
$askCfg = json_decode(@file_get_contents(dirname(__DIR__) . '/data/ask-fields.json'), true) ?: [];

echo str_repeat('=', 74), "\n";
printf("语料评测：%d 个客户开场问题，目录 %d 个型号\n", count($cases), count($codes));
printf("接口：%s%s\n", $opts['endpoint'], $opts['offline'] ? '（offline，不调用）' : '');
echo str_repeat('=', 74), "\n\n";

if ($opts['offline']) {
    $byCat = [];
    foreach ($cases as $c) {
        $cat = lisun_expected_category($c['question'], $askCfg);
        $byCat[$cat === '' ? '(unknown)' : $cat] = ($byCat[$cat === '' ? '(unknown)' : $cat] ?? 0) + 1;
    }
    arsort($byCat);
    echo "题面品类分布：\n";
    foreach ($byCat as $cat => $n) printf("  %-42s %d\n", $cat, $n);
    $unknown = $byCat['(unknown)'] ?? 0;
    printf("\n可判定品类 %d / %d（其余无品类线索，仅计前 4 项指标）\n", count($cases) - $unknown, count($cases));
    exit(0);
}

$results = [];
$fail = 0;
foreach ($cases as $i => $case) {
    $n = $i + 1;
    try {
        list($reply, $sources) = lisun_call_chat($opts['endpoint'], $case['question'], $opts['timeout'], $opts['insecure'], $opts['cainfo']);
    } catch (Throwable $e) {
        fwrite(STDERR, sprintf("[%02d] ERROR %s\n", $n, $e->getMessage()));
        $fail++;
        continue;
    }

    $expected = lisun_expected_category($case['question'], $askCfg);
    $score = LISUN_Online_Chat_Eval_Scorer::score_reply($reply, $sources, $codes, $expected, $case['question']);
    $score['com_id']   = $case['com_id'];
    $score['question'] = $case['question'];
    $score['reply']    = $reply;
    $results[] = $score;

    printf("[%02d] q=%d contact=%s grounded=%s cat=%s%s  fake=%s\n",
        $n,
        $score['questions'],
        $score['asks_contact'] ? 'YES' : 'no',
        $score['grounded'] ? 'yes' : 'NO',
        $expected === '' ? '-' : ($score['category_match'] ? 'hit' : 'miss'),
        $expected === '' ? '' : " ({$expected} vs {$score['top_category']})",
        $score['hallucinated'] ? implode(',', $score['hallucinated']) : '-'
    );
}

if (empty($results)) {
    fwrite(STDERR, "No results collected\n");
    exit(1);
}

$summary = LISUN_Online_Chat_Eval_Scorer::summarise($results);
$n = $summary['cases'];

echo "\n" . str_repeat('-', 74), "\n";
printf("有效样本 %d（失败 %d）\n", $n, $fail);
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
        'endpoint'     => $opts['endpoint'],
        'summary'      => $summary,
        'results'      => $results,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    echo "\n报告已写入 {$opts['out']}\n";
}

exit($fail > 0 && $results === [] ? 1 : 0);
