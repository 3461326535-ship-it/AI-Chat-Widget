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
        $vector = self::validate($vector);
        if (!$vector) return '';
        $packed = pack('g*', ...$vector);
        // Finite doubles can overflow when narrowed to float32.
        return self::decode_binary($packed, count($vector)) ? $packed : '';
    }

    /** Validate a nonempty, sequential vector of finite numbers. */
    private static function validate($vector, $dimensions = null) {
        if (!is_array($vector) || !$vector || array_keys($vector) !== range(0, count($vector) - 1)) return [];
        if ($dimensions !== null && count($vector) !== $dimensions) return [];
        foreach ($vector as $value) {
            if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) return [];
        }
        return array_map('floatval', $vector);
    }

    /** Decode legacy JSON only. Never infer binary from arbitrary text bytes. */
    public static function decode($stored, $dimensions = null) {
        if (is_string($stored)) {
            if ((ltrim($stored)[0] ?? '') !== '[') return [];
            $stored = json_decode($stored, true);
        }
        return self::validate($stored, $dimensions);
    }

    /**
     * Decode trusted embedding_bin bytes (unmarked little-endian float32).
     * Provenance MUST come from the column, not a content heuristic. Existing
     * packed rows remain compatible, even if their first byte happens to be '['.
     */
    public static function decode_binary($stored, $dimensions = null) {
        if (!is_string($stored) || $stored === '' || strlen($stored) % 4 !== 0) return [];
        if ($dimensions !== null && strlen($stored) !== $dimensions * 4) return [];
        return self::validate(array_values(unpack('g*', $stored)), $dimensions);
    }

    /** Prefer a valid binary vector; corrupt/empty/wrong-dimension rows fall back. */
    public static function decode_row($row, $dimensions = null) {
        $vector = self::decode_binary($row[self::BIN_COLUMN] ?? null, $dimensions);
        return $vector ?: self::decode($row['embedding'] ?? null, $dimensions);
    }

    /** Unmarked bytes cannot be identified safely; caller must assert provenance. */
    public static function is_binary($stored, $trusted_binary_column = false, $dimensions = null) {
        return $trusted_binary_column && self::decode_binary($stored, $dimensions) !== [];
    }

    /**
     * Read-only compatibility probe. Schema changes belong to the offline CLI.
     *
     * @return array<string,bool> table => column present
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

            $result[$suffix] = false; // Never run DDL from a runtime codec API.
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
        if (!isset(self::tables()[$suffix])) throw new InvalidArgumentException('Unknown vector table');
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
        $legacy = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}` WHERE embedding IS NOT NULL AND `{$col}` IS NULL");
        if ($wpdb->last_error) throw new RuntimeException('Vector migration statistics failed: ' . $wpdb->last_error);
        return ['total' => $total, 'binary' => $binary, 'legacy' => $legacy];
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

        if (empty(self::ensure_binary_column()[$suffix])) {
            throw new RuntimeException('Missing binary column; run offline CLI --ensure first');
        }
        $limit = max(1, min(5000, (int) $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, embedding FROM `{$table}`
             WHERE embedding IS NOT NULL AND `{$col}` IS NULL
             ORDER BY id LIMIT %d",
            $limit
        ), ARRAY_A);

        if ($wpdb->last_error) throw new RuntimeException('Vector migration SELECT failed: ' . $wpdb->last_error);
        $processed = 0;
        foreach ((array) $rows as $row) {
            $vec = self::decode($row['embedding']);
            if (empty($vec)) continue;
            $packed = self::encode($vec);
            if ($packed === '') continue;
            $updated = $wpdb->update(
                $table,
                [$col => $packed],
                ['id' => $row['id']],
                ['%s'],
                ['%d']
            );
            if ($updated !== false && $updated > 0) $processed++;
        }

        $stats = self::migration_stats($suffix);
        return [
            'processed' => $processed,
            'remaining' => $stats['legacy'],
            'done'      => $stats['legacy'] <= 0,
        ];
    }
}
