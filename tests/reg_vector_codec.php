<?php
/**
 * 回归测试：向量编解码器
 * 用法: php tests/reg_vector_codec.php
 *
 * 目标：
 *   · encode/decode 往返一致（float32 精度）
 *   · 兼容旧 JSON 格式（迁移期间两格式共存）
 *   · is_binary 正确区分
 *   · 存储体积确实下降
 */
require_once dirname(__DIR__) . '/includes/class-vector-codec.php';

$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail ? " — {$detail}" : '');
}

echo str_repeat('=', 74), "\n";
echo "向量编解码器\n";
echo str_repeat('=', 74), "\n\n";

// ── 1. 往返一致性 ──
echo "[1] 编解码往返\n";
$orig = [];
for ($i = 0; $i < 2048; $i++) $orig[] = (mt_rand() / mt_getrandmax() - 0.5) * 2;
$bin = LISUN_Online_Chat_Vector_Codec::encode($orig);
$back = LISUN_Online_Chat_Vector_Codec::decode_binary($bin, 2048);

check('维度保持', count($back) === 2048, count($back) . ' 维');
$maxDiff = 0;
foreach ($orig as $i => $v) {
    $d = abs($v - $back[$i]);
    if ($d > $maxDiff) $maxDiff = $d;
}
check('float32 精度误差 < 1e-6', $maxDiff < 1e-6, 'maxDiff=' . sprintf('%.2e', $maxDiff));

// ── 2. 旧 JSON 兼容 ──
echo "\n[2] 兼容旧 JSON\n";
$legacyJson = json_encode(array_slice($orig, 0, 8));
$decoded = LISUN_Online_Chat_Vector_Codec::decode($legacyJson);
check('旧 JSON 可解码', count($decoded) === 8, count($decoded) . ' 维');
check('旧 JSON 首值一致', abs($decoded[0] - $orig[0]) < 1e-9);

// ── 3. is_binary ──
echo "\n[3] 格式判定\n";
check('trusted binary validates', LISUN_Online_Chat_Vector_Codec::is_binary($bin, true, 2048));
check('unmarked binary cannot be autodetected', !LISUN_Online_Chat_Vector_Codec::is_binary($bin));
check('JSON 不被识别为 binary', !LISUN_Online_Chat_Vector_Codec::is_binary($legacyJson));
check('空串不是 binary', !LISUN_Online_Chat_Vector_Codec::is_binary(''));

// ── 4. 体积对比 ──
echo "\n[4] 存储体积\n";
$jsonSize = strlen(json_encode($orig));
$binSize  = strlen($bin);
$ratio    = $jsonSize / max(1, $binSize);
printf("  JSON: %d bytes (%.1f KB)\n", $jsonSize, $jsonSize / 1024);
printf("  BIN : %d bytes (%.1f KB)\n", $binSize, $binSize / 1024);
check('二进制显著更小（>3x）', $ratio > 3, sprintf('%.1fx', $ratio));
check('二进制大小 = 2048*4', $binSize === 8192, $binSize . ' bytes');

// ── 5. 边界 ──
echo "\n[5] 边界情况\n";
check('空数组编码为空串', LISUN_Online_Chat_Vector_Codec::encode([]) === '');
check('空串解码为空数组', LISUN_Online_Chat_Vector_Codec::decode('') === []);
check('非法长度二进制返回空', LISUN_Online_Chat_Vector_Codec::decode("\x01\x02\x03") === []);

// Provenance, malformed text, numeric validation and legacy packed compatibility.
foreach (['null', 'oops', '1234', '[1,2', '{"a":1}', '[true]', '["1"]', '[[1]]', '[1e999]'] as $bad) {
    check('reject malformed/non-vector JSON ' . $bad, LISUN_Online_Chat_Vector_Codec::decode($bad) === []);
    check('never infer binary from text ' . $bad, !LISUN_Online_Chat_Vector_Codec::is_binary($bad));
}
foreach ([[NAN], [INF], [1e100], ['1'], [true], [1 => 2]] as $bad) {
    check('reject invalid encoding', LISUN_Online_Chat_Vector_Codec::encode($bad) === '');
}
$bracketBytes = "[\x00\x80\x3f"; // A valid float32 whose first byte is '['.
check('legacy binary beginning with bracket survives', count(LISUN_Online_Chat_Vector_Codec::decode_binary($bracketBytes, 1)) === 1);
check('binary finite validation', LISUN_Online_Chat_Vector_Codec::decode_binary(pack('g', INF)) === []);
check('binary dimension validation', LISUN_Online_Chat_Vector_Codec::decode_binary($bin, 2) === []);
check('JSON dimension validation', LISUN_Online_Chat_Vector_Codec::decode('[1,2]', 1) === []);
foreach ([null, '', 'bad', pack('g', INF), pack('g', 1)] as $bad) {
    check('invalid binary falls back to JSON', LISUN_Online_Chat_Vector_Codec::decode_row(['embedding_bin' => $bad, 'embedding' => '[1,2]'], 2) === [1.0, 2.0]);
}
check('legacy JSON-only row', LISUN_Online_Chat_Vector_Codec::decode_row(['embedding' => '[1,2]'], 2) === [1.0, 2.0]);
check('trusted packed preferred', LISUN_Online_Chat_Vector_Codec::decode_row(['embedding_bin' => pack('g*', 3, 4), 'embedding' => '[1,2]'], 2) === [3.0, 4.0]);

// Runtime schema API must be strictly read-only, even with all columns absent.
$wpdb = new class {
    public $prefix = 'test_';
    public $queries = [];
    public function prepare($sql, ...$args) { return $sql; }
    public function get_var($sql) { return strpos($sql, 'SHOW TABLES') === 0 ? 'table' : null; }
    public function query($sql) { $this->queries[] = $sql; return true; }
};
check('missing columns reported', LISUN_Online_Chat_Vector_Codec::ensure_binary_column() === array_fill_keys(array_keys(LISUN_Online_Chat_Vector_Codec::tables()), false));
check('runtime never issues DDL', $wpdb->queries === []);
try {
    LISUN_Online_Chat_Vector_Codec::migrate_batch('lisun_knowledge_chunks');
    check('migration refuses missing columns', false);
} catch (RuntimeException $e) {
    check('migration refuses missing columns', true);
}

if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');
$wpdb = new class {
    public $prefix = 'test_';
    public $last_error = '';
    public $writes = [];
    public function prepare($sql, ...$args) { return $sql; }
    public function get_var($sql) {
        if (strpos($sql, 'COUNT(*)') !== false) return 1;
        return 'present';
    }
    public function get_results($sql, $format) { return [['id' => 1, 'embedding' => '[1,2]'], ['id' => 2, 'embedding' => 'null']]; }
    public function update($table, $data, $where, $format, $where_format) { $this->writes[] = $data; return false; }
};
$result = LISUN_Online_Chat_Vector_Codec::migrate_batch('lisun_knowledge_chunks');
check('failed writes not counted as migrated', $result['processed'] === 0 && !$result['done']);
check('migration writes binary only and skips malformed JSON', count($wpdb->writes) === 1 && array_keys($wpdb->writes[0]) === ['embedding_bin']);

echo "\n" . str_repeat('-', 74), "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail > 0 ? 1 : 0);
