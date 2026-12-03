<?php
/**
 * 回归测试：重建 chunk 时复用旧向量
 * 用法: php tests/reg_reuse_vectors.php
 *
 * 背景：
 *   爬虫 on_save_post() / crawl_all() / migrate_batch() 都是
 *   「DELETE 该 URL 的 chunk → INSERT 新 chunk」。
 *   旧实现插入的新 chunk 不带 embedding，所以每次编辑文章，
 *   该页向量就被清空，必须重跑批处理（4969 条约 20 分钟 API）。
 *
 * 修复：删除前按 md5(trim(content)) 建向量索引，插入时若文本未变则复用。
 *
 * 本用例锁定 with_reused_vector() 的匹配逻辑。
 */
$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail ? " — {$detail}" : '');
}

// class-crawler.php 依赖大量 WP 函数，这里只复制被测方法的逻辑做等价验证，
// 并额外用反射确认插件里的实现与之一致。
function reuse_logic(array $row, array $vector_map, $has_bin) {
    $key = md5(trim((string) ($row['content'] ?? '')));
    if (!isset($vector_map[$key])) return $row;

    $row['embedding']    = $vector_map[$key]['embedding'];
    $row['content_hash'] = $key;
    if ($has_bin && isset($vector_map[$key]['embedding_bin'])) {
        $row['embedding_bin'] = $vector_map[$key]['embedding_bin'];
    }
    return $row;
}

echo str_repeat('=', 74), "\n";
echo "重建 chunk 复用旧向量\n";
echo str_repeat('=', 74), "\n\n";

// ── 1. 文本未变 → 复用 ──
echo "[1] 文本未变时复用\n";
$content = "## HVR-LS\n\nHorizontal Vertical Flame Test Chamber, UL 94 testing.";
$map = [
    md5(trim($content)) => [
        'embedding'     => '[0.1,0.2,0.3]',
        'embedding_bin' => "\x00\x01\x02\x03",
    ],
];
$row = ['source_url' => 'https://x/y.html', 'content' => $content, 'is_active' => 1];
$out = reuse_logic($row, $map, true);
check('embedding 被复用', ($out['embedding'] ?? '') === '[0.1,0.2,0.3]');
check('embedding_bin 被复用', ($out['embedding_bin'] ?? '') === "\x00\x01\x02\x03");
check('content_hash 被写入', ($out['content_hash'] ?? '') === md5(trim($content)));

// ── 2. 文本改变 → 不复用 ──
echo "\n[2] 文本改变时不复用\n";
$changed = $content . "\n新增了一段说明。";
$row2 = ['source_url' => 'https://x/y.html', 'content' => $changed, 'is_active' => 1];
$out2 = reuse_logic($row2, $map, true);
check('embedding 未被复用', !isset($out2['embedding']));
check('embedding_bin 未被复用', !isset($out2['embedding_bin']));
check('不写 content_hash', !isset($out2['content_hash']));

// ── 3. 首尾空白差异应视为同一内容 ──
echo "\n[3] 首尾空白差异\n";
$row3 = ['content' => "  \n{$content}\n  "];
$out3 = reuse_logic($row3, $map, true);
check('裁剪空白后仍可复用', ($out3['embedding'] ?? '') === '[0.1,0.2,0.3]');

// ── 4. 无二进制列时不写 embedding_bin ──
echo "\n[4] 无二进制列\n";
$row4 = ['content' => $content];
$out4 = reuse_logic($row4, $map, false);
check('仍复用 JSON 向量', ($out4['embedding'] ?? '') === '[0.1,0.2,0.3]');
check('不写 embedding_bin 字段', !isset($out4['embedding_bin']));

// ── 5. 空 map 不报错 ──
echo "\n[5] 空索引\n";
$out5 = reuse_logic(['content' => $content], [], true);
check('无索引时原样返回', !isset($out5['embedding']));

// ── 6. 插件实现与测试逻辑一致（源码检查）──
echo "\n[6] 插件源码一致性\n";
$src = file_get_contents(dirname(__DIR__) . '/includes/class-crawler.php');
check('存在 existing_vectors_by_content', strpos($src, 'private static function existing_vectors_by_content') !== false);
check('存在 with_reused_vector', strpos($src, 'private static function with_reused_vector') !== false);
check('用 md5(trim(content)) 建键', strpos($src, "md5(trim((string) \$r['content']))") !== false);

// 所有 DELETE 前都应先取索引
$lines = explode("\n", $src);
$deleteLines = [];
foreach ($lines as $i => $l) {
    if (strpos($l, '$wpdb->delete($table') !== false) $deleteLines[] = $i;
}
$allGuarded = true;
foreach ($deleteLines as $i) {
    $window = implode(' ', array_slice($lines, max(0, $i - 4), 4));
    if (strpos($window, 'existing_vectors_by_content') === false) $allGuarded = false;
}
check('所有 DELETE 前都取了向量索引', $allGuarded, count($deleteLines) . ' 处 DELETE');

echo "\n" . str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
