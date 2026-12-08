<?php
/**
 * Explicit offline vector migration (never load through a web request).
 * php tools/vector-migrate.php --wp-load=/path/to/wp-load.php --stats
 * php tools/vector-migrate.php --wp-load=/path/to/wp-load.php --ensure
 * php tools/vector-migrate.php --wp-load=/path/to/wp-load.php --migrate
 * Stop embedding/crawler writers and back up the DB before writes. JSON is retained.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
$args = $argv ?? [];
$doEnsure = in_array('--ensure', $args, true);
$doMigrate = in_array('--migrate', $args, true);
$doStats = in_array('--stats', $args, true) || (!$doEnsure && !$doMigrate);
$wpLoad = null;
foreach (array_slice($args, 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $wpLoad = substr($arg, 10);
    elseif (!in_array($arg, ['--ensure', '--migrate', '--stats'], true)) {
        fwrite(STDERR, "Unknown argument: {$arg}\n");
        exit(2);
    }
}
if (!defined('ABSPATH')) {
    if (!$wpLoad || !is_file($wpLoad)) {
        fwrite(STDERR, "Specify --wp-load=/absolute/path/to/wp-load.php\n");
        exit(2);
    }
    require_once $wpLoad;
}
require_once dirname(__DIR__) . '/includes/class-vector-codec.php';

try {
    if ($doEnsure) {
        // INSTANT prohibits silent table-copy/rebuild fallback. Metadata locks are
        // still required: bound their wait and restore this session's setting.
        $oldTimeout = $wpdb->get_var('SELECT @@SESSION.lock_wait_timeout');
        if (!is_numeric($oldTimeout) || $wpdb->query('SET SESSION lock_wait_timeout = 5') === false) {
            throw new RuntimeException('Cannot bound metadata lock wait; no DDL attempted');
        }
        try {
            foreach (LISUN_Online_Chat_Vector_Codec::ensure_binary_column() as $suffix => $exists) {
                if ($exists) { echo "$suffix: already present\n"; continue; }
                $table = str_replace('`', '``', $wpdb->prefix . $suffix);
                // No fallback to INPLACE or COPY on unsupported servers/tables.
                $sql = "ALTER TABLE `{$table}` ADD COLUMN `embedding_bin` LONGBLOB NULL, ALGORITHM=INSTANT";
                if ($wpdb->query($sql) === false) {
                    throw new RuntimeException("$suffix: INSTANT ALTER failed; no fallback: " . $wpdb->last_error);
                }
                echo "$suffix: added (INSTANT)\n";
            }
        } finally {
            if ($wpdb->query('SET SESSION lock_wait_timeout = ' . (int) $oldTimeout) === false) {
                throw new RuntimeException('Could not restore session lock_wait_timeout');
            }
        }
    }
    if ($doStats) {
        foreach (array_keys(LISUN_Online_Chat_Vector_Codec::tables()) as $suffix) {
            $s = LISUN_Online_Chat_Vector_Codec::migration_stats($suffix);
            printf("%s total=%d binary=%d legacy=%d\n", $suffix, $s['total'], $s['binary'], $s['legacy']);
        }
    }
    if ($doMigrate) {
        foreach (array_keys(LISUN_Online_Chat_Vector_Codec::tables()) as $suffix) {
            for ($round = 0; $round < 200; $round++) {
                $r = LISUN_Online_Chat_Vector_Codec::migrate_batch($suffix, 500);
                printf("%s processed=%d remaining=%d\n", $suffix, $r['processed'], $r['remaining']);
                if ($r['done']) break;
                if ($r['processed'] === 0) throw new RuntimeException("$suffix: no progress; inspect invalid JSON or failed writes");
            }
            if (!$r['done']) throw new RuntimeException("$suffix: batch limit reached; rerun to resume");
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
