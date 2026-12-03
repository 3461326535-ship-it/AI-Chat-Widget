<?php
/**
 * Text Embedding System (semantic RAG retrieval)
 *
 * Uses the Volcano Ark / Doubao text-embedding model to convert knowledge
 * chunks (product_parent / standards_single / cases_single / manual_correction)
 * into vectors, then does cosine-similarity search over those vectors at query
 * time so retrieval is driven by semantic meaning, not just keyword overlap.
 *
 * Flow:
 * 1. Background cron embeds each knowledge chunk's `content` → stores vector
 *    in a JSON column on `wp_lisun_knowledge_chunks`.
 * 2. Query: embed the user's query → cosine similarity over stored vectors →
 *    return top-k chunks in the same unified shape RAG already consumes.
 *
 * Mirrors the existing image-embedding pattern (class-image-embedding.php) and
 * reuses the same Doubao/Volcano Ark API key (`lisun_online_doubao_api_key`).
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Text_Embedding {

    // Volcano Ark text-embedding config (same account/key as the image embedding).
    // The multimodal model (doubao-embedding-vision-*) ALSO embeds text, so we reuse
    // the same /embeddings/multimodal endpoint as the image embedding, just with a
    // text input item. TEXT_EMBEDDING_MODEL is only a fallback — the real 接入点
    // (ep-xxx) comes from the "文本 Embedding 接入点" setting
    // (lisun_online_text_embedding_model).
    const TEXT_EMBEDDING_MODEL    = 'doubao-embedding-vision-251215';
    const TEXT_EMBEDDING_ENDPOINT = 'https://ark.cn-beijing.volces.com/api/v3/embeddings/multimodal';

    // Minimum cosine similarity before a semantic hit is considered relevant.
    const MIN_SIMILARITY = 0.30;

    // Which knowledge-chunk types to embed. product_child is skipped — the
    // parent record already contains the full structured product data, and
    // RAG::search() resolves child→parent anyway.
    const EMBED_SOURCE_TYPES = "'product_parent','standards_single','cases_single','manual_correction'";

    /**
     * Initialize hooks.
     */
    public static function init() {
        add_action('lisun_text_embed_cron', [__CLASS__, 'cron_process_batch']);

        // Ensure the vector columns exist, then auto-start the background cron if needed.
        add_action('admin_init', [__CLASS__, 'ensure_column'], 20);
        add_action('admin_init', [__CLASS__, 'maybe_start_cron'], 30);
    }

    /* ══════════════════════════════════════════════════════════════
       Schema migration
       ══════════════════════════════════════════════════════════════ */

    /**
     * Add `embedding` + `content_hash` columns to the knowledge chunks table
     * if they don't exist (existing installs).
     */
    public static function ensure_column() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table))) {
            return; // table created elsewhere; will self-heal on next admin load
        }

        $has_embedding = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'embedding'",
            $table
        ));
        if (empty($has_embedding)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN embedding JSON DEFAULT NULL AFTER content");
        }

        $has_hash = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'content_hash'",
            $table
        ));
        if (empty($has_hash)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN content_hash VARCHAR(32) DEFAULT NULL AFTER embedding");
        }
    }

    /**
     * Whether the embedding column exists on the chunks table.
     */
    private static function has_column() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $col = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'embedding'",
            $table
        ));
        return !empty($col);
    }

    /**
     * Whether every active embeddable row already has a packed binary vector.
     *
     * Used to decide if the JSON column can be skipped in the scan query.
     * Cached per request.
     *
     * @return bool
     */
    private static function all_rows_have_binary() {
        static $all = null;
        if ($all !== null) return $all;

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $bin = LISUN_Online_Chat_Vector_Codec::BIN_COLUMN;

        $missing = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table}
             WHERE is_active = 1
               AND source_type IN (" . self::EMBED_SOURCE_TYPES . ")
               AND embedding IS NOT NULL
               AND ({$bin} IS NULL OR LENGTH({$bin}) = 0)"
        );
        $all = ($missing === 0);
        return $all;
    }

    /**
     * Whether the packed-binary vector column exists (cached per request).
     *
     * @return bool
     */
    private static function has_binary_column() {
        static $has = null;
        if ($has !== null) return $has;

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $col = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            $table, LISUN_Online_Chat_Vector_Codec::BIN_COLUMN
        ));
        $has = !empty($col);
        return $has;
    }

    /* ══════════════════════════════════════════════════════════════
       Embedding provider + API call
       ══════════════════════════════════════════════════════════════ */

    /**
     * Get the Doubao/Volcano Ark provider (shared with image embedding).
     *
     * @return LISUN_Online_Chat_LLM_Provider|null
     */
    private static function get_embedding_provider() {
        $doubao = new LISUN_Online_Chat_Doubao_Provider();
        if ($doubao->has_credentials()) return $doubao;
        return null;
    }

    /**
     * Generate a text embedding vector for a string.
     *
     * @param string $text
     * @return array|null  Float vector, or null on failure
     */
    public static function get_text_embedding($text) {
        $provider = self::get_embedding_provider();
        if (!$provider) {
            error_log('[lisun online chat] Text embedding: no provider available');
            return null;
        }

        // Use the dedicated embedding 接入点 if configured; fall back to the bare model name.
        $model = get_option('lisun_online_text_embedding_model', self::TEXT_EMBEDDING_MODEL);
        if ($model === '') $model = self::TEXT_EMBEDDING_MODEL;

        // Multimodal endpoint takes an input item list; text uses a text item.
        $body = [
            'model'           => $model,
            'input'           => [
                ['type' => 'text', 'text' => $text],
            ],
            'encoding_format' => 'float',
        ];

        $response = wp_remote_post(self::TEXT_EMBEDDING_ENDPOINT, [
            'timeout' => 10,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $provider->get_api_key(),
            ],
            'body' => json_encode($body),
        ]);

        if (is_wp_error($response)) {
            error_log('[lisun online chat] Text embedding: API error: ' . $response->get_error_message());
            return null;
        }

        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            $resp_body = wp_remote_retrieve_body($response);
            error_log('[lisun online chat] Text embedding: HTTP ' . $status . ': ' . substr($resp_body, 0, 300));
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        // Multimodal endpoint returns data.embedding (object); the plain text
        // endpoint returns data[0].embedding (array). Support both.
        $vector = $data['data']['embedding'] ?? ($data['data'][0]['embedding'] ?? null);
        return is_array($vector) ? $vector : null;
    }

    /* ══════════════════════════════════════════════════════════════
       Background batch embedding (cron)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Auto-start background embedding if there are pending chunks.
     */
    public static function maybe_start_cron() {
        if (!current_user_can('manage_options')) return;
        self::schedule_if_pending();
    }

    /**
     * Schedule the embedding cron if there is pending work AND the Doubao/Ark
     * credentials are configured. No capability check — safe to call from
     * activation (where current_user_can() is unreliable) as well as admin_init.
     */
    public static function schedule_if_pending() {
        if (!self::get_embedding_provider()) return; // no API key → don't spin

        $stats = self::get_stats();
        if ($stats['remaining'] <= 0) return;

        if (!wp_next_scheduled('lisun_text_embed_cron')) {
            wp_schedule_event(time() + 30, 'every_2_minutes', 'lisun_text_embed_cron');
            error_log('[lisun online chat] Text embedding: auto-started cron (' . $stats['remaining'] . ' chunks pending)');
        }
    }

    /**
     * Cron callback: embed one batch of pending chunks.
     */
    public static function cron_process_batch() {
        self::ensure_column();

        $batch_size = (int) get_option('lisun_text_embed_batch_size', 20);
        $result = self::process_batch($batch_size);

        update_option('lisun_text_embed_last_run', time());
        update_option('lisun_text_embed_count', self::embedded_count());

        if ($result['done']) {
            $ts = wp_next_scheduled('lisun_text_embed_cron');
            if ($ts) wp_unschedule_event($ts, 'lisun_text_embed_cron');
            error_log('[lisun online chat] Text embedding: all chunks embedded, cron stopped');
        } else {
            error_log('[lisun online chat] Text embedding: batch processed ' . $result['processed'] . ', remaining ' . $result['remaining']);
        }
    }

    /**
     * Embed up to $batch_size pending knowledge chunks.
     *
     * A chunk is pending when it has no vector yet, or its content has changed
     * since it was last embedded (detected via content_hash).
     *
     * @param int $batch_size
     * @return array ['processed' => int, 'errors' => int, 'remaining' => int, 'done' => bool]
     */
    public static function process_batch($batch_size = 20) {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, content FROM {$table}
             WHERE is_active = 1 AND source_type IN (" . self::EMBED_SOURCE_TYPES . ")
               AND (embedding IS NULL OR content_hash IS NULL OR content_hash != MD5(content))
             ORDER BY id LIMIT %d",
            $batch_size
        ), ARRAY_A);

        $processed = 0;
        $errors = 0;

        foreach ((array) $rows as $row) {
            if (trim($row['content']) === '') continue;

            $vector = self::get_text_embedding($row['content']);
            if (empty($vector)) {
                $errors++;
                error_log('[lisun online chat] Text embedding: failed to embed chunk id ' . $row['id']);
                continue;
            }

            // Dual-write: legacy JSON column kept for rollback, packed binary
            // column used by the read path (about 1/4 the size, no JSON parse).
            $fields = [
                'embedding'    => json_encode($vector),
                'content_hash' => md5($row['content']),
            ];
            $formats = ['%s', '%s'];
            if (self::has_binary_column()) {
                $fields[LISUN_Online_Chat_Vector_Codec::BIN_COLUMN] = LISUN_Online_Chat_Vector_Codec::encode($vector);
                $formats[] = '%s';
            }

            $wpdb->update(
                $table,
                $fields,
                ['id' => $row['id']],
                $formats,
                ['%d']
            );

            $processed++;
            if ($processed < count($rows)) {
                usleep(100000); // 100ms between API calls to be gentle on rate limits
            }
        }

        $remaining = self::get_stats()['remaining'];
        return [
            'processed' => $processed,
            'errors'    => $errors,
            'remaining' => $remaining,
            'done'      => $remaining <= 0,
        ];
    }

    /**
     * Progress stats for the background embedding.
     */
    public static function get_stats() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE is_active = 1 AND source_type IN (" . self::EMBED_SOURCE_TYPES . ")"
        );
        $remaining = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table}
             WHERE is_active = 1 AND source_type IN (" . self::EMBED_SOURCE_TYPES . ")
               AND (embedding IS NULL OR content_hash IS NULL OR content_hash != MD5(content))"
        );

        return [
            'total'     => $total,
            'embedded'  => $total - $remaining,
            'remaining' => $remaining,
        ];
    }

    /**
     * Number of chunks that currently have an embedding vector.
     */
    private static function embedded_count() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE is_active = 1 AND embedding IS NOT NULL"
        );
    }

    /* ══════════════════════════════════════════════════════════════
       Query-time semantic search
       ══════════════════════════════════════════════════════════════ */

    /**
     * Whether semantic search is usable (provider configured + vectors present).
     * Static-cached so we don't re-check on every call within a request; the
     * gate avoids an expensive query-embedding API call during cold start.
     */
    public static function is_ready() {
        static $ready = null;
        if ($ready !== null) return $ready;

        if (!self::get_embedding_provider() || !self::has_column()) {
            $ready = false;
            return $ready;
        }

        $ready = (self::embedded_count() > 0);
        return $ready;
    }

    /**
     * Semantic search over embedded knowledge chunks.
     *
     * @param string $query  User query
     * @param int    $top_k  Max results
     * @return array Array of ['content','source_url','source_title','source_type','score']
     */
    public static function search_semantic($query, $top_k = 5) {
        $query_vector = self::get_text_embedding($query);
        if (empty($query_vector)) return [];

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        // Scan in chunks rather than loading every vector at once.
        // embedding_bin (packed float32, ~8KB) is preferred; embedding (JSON,
        // ~36KB) is the legacy fallback for rows not yet migrated.
        $batch  = 400;
        $offset = 0;
        $top    = [];

        $has_bin = self::has_binary_column();

        while (true) {
            // When the packed column is present AND fully populated, select ONLY
            // it. Selecting `embedding` alongside would still ship the ~36 KB
            // JSON blob per row over the MySQL connection, which dominates the
            // query time (measured: 4.6 s with JSON, 0.37 s binary-only).
            $use_bin_only = $has_bin && self::all_rows_have_binary();
            if ($use_bin_only) {
                $vec_cols = LISUN_Online_Chat_Vector_Codec::BIN_COLUMN;
                $where    = LISUN_Online_Chat_Vector_Codec::BIN_COLUMN . " IS NOT NULL";
            } elseif ($has_bin) {
                $vec_cols = LISUN_Online_Chat_Vector_Codec::BIN_COLUMN . ', embedding';
                $where    = "(embedding IS NOT NULL OR " . LISUN_Online_Chat_Vector_Codec::BIN_COLUMN . " IS NOT NULL)";
            } else {
                $vec_cols = 'embedding';
                $where    = "embedding IS NOT NULL";
            }

            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT content, source_url, source_title, source_type, {$vec_cols}
                 FROM {$table}
                 WHERE is_active = 1 AND {$where}
                   AND source_type IN (" . self::EMBED_SOURCE_TYPES . ")
                 ORDER BY id
                 LIMIT %d OFFSET %d",
                $batch, $offset
            ), ARRAY_A);

            if (empty($rows)) break;

            foreach ($rows as $row) {
                $raw = $row[LISUN_Online_Chat_Vector_Codec::BIN_COLUMN] ?? null;
                if ($raw === null || $raw === '') $raw = $row['embedding'] ?? null;
                $stored = LISUN_Online_Chat_Vector_Codec::decode($raw);
                if (empty($stored)) continue;

                $score = LISUN_Online_Chat_Image_Embedding::cosine_similarity($query_vector, $stored);
                if ($score < self::MIN_SIMILARITY) continue;

                $top[] = [
                    'content'      => $row['content'],
                    'source_url'   => $row['source_url'],
                    'source_title' => $row['source_title'],
                    'source_type'  => $row['source_type'],
                    'score'        => round($score, 3),
                ];

                // Keep only the best $top_k so far so memory stays bounded.
                if (count($top) > $top_k) {
                    usort($top, function($a, $b) { return $b['score'] <=> $a['score']; });
                    $top = array_slice($top, 0, $top_k);
                }
            }

            $offset += $batch;
        }

        usort($top, function($a, $b) { return $b['score'] <=> $a['score']; });
        return array_slice($top, 0, $top_k);
    }
}
