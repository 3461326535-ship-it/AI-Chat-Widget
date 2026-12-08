<?php
/**
 * 真实 MySQL 集成验证：向量编解码 + 迁移 SQL（opt-in，使用临时库）
 *
 * 目的：单元测试验证不了 MySQL 是否真的支持 ALGORITHM=INSTANT、BLOB 往返是否
 * 逐字节无损、迁移后 JSON 是否被保留。这三个问题只有真库能回答。
 *
 * 安全约束：
 *   · 必须显式设置两个环境变量才会运行，否则 exit 2（不算通过）；
 *   · 只创建形如 lisun_it_<12hex> 的全新库，不触碰任何已有库；
 *   · 结束时 DROP 本进程创建的库；即使断言失败也在 finally 里清理；
 *   · 通过极薄的 $wpdb 兼容层驱动真实 mysqli，被测代码是仓库里的
 *     LISUN_Online_Chat_Vector_Codec 本体，不是复制品。
 *
 * 用法：
 *   $env:LISUN_RUN_MYSQL_CODEC='1'
 *   $env:LISUN_MYSQL_ALLOW_DISPOSABLE_DB='1'
 *   $env:LISUN_MYSQL_HOST='127.0.0.1'   # 仅允许 localhost/127.0.0.1
 *   $env:LISUN_MYSQL_USER='...'
 *   $env:LISUN_MYSQL_PASS='...'
 *   php -d extension_dir=D:\ext -d extension=mysqli tests/integration/mysql-codec.php
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (getenv('LISUN_RUN_MYSQL_CODEC') !== '1' || getenv('LISUN_MYSQL_ALLOW_DISPOSABLE_DB') !== '1') {
    fwrite(STDERR, "NOT RUN: requires LISUN_RUN_MYSQL_CODEC=1 and LISUN_MYSQL_ALLOW_DISPOSABLE_DB=1\n");
    exit(2);
}
if (!extension_loaded('mysqli')) {
    fwrite(STDERR, "NOT RUN: real mysqli extension required\n");
    exit(2);
}
// The codec passes ARRAY_A to $wpdb->get_results(); WordPress normally defines it.
if (!defined('ARRAY_A')) define('ARRAY_A', 'ARRAY_A');

$dbHost = getenv('LISUN_MYSQL_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('LISUN_MYSQL_PORT') ?: 3306);
$dbUser = getenv('LISUN_MYSQL_USER') ?: '';
$dbPass = getenv('LISUN_MYSQL_PASS') ?: '';
if (!preg_match('/^(localhost|127\.0\.0\.1)$/', $dbHost)) {
    fwrite(STDERR, "REFUSED: only localhost/127.0.0.1 disposable databases are allowed, got {$dbHost}\n");
    exit(2);
}
if ($dbUser === '') {
    fwrite(STDERR, "REFUSED: LISUN_MYSQL_USER is required\n");
    exit(2);
}

/** Minimal $wpdb surface used by the codec: prefix/prepare/query/get_var/get_results/update/last_error. */
class Lisun_Wpdb_Shim {
    public $prefix;
    public $last_error = '';
    private $db;

    public function __construct(mysqli $db, string $prefix) {
        $this->db = $db;
        $this->prefix = $prefix;
    }

    public function prepare($sql, ...$args) {
        if (count($args) === 1 && is_array($args[0])) $args = $args[0];
        $i = 0;
        return preg_replace_callback('/%[sd]/', function ($m) use (&$i, $args) {
            $value = $args[$i++] ?? '';
            if ($m[0] === '%d') return (string) (int) $value;
            return "'" . $this->db->real_escape_string((string) $value) . "'";
        }, $sql);
    }

    public function query($sql) {
        $this->last_error = '';
        $res = $this->db->query($sql);
        if ($res === false) { $this->last_error = $this->db->error; return false; }
        return ($res === true) ? 0 : $res->num_rows;
    }

    public function get_var($sql) {
        $this->last_error = '';
        $res = $this->db->query($sql);
        if ($res === false) { $this->last_error = $this->db->error; return null; }
        if ($res === true) return null;
        $row = $res->fetch_row();
        $res->free();
        return $row ? $row[0] : null;
    }

    public function get_results($sql, $mode = 'ARRAY_A') {
        $this->last_error = '';
        $res = $this->db->query($sql);
        if ($res === false) { $this->last_error = $this->db->error; return []; }
        if ($res === true) return [];
        $out = [];
        while ($row = $res->fetch_assoc()) $out[] = $row;
        $res->free();
        return $out;
    }

    public function update($table, array $data, array $where, $format = null, $whereFormat = null) {
        $sets = [];
        foreach ($data as $col => $value) $sets[] = "`{$col}` = " . $this->literal($value);
        $conds = [];
        foreach ($where as $col => $value) $conds[] = "`{$col}` = " . $this->literal($value);
        $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $conds);
        $this->last_error = '';
        if ($this->db->query($sql) === false) { $this->last_error = $this->db->error; return false; }
        return $this->db->affected_rows;
    }

    private function literal($value) {
        if ($value === null) return 'NULL';
        if (is_int($value) || is_float($value)) return (string) $value;
        return "'" . $this->db->real_escape_string((string) $value) . "'";
    }
}

$suffix   = bin2hex(random_bytes(6));
$dbName   = 'lisun_it_' . $suffix;
$prefix   = 'it_' . $suffix . '_';
$created  = false;
$createdTables = [];
$db       = null;
$failures = 0;

function check(string $label, bool $ok, string $detail = '') {
    global $failures;
    if (!$ok) $failures++;
    echo ($ok ? 'PASS' : 'FAIL') . " {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

try {
    $db = @new mysqli($dbHost, $dbUser, $dbPass, '', $dbPort);
    if ($db->connect_errno) throw new RuntimeException('connect failed: ' . $db->connect_error);

    // Two safe modes:
    //   A. account may CREATE DATABASE → own isolated database, dropped at the end.
    //   B. account cannot (typical WordPress grant) → use an explicitly named
    //      database, but ONLY with random-suffix tables created by this run and
    //      dropped in finally. Existing tables are never referenced.
    $existingDb = getenv('LISUN_MYSQL_DB') ?: '';
    if ($existingDb !== '') {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $existingDb)) {
            throw new RuntimeException('LISUN_MYSQL_DB must match [A-Za-z0-9_]+');
        }
        if ($db->select_db($existingDb) === false) {
            throw new RuntimeException("cannot select LISUN_MYSQL_DB: " . $db->error);
        }
        $dbName = $existingDb;
        echo "模式 B：在已有库 `{$dbName}` 内使用一次性表前缀 `{$prefix}`\n";
    } elseif ($db->query("CREATE DATABASE `{$dbName}`") === false) {
        throw new RuntimeException(
            'cannot CREATE DATABASE (grant denied). Set LISUN_MYSQL_DB=<existing db> to use '
            . 'random-suffix disposable tables instead. Server said: ' . $db->error
        );
    } else {
        $created = true;
        $db->select_db($dbName);
        echo "模式 A：新建一次性库 `{$dbName}`\n";
    }

    // 与生产一致的列形状：embedding 是 LONGTEXT（JSON），主键 id。
    foreach (['lisun_knowledge_chunks', 'lisun_product_embeddings', 'lisun_product_image_descriptions'] as $suffixName) {
        $table = $prefix . $suffixName;
        $ddl = "CREATE TABLE `{$table}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            content LONGTEXT NULL,
            content_hash VARCHAR(32) NULL,
            embedding LONGTEXT NULL,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        if ($db->query($ddl) === false) throw new RuntimeException("create {$table}: " . $db->error);
        $createdTables[] = $table;
    }

    $GLOBALS['wpdb'] = new Lisun_Wpdb_Shim($db, $prefix);
    require_once dirname(__DIR__, 2) . '/includes/class-vector-codec.php';
    $codec = 'LISUN_Online_Chat_Vector_Codec';

    echo "== 1. 运行时探测不得执行 DDL ==\n";
    $probe = $codec::ensure_binary_column();
    check('探测报告三张表都缺列', $probe === [
        'lisun_knowledge_chunks' => false,
        'lisun_product_embeddings' => false,
        'lisun_product_image_descriptions' => false,
    ], json_encode($probe));
    $colCheck = $db->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$prefix}lisun_knowledge_chunks'
          AND COLUMN_NAME = 'embedding_bin'")->num_rows;
    check('探测后列仍不存在（没有偷偷 ALTER）', $colCheck === 0);

    echo "\n== 2. 显式离线 DDL：ALGORITHM=INSTANT 真实可用 ==\n";
    $instantOk = true;
    foreach (array_keys($codec::tables()) as $suffixName) {
        $table = $prefix . $suffixName;
        $sql = "ALTER TABLE `{$table}` ADD COLUMN `embedding_bin` LONGBLOB NULL, ALGORITHM=INSTANT";
        if ($db->query($sql) === false) { $instantOk = false; echo "  {$suffixName}: " . $db->error . "\n"; }
    }
    check('三张表都能 INSTANT 加列（无需表拷贝）', $instantOk);
    $probe2 = $codec::ensure_binary_column();
    check('探测现在报告列已存在', !in_array(false, $probe2, true), json_encode($probe2));

    echo "\n== 3. JSON → 二进制迁移，且保留 JSON 回滚副本 ==\n";
    $vecA = [0.5, -1.25, 3.75, 0.0, 1.0, -0.5, 2.5, -3.125];
    $jsonA = json_encode($vecA);
    $tA = $prefix . 'lisun_knowledge_chunks';
    $db->query("INSERT INTO `{$tA}` (content, content_hash, embedding) VALUES ('chunk-a', 'hash-a', '{$jsonA}')");
    $idA = (int) $db->insert_id;
    $db->query("INSERT INTO `{$tA}` (content, content_hash, embedding) VALUES ('chunk-b', 'hash-b', '{\"broken\":')");

    $mig = $codec::migrate_batch('lisun_knowledge_chunks', 500);
    check('迁移处理了 1 条（坏 JSON 被跳过）', $mig['processed'] === 1, json_encode($mig));
    $stats = $codec::migration_stats('lisun_knowledge_chunks');
    check('统计：二进制 1 / 遗留 1', $stats['binary'] === 1 && $stats['legacy'] === 1, json_encode($stats));

    $row = $GLOBALS['wpdb']->get_results("SELECT id, embedding, embedding_bin FROM `{$tA}` WHERE id = {$idA}", 'ARRAY_A')[0];
    check('JSON 回滚副本原样保留', $row['embedding'] === $jsonA, (string) $row['embedding']);
    check('二进制列字节数 = 维数 × 4', strlen($row['embedding_bin']) === count($vecA) * 4, (string) strlen($row['embedding_bin']));

    $decoded = $codec::decode_row($row, count($vecA));
    $maxDiff = 0.0;
    foreach ($vecA as $i => $expected) $maxDiff = max($maxDiff, abs($decoded[$i] - $expected));
    check('读回向量误差 < 1e-6', count($decoded) === count($vecA) && $maxDiff < 1e-6, sprintf('maxDiff=%.2e', $maxDiff));

    $mig2 = $codec::migrate_batch('lisun_knowledge_chunks', 500);
    check('重复迁移幂等（不再处理）', $mig2['processed'] === 0, json_encode($mig2));

    echo "\n== 4. 损坏 / 维度不符时回退 JSON ==\n";
    $db->query("UPDATE `{$tA}` SET embedding_bin = 'abc' WHERE id = {$idA}");
    $rowBad = $GLOBALS['wpdb']->get_results("SELECT id, embedding, embedding_bin FROM `{$tA}` WHERE id = {$idA}", 'ARRAY_A')[0];
    $fallback = $codec::decode_row($rowBad, count($vecA));
    check('截断二进制回退到 JSON', $fallback === array_map('floatval', $vecA));

    $db->query("UPDATE `{$tA}` SET embedding_bin = '" . $db->real_escape_string($codec::encode([1.0, 2.0])) . "' WHERE id = {$idA}");
    $rowWrongDim = $GLOBALS['wpdb']->get_results("SELECT id, embedding, embedding_bin FROM `{$tA}` WHERE id = {$idA}", 'ARRAY_A')[0];
    $wrongDim = $codec::decode_row($rowWrongDim, count($vecA));
    check('维度不符回退到 JSON', $wrongDim === array_map('floatval', $vecA));

    $nanPacked = pack('g*', NAN, 1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0);
    $db->query("UPDATE `{$tA}` SET embedding_bin = '" . $db->real_escape_string($nanPacked) . "' WHERE id = {$idA}");
    $rowNan = $GLOBALS['wpdb']->get_results("SELECT id, embedding, embedding_bin FROM `{$tA}` WHERE id = {$idA}", 'ARRAY_A')[0];
    check('非有限值回退到 JSON', $codec::decode_row($rowNan, count($vecA)) === array_map('floatval', $vecA));

    echo "\n== 5. 二进制内容不需要格式标记也能读回 ==\n";
    $firstByteIsBracket = pack('g*', 0.0, 1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0);
    check('首字节为 0x00 的向量仍可解码', $codec::decode_binary($firstByteIsBracket, 8) !== []);
} catch (Throwable $e) {
    fwrite(STDERR, "\nERROR: " . $e->getMessage() . "\n");
    $failures++;
} finally {
    if ($db && $created) {
        if ($db->query("DROP DATABASE IF EXISTS `{$dbName}`") === false) {
            fwrite(STDERR, "CLEANUP FAILED: drop {$dbName}: " . $db->error . "\n");
            $failures++;
        } else {
            echo "\n清理：已删除临时库 {$dbName}\n";
        }
    } elseif ($db && !$created && $createdTables !== []) {
        // Mode B: only the tables this run created, by their exact random names.
        $dropped = 0;
        foreach ($createdTables as $t) {
            if (preg_match('/^it_[0-9a-f]{12}_lisun_[a-z_]+$/', $t)
                && $db->query("DROP TABLE IF EXISTS `{$t}`") !== false) {
                $dropped++;
            }
        }
        if ($dropped !== count($createdTables)) {
            fwrite(STDERR, "CLEANUP FAILED: dropped {$dropped}/" . count($createdTables) . " tables\n");
            $failures++;
        } else {
            echo "\n清理：已删除 {$dropped} 张一次性表\n";
        }
    }
    if ($db) $db->close();
}

echo "\n" . str_repeat('-', 66) . "\n";
echo $failures === 0 ? "全部通过\n" : "失败项：{$failures}\n";
exit($failures === 0 ? 0 : 1);
