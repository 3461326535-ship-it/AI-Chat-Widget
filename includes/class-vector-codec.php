<?php
/**
 * Vector codec — compact binary serialisation for embedding vectors.
 *
 * Why: vectors were stored as JSON text. A 2048-dimension float32 vector is
 * 8 KB of binary but ~36 KB of JSON, and json_decode() dominates the cost of
 * the similarity scan (measured on web1: 4.6 s to scan 4969 chunks / 170 MB).
 *
 * This codec packs with pack('g*') (little-endian float32):
 *   · storage drops to roughly 1/4
 *   · decoding is one unpack() instead of a JSON parse
 *
 * Storage strategy (non-destructive):
 *   · `embedding`     — legacy JSON column, kept as-is (JSON type rejects binary)
 *   · `embedding_bin` — new LONGBLOB column holding the packed vector
 *
 * Readers prefer `embedding_bin` and fall back to `embedding`, so rows written
 * before this change keep working until they are re-embedded.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Vector_Codec {

    /** Column holding the packed binary vector. */
    const BIN_COLUMN = 'embedding_bin';

    /**
     * Tables that carry an embedding vector, and their key column.
     *
     * @return array<string,string> table-suffix => primary key column
     */
    public static function tables() {
        return [
            'lisun_knowledge_chunks'           => 'id',
            'lisun_product_embeddings'         => 'id',
            'lisun_product_image_descriptions' => 'id',
        ];
    }

    /**
     * Encode a float vector to a compact binary string.
     *
     * @param array $vector
     * @return string Binary payload (empty string on invalid input)
     */
    public static function encode($vector) {
        if (!is_array($vector) || empty($vector)) return '';
        return pack('g*', ...array_map('floatval', array_values($vector)));
    }

    /**
     * Decode a stored vector into a PHP float array.
     *
     * Accepts both the packed binary payload and legacy JSON text.
     *
     * @param mixed $stored
     * @return float[] Empty array on failure
     */
    public static function decode($stored) {
        if (is_array($stored)) return $stored;
        if (!is_string($stored) || $stored === '') return [];

        $first = ltrim($stored)[0] ?? '';
        if ($first === '[') {                       // legacy JSON
            $arr = json_decode($stored, true);
            return is_array($arr) ? $arr : [];
        }

        if (strlen($stored) % 4 !== 0) return [];    // not a float32 payload
        $unpacked = unpack('g*', $stored);
        return is_array($unpacked) ? array_values($unpacked) : [];
    }

    /**
     * Whether a stored value is already packed binary.
     *
     * @param mixed $stored
     * @return bool
     */
    public static function is_binary($stored) {
        if (!is_string($stored) || $stored === '') return false;
        if ((ltrim($stored)[0] ?? '') === '[') return false;
        return strlen($stored) % 4 === 0;
    }

    /**
     * Ensure the binary column exists on all embedding tables.
     *
     * @return array<string,bool> table => created/already present
     */
    public static function ensure_binary_column() {
        global $wpdb;
        $result = [];

        foreach (self::tables() as $suffix => $pk) {
            $table = $wpdb->prefix . $suffix;
            $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
            if (!$exists) { $result[$suffix] = false; continue; }

            $has = $wpdb->get_var($wpdb->prepare(
                "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
                $table, self::BIN_COLUMN
            ));
            if ($has) { $result[$suffix] = true; continue; }

            $ok = $wpdb->query("ALTER TABLE `{$table}` ADD COLUMN `" . self::BIN_COLUMN . "` LONGBLOB NULL");
            $result[$suffix] = ($ok !== false);
        }

        return $result;
    }

    /**
     * Progress of the binary migration for one table.
     *
     * @param string $suffix
     * @return array{total:int,binary:int,legacy:int}
     */
    public static function migration_stats($suffix) {
        global $wpdb;
        $table = $wpdb->prefix . $suffix;
        $col = self::BIN_COLUMN;

        $has = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            $table, $col
        ));
        if (!$has) return ['total' => 0, 'binary' => 0, 'legacy' => 0];

        $total  = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}` WHERE embedding IS NOT NULL");
        $binary = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}` WHERE `{$col}` IS NOT NULL");
        return ['total' => $total, 'binary' => $binary, 'legacy' => max(0, $total - $binary)];
    }

    /**
     * Migrate a batch of legacy JSON vectors to binary for one table.
     *
     * Reads `embedding`, packs it, writes `embedding_bin`. The JSON column is
     * left untouched so the operation is reversible and rolling back is safe.
     *
     * @param string $suffix
     * @param int    $limit
     * @return array{processed:int,remaining:int,done:bool}
     */
    public static function migrate_batch($suffix, $limit = 500) {
        global $wpdb;
        $table = $wpdb->prefix . $suffix;
        $col = self::BIN_COLUMN;

        if (!isset(self::tables()[$suffix])) {
            return ['processed' => 0, 'remaining' => 0, 'done' => true];
        }

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, embedding FROM `{$table}`
             WHERE embedding IS NOT NULL AND `{$col}` IS NULL
             ORDER BY id LIMIT %d",
            $limit
        ), ARRAY_A);

        $processed = 0;
        foreach ((array) $rows as $row) {
            $vec = self::decode($row['embedding']);
            if (empty($vec)) continue;
            $wpdb->update(
                $table,
                [$col => self::encode($vec)],
                ['id' => $row['id']],
                ['%s'],
                ['%d']
            );
            $processed++;
        }

        $stats = self::migration_stats($suffix);
        return [
            'processed' => $processed,
            'remaining' => $stats['legacy'],
            'done'      => $stats['legacy'] <= 0,
        ];
    }
}
