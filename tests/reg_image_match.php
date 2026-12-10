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

echo "\n", str_repeat('-', 74), "\n";
if ($fail > 0) {
    printf("❌ %d 项失败\n", $fail);
    exit(1);
}
echo "✅ 全部通过\n";
exit(0);
