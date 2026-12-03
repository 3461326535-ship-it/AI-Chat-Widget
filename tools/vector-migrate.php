<?php
/**
 * Migration + performance CLI for the packed-binary vector store.
 *
 * Usage (from the WordPress root):
 *   wp eval-file wp-content/plugins/lisun-online-chat/tools/vector-migrate.php
 *
 * Or run directly with the WP bootstrap used by the test suite:
 *   php tools/vector-migrate.php
 *
 * Steps:
 *   --stats        show per-table migration progress
 *   --ensure       add embedding_bin columns if missing
 *   --migrate      convert legacy JSON rows to binary (batched, resumable)
 *
 * @package LISUN_Online_Chat
 */

$root = dirname(dirname(dirname(__DIR__)));
if (!file_exists($root . '/wp-load.php')) {
    // Fallback when run from inside the plugin directory in a test harness.
    $root = dirname(dirname(__DIR__));
}
require_once $root . '/wp-load.php';
require_once dirname(__DIR__) . '/includes/class-vector-codec.php';

if (!class_exists('LISUN_Online_Chat_Vector_Codec')) {
    fwrite(STDERR, "Vector codec not loaded\n");
    exit(2);
}

$args = $argv ?? [];
$doEnsure  = in_array('--ensure', $args, true);
$doMigrate = in_array('--migrate', $args, true);
$doStats   = in_array('--stats', $args, true) || (!$doEnsure && !$doMigrate);

if ($doEnsure) {
    echo "== Ensuring embedding_bin columns ==\n";
    foreach (LISUN_Online_Chat_Vector_Codec::ensure_binary_column() as $table => $ok) {
        printf("  %-36s %s\n", $table, $ok ? 'OK' : 'FAILED');
    }
    echo "\n";
}

if ($doStats) {
    echo "== Migration progress ==\n";
    foreach (array_keys(LISUN_Online_Chat_Vector_Codec::tables()) as $suffix) {
        $s = LISUN_Online_Chat_Vector_Codec::migration_stats($suffix);
        printf("  %-36s total=%-6d binary=%-6d legacy=%d\n", $suffix, $s['total'], $s['binary'], $s['legacy']);
    }
    echo "\n";
}

if ($doMigrate) {
    echo "== Migrating JSON vectors to binary ==\n";
    foreach (array_keys(LISUN_Online_Chat_Vector_Codec::tables()) as $suffix) {
        $rounds = 0;
        while ($rounds < 200) {
            $rounds++;
            $r = LISUN_Online_Chat_Vector_Codec::migrate_batch($suffix, 500);
            if ($r['processed'] === 0) break;
            printf("  %-36s round=%-3d processed=%-4d remaining=%d\n",
                $suffix, $rounds, $r['processed'], $r['remaining']);
            if ($r['done']) break;
        }
    }
    echo "\nDone.\n";
}
