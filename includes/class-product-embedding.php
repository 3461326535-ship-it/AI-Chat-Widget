<?php
/**
 * Product Embedding System (semantic search over products.json)
 *
 * The knowledge-chunk embeddings (class-text-embedding.php) only cover chunks
 * whose source_type is product_parent — about 704 of the 2,530 products in
 * products.json. The other ~1,800 products are invisible to semantic search and
 * rely on token/keyword matching alone. This class closes that gap: it embeds
 * every product in products.json into a vector, stores the vector in a dedicated
 * table, and exposes a cosine-similarity search over the whole catalog.
 *
 * Flow:
 * 1. Background cron embeds each product → stores vector in
 *    wp_lisun_product_embeddings.
 * 2. Query: embed the user's query → cosine similarity over stored vectors →
 *    return top-k products in the same unified shape RAG already consumes.
 *
 * Reuses the text-embedding API call (same Doubao/Volcano Ark key) and the image
 * embedding's cosine_similarity(). The embed text is the product's identity
 * (nameEn + nameCn + code + categoryName + descriptionCn) — clean and bilingual,
 * without the FAQ/review tail that pollutes searchText.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Product_Embedding {

    private static $table_name = 'lisun_product_embeddings';

    // Minimum cosine similarity before a semantic product hit is considered relevant.
    const MIN_SIMILARITY = 0.30;

    /**
     * Initialize hooks.
     */
    public static function init() {
        add_action('lisun_product_embed_cron', [__CLASS__, 'cron_process_batch']);

        // Ensure the table exists, then auto-start the background cron if needed.
        add_action('admin_init', [__CLASS__, 'ensure_table'], 20);
        add_action('admin_init', [__CLASS__, 'maybe_start_cron'], 30);
    }

    /* ══════════════════════════════════════════════════════════════
       Table management
       ══════════════════════════════════════════════════════════════ */

    public static function get_table() {
        global $wpdb;
        return $wpdb->prefix . self::$table_name;
    }

    /**
     * Create the product embeddings table if it doesn't exist.
     */
    public static function ensure_table() {
        global $wpdb;
        $table = self::get_table();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(80) NOT NULL,
            name_en VARCHAR(255) DEFAULT NULL,
            content TEXT DEFAULT NULL,
            embedding JSON DEFAULT NULL,
            content_hash VARCHAR(32) DEFAULT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY code (code)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public static function has_table() {
        global $wpdb;
        $table = self::get_table();
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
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
        $col = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            self::get_table(), LISUN_Online_Chat_Vector_Codec::BIN_COLUMN
        ));
        $has = !empty($col);
        return $has;
    }

    /* ══════════════════════════════════════════════════════════════
       Product loading + text building
       ══════════════════════════════════════════════════════════════ */

    /**
     * Load the raw products.json catalog.
     */
    public static function load_products() {
        $path = LISUN_ONLINE_CHAT_DIR . 'data/products.json';
        if (!file_exists($path)) return [];
        $data = json_decode(file_get_contents($path), true);
        return is_array($data) ? $data : [];
    }

    /**
     * The text that gets embedded for a product. Identity + category +
     * description, bilingual, without the FAQ/review tail in searchText.
     */
    public static function build_embed_text(array $p) {
        $parts = [
            trim($p['nameEn'] ?? ''),
            trim($p['nameCn'] ?? ''),
            trim($p['code'] ?? ''),
            trim($p['categoryName'] ?? ''),
            trim($p['descriptionCn'] ?? ''),
        ];
        return implode(' ', array_filter($parts, function ($s) { return $s !== ''; }));
    }

    /**
     * The context string surfaced to the LLM — matches the keyword path's
     * "nameEn: descriptionCn" shape.
     */
    public static function build_content(array $p) {
        return trim(($p['nameEn'] ?? '') . ': ' . ($p['descriptionCn'] ?? ''));
    }

    /**
     * Dedupe products.json to one representative per model code, keeping the
     * richest variant (longest embed text) so each model is covered by its most
     * complete description. products.json repeats many products ~19x; most copies
     * are byte-identical, but ~16 codes have divergent variants (e.g. a longer
     * spec sheet), so we collapse to a single, stable representative per code.
     *
     * @return array code => ['p' => product, 'len' => int]
     */
    public static function get_distinct_products() {
        $map = [];
        foreach (self::load_products() as $p) {
            $code = strtoupper(trim($p['code'] ?? ''));
            if ($code === '') continue;
            $embed_text = self::build_embed_text($p);
            if ($embed_text === '') continue;
            $len = strlen($embed_text);
            if (!isset($map[$code]) || $len > $map[$code]['len']) {
                $map[$code] = ['p' => $p, 'len' => $len];
            }
        }
        return $map;
    }

    /* ══════════════════════════════════════════════════════════════
       Readiness + provider
       ══════════════════════════════════════════════════════════════ */

    /**
     * Whether semantic product search is usable (provider + table + vectors).
     * Static-cached so we don't re-check on every call within a request; avoids
     * an expensive query-embedding API call during cold start.
     */
    public static function is_ready() {
        static $ready = null;
        if ($ready !== null) return $ready;

        if (!self::has_provider() || !self::has_table()) {
            $ready = false;
            return $ready;
        }

        $ready = (self::embedded_count() > 0);
        return $ready;
    }

    private static function has_provider() {
        $doubao = new LISUN_Online_Chat_Doubao_Provider();
        return $doubao->has_credentials();
    }

    private static function embedded_count() {
        global $wpdb;
        $table = self::get_table();
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE embedding IS NOT NULL");
    }

    /* ══════════════════════════════════════════════════════════════
       Background batch embedding (cron)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Auto-start background embedding if there are pending products.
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
        if (!self::has_provider()) return; // no API key → don't spin

        $stats = self::get_stats();
        if ($stats['remaining'] <= 0) return;

        if (!wp_next_scheduled('lisun_product_embed_cron')) {
            wp_schedule_event(time() + 30, 'every_2_minutes', 'lisun_product_embed_cron');
            error_log('[lisun online chat] Product embedding: auto-started cron (' . $stats['remaining'] . ' products pending)');
        }
    }

    /**
     * Cron callback: embed one batch of pending products.
     */
    public static function cron_process_batch() {
        self::ensure_table();

        $batch_size = (int) get_option('lisun_product_embed_batch_size', 40);
        $result = self::process_batch($batch_size);

        update_option('lisun_product_embed_last_run', time());
        update_option('lisun_product_embed_count', self::embedded_count());

        if ($result['done']) {
            $ts = wp_next_scheduled('lisun_product_embed_cron');
            if ($ts) wp_unschedule_event($ts, 'lisun_product_embed_cron');
            error_log('[lisun online chat] Product embedding: all products embedded, cron stopped');
        } else {
            error_log('[lisun online chat] Product embedding: batch processed ' . $result['processed'] . ', remaining ' . $result['remaining']);
        }
    }

    /**
     * Embed up to $batch_size products that are new or changed since last embed.
     *
     * @param int $batch_size
     * @return array ['processed' => int, 'errors' => int, 'total' => int, 'remaining' => int, 'done' => bool]
     */
    public static function process_batch($batch_size = 40) {
        global $wpdb;
        $table = self::get_table();
        self::ensure_table();

        // Work at the distinct-code level (one representative per model code).
        $products = self::get_distinct_products();

        // Existing hashes for change detection (code => content_hash).
        $hashes = [];
        $rows = $wpdb->get_results("SELECT code, content_hash FROM {$table}", ARRAY_A);
        foreach ((array) $rows as $r) {
            $hashes[$r['code']] = $r['content_hash'];
        }

        $processed = 0;
        $errors = 0;

        foreach ($products as $code => $entry) {
            if ($processed >= $batch_size) break;

            $p = $entry['p'];
            $embed_text = self::build_embed_text($p);
            $hash = md5($embed_text);

            // Skip unchanged products.
            if (isset($hashes[$code]) && $hashes[$code] === $hash) continue;

            $vector = LISUN_Online_Chat_Text_Embedding::get_text_embedding($embed_text);
            if (empty($vector)) {
                $errors++;
                error_log('[lisun online chat] Product embedding: failed to embed ' . $code);
                continue;
            }

            $data = [
                'name_en'      => trim($p['nameEn'] ?? ''),
                'content'      => self::build_content($p),
                'embedding'    => json_encode($vector),
                'content_hash' => $hash,
            ];
            $formats = ['%s', '%s', '%s', '%s'];

            if (self::has_binary_column()) {
                $data[LISUN_Online_Chat_Vector_Codec::BIN_COLUMN] = LISUN_Online_Chat_Vector_Codec::encode($vector);
                $formats[] = '%s';
            }

            $existing = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE code = %s", $code));
            if ($existing) {
                $wpdb->update($table, $data, ['code' => $code], $formats, ['%s']);
            } else {
                $data['code'] = $code;
                $formats[] = '%s';
                $wpdb->insert($table, $data, $formats);
            }

            $processed++;
            usleep(100000); // 100ms between API calls to be gentle on rate limits
        }

        // Invalidate the stats cache so the next admin load / cron sees fresh numbers.
        delete_transient('lisun_product_embed_stats');

        $stats = self::get_stats(true);
        return [
            'processed' => $processed,
            'errors'    => $errors,
            'total'     => $stats['total'],
            'remaining' => $stats['remaining'],
            'done'      => $stats['remaining'] <= 0,
        ];
    }

    /**
     * Progress stats for the background embedding.
     *
     * @param bool $force Bypass the transient cache (used right after a batch).
     */
    public static function get_stats($force = false) {
        if (!$force) {
            $cached = get_transient('lisun_product_embed_stats');
            if (is_array($cached)) return $cached;
        }

        global $wpdb;
        $table = self::get_table();

        $hashes = [];
        if (self::has_table()) {
            $rows = $wpdb->get_results("SELECT code, content_hash FROM {$table}", ARRAY_A);
            foreach ((array) $rows as $r) {
                $hashes[$r['code']] = $r['content_hash'];
            }
        }

        $products = self::get_distinct_products();
        $total = count($products);
        $remaining = 0;
        foreach ($products as $code => $entry) {
            $hash = md5(self::build_embed_text($entry['p']));
            if (!isset($hashes[$code]) || $hashes[$code] !== $hash) {
                $remaining++;
            }
        }

        $stats = [
            'total'     => $total,
            'embedded'  => $total - $remaining,
            'remaining' => $remaining,
        ];
        set_transient('lisun_product_embed_stats', $stats, 60);
        return $stats;
    }

    /* ══════════════════════════════════════════════════════════════
       Query-time semantic search
       ══════════════════════════════════════════════════════════════ */

    /**
     * Semantic search over embedded products.
     *
     * @param string $query  User query
     * @param int    $top_k  Max results
     * @return array Array of ['code', 'name_en', 'content', 'score']
     */
    public static function search_semantic_products($query, $top_k = 5) {
        $query_vector = LISUN_Online_Chat_Text_Embedding::get_text_embedding($query);
        if (empty($query_vector)) return [];

        global $wpdb;
        $table = self::get_table();

        // Scan in chunks rather than loading every vector at once.
        // embedding_bin (packed float32) is preferred over legacy JSON.
        $batch  = 400;
        $offset = 0;
        $top    = [];

        $has_bin = self::has_binary_column();

        while (true) {
            $vec_cols = $has_bin ? 'embedding_bin, embedding' : 'embedding';
            $where    = $has_bin ? "(embedding IS NOT NULL OR embedding_bin IS NOT NULL)" : "embedding IS NOT NULL";
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT code, name_en, content, {$vec_cols}
                 FROM {$table}
                 WHERE {$where}
                 ORDER BY id
                 LIMIT %d OFFSET %d",
                $batch, $offset
            ), ARRAY_A);

            if (empty($rows)) break;

            foreach ($rows as $row) {
                $stored = LISUN_Online_Chat_Vector_Codec::decode(
                    $row[LISUN_Online_Chat_Vector_Codec::BIN_COLUMN] ?? $row['embedding']
                );
                if (empty($stored)) continue;

                $score = LISUN_Online_Chat_Image_Embedding::cosine_similarity($query_vector, $stored);
                if ($score < self::MIN_SIMILARITY) continue;

                $top[] = [
                    'code'    => $row['code'],
                    'name_en' => $row['name_en'],
                    'content' => $row['content'],
                    'score'   => round($score, 3),
                ];

                // Keep only the best $top_k so far so memory stays bounded.
                if (count($top) > $top_k) {
                    usort($top, function ($a, $b) { return $b['score'] <=> $a['score']; });
                    $top = array_slice($top, 0, $top_k);
                }
            }

            $offset += $batch;
        }

        usort($top, function ($a, $b) { return $b['score'] <=> $a['score']; });
        return array_slice($top, 0, $top_k);
    }
}
