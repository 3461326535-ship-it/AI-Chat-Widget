<?php
/**
 * 回归测试：图片→产品匹配不得编造命中
 * 用法: php tests/reg_image_match.php
 *
 * 背景（2026-12-10 demo1 实测）：客户只发了一张 GNGPL-BS1363 的产品主图，
 * 机器人回了一个真实但完全无关的型号 GNGPL-SB1889C（UL 498 Figure 100.1
 * 插头量规），还把图号说成不存在的 "Figure 188.1"。
 *
 * 根因不是幻觉，而是三段代码叠出来的假命中：
 *   1. 图片向量表 607 行、向量 0 条（全部是 "[SKIPPED] ..." 占位）；
 *   2. search_by_embedding() 在无向量时回退到 search_by_description('')，
 *      而该分支直接 "ORDER BY updated_at DESC" 返回最新 3 行；
 *   3. enrich_and_format() 再按最大值归一化，把恒定分布一律放大成 1.000，
 *      引擎据此告诉模型 "these matched the uploaded image, use as primary
 *      reference"，模型就照着念了。
 *
 * 本用例锁死这三点：
 *   · 无描述的全文检索必须返回空，不得返回"最新产品"；
 *   · 无向量时必须返回空，不得回退；
 *   · 分数不得按最大值归一化（0.5 就是 0.5，不是 1.000）。
 */
require_once __DIR__ . '/_bootstrap.php';
require_once dirname(__DIR__) . '/includes/class-vector-codec.php';
require_once dirname(__DIR__) . '/includes/class-image-embedding.php';

if (!defined('LISUN_ONLINE_CHAT_DIR')) {
    define('LISUN_ONLINE_CHAT_DIR', dirname(__DIR__) . '/');
}
if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');

// fetch_image_binary() 只允许读站点目录内的文件。测试环境下把仓库根目录
// 当作 ABSPATH，这样才能用 data/probe-base.png 做探针。
if (!defined('ABSPATH')) define('ABSPATH', dirname(__DIR__) . '/');

// HTTP 桩：测试里绝不允许真的发请求。返回 0 → 调用方按失败处理。
if (!function_exists('wp_remote_get')) {
    function wp_remote_get($url, $args = []) {
        return ['response' => ['code' => 0], 'body' => ''];
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) { return false; }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($r) { return (int) ($r['response']['code'] ?? 0); }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($r) { return (string) ($r['body'] ?? ''); }
}

// ensure_schema() 会读 option 决定要不要跑迁移。测试里直接返回"已是最新"，
// 避免在没有 dbDelta / 数据库的环境里去改表。
if (!function_exists('get_option')) {
    function get_option($key, $default = false) {
        if ($key === 'lisun_online_image_schema_version') return 999;
        return $default;
    }
}
if (!function_exists('update_option')) {
    function update_option($key, $value, $autoload = null) { return true; }
}

/**
 * 最小 $wpdb 替身：只回答这几个类需要的问题，并记录调用。
 */
class LISUN_Test_WPDB {
    public $prefix = 'wp_';
    public $rows_with_vectors = [];
    public $description_rows = [];
    public $var_calls = [];
    public $result_calls = [];

    public $row_count = 607;
    public $vector_count = 0;
    public $skipped_count = 607;
    public $phash_rows = [];

    public function prepare($sql, ...$args) { return $sql; }
    public function esc_like($s) { return $s; }
    public function query($sql) { return true; }
    public function suppress_errors($v = null) { return null; }

    public function get_var($sql) {
        $this->var_calls[] = $sql;
        if (stripos($sql, 'COLUMN_NAME') !== false) return 'embedding_bin';
        if (stripos($sql, 'LIKE') !== false) return $this->skipped_count;
        if (stripos($sql, 'embedding IS NOT NULL') !== false) return $this->vector_count;
        if (stripos($sql, 'MAX(updated_at)') !== false) return '2026-07-15 16:44:09';
        if (stripos($sql, 'COUNT(') !== false) return $this->row_count;
        return null;
    }

    public function get_results($sql, $mode = null) {
        $this->result_calls[] = $sql;
        if (stripos($sql, 'phash IS NOT NULL') !== false) return $this->phash_rows;
        if (stripos($sql, 'embedding IS NOT NULL') !== false) return $this->rows_with_vectors;
        if (stripos($sql, 'MATCH(') !== false) return [];
        if (stripos($sql, 'LIKE') !== false) return [];
        return $this->description_rows;
    }
}

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail ? " — {$detail}" : '');
}

$wpdb = new LISUN_Test_WPDB();   // get_table() 读的就是这个 global

echo str_repeat('=', 74), "\n";
echo "图片→产品匹配：不得编造命中\n";
echo str_repeat('=', 74), "\n\n";

// ── 1. 占位文本不算"可用描述" ──
echo "[1] 描述可用性判定\n";
check('空字符串不可用', LISUN_Online_Chat_Image_Embedding::has_usable_description('') === false);
check('纯空白不可用', LISUN_Online_Chat_Image_Embedding::has_usable_description("  \n\t") === false);
check('非字符串不可用', LISUN_Online_Chat_Image_Embedding::has_usable_description(null) === false);
check(
    '[SKIPPED] 占位不可用',
    LISUN_Online_Chat_Image_Embedding::has_usable_description('[SKIPPED] Multimodal embedding API failed') === false
);
check('真实描述可用', LISUN_Online_Chat_Image_Embedding::has_usable_description('A set of plug gauges.') === true);

// ── 2. 无描述时不得返回"最新产品" ──
echo "\n[2] search_by_description('') 必须返回空\n";
$wpdb->description_rows = [
    ['product_code' => 'ESD-RPB', 'product_name' => 'Meltblown Cloth', 'image_url' => '', 'image_description' => '[SKIPPED] x', 'relevance' => 0.5],
    ['product_code' => 'GNGPL-SB1889C', 'product_name' => 'UL 498 Figure 100.1', 'image_url' => '', 'image_description' => '[SKIPPED] x', 'relevance' => 0.5],
    ['product_code' => 'SMT-B535O', 'product_name' => 'Steel Ball', 'image_url' => '', 'image_description' => '[SKIPPED] x', 'relevance' => 0.5],
];
$wpdb->result_calls = [];
$out = LISUN_Online_Chat_Image_Embedding::search_by_description('', 3);
check('返回空数组', $out === [], 'got ' . count((array) $out) . ' rows');
check('完全没有执行查询', $wpdb->result_calls === [], implode(' | ', $wpdb->result_calls));

$out = LISUN_Online_Chat_Image_Embedding::search_by_description('[SKIPPED] Multimodal embedding API failed', 3);
check('占位描述同样返回空', $out === [], 'got ' . count((array) $out) . ' rows');

// ── 3. 无向量时不得回退 ──
echo "\n[3] search_by_embedding 无向量必须返回空\n";
$wpdb->rows_with_vectors = [];   // 生产现状：607 行，embedding 全 NULL
$wpdb->result_calls = [];
$vec = array_fill(0, 8, 0.1);
$out = LISUN_Online_Chat_Image_Embedding::search_by_embedding($vec, 3);
check('返回空数组', $out === [], 'got ' . count((array) $out) . ' rows');
check(
    '没有回退成"最新产品"查询',
    strpos(strtoupper(implode(' ', $wpdb->result_calls)), 'ORDER BY UPDATED_AT') === false,
    implode(' | ', $wpdb->result_calls) ?: '(无查询)'
);

// ── 4. 分数不得按最大值归一化 ──
echo "\n[4] enrich_and_format 保留绝对分数\n";
$rows = [
    ['product_code' => 'A-1', 'product_name' => 'A', 'image_url' => '', 'image_description' => 'd', 'relevance' => 0.5],
    ['product_code' => 'B-2', 'product_name' => 'B', 'image_url' => '', 'image_description' => 'd', 'relevance' => 0.25],
];
$formatted = lisun_method('LISUN_Online_Chat_Image_Embedding', 'enrich_and_format')->invoke(null, $rows);
$byCode = [];
foreach ((array) $formatted as $r) $byCode[$r['code']] = (float) $r['score'];
check('0.5 仍是 0.5，没有放大成 1.0', ($byCode['A-1'] ?? -1) === 0.5, 'score=' . ($byCode['A-1'] ?? 'null'));
check('0.25 仍是 0.25', ($byCode['B-2'] ?? -1) === 0.25, 'score=' . ($byCode['B-2'] ?? 'null'));
check('上限被夹到 [0,1]', LISUN_Online_Chat_Image_Embedding::clamp_score(3.7) === 1.0);
check('下限被夹到 [0,1]', LISUN_Online_Chat_Image_Embedding::clamp_score(-2.0) === 0.0);

// ── 5. 命中阈值是绝对阈值 ──
echo "\n[5] 命中阈值\n";
check('绝对阈值 ≥ 0.5', LISUN_Online_Chat_Image_Embedding::MIN_MATCH_SCORE >= 0.5,
    'MIN_MATCH_SCORE=' . LISUN_Online_Chat_Image_Embedding::MIN_MATCH_SCORE);
// 第二名不能因为在 0.60 以下而消失；top_k=1 也不能绕过分差。
$wpdb->rows_with_vectors = [
    ['product_code' => 'NEAR-1', 'product_name' => 'Near A', 'image_url' => '',
     'image_description' => '', 'embedding_bin' => null,
     'embedding' => json_encode([0.61, sqrt(1 - 0.61 * 0.61)])],
    ['product_code' => 'NEAR-2', 'product_name' => 'Near B', 'image_url' => '',
     'image_description' => '', 'embedding_bin' => null,
     'embedding' => json_encode([0.59, sqrt(1 - 0.59 * 0.59)])],
];
check('0.61 vs 0.59 不足分差不认',
    LISUN_Online_Chat_Image_Embedding::search_by_embedding([1.0, 0.0], 3) === []);
check('top_k=1 仍检查第二名',
    LISUN_Online_Chat_Image_Embedding::search_by_embedding([1.0, 0.0], 1) === []);

// 一个型号现在有多张图（ACF slot 0..3）。同一型号的两张图分数本来就接近，
// 若按行比较会被误判成"两个产品分不清"，导致该型号永远认不出来。
$wpdb->rows_with_vectors = [
    ['product_code' => 'MULTI-1', 'product_name' => 'Multi', 'image_url' => 'a.jpg',
     'image_description' => '', 'image_slot' => 0, 'embedding_bin' => null,
     'embedding' => json_encode([0.85, sqrt(1 - 0.85 * 0.85)])],
    ['product_code' => 'MULTI-1', 'product_name' => 'Multi', 'image_url' => 'b.jpg',
     'image_description' => '', 'image_slot' => 1, 'embedding_bin' => null,
     'embedding' => json_encode([0.83, sqrt(1 - 0.83 * 0.83)])],
];
$multi = LISUN_Online_Chat_Image_Embedding::search_by_embedding([1.0, 0.0], 3);
check('同型号多图按型号聚合，不算冲突',
    count($multi) === 1 && ($multi[0]['code'] ?? '') === 'MULTI-1',
    'count=' . count($multi) . ' code=' . ($multi[0]['code'] ?? '-'));
check('聚合后保留最高分那张', abs(((float) ($multi[0]['score'] ?? 0)) - 0.85) < 1e-6,
    'score=' . ($multi[0]['score'] ?? '-'));
$wpdb->rows_with_vectors = [];
$wpdb->rows_with_vectors = [];

// ── 6. 引擎不把占位句当检索问题 ──
echo "\n[6] 图片占位句不得进入检索\n";
require_once dirname(__DIR__) . '/includes/class-engine.php';
check(
    "'Please look at this image.' 识别为占位",
    LISUN_Online_Chat_Engine::is_image_placeholder_query('Please look at this image.') === true
);
check(
    '大小写/空白不敏感',
    LISUN_Online_Chat_Engine::is_image_placeholder_query('  PLEASE LOOK AT THIS IMAGE. ') === true
);
check(
    '真实问题不是占位',
    LISUN_Online_Chat_Engine::is_image_placeholder_query('Do you have BS 1363 gauges?') === false
);

// ── 7. 统计口径：有向量才算处理过 ──
echo "\n[7] get_stats 不得把占位行算成已处理\n";
// 生产快照：607 行 / 0 向量 / 607 行占位
$wpdb->row_count = 607;
$wpdb->vector_count = 0;
$wpdb->skipped_count = 607;
$counts = LISUN_Online_Chat_Image_Embedding::count_stored();
check('processed 按向量计数', $counts['processed'] === 0, 'processed=' . $counts['processed']);
check('rows 仍暴露总行数', $counts['rows'] === 607, 'rows=' . $counts['rows']);
check('skipped_rows 单独暴露', $counts['skipped_rows'] === 607, 'skipped=' . $counts['skipped_rows']);

$stats = LISUN_Online_Chat_Image_Embedding::build_stats(692, $counts);
check('percent 不是 100%', $stats['percent'] == 0, 'percent=' . $stats['percent']);
check('remaining 不为 0', $stats['remaining'] === 692, 'remaining=' . $stats['remaining']);

// 真有一半向量时统计要能反映出来
$counts['processed'] = 346;
$stats = LISUN_Online_Chat_Image_Embedding::build_stats(692, $counts);
check('processed=346 → percent=50', $stats['percent'] == 50, 'percent=' . $stats['percent']);

// ── 8. 图号指纹匹配（替代不可用的图片向量） ──
echo "\n[8] 图号指纹匹配\n";
require_once dirname(__DIR__) . '/includes/class-image-figure-match.php';
$FM = 'LISUN_Online_Chat_Image_Figure_Match';

check('索引已载入', count($FM::index()) > 100, count($FM::index()) . ' 个产品带图号');

// 视觉模型对客户那张 BS1363 主图的实际输出
$visionText = "FIGURES: Figure 1, Figure 2, Figure 5, Figure 11, Figure 12, Figure 14, "
    . "Figure 15, Figure 16, Figure 17, Figure 23, Figure 30, Figure 34\n"
    . "PRINTED_MODEL: none\nITEM_TYPE: metal gauge blocks";
$figs = $FM::figures_of($visionText);
check('抽出 12 个图号', count($figs) === 12, implode(',', $figs));

$ranked = $FM::rank($figs);
$decided = $FM::decide($ranked, $figs);
check('第一名是 GNGPL-BS1363', ($ranked[0]['code'] ?? '') === 'GNGPL-BS1363',
    'top=' . ($ranked[0]['code'] ?? '') . ' coverage=' . ($ranked[0]['coverage'] ?? '-'));
check('覆盖率 ≥ 0.9', ($ranked[0]['coverage'] ?? 0) >= 0.9, 'coverage=' . ($ranked[0]['coverage'] ?? '-'));
check('第二名远落后（margin ≥ 0.5）',
    (($ranked[0]['coverage'] ?? 0) - ($ranked[1]['coverage'] ?? 0)) >= 0.5,
    'second=' . ($ranked[1]['code'] ?? '-') . ' ' . ($ranked[1]['coverage'] ?? '-'));
check('阈值判定通过', $decided !== null && $decided['code'] === 'GNGPL-BS1363',
    $decided === null ? 'decide() 返回 null' : $decided['code']);
check('回传命中的图号', count($decided['matched_figures'] ?? []) >= 11,
    count($decided['matched_figures'] ?? []) . ' 个');

// 图号太少不足以当指纹
check('少于 3 个图号不排序', $FM::rank(['1', '2']) === []);
check('"Figure 1" 单发不会误判', $FM::decide($FM::rank(['1']), ['1']) === null);

// 分不清时必须放弃，而不是硬猜
$ambiguous = [
    ['code' => 'A', 'coverage' => 0.6, 'hit' => 3, 'precision' => 0.3, 'name' => 'A', 'category' => '', 'score' => 0.6, 'images' => []],
    ['code' => 'B', 'coverage' => 0.5, 'hit' => 3, 'precision' => 0.3, 'name' => 'B', 'category' => '', 'score' => 0.5, 'images' => []],
];
check('margin 太小则放弃', $FM::decide($ambiguous, ['1', '2', '3', '4', '5']) === null);

$weak = [
    ['code' => 'C', 'coverage' => 0.3, 'hit' => 2, 'precision' => 0.2, 'name' => 'C', 'category' => '', 'score' => 0.3, 'images' => []],
];
check('覆盖率不足则放弃', $FM::decide($weak, ['1', '2', '3', '4', '5']) === null);

// ── 11. 客户端图片地址白名单（SSRF / 大小边界） ──
echo "\n[11] 客户端图片地址白名单\n";
$IE = 'LISUN_Online_Chat_Image_Embedding';
$host = 'demo1.lisungroup.com';

check('本站 uploads 允许',
    $IE::is_allowed_image_source('https://demo1.lisungroup.com/wp-content/uploads/2026/01/a.jpg', $host) === true);
check('外站一律拒绝（SSRF）',
    $IE::is_allowed_image_source('https://evil.example.com/wp-content/uploads/a.jpg', $host) === false);
check('云元数据地址拒绝',
    $IE::is_allowed_image_source('http://169.254.169.254/latest/meta-data/', $host) === false);
check('本站非 uploads 路径拒绝',
    $IE::is_allowed_image_source('https://demo1.lisungroup.com/wp-config.php', $host) === false);
check('路径穿越拒绝',
    $IE::is_allowed_image_source('https://demo1.lisungroup.com/wp-content/uploads/../../wp-config.php', $host) === false);
check('非 http(s) 协议拒绝',
    $IE::is_allowed_image_source('file:///etc/passwd', $host) === false);
check('空 host 拒绝',
    $IE::is_allowed_image_source('https://demo1.lisungroup.com/wp-content/uploads/a.jpg', '') === false);
check('非字符串拒绝',
    $IE::is_allowed_image_source(['x'], $host) === false);
check('超长地址拒绝',
    $IE::is_allowed_image_source('https://demo1.lisungroup.com/wp-content/uploads/' . str_repeat('a', 2100) . '.jpg', $host) === false);
check('图片 data URL 允许',
    $IE::is_allowed_image_source('data:image/png;base64,iVBORw0KGgo=', $host) === true);
check('非图片 data URL 拒绝',
    $IE::is_allowed_image_source('data:text/html;base64,PHNjcmlwdD4=', $host) === false);

// ── 12. 纯图消息被拼接后仍要认作占位句 ──
echo "\n[12] 占位句被拼接后仍能识别\n";
$placeholder = 'please look at this image.';
check('单句占位', LISUN_Online_Chat_Engine::is_image_placeholder_query($placeholder) === true);
check('被自身拼接（旧 bug 的实际形态）',
    LISUN_Online_Chat_Engine::is_image_placeholder_query($placeholder . "\n---\n" . $placeholder) === true);
check('占位 + 真实问题 → 不是占位',
    LISUN_Online_Chat_Engine::is_image_placeholder_query($placeholder . "\n---\nDo you have BS 1363?") === false);
check('真实问题 + 占位 → 不是占位',
    LISUN_Online_Chat_Engine::is_image_placeholder_query("Do you have BS 1363?\n---\n" . $placeholder) === false);

// ── 13. 图片超限后不得回退 URL 给向量服务 ──
echo "\n[13] 取不到合法字节就直接结束\n";
$src = @file_get_contents(dirname(__DIR__) . '/includes/class-image-embedding.php');
if ($src === false) {
    echo "  ⏭  跳过：读不到源文件\n";
} else {
    // get_image_embedding() 的函数体里不允许再出现发请求的代码：否则
    // fetch_image_binary() 因超限返回 null 后，会把原地址交给向量服务，
    // 服务端的大小/像素限制等于被绕过。
    $body = '';
    if (preg_match('/function\s+get_image_embedding\s*\([^)]*\)\s*\{(.*?)\n    \}/s', $src, $m)) {
        $body = $m[1];
    }
    $hasPost = (strpos($body, 'wp_remote_post') !== false);
    check('get_image_embedding 不再自己发请求',
        $body !== '' && !$hasPost,
        $body === '' ? '没解析到函数体' : ($hasPost ? '函数体仍含 wp_remote_post' : ''));
    check('get_image_embedding 不再构造 image_url 请求体',
        $body !== '' && strpos($body, "'image_url'") === false);
}

// ── 14. 空表不得被当成"全部完成" ──
echo "\n[14] 空表语义\n";
check('存在"按 ACF 估算待处理量"的方法',
    method_exists('LISUN_Online_Chat_Image_Embedding', 'count_expected_images'));
check('存在升级期结构迁移入口',
    method_exists('LISUN_Online_Chat_Image_Embedding', 'ensure_schema'));

// ── 15. 前端追加的附件标记必须先剥掉 ──
echo "\n[15] 附件标记 [Image](url)\n";
// assets/js/lisun-upload.js:172 的真实形态
$withMarkup = $placeholder . "\n\n[Image](https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_abc.jpg)";
check('占位句 + [Image] 标记 → 认作占位',
    LISUN_Online_Chat_Engine::is_image_placeholder_query($withMarkup) === true,
    $withMarkup);
check('只有 [Image] 标记、没有文字 → 认作占位',
    LISUN_Online_Chat_Engine::is_image_placeholder_query('[Image](https://x.test/a.jpg)') === true);
check('[Document] 标记同样处理',
    LISUN_Online_Chat_Engine::is_image_placeholder_query(
        'please look at this document.' . "\n\n[Document](https://x.test/a.pdf)") === true);
check('真实问题 + [Image] 标记 → 不是占位',
    LISUN_Online_Chat_Engine::is_image_placeholder_query(
        'Do you have BS 1363 gauges?' . "\n\n[Image](https://x.test/a.jpg)") === false);

// ── 16. 内联图片不受 2048 字符限制 ──
echo "\n[16] data URL 与长度限制的顺序\n";
// 225KB 的 probe-base.png 转 base64 约 300KB，远超 2048，但远低于 8MB
$big = 'data:image/png;base64,' . str_repeat('A', 5000);
check('超过 2048 字符的内联图仍被接受',
    LISUN_Online_Chat_Image_Embedding::is_allowed_image_source($big, $host) === true,
    strlen($big) . ' 字符');
check('超过 8MB 的内联图被拒',
    LISUN_Online_Chat_Image_Embedding::is_allowed_image_source(
        'data:image/png;base64,' . str_repeat('A', (int) (LISUN_Online_Chat_Image_Embedding::MAX_IMAGE_BYTES * 4 / 3) + 100),
        $host) === false);
check('普通 URL 仍受 2048 限制',
    LISUN_Online_Chat_Image_Embedding::is_allowed_image_source(
        'https://demo1.lisungroup.com/wp-content/uploads/' . str_repeat('a', 2100) . '.jpg', $host) === false);

echo "\n[9] 感知哈希\n";
require_once dirname(__DIR__) . '/includes/class-image-phash.php';
$PH = 'LISUN_Online_Chat_Image_Phash';

$basePath = dirname(__DIR__) . '/data/probe-base.png';
if (!function_exists('imagecreatefromstring')) {
    // 感知哈希依赖 GD；没有扩展就跳过这一节（不算失败）
    echo "  ⏭  跳过：GD 扩展未启用\n";
} elseif (!is_file($basePath)) {
    // 没有探针图就跳过这一节，不算失败（探针图是生成的，不进版本库）
    echo "  ⏭  跳过：缺少 data/probe-base.png\n";
} else {
    $bin = file_get_contents($basePath);
    $h1  = $PH::from_binary($bin);
    $h2  = $PH::from_binary($bin);
    check('同一份字节哈希稳定', $h1 !== null && $h1 === $h2, (string) $h1);
    check('哈希是 16 位十六进制', is_string($h1) && preg_match('/^[0-9a-f]{16}$/', $h1) === 1, (string) $h1);

    $img = imagecreatefromstring($bin);
    ob_start(); imagejpeg($img, null, 60); $jpeg = ob_get_clean();
    ob_start(); imagepng(imagescale($img, (int) (imagesx($img) / 2))); $half = ob_get_clean();
    $hj = $PH::from_binary($jpeg);
    $hh = $PH::from_binary($half);

    check('JPEG 重编码后距离 ≤ 4',
        $PH::distance($h1, $hj) <= 4, 'd=' . $PH::distance($h1, $hj));
    check('缩放 50% 后距离 ≤ 4',
        $PH::distance($h1, $hh) <= 4, 'd=' . $PH::distance($h1, $hh));

    // 无关图（纯色块）必须离得远
    $solid = imagecreatetruecolor(400, 400);
    imagefill($solid, 0, 0, imagecolorallocate($solid, 12, 90, 200));
    ob_start(); imagepng($solid); $solidBin = ob_get_clean();
    $hs = $PH::from_binary($solidBin);
    check('无关图距离 > 阈值',
        $PH::distance($h1, $hs) > LISUN_Online_Chat_Image_Embedding::PHASH_MAX_DISTANCE,
        'd=' . $PH::distance($h1, $hs) . ' 阈值=' . LISUN_Online_Chat_Image_Embedding::PHASH_MAX_DISTANCE);

    check('距离对称', $PH::distance($h1, $hs) === $PH::distance($hs, $h1));
    check('坏输入返回 64', $PH::distance('', $h1) === 64);
    check('长度不等返回 64', $PH::distance('abc', $h1) === 64);
    check('无法解码返回 null', $PH::from_binary('not an image') === null);

    // ── 级联：独占一图 → 认；共用一图 → 不认 ──
    echo "\n[10] pHash 级联：独占才认。\n";
    check('独占阈值常量 = 1', LISUN_Online_Chat_Image_Embedding::PHASH_MAX_GROUP === 1,
        'PHASH_MAX_GROUP=' . LISUN_Online_Chat_Image_Embedding::PHASH_MAX_GROUP);

    $probe = $PH::from_binary($bin);

    // 独占：只有 GNGPL-BS1363 用这张图
    $wpdb->phash_rows = [[
        'product_code' => 'GNGPL-BS1363', 'product_name' => 'BS 1363 gauges',
        'image_url' => 'https://web.lisungroup.com/x.jpg',
        'image_description' => '', 'phash' => $probe, 'dhash' => $PH::dhash_from_binary($bin),
    ]];
    $m = LISUN_Online_Chat_Image_Embedding::match_by_phash($basePath);
    check('独占图能认出型号', (($m[0]['code'] ?? '') === 'GNGPL-BS1363'), 'got=' . ($m[0]['code'] ?? '空'));

    // 共用：三个不同产品挂同一张图（demo1 真实数据就是这样）
    $wpdb->phash_rows = [];
    foreach (['GNGPL-BS1363', 'GNGPL-UL498', 'GNGPL-SB1889C'] as $c) {
        $wpdb->phash_rows[] = [
            'product_code' => $c, 'product_name' => $c, 'image_url' => 'https://web.lisungroup.com/gngpl-3616.jpg',
            'image_description' => '', 'phash' => $probe, 'dhash' => $PH::dhash_from_binary($bin),
        ];
    }
    $m = LISUN_Online_Chat_Image_Embedding::match_by_phash($basePath);
    check('共用图不认（交给图号/追问）', $m === [], 'got ' . count((array) $m) . ' matches');

    // dHash 必须实际否决：仅 pHash 相同而梯度截然相反不算一张图。
    $wpdb->phash_rows = [[
        'product_code' => 'WRONG-1', 'product_name' => 'wrong', 'image_url' => 'https://example.com/wrong.jpg',
        'image_description' => '', 'phash' => $probe,
        'dhash' => bin2hex(hex2bin($PH::dhash_from_binary($bin)) ^ hex2bin('ffffffffffffffff')),
    ]];
    check('pHash 相同而 dHash 差 64 必须放弃',
        LISUN_Online_Chat_Image_Embedding::match_by_phash($basePath) === []);

    // 旧版只看 best+2，会把距离 best+4 的另一型号藏起来并误报。
    $wpdb->phash_rows = [[
        'product_code' => 'A-1', 'product_name' => 'A', 'image_url' => 'https://example.com/a.jpg',
        'image_description' => '', 'phash' => $probe, 'dhash' => $PH::dhash_from_binary($bin),
    ], [
        'product_code' => 'B-2', 'product_name' => 'B', 'image_url' => 'https://example.com/b.jpg',
        'image_description' => '',
        'phash' => bin2hex(hex2bin($probe) ^ hex2bin('000000000000000f')),
        'dhash' => $PH::dhash_from_binary($bin),
    ]];
    check('第二型号距最优 4 仍视为歧义',
        LISUN_Online_Chat_Image_Embedding::match_by_phash($basePath) === []);
}

echo "\n", str_repeat('-', 74), "\n";
if ($fail > 0) {
    printf("❌ %d 项失败\n", $fail);
    exit(1);
}
echo "✅ 全部通过\n";
exit(0);