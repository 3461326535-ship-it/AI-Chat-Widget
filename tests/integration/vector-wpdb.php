<?php
/** Opt-in real WordPress/wpdb test; never included in tests/run.php. */
function integration_fail($message) {
    fwrite(STDERR, $message . "\n");
    exit(2);
}
if (PHP_SAPI !== 'cli') integration_fail('CLI only.');
if (getenv('LISUN_RUN_WP_INTEGRATION') !== '1' || getenv('LISUN_ALLOW_DISPOSABLE_TABLES') !== '1') {
    integration_fail('NOT RUN: requires LISUN_RUN_WP_INTEGRATION=1 and LISUN_ALLOW_DISPOSABLE_TABLES=1; see README.md.');
}
$load = getenv('LISUN_TEST_WP_LOAD');
$expected_db = getenv('LISUN_TEST_DB_NAME');
if (!$load || !is_file($load) || basename($load) !== 'wp-load.php') integration_fail('Require an explicit test WordPress wp-load.php path.');
if (!$expected_db || !preg_match('/\A[a-zA-Z0-9_]*_test\z/', $expected_db)) integration_fail('Explicit dedicated database name must end in _test.');
if (!extension_loaded('mysqli') || !extension_loaded('mbstring')) integration_fail('Real mysqli and mbstring extensions required.');
// SHORTINIT avoids themes, plugins, cron and normal request hooks. This still
// connects to the configured database: the operator MUST supply a test install.
define('SHORTINIT', true);
define('DISABLE_WP_CRON', true);
require $load;
if (!isset($wpdb) || !($wpdb instanceof wpdb)) integration_fail('WordPress did not provide real wpdb.');
if (!defined('DB_NAME') || DB_NAME !== $expected_db) integration_fail('Database name mismatch: refusing table operations.');
if (!defined('DB_HOST') || !preg_match('/\A(?:localhost|127\.0\.0\.1)(?::[0-9]+)?\z/', DB_HOST)) integration_fail('Only a local disposable database is allowed.');
if ($wpdb->get_var('SELECT DATABASE()') !== $expected_db) integration_fail('Connected database mismatch.');
require_once dirname(__DIR__, 2) . '/includes/class-vector-codec.php';
$old_prefix = $wpdb->prefix;
$prefix = 'lisun_it_' . bin2hex(random_bytes(6)) . '_';
$wpdb->prefix = $prefix;
$created = [];
$checks = 0;
$exit = 0;
function integration_check($condition, $label) {
    global $checks;
    if (!$condition) throw new RuntimeException($label);
    ++$checks;
    echo "PASS {$label}\n";
}
function integration_sql($sql) {
    global $wpdb;
    $result = $wpdb->query($sql);
    if ($result === false) throw new RuntimeException('SQL failure: ' . $wpdb->last_error);
    return $result;
}
try {
    foreach (LISUN_Online_Chat_Vector_Codec::tables() as $suffix => $pk) {
        $table = $prefix . $suffix;
        // No IF NOT EXISTS: never adopt or drop a pre-existing table.
        integration_sql("CREATE TABLE `{$table}` (id BIGINT UNSIGNED PRIMARY KEY, embedding LONGTEXT NULL) ENGINE=InnoDB");
        $created[] = $table;
        $schema = LISUN_Online_Chat_Vector_Codec::ensure_binary_column();
        integration_check($schema[$suffix] === false, "{$suffix}: missing binary column detected without DDL");
        $column = $wpdb->get_var("SHOW COLUMNS FROM `{$table}` LIKE 'embedding_bin'");
        integration_check($column === null, "{$suffix}: runtime probe did not alter schema");
        $json = '[0.25,-0.5,1]';
        integration_check($wpdb->insert($table, ['id' => 1, 'embedding' => $json], ['%d', '%s']) === 1, "{$suffix}: insert legacy JSON");
        $row = $wpdb->get_row("SELECT * FROM `{$table}` WHERE id=1", ARRAY_A);
        integration_check(LISUN_Online_Chat_Vector_Codec::decode_row($row, 3) === [0.25, -0.5, 1.0], "{$suffix}: legacy-only schema read");
        integration_sql("ALTER TABLE `{$table}` ADD embedding_bin LONGBLOB NULL");
        $migration = LISUN_Online_Chat_Vector_Codec::migrate_batch($suffix, 10);
        integration_check($migration['processed'] === 1 && $migration['done'], "{$suffix}: real wpdb migration completed");
        $row = $wpdb->get_row("SELECT * FROM `{$table}` WHERE id=1", ARRAY_A);
        integration_check($row['embedding'] === $json, "{$suffix}: migration preserved JSON exactly");
        integration_check($row['embedding_bin'] === pack('g*', 0.25, -0.5, 1), "{$suffix}: blob bytes survived SQL roundtrip");
        integration_check(LISUN_Online_Chat_Vector_Codec::decode_row($row, 3) === [0.25, -0.5, 1.0], "{$suffix}: migrated binary read");
        $again = LISUN_Online_Chat_Vector_Codec::migrate_batch($suffix, 10);
        integration_check($again['processed'] === 0 && $again['done'], "{$suffix}: migration is idempotent");
        foreach (['', 'bad', pack('g*', 1, 2), pack('g*', INF, 2, 3)] as $invalid) {
            integration_check($wpdb->update($table, ['embedding_bin' => $invalid], ['id' => 1], ['%s'], ['%d']) !== false, "{$suffix}: persist invalid binary fixture");
            $row = $wpdb->get_row("SELECT * FROM `{$table}` WHERE id=1", ARRAY_A);
            integration_check(LISUN_Online_Chat_Vector_Codec::decode_row($row, 3) === [0.25, -0.5, 1.0], "{$suffix}: invalid binary falls back to JSON");
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    $exit = 1;
} finally {
    foreach (array_reverse($created) as $table) {
        // Names must be from this invocation's successful CREATE statements.
        if (strpos($table, $prefix) !== 0 || !preg_match('/\Alisun_it_[a-f0-9]{12}_lisun_[a-z_]+\z/', $table)) {
            fwrite(STDERR, "Refused cleanup of unexpected table name.\n");
            $exit = 1;
            continue;
        }
        if ($wpdb->query("DROP TABLE `{$table}`") === false) {
            fwrite(STDERR, "Cleanup failed for {$table}; remove only this disposable table manually.\n");
            $exit = 1;
        }
    }
    $wpdb->prefix = $old_prefix;
}
echo "Assertions passed: {$checks}; integration " . ($exit ? 'FAILED' : 'PASSED') . "\n";
exit($exit);
