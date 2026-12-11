<?php
/**
 * Product Image Embedding System
 *
 * Uses multimodal CLIP-style embedding (Doubao/Volcano Ark) to convert product
 * images directly into 1024d vectors, capturing visual brand features (logo, color
 * scheme, fonts, enclosure design) that text descriptions cannot represent.
 *
 * Flow:
 * 1. Batch: CLIP embeds each product image → store vector (JSON column)
 * 2. Query: user uploads image → CLIP embeds it → cosine similarity search → return matching products
 * 3. Matched products are added as enhanced RAG context in the chat
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Image_Embedding {

    private static $table_name = 'lisun_product_image_descriptions';

    // Multimodal embedding config (volcano engine / Doubao Ark).
    // EMBEDDING_MODEL is only a fallback — the real 接入点 (ep-xxx) comes from the
    // "图片 Embedding 接入点" setting (lisun_online_image_embedding_model),
    // because chat and embedding are DIFFERENT 接入点 on Volcano Ark.
    const EMBEDDING_MODEL      = 'doubao-embedding-vision-251215';
    const EMBEDDING_ENDPOINT   = 'https://ark.cn-beijing.volces.com/api/v3/embeddings/multimodal';
    const EMBEDDING_DIMENSIONS = 1024;

    /**
     * Minimum cosine similarity for an image embedding match to be reported as
     * a match at all. Below this the two vectors are not related enough to say
     * "this photo is that product". Absolute, never normalised against the best
     * result in the batch — see enrich_and_format().
     */
    const MIN_MATCH_SCORE = 0.60;

    /**
     * How far the best image match must lead the runner-up before it is treated
     * as an identification. Products that share one catalogue photo (LS5562A and
     * LS5560 do on demo1) must not be resolved by a coin flip.
     */
    const MIN_SCORE_MARGIN = 0.05;

    /**
     * MySQL FULLTEXT relevance is not a 0..1 cosine; this is the floor for the
     * text-only fallback path (used when a real description is supplied).
     */
    const MIN_FULLTEXT_SCORE = 0.15;

    /**
     * Clamp a raw similarity into [0, 1].
     *
     * @param mixed $score
     * @return float
     */
    public static function clamp_score($score) {
        $score = (float) $score;
        if ($score < 0.0) return 0.0;
        if ($score > 1.0) return 1.0;
        return $score;
    }

    /**
     * A description is only usable if it carries real text.
     *
     * Ingest used to write "[SKIPPED] Multimodal embedding API failed" into
     * image_description for every product when the embedding call failed, so
     * "non-empty" is not the same as "usable".
     *
     * @param mixed $description
     * @return bool
     */
    public static function has_usable_description($description) {
        if (!is_string($description)) return false;
        $description = trim($description);
        if ($description === '') return false;
        if (stripos($description, '[SKIPPED]') === 0) return false;
        return true;
    }

    /**
     * Initialize hooks.
     */
    public static function init() {
        add_action('wp_ajax_lisun_image_embed_process_batch', [__CLASS__, 'ajax_process_batch']);
        add_action('wp_ajax_lisun_image_embed_clear', [__CLASS__, 'ajax_clear']);
        add_action('wp_ajax_lisun_image_embed_stats', [__CLASS__, 'ajax_stats']);

        // Background cron processing
        add_action('lisun_image_embed_cron', [__CLASS__, 'cron_process_batch']);

        // Auto-start cron if there are unprocessed products and cron isn't scheduled
        add_action('admin_init', [__CLASS__, 'maybe_start_cron']);
    }

    /**
     * Auto-start background processing if needed.
     * Runs on admin_init — no manual button click required.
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

        // 节流：本函数由 admin_init 驱动，后台每翻一页都会进来一次。
        // 没有这道闸，一个开着后台刷新的管理员就能把 PHP 工人占满。
        if (get_transient('lisun_image_embed_schedule_check')) return;
        set_transient('lisun_image_embed_schedule_check', 1, 5 * MINUTE_IN_SECONDS);

        $stats = self::get_stats();
        if ($stats['remaining'] <= 0) return; // All done

        // Schedule cron if not already running
        if (!wp_next_scheduled('lisun_image_embed_cron')) {
            wp_schedule_event(time() + 30, 'every_2_minutes', 'lisun_image_embed_cron');
            error_log('[lisun online chat] Image embedding: auto-started background cron (' . $stats['remaining'] . ' products pending)');
        }
    }

    /**
     * Cron callback: process one batch in the background.
     */
    public static function cron_process_batch() {
        $stats = self::get_stats();

        // All done — unschedule
        if ($stats['remaining'] <= 0) {
            $timestamp = wp_next_scheduled('lisun_image_embed_cron');
            if ($timestamp) wp_unschedule_event($timestamp, 'lisun_image_embed_cron');
            error_log('[lisun online chat] Image embedding: all products processed, cron stopped');
            return;
        }

        // Process a small batch
        $offset = (int) get_option('lisun_image_embed_offset', 0);
        $batch_size = (int) get_option('lisun_image_embed_batch_size', 2);

        self::create_table();
        $result = self::process_batch($batch_size, $offset);

        // Update progress
        update_option('lisun_image_embed_offset', $result['offset']);
        update_option('lisun_image_embed_last_run', time());

        // If done, unschedule
        if ($result['done']) {
            $timestamp = wp_next_scheduled('lisun_image_embed_cron');
            if ($timestamp) wp_unschedule_event($timestamp, 'lisun_image_embed_cron');
            delete_option('lisun_image_embed_offset');
            error_log('[lisun online chat] Image embedding: cron finished — processed ' . $result['total'] . ' products');
        } else {
            error_log('[lisun online chat] Image embedding: cron batch processed ' . $result['processed'] . ' images, offset now ' . $result['offset'] . '/' . $result['total']);
        }
    }

    /* ══════════════════════════════════════════════════════════════
       Table Management
       ══════════════════════════════════════════════════════════════ */

    /**
     * Get full table name with prefix.
     */
    public static function get_table() {
        global $wpdb;
        return $wpdb->prefix . self::$table_name;
    }

    /**
     * Whether the packed-binary vector column exists (cached per request).
     *
     * @return bool
     */
    private static function has_binary_column() {
        if (self::$bin_column_cache !== null) return self::$bin_column_cache;

        global $wpdb;
        $col = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
            self::get_table(), LISUN_Online_Chat_Vector_Codec::BIN_COLUMN
        ));
        self::$bin_column_cache = !empty($col);
        return self::$bin_column_cache;
    }

    /**
     * 建表/加列之后必须清掉列探测缓存，否则同一请求里先探测、后建列时
     * 会一直读到"没有这一列"的旧结论。
     */
    public static function reset_column_cache() {
        self::$bin_column_cache = null;
    }

    /** @var bool|null 见 has_binary_column() */
    private static $bin_column_cache = null;

    /**
     * Create or update the image descriptions table.
     */
    public static function create_table() {
        global $wpdb;
        $table = self::get_table();
        $charset = $wpdb->get_charset_collate();

        // dbDelta 要求：不能写 IF NOT EXISTS，索引必须在 CREATE 里声明，
        // 否则新装站点拿不到 idx_phash / idx_slot，只能靠后面的增量迁移补。
        //
        // index_url 是试验阶段"公网可抓副本"的地址列。批量索引最终改成把图缩到
        // 512px 转 base64 直接送接口（死域名和 Cloudflare 超时都绕开了），所以
        // 这一列目前不写入；保留是为了兼容已存在的表，不触发删列迁移。
        $sql = "CREATE TABLE {$table} (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            product_code VARCHAR(80) NOT NULL,
            product_name VARCHAR(255) DEFAULT NULL,
            image_url VARCHAR(512) NOT NULL,
            image_description TEXT NOT NULL,
            embedding JSON DEFAULT NULL,
            embedding_bin LONGBLOB,
            image_hash VARCHAR(64) DEFAULT NULL,
            phash CHAR(16) DEFAULT NULL,
            dhash CHAR(16) DEFAULT NULL,
            index_url VARCHAR(512) DEFAULT NULL,
            image_slot TINYINT DEFAULT 0,
            attachment_id INT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_code (product_code),
            KEY idx_hash (image_hash),
            KEY idx_phash (phash),
            KEY idx_slot (product_code, image_slot),
            FULLTEXT KEY idx_description (image_description)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        // Migration: add embedding JSON column if missing (for existing installs)
        $col = $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'embedding'",
            $table
        ));
        if (empty($col)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN embedding JSON DEFAULT NULL AFTER image_description");
        }

        // Ensure FULLTEXT index exists (dbDelta may miss it on some MySQL versions)
        $indexes = $wpdb->get_results("SHOW INDEX FROM {$table} WHERE Key_name = 'idx_description'");
        if (empty($indexes)) {
            $wpdb->query("ALTER TABLE {$table} ADD FULLTEXT idx_description (image_description)");
        }

        // Migration: perceptual-hash columns (added 2026-12-10 when the image
        // index was rebuilt for real — the old rows only carried md5(image_url)
        // in image_hash, which cannot match anything).
        $migrate = [
            // 打包成 float32 的向量列（LONGBLOB 不支持 DEFAULT，别加）
            'embedding_bin' => 'LONGBLOB',
            'phash'         => 'CHAR(16)',
            'dhash'         => 'CHAR(16)',
            'index_url'     => 'VARCHAR(512)',
            // 2026-12-11：一个型号在 ACF 里最多挂 4 张图（0=主图），
            // 必须能区分，否则副图会覆盖主图。
            'image_slot'    => 'TINYINT DEFAULT 0',
            'attachment_id' => 'INT UNSIGNED DEFAULT NULL',
        ];
        foreach ($migrate as $name => $type) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s",
                $table, $name
            ));
            if (empty($exists)) {
                $wpdb->query("ALTER TABLE {$table} ADD COLUMN {$name} {$type}");
            }
        }
        $hasIdx = $wpdb->get_results("SHOW INDEX FROM {$table} WHERE Key_name = 'idx_phash'");
        if (empty($hasIdx)) {
            $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_phash (phash)");
        }
        $slotIdx = $wpdb->get_results("SHOW INDEX FROM {$table} WHERE Key_name = 'idx_slot'");
        if (empty($slotIdx)) {
            $wpdb->query("ALTER TABLE {$table} ADD INDEX idx_slot (product_code, image_slot)");
        }

        // 表结构可能刚刚变了，别让本次请求继续用旧的列探测结果
        self::reset_column_cache();
    }

    /* ══════════════════════════════════════════════════════════════
       Product Image Collection
       ══════════════════════════════════════════════════════════════ */

    /**
     * 收集每个产品自己的图片 —— 唯一真值是后端的 ACF 字段。
     *
     * 为什么不再用别的源（2026-12-11 实测）：
     *   · 特色图片（_thumbnail_id）：748 个产品一个都没有；
     *   · products.json 的 productImg：81.9% 文件名对不上型号，
     *     LS-PA 系列 10 个不同功率共用一张 LS-PA80M1G-300W 的图；
     *   · 旧图片表：607 行里 101 个型号共用同一张默认图。
     *   ACF 是后台手工维护的，748 个产品有 729 个填了图，且能一一对上。
     *
     * ACF 结构是一个 repeater：product-image_{0..3}_product-image-item 存附件 ID。
     * slot 0 是主图，其余是副图。
     *
     * URL 必须走 wp_get_attachment_url()，不要读 wp_posts.guid ——
     * guid 是入库时的历史字符串（web1.lisungroup.com），迁移后 WordPress 不更新它，
     * 而前台展示走的是 siteurl。
     *
     * @return array<int,array{code:string,name:string,image_url:string,slot:int,attachment_id:int}>
     */
    public static function collect_product_images() {
        global $wpdb;

        $posts = $wpdb->get_results(
            "SELECT p.ID, p.post_title, m_no.meta_value AS code
               FROM {$wpdb->posts} p
               JOIN {$wpdb->postmeta} m_no
                 ON m_no.post_id = p.ID AND m_no.meta_key = 'product-no'
              WHERE p.post_type = 'products' AND p.post_status = 'publish'
                AND m_no.meta_value <> ''
              ORDER BY p.ID",
            ARRAY_A
        );

        $images = [];
        $seen   = [];

        foreach ($posts as $post) {
            $code = trim((string) $post['code']);
            if ($code === '') continue;

            foreach (self::IMAGE_SLOTS as $slot) {
                $att_id = get_post_meta(
                    (int) $post['ID'],
                    'product-image_' . $slot . '_product-image-item',
                    true
                );
                if (empty($att_id)) continue;

                $att_id = (int) $att_id;
                if ($att_id <= 0) continue;

                $url = wp_get_attachment_url($att_id);
                if (!$url) continue;

                $key = $code . '|' . $slot;
                if (isset($seen[$key])) continue;
                $seen[$key] = true;

                $images[] = [
                    'code'          => $code,
                    'name'          => (string) $post['post_title'],
                    'image_url'     => $url,
                    'slot'          => $slot,
                    'attachment_id' => $att_id,
                ];
            }
        }

        return $images;
    }

    /** ACF 图片槽位：0=主图，1..3=副图。 */
    const IMAGE_SLOTS = [0, 1, 2, 3];

    /* ══════════════════════════════════════════════════════════════
       Multimodal Embedding (CLIP-style: image → vector)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Get a provider with credentials for multimodal embedding.
     *
     * Currently only Doubao/Volcano Ark supports multimodal embedding.
     * OpenAI embedding models are text-only and cannot be used for image→image matching.
     *
     * @return LISUN_Online_Chat_LLM_Provider|null
     */
    private static function get_embedding_provider() {
        $doubao = new LISUN_Online_Chat_Doubao_Provider();
        if ($doubao->has_credentials()) return $doubao;
        return null;
    }

    /**
     * Generate a multimodal embedding vector for an image.
     *
     * 只从字节求向量，**不再把 URL 交给接口去抓**。
     *
     * 为什么删掉 URL 回退（2026-12-11 复审）：fetch_image_binary() 会因字节数
     * 或像素数超限返回 null，而原来的回退分支会把这个 URL 原样交给向量服务，
     * 等于服务端的大小/像素限制被完全绕过 —— 超限的图照样被拉取。现在拿不到
     * 合法字节就直接结束，不消耗 API、也不给外部服务递地址。
     *
     * @param string $image_url  Full URL or allowed local path to the image
     * @return array|null  Float vector, or null on failure
     */
    public static function get_image_embedding($image_url) {
        $binary = self::fetch_image_binary($image_url);
        if ($binary === null) {
            error_log('[lisun online chat] Image embedding: image rejected or unreadable, skipped: '
                . mb_substr((string) $image_url, 0, 120));
            return null;
        }

        return self::embed_image_binary($binary);
    }

    /**
     * Compute cosine similarity between two float vectors.
     *
     * @param array $a  First vector (float[])
     * @param array $b  Second vector (float[])
     * @return float  Cosine similarity [-1, 1]
     */
    public static function cosine_similarity($a, $b) {
        $dot = 0.0;
        $norm_a = 0.0;
        $norm_b = 0.0;
        $len = count($a);
        for ($i = 0; $i < $len; $i++) {
            $dot   += $a[$i] * $b[$i];
            $norm_a += $a[$i] * $a[$i];
            $norm_b += $b[$i] * $b[$i];
        }
        return ($norm_a > 0 && $norm_b > 0) ? $dot / (sqrt($norm_a) * sqrt($norm_b)) : 0.0;
    }

    /* ══════════════════════════════════════════════════════════════
       Vision Description (auxiliary — for RAG context and debugging)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Get a vision-capable LLM provider.
     *
     * @return LISUN_Online_Chat_LLM_Provider|null
     */
    private static function get_vision_provider() {
        $registry = [
            'openai'   => 'LISUN_Online_Chat_OpenAI_Provider',
            'doubao'   => 'LISUN_Online_Chat_Doubao_Provider',
        ];

        $order = get_option('lisun_online_provider_order', 'deepseek,openai,anthropic,gemini,grok,doubao');
        $ids = array_map('trim', explode(',', $order));

        foreach ($ids as $id) {
            if (!isset($registry[$id])) continue;
            $class = $registry[$id];
            $provider = new $class();
            if ($provider->has_credentials()) {
                return $provider;
            }
        }

        foreach (['openai', 'doubao'] as $id) {
            if (isset($registry[$id])) {
                $class = $registry[$id];
                $provider = new $class();
                if ($provider->has_credentials()) {
                    return $provider;
                }
            }
        }

        return null;
    }

    /**
     * Describe a product image using a vision-capable LLM.
     *
     * NOTE: This is now AUXILIARY. Primary matching uses CLIP multimodal embedding
     * vectors (see get_image_embedding). The vision description is kept for:
     * 1. Debugging — admin can read the description in the DB
     * 2. RAG context — descriptions can be used in the LLM prompt alongside
     *    product data from products.json
     *
     * @param string $image_url     Full URL to the image
     * @param string $product_code  Model code for context
     * @param string $product_name  Product name for context
     * @return string|null  Description or null on failure
     */
    public static function describe_product_image($image_url, $product_code, $product_name) {
        $provider = self::get_vision_provider();
        if (!$provider) {
            return null;
        }

        $system_prompt = "You are a product image analyzer. Describe the testing instrument/equipment in the image concisely but thoroughly. Focus on: visible components, form factor, color, key features, any visible labels/model numbers, and the type of equipment. Output in English. Keep description under 300 characters.";

        $query = "Describe this product image for {$product_code} - {$product_name}. Be specific about visible features, components, connectors, display panels, and overall appearance.";

        $endpoint = ($provider->get_id() === 'doubao')
            ? 'https://ark.cn-beijing.volces.com/api/v3/chat/completions'
            : 'https://api.openai.com/v1/chat/completions';

        $body = [
            'model'       => $provider->get_model(),
            'temperature' => 0.3,
            'max_tokens'  => 512,
            'messages'    => [
                ['role' => 'system', 'content' => $system_prompt],
                ['role' => 'user', 'content' => [
                    ['type' => 'text', 'text' => $query],
                    ['type' => 'image_url', 'image_url' => ['url' => $image_url]],
                ]],
            ],
        ];

        $response = wp_remote_post($endpoint, [
            'timeout' => 60,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $provider->get_api_key(),
            ],
            'body' => json_encode($body),
        ]);

        if (is_wp_error($response)) {
            error_log('[lisun online chat] Image embedding: vision API error for ' . $product_code . ': ' . $response->get_error_message());
            return null;
        }

        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            $resp_body = wp_remote_retrieve_body($response);
            error_log('[lisun online chat] Image embedding: vision HTTP ' . $status . ' for ' . $product_code . ': ' . substr($resp_body, 0, 300));
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        $text = $data['choices'][0]['message']['content'] ?? null;

        return $text ? trim($text) : null;
    }

    /* ══════════════════════════════════════════════════════════════
       Batch Processing
       ══════════════════════════════════════════════════════════════ */

    /**
     * Perceptual hashes for a catalogue image, cached per request and per URL.
     *
     * 387 distinct images back 607 product rows on demo1, so hashing per code
     * would download the same file several times.
     *
     * @param string $image_url
     * @return array ['phash'=>?string, 'dhash'=>?string]
     */
    public static function url_hashes($image_url) {
        static $cache = [];
        $key = (string) $image_url;
        if (array_key_exists($key, $cache)) return $cache[$key];

        if (!class_exists('LISUN_Online_Chat_Image_Phash')) {
            $cache[$key] = ['phash' => null, 'dhash' => null];
            return $cache[$key];
        }

        $binary = self::fetch_image_binary($key);
        $cache[$key] = $binary === null
            ? ['phash' => null, 'dhash' => null]
            : LISUN_Online_Chat_Image_Phash::hashes_from_binary($binary);

        return $cache[$key];
    }

    /**
     * 把图片发布到本站 uploads 下，返回一个"外部 API 能抓到"的 URL。
     *
     * 为什么需要：目录里 552 行图片 URL 指向 web.lisungroup.com，那个域名已经
     * 不解析了（DNS 查不到），但文件本身都在本站 uploads 磁盘上。多模态
     * embedding 接口是拿 URL 自己去抓的，所以必须给它一个活得下来的地址。
     *
     * 幂等：同名文件已存在就直接复用。
     *
     * @param string $local_path 本地图片绝对路径
     * @param string $code       产品型号（仅用于文件名可读性）
     * @return string|null
     */
    public static function ensure_public_copy($local_path, $code = '') {
        if (!is_file($local_path)) return null;

        $upload = wp_upload_dir();
        if (!empty($upload['error'])) return null;

        $dir = trailingslashit($upload['basedir']) . 'lisun-image-index';
        if (!is_dir($dir) && !wp_mkdir_p($dir)) return null;

        $ext = strtolower(pathinfo($local_path, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) $ext = 'jpg';

        $slug = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $code);
        $name = ($slug !== '' ? $slug : 'img') . '-' . substr(md5_file($local_path), 0, 10) . '.' . $ext;
        $dest = $dir . '/' . $name;

        if (!is_file($dest)) {
            if (!@copy($local_path, $dest)) return null;
        }

        return trailingslashit($upload['baseurl']) . 'lisun-image-index/' . $name;
    }

    /**
     * 把图片缩到可接受大小并转成 base64 data URL。
     *
     * 为什么不再依赖"公网可抓的 URL"：
     *   · 目录里 552 行图片 URL 指向已消失的 web.lisungroup.com；
     *   · 把图复制到本站 uploads 再让接口去抓，实测会 "Timeout while downloading"
     *     （demo1 走 Cloudflare）；
     *   · 原图直接 base64 又太大（877KB 的图耗时 40 秒）。
     * 缩到最长边 512、JPEG q80 后一般在 40-80KB，接口 1-3 秒出向量。
     *
     * @param string $binary
     * @param int    $max_side
     * @param int    $quality
     * @return string|null data URL
     */
    public static function to_data_url($binary, $max_side = 512, $quality = 80) {
        if (!is_string($binary) || $binary === '') return null;
        if (!function_exists('imagecreatefromstring')) return null;

        $img = @imagecreatefromstring($binary);
        if ($img === false) return null;

        $w = imagesx($img); $h = imagesy($img);
        if ($w < 1 || $h < 1) return null;

        $scale = min(1.0, $max_side / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $small = imagecreatetruecolor($nw, $nh);
        // 透明 PNG 转 JPEG 会变黑底，先铺白
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagejpeg($small, null, $quality);
        $jpeg = ob_get_clean();
        if (!is_string($jpeg) || $jpeg === '') return null;

        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }

    /**
     * 直接对图片字节求多模态向量（不走 URL）。
     *
     * @param string $binary 原始图片字节
     * @return array|null
     */
    public static function embed_image_binary($binary) {
        $data_url = self::to_data_url($binary);
        if ($data_url === null) return null;
        return self::request_embedding(['type' => 'image_url', 'image_url' => ['url' => $data_url]]);
    }

    /**
     * 调多模态 embedding 接口。
     *
     * @param array $input_item  例如 ['type'=>'image_url','image_url'=>['url'=>...]]
     * @return array|null
     */
    private static function request_embedding(array $input_item) {
        $provider = self::get_embedding_provider();
        if (!$provider) return null;

        $model = get_option('lisun_online_image_embedding_model', self::EMBEDDING_MODEL);
        if ($model === '') $model = self::EMBEDDING_MODEL;

        $body = [
            'model'           => $model,
            'input'           => [$input_item],
            'encoding_format' => 'float',
        ];
        if (strpos($model, 'ep-') !== 0) {
            $body['dimensions'] = self::EMBEDDING_DIMENSIONS;
        }

        $response = wp_remote_post(self::EMBEDDING_ENDPOINT, [
            'timeout' => 60,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $provider->get_api_key(),
            ],
            'body' => json_encode($body),
        ]);

        if (is_wp_error($response)) {
            error_log('[lisun online chat] Image embedding: ' . $response->get_error_message());
            return null;
        }
        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            error_log('[lisun online chat] Image embedding: embedding HTTP ' . $status . ': '
                . substr(wp_remote_retrieve_body($response), 0, 300));
            return null;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        $vector = $data['data']['embedding'] ?? ($data['data'][0]['embedding'] ?? null);
        if ($vector === null) {
            error_log('[lisun online chat] Image embedding: no embedding in response');
        }
        return $vector;
    }

    /**
     * 判断客户端给的图片地址是否允许被识别链路读取。
     *
     * 纯逻辑、不依赖 WordPress，方便单测。`/chat` 的 images 直接来自请求体，
     * 而读取端会读本地文件或发 HTTP 请求 —— 白名单必须挡在最前面：
     * 只放行本站 uploads 目录下的地址，也就是只有走过 `/upload` 落盘的图
     * 才参与识别。否则可以把服务器当代理去访问内网/云元数据地址。
     *
     * @param mixed  $url
     * @param string $allowed_host 只允许这个主机（通常是本站 host）
     * @return bool
     */
    public static function is_allowed_image_source($url, $allowed_host) {
        if (!is_string($url)) return false;
        $url = trim($url);
        if ($url === '') return false;

        // 内联图片要单独判，而且必须在长度检查之前：一条 8MB 的 data URL
        // 光是 base64 就有上千万字符，先套 2048 会让这个分支永远走不到
        // （之前就是这样，内联图基本无一生还）。体积靠 MAX_IMAGE_BYTES 兜。
        if (strpos($url, 'data:') === 0) {
            if (!preg_match('#^data:image/(png|jpe?g|webp|gif);base64,#i', $url)) return false;
            return (strlen($url) * 3 / 4) <= self::MAX_IMAGE_BYTES;
        }

        // 普通 URL 才限制长度
        if (strlen($url) > 2048) return false;

        $parts = parse_url($url);
        if (empty($parts['host']) || empty($parts['scheme'])) return false;
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return false;

        if ($allowed_host === '' || $allowed_host === null) return false;
        if (strcasecmp($parts['host'], $allowed_host) !== 0) return false;

        $path = (string) ($parts['path'] ?? '');
        if (strpos($path, '/wp-content/uploads/') === false) return false;
        if (strpos($path, '..') !== false) return false;

        return true;
    }

    /** 单张图片字节上限，与 LLM 抓图那条链保持一致。 */
    const MAX_IMAGE_BYTES = 8388608;        // 8 MB

    /** 解码前就拦掉的像素上限，防止一张小文件解出几 GB 的位图。 */
    const MAX_IMAGE_PIXELS = 40000000;      // 约 6300×6300

    /**
     * 取图片字节。
     *
     * 优先映射到本地 wp-content/uploads 下的真实文件：服务器 curl 自己的域名
     * 会连不上（demo1 实测 HTTP 000），但文件就在磁盘上；直接读盘既稳又快。
     * 映射不到才走 HTTP（外部图片）。
     *
     * 边界（2026-12-11 补）：这个函数的入参可能来自客户端，所以
     *   · 不接受站点目录以外的本地路径（否则是可读任意文件）；
     *   · 三种来源都先卡字节数，再用 getimagesizefromstring 卡像素数，
     *     之后才允许解码。
     *
     * @param string $image_url
     * @return string|null
     */
    public static function fetch_image_binary($image_url) {
        $image_url = (string) $image_url;
        if ($image_url === '') return null;

        $binary = null;

        // 1) 内联 data URL
        if (strpos($image_url, 'data:') === 0) {
            if (!preg_match('#^data:image/[a-z+]+;base64,(.+)$#i', $image_url, $m)) return null;
            if (strlen($m[1]) * 3 / 4 > self::MAX_IMAGE_BYTES) {
                error_log('[lisun online chat] image: inline payload too large');
                return null;
            }
            $binary = base64_decode($m[1], true);
            if ($binary === false) return null;
        } else {
            // 2) 本站磁盘文件（工具脚本会直接传绝对路径）
            $local = self::resolve_local_source($image_url);
            if ($local !== null) {
                $size = @filesize($local);
                if ($size !== false && $size > self::MAX_IMAGE_BYTES) {
                    error_log('[lisun online chat] image: local file too large ' . $local);
                    return null;
                }
                $read = @file_get_contents($local);
                if ($read !== false) $binary = $read;
            }

            // 3) 外部 HTTP
            if ($binary === null) {
                $res = wp_remote_get($image_url, [
                    'timeout'             => 20,
                    'limit_response_size' => self::MAX_IMAGE_BYTES,
                ]);
                if (is_wp_error($res)) return null;
                if ((int) wp_remote_retrieve_response_code($res) !== 200) return null;
                $body = wp_remote_retrieve_body($res);
                if ($body === '' || $body === null) return null;
                $binary = $body;
            }
        }

        if ($binary === null || $binary === '') return null;
        if (strlen($binary) > self::MAX_IMAGE_BYTES) {
            error_log('[lisun online chat] image: payload too large after fetch');
            return null;
        }

        // 解码前先用文件头判断尺寸：小文件也可能解出巨图
        $info = @getimagesizefromstring($binary);
        if ($info === false) {
            error_log('[lisun online chat] image: not a readable image');
            return null;
        }
        $pixels = (int) $info[0] * (int) $info[1];
        if ($pixels > self::MAX_IMAGE_PIXELS) {
            error_log('[lisun online chat] image: too many pixels ' . $info[0] . 'x' . $info[1]);
            return null;
        }

        return $binary;
    }

    /**
     * 把入参解析成一个允许读取的本地文件路径。
     *
     * 只放行站点目录（ABSPATH / WP_CONTENT_DIR）下的文件；`/etc/passwd`
     * 这类路径一律返回 null，交给后面的 HTTP 分支去失败。
     *
     * @param string $path_or_url
     * @return string|null
     */
    private static function resolve_local_source($path_or_url) {
        $candidates = [];

        // 直接给的绝对路径
        if (strpos($path_or_url, '://') === false && strpos($path_or_url, 'data:') !== 0) {
            $candidates[] = $path_or_url;
        }
        // URL 映射到 uploads
        $mapped = self::url_to_local_path($path_or_url);
        if ($mapped !== null) $candidates[] = $mapped;

        $roots = [];
        if (defined('ABSPATH')) $roots[] = rtrim(ABSPATH, '/\\') . DIRECTORY_SEPARATOR;
        if (defined('WP_CONTENT_DIR')) $roots[] = rtrim(WP_CONTENT_DIR, '/\\') . DIRECTORY_SEPARATOR;

        foreach ($candidates as $candidate) {
            if ($candidate === '' || !is_file($candidate)) continue;
            $real = @realpath($candidate);
            if ($real === false) continue;
            foreach ($roots as $root) {
                $real_root = @realpath($root);
                if ($real_root === false) continue;
                if (strpos($real, $real_root) === 0) return $real;
            }
        }

        return null;
    }

    /**
     * 把 wp-content/uploads 下的 URL 映射成本地绝对路径。
     *
     * @param string $image_url
     * @return string|null
     */
    public static function url_to_local_path($image_url) {
        $path = parse_url((string) $image_url, PHP_URL_PATH);
        if (!is_string($path) || $path === '') return null;

        $marker = '/wp-content/uploads/';
        $pos = strpos($path, $marker);
        if ($pos === false) return null;

        $relative = rawurldecode(substr($path, $pos + strlen($marker)));
        if ($relative === '' || strpos($relative, '..') !== false) return null;

        $base = defined('WP_CONTENT_DIR')
            ? WP_CONTENT_DIR . '/uploads/'
            : (defined('ABSPATH') ? ABSPATH . 'wp-content/uploads/' : null);
        if ($base === null) return null;

        return $base . $relative;
    }

    /**
     * Process a batch of product images.
     *
     * Primary: generates CLIP multimodal embedding vector for each image.
     * Auxiliary: optionally generates a vision text description (for admin debug).
     *
     * @param int    $batch_size  Max images to process in this batch
     * @param int    $offset      Starting offset
     * @return array ['processed' => int, 'total' => int, 'errors' => int, 'done' => bool]
     */
    public static function process_batch($batch_size = 5, $offset = 0) {
        global $wpdb;
        $table = self::get_table();

        $all_images = self::collect_product_images();
        $total = count($all_images);
        $batch = array_slice($all_images, $offset, $batch_size);

        // 每个型号当前实际有几个 slot（后台可能把 4 张图删成 2 张）
        $maxSlotByCode = [];
        foreach ($all_images as $im) {
            $c = $im['code'];
            $s = isset($im['slot']) ? (int) $im['slot'] : 0;
            if (!isset($maxSlotByCode[$c]) || $s > $maxSlotByCode[$c]) $maxSlotByCode[$c] = $s;
        }

        $processed = 0;
        $errors = 0;
        $pruned = 0;

        foreach ($batch as $img) {
            // Skip if already processed and image hasn't changed
            $binary_col = self::has_binary_column();
            // 一个型号现在最多有 4 张图（ACF 的 0..3），所以按 code+slot 认行，
            // 不能只按 product_code —— 那样每张副图都会覆盖主图。
            $slot = isset($img['slot']) ? (int) $img['slot'] : 0;
            $existing = $wpdb->get_row($wpdb->prepare(
                "SELECT id, image_hash, embedding" . ($binary_col ? ", embedding_bin" : "")
                . " FROM {$table} WHERE product_code = %s AND image_slot = %d",
                $img['code'], $slot
            ));

            // Hash based on image URL — re-embed if URL changes
            $hash = md5($img['image_url']);

            if ($existing && $existing->image_hash === $hash
                && ($existing->embedding !== null || ($binary_col && $existing->embedding_bin !== null))) {
                // Already processed, touch updated_at
                $wpdb->update($table,
                    ['updated_at' => current_time('mysql')],
                    ['id' => $existing->id],
                    ['%s'], ['%d']
                );
                $processed++;
                continue;
            }

            // ★ Primary: generate CLIP multimodal embedding vector
            $vector = self::get_image_embedding($img['image_url']);
            if (empty($vector)) {
                $errors++;
                error_log('[lisun online chat] Image embedding: failed to embed ' . $img['code']);
                // Keep image_hash NULL on failure so the next pass may retry.
                $embedding_json = null;
                $description = '[SKIPPED] Multimodal embedding API failed';
            } else {
                $embedding_json = json_encode($vector);
                // Auxiliary: also generate a vision text description for admin debugging
                $description = self::describe_product_image($img['image_url'], $img['code'], $img['name']);
                if (empty($description)) {
                    $description = ''; // embedding succeeded, description is optional
                }
            }

            // Dual-write: keep legacy JSON for rollback, also store packed binary.
            $bin = '';
            if (!empty($vector) && $binary_col) {
                $bin = LISUN_Online_Chat_Vector_Codec::encode($vector);
            }

            // Perceptual hashes: local GD, no API cost, and the only thing that
            // reliably recognises "customer sent a copy/screenshot of our photo".
            $hashes = self::url_hashes($img['image_url']);

            // Upsert
            if ($existing) {
                $fields = [
                    'product_name'      => $img['name'],
                    'image_url'         => $img['image_url'],
                    'image_description' => $description ?? '',
                    'embedding'         => $embedding_json,
                    'image_hash'        => empty($vector) ? null : $hash,
                    'phash'             => $hashes['phash'],
                    'dhash'             => $hashes['dhash'],
                    'image_slot'        => $slot,
                    'attachment_id'     => isset($img['attachment_id']) ? (int) $img['attachment_id'] : null,
                    'updated_at'        => current_time('mysql'),
                ];
                $fmts = ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s'];
                // An old binary vector must never survive a changed image URL or a failed re-embed.
                if ($binary_col) {
                    $fields[LISUN_Online_Chat_Vector_Codec::BIN_COLUMN] = $bin !== '' ? $bin : null;
                    $fmts[] = '%s';
                }
                $wpdb->update($table, $fields, ['id' => $existing->id], $fmts, ['%d']);
            } else {
                $fields = [
                    'product_code'      => $img['code'],
                    'product_name'      => $img['name'],
                    'image_url'         => $img['image_url'],
                    'image_description' => $description ?? '',
                    'embedding'         => $embedding_json,
                    'image_hash'        => empty($vector) ? null : $hash,
                    'phash'             => $hashes['phash'],
                    'dhash'             => $hashes['dhash'],
                    'image_slot'        => $slot,
                    'attachment_id'     => isset($img['attachment_id']) ? (int) $img['attachment_id'] : null,
                    'created_at'        => current_time('mysql'),
                    'updated_at'        => current_time('mysql'),
                ];
                $fmts = ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s'];
                if ($bin !== '') { $fields[LISUN_Online_Chat_Vector_Codec::BIN_COLUMN] = $bin; $fmts[] = '%s'; }
                $wpdb->insert($table, $fields, $fmts);
            }

            $processed++;
            // Small delay between API calls to avoid rate limits
            if ($processed < count($batch)) {
                usleep(200000); // 200ms
            }
        }

        // 回收多余的 slot：后台把某产品的图从 4 张删到 2 张后，
        // slot 2/3 的旧行不会因为 upsert 而消失，会永远留在索引里参与匹配。
        $batchMax = [];
        foreach (array_unique(array_column($batch, 'code')) as $code) {
            $batchMax[$code] = isset($maxSlotByCode[$code]) ? (int) $maxSlotByCode[$code] : 0;
        }
        $pruned = self::prune_stale_slots($batchMax);

        $new_offset = $offset + count($batch);
        $done = $new_offset >= $total;

        return [
            'processed' => $processed,
            'total'     => $total,
            'errors'    => $errors,
            'offset'    => $new_offset,
            'done'      => $done,
            'pruned'    => $pruned,
        ];
    }

    /**
     * 删掉超出实际图片数的 slot 行。
     *
     * 一个型号在 ACF 里最多 4 张图。若后台把图删到只剩 2 张，slot 2/3 的
     * 旧行不会因为 upsert 消失，会一直留在索引里参与匹配 —— 那等于拿一张
     * 后台已经删掉的图去认产品。
     *
     * @param array<string,int> $maxSlotByCode 型号 => 当前最大 slot
     * @return int 删除的行数
     */
    public static function prune_stale_slots(array $maxSlotByCode) {
        global $wpdb;
        $table = self::get_table();
        $deleted = 0;
        foreach ($maxSlotByCode as $code => $max) {
            $n = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$table} WHERE product_code = %s AND image_slot > %d",
                $code, (int) $max
            ));
            if ($n) $deleted += (int) $n;
        }
        return $deleted;
    }

    /* ══════════════════════════════════════════════════════════════
       Search (cosine similarity over multimodal embedding vectors)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Search for matching products given a CLIP embedding vector.
     *
     * Loads all stored vectors, computes cosine similarity, and returns the
     * top-k matches. O(n) scan is fine for <1000 products.
     *
     * @param array $query_vector  CLIP embedding of the user's image
     * @param int   $top_k         Max results
     * @return array Matched products with code, name, image_url, and score
     */
    public static function search_by_embedding($query_vector, $top_k = 3) {
        global $wpdb;
        $table = self::get_table();

        // 老库可能还没有 image_slot 等列，先保证结构可用，
        // 否则下面的 SELECT 会 "Unknown column" 直接返回空。
        self::ensure_schema();

        // Load all rows that have an embedding vector.
        // Prefer the packed binary column (1/4 size, no JSON parse).
        $has_bin = self::has_binary_column();
        $vec_cols = $has_bin ? 'embedding_bin, embedding' : 'embedding';
        $where    = $has_bin ? "(embedding IS NOT NULL OR embedding_bin IS NOT NULL)" : "embedding IS NOT NULL";

        $rows = $wpdb->get_results(
            "SELECT product_code, product_name, image_url, image_description, image_slot, {$vec_cols}
             FROM {$table}
             WHERE {$where}",
            ARRAY_A
        );

        if (empty($rows)) {
            // NO FALLBACK. An empty vector table means image matching is not
            // available yet, and the only thing left in this table is the
            // ingest-time placeholder text ("[SKIPPED] ..."), which matches
            // nothing meaningful. The old fallback here returned the most
            // recently updated rows, the caller normalised that constant score
            // to 1.000 and the engine told the model those products "matched
            // the uploaded image ... use as primary reference". In production
            // (2026-12-10) that made every uploaded photo "match" the same
            // three unrelated products, and the bot answered a BS 1363 gauge
            // photo with GNGPL-SB1889C (UL 498 Figure 100.1 test blades).
            error_log('[lisun online chat] Image embedding: no vectors stored — image matching unavailable');
            return [];
        }

        // Compute cosine similarity for every row
        $scored = [];
        foreach ($rows as $row) {
            $stored_vector = LISUN_Online_Chat_Vector_Codec::decode_row($row, count($query_vector));
            if (empty($stored_vector) || count($stored_vector) !== count($query_vector)) {
                continue;
            }
            $score = self::cosine_similarity($query_vector, $stored_vector);
            // Keep the runner-up even below the acceptance floor. A winner at
            // 0.61 versus a runner-up at 0.59 is ambiguous, not a unique match.
            $code = (string) $row['product_code'];
            // 一个型号最多有 4 张图（ACF slot 0..3）。同一型号的两张图分数本来
            // 就接近，若按行比较会把它们当成"两个产品分不清"，必须按型号聚合。
            if (isset($scored[$code]) && $scored[$code]['score'] >= $score) continue;
            $scored[$code] = [
                'code'        => $code,
                'name'        => $row['product_name'],
                'image_url'   => $row['image_url'],
                'description' => $row['image_description'] ?? '',
                'score'       => $score,
                'match_type'  => 'image',
                'image_slot'  => isset($row['image_slot']) ? (int) $row['image_slot'] : 0,
            ];
        }

        // Sort by descending score
        $scored = array_values($scored);
        usort($scored, function($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        // Score and margin are checked across ALL rows before top_k slicing.
        // This prevents both the 0.61-vs-0.59 boundary bug and top_k=1 bypass.
        if (empty($scored) || $scored[0]['score'] < self::MIN_MATCH_SCORE) return [];
        if (count($scored) > 1) {
            $lead = $scored[0]['score'] - $scored[1]['score'];
            if ($lead < self::MIN_SCORE_MARGIN) {
                error_log(sprintf(
                    '[lisun online chat] Image embedding: ambiguous match (%s %.3f vs %s %.3f, lead %.3f) — not used',
                    $scored[0]['code'], $scored[0]['score'], $scored[1]['code'], $scored[1]['score'], $lead
                ));
                return [];
            }
        }

        // Only report accepted candidates; never imply a below-floor row matched.
        $accepted = array_values(array_filter($scored, function ($row) {
            return $row['score'] >= self::MIN_MATCH_SCORE;
        }));
        $results = array_slice($accepted, 0, max(0, (int) $top_k));
        return self::enrich_with_product_data($results);
    }

    /**
     * FULLTEXT fallback search (used when no embedding vectors exist yet).
     *
     * @param string $description  Vision-generated description of the query image
     * @param int    $top_k        Max results
     * @return array Matched products with code, name, image_url, and score
     */
    public static function search_by_description($description, $top_k = 3) {
        global $wpdb;
        $table = self::get_table();

        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        if ($count === 0) return [];

        // No description = nothing to match on. Returning the most recently
        // updated rows here is what produced the fake "image match" in
        // production; an empty list is the honest answer.
        if (!self::has_usable_description($description)) {
            return [];
        }

        // Try FULLTEXT search first
        $prev = $wpdb->suppress_errors(true);

        $sql = $wpdb->prepare(
            "SELECT product_code, product_name, image_url, image_description,
                    MATCH(image_description) AGAINST(%s IN BOOLEAN MODE) AS relevance
             FROM {$table}
             WHERE MATCH(image_description) AGAINST(%s IN BOOLEAN MODE)
             ORDER BY relevance DESC
             LIMIT %d",
            $description, $description, $top_k
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        $wpdb->suppress_errors($prev);

        // Fallback to LIKE search if FULLTEXT returns nothing
        if (empty($rows)) {
            $rows = self::like_search_description($description, $top_k);
        }

        return self::enrich_and_format($rows);
    }

    /**
     * Enrich rows and format for return.
     */
    private static function enrich_and_format($rows) {
        if (empty($rows)) return [];

        // Enrich with products.json
        $enriched = [];
        foreach ($rows as $row) {
            $enriched[] = [
                'code'        => $row['product_code'] ?? '',
                'name'        => $row['product_name'] ?? '',
                'image_url'   => $row['image_url'] ?? '',
                'description' => $row['image_description'] ?? '',
                'score'       => (float) ($row['relevance'] ?? 0.5),
            ];
        }
        $enriched = self::enrich_with_product_data($enriched);

        // Keep the ABSOLUTE score. Dividing every result by the best result in
        // the batch turns the winner into 1.000 no matter how bad the match is,
        // so the caller cannot tell a real match from noise. Callers apply
        // MIN_MATCH_SCORE to the number they get back.
        $results = [];
        foreach ($enriched as $r) {
            $score = self::clamp_score($r['score'] ?? 0.0);
            if ($score < self::MIN_FULLTEXT_SCORE) continue;
            $results[] = [
                'code'          => $r['code'] ?? $r['product_code'] ?? '',
                'name'          => $r['name'] ?? $r['product_name'] ?? '',
                'image_url'     => $r['image_url'] ?? '',
                'description'   => $r['description'] ?? '',
                'score'         => $score,
                'match_type'    => 'text',
                'nameEn'        => $r['nameEn'] ?? $r['name'] ?? '',
                'nameCn'        => $r['nameCn'] ?? '',
                'categoryName'  => $r['categoryName'] ?? '',
                'descriptionCn' => $r['descriptionCn'] ?? '',
                'searchText'    => $r['searchText'] ?? '',
            ];
        }

        return $results;
    }

    /**
     * LIKE-based fallback search.
     */
    private static function like_search_description($description, $top_k) {
        global $wpdb;
        $table = self::get_table();

        $words = preg_split('/[^a-zA-Z0-9_-]+/', $description);
        $words = array_filter($words, function($w) { return strlen($w) >= 3; });
        if (empty($words)) return [];

        $conditions = [];
        $params = [];
        foreach ($words as $w) {
            $conditions[] = 'image_description LIKE %s';
            $params[] = '%' . $wpdb->esc_like($w) . '%';
        }
        $where = implode(' AND ', $conditions);
        $params[] = $top_k;

        $prev = $wpdb->suppress_errors(true);
        $sql = $wpdb->prepare(
            "SELECT product_code, product_name, image_url, image_description
             FROM {$table}
             WHERE {$where}
             LIMIT %d",
            $params
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        $wpdb->suppress_errors($prev);

        // Add dummy relevance for uniform processing
        if (is_array($rows)) {
            foreach ($rows as &$row) {
                $row['relevance'] = 0.5;
            }
        }

        return is_array($rows) ? $rows : [];
    }

    /**
     * Full pipeline: given a user-uploaded image, generate its CLIP embedding and
     * find the most similar product images by cosine similarity.
     *
     * The CLIP multimodal embedding captures visual brand features (logo, color
     * scheme, fonts, enclosure design) that text descriptions cannot represent.
     *
     * NOTE: The embedding API call is fast (~1-3s for a single image) and uses
     * a short timeout so it won't block the chat flow if the API is unreachable.
     * On failure we return empty matches — the chat still works, just without
     * image-matched product context.
     *
     * @param string $user_image_url  URL of the user-uploaded image
     * @param int    $top_k           Max matching products to return
     * @return array ['description' => string, 'matches' => array]
     */
    public static function match_user_image($user_image_url, $top_k = 3) {
        // ── Stage 1: perceptual hash ──────────────────────────────────────
        // "Did the customer send a copy of one of OUR photos?" covers the
        // common case: screenshot, PDF paste, Watermarked/resized/transcoded
        // copy. Local GD, no API, and far more precise than a visual embedding
        // for this. Measured on demo1: a 50% resize and a JPEG q60 re-encode
        // both stay at distance 0; an unrelated image sits around 32.
        $by_hash = self::match_by_phash($user_image_url);
        if (!empty($by_hash)) {
            return ['description' => '', 'matches' => $by_hash, 'reason' => 'phash'];
        }

        // ── Stage 2: visual embedding ─────────────────────────────────────
        // Different photo of the same product (customer's own shot, another
        // angle) — pHash cannot help here.
        // Short timeout (10s) — if the API is slow or down, skip embedding
        // and let the chat proceed without image-matched context.
        $query_vector = self::get_image_embedding($user_image_url);
        if (empty($query_vector)) {
            error_log('[lisun online chat] Image embedding: failed to embed user image — skipping image match');
            return ['description' => '', 'matches' => [], 'reason' => 'query_embed_failed'];
        }

        // Step 2: Search by cosine similarity over stored product vectors
        $matches = self::search_by_embedding($query_vector, $top_k);

        // The caller must be able to tell "nothing matched" apart from
        // "matching is not built yet"; both are empty lists otherwise.
        return [
            'description' => '',
            'matches'     => $matches,
            'reason'      => empty($matches) ? 'no_match' : 'matched',
        ];
    }

    /** pHash 汉明距离上限（64 位里允许差这么多）。见 match_by_phash()。 */
    const PHASH_MAX_DISTANCE = 14;

    /** Two independent perceptual fingerprints must corroborate a proposed match. */
    const DHASH_MAX_DISTANCE = 10;

    /** Reject a close alternative model even if it falls outside the best+2 tier. */
    const PHASH_MIN_MARGIN = 5;

    /**
     * 同一张图最多允许对应多少个型号。
     *
     * 取 1 = 只有"这张图恰好只属于一个产品"才算识别成功。demo1 上 607 个型号
     * 只对应 387 张图，也就是 220 个型号跟别人共用一张缩略图；其中一部分是
     * 真错配（GNGPL-BS1363 / GNGPL-UL498 / GNGPL-SB1889C 三个完全不同的产品
     * 共用 GNGPL-3616_AL 这一张），拿这种图去"识别"只会把错误放大。
     * 共用图的型号交给图号指纹和追问去区分。
     */
    const PHASH_MAX_GROUP = 1;

    /**
     * 感知哈希匹配：客户发来的图是不是目录里某张图的副本。
     *
     * @param string $user_image_url
     * @return array 匹配到的产品行（可能多个型号共用一张图）
     */
    public static function match_by_phash($user_image_url) {
        global $wpdb;

        if (!class_exists('LISUN_Online_Chat_Image_Phash')) return [];

        // phash/dhash 列在老库上可能还不存在
        self::ensure_schema();

        $binary = self::fetch_image_binary($user_image_url);
        if ($binary === null) {
            error_log('[lisun online chat] pHash: cannot read user image');
            return [];
        }
        $hashes = LISUN_Online_Chat_Image_Phash::hashes_from_binary($binary);
        if (empty($hashes['phash'])) {
            error_log('[lisun online chat] pHash: unsupported image format');
            return [];
        }

        $table = self::get_table();
        $rows  = $wpdb->get_results(
            "SELECT product_code, product_name, image_url, image_description, phash, dhash
             FROM {$table}
             WHERE phash IS NOT NULL AND phash <> ''",
            ARRAY_A
        );
        if (empty($rows)) return [];

        $scored = [];
        foreach ($rows as $r) {
            $d = LISUN_Online_Chat_Image_Phash::distance($hashes['phash'], (string) $r['phash']);
            if ($d > self::PHASH_MAX_DISTANCE) continue;
            $d2 = LISUN_Online_Chat_Image_Phash::distance($hashes['dhash'], (string) $r['dhash']);
            if ($d2 > self::DHASH_MAX_DISTANCE) continue;
            $scored[] = [
                'code'        => (string) $r['product_code'],
                'name'        => (string) $r['product_name'],
                'image_url'   => (string) $r['image_url'],
                'description' => (string) ($r['image_description'] ?? ''),
                'phash_dist'  => $d,
                'dhash_dist'  => $d2,
            ];
        }
        if (empty($scored)) return [];

        usort($scored, function ($a, $b) {
            if ($a['phash_dist'] !== $b['phash_dist']) return $a['phash_dist'] <=> $b['phash_dist'];
            return $a['dhash_dist'] <=> $b['dhash_dist'];
        });
        $best = $scored[0]['phash_dist'];
        $winner = $scored[0]['code'];
        // A different code at best+3 (or +4) is still plausible; do not
        // declare a unique model because the old best+2 filter hid it.
        $near = array_values(array_filter($scored, function ($candidate) use ($best) {
            return $candidate['phash_dist'] - $best < self::PHASH_MIN_MARGIN;
        }));
        $codes = array_values(array_unique(array_column($near, 'code')));
        if (count($codes) > self::PHASH_MAX_GROUP) {
            error_log('[lisun online chat] pHash: competing models near ' . $winner
                . ' (' . implode(',', array_slice($codes, 0, 5)) . ') — not used');
            return [];
        }
        $top = array_values(array_filter($near, function ($x) use ($winner) {
            return $x['code'] === $winner;
        }));

        $out = [];
        $seen = [];
        foreach ($top as $t) {
            if (isset($seen[$t['code']])) continue;
            $seen[$t['code']] = true;
            // 距离越近分越高，14 → 0.5，0 → 1.0
            $score = round(1.0 - ($t['phash_dist'] / (2 * self::PHASH_MAX_DISTANCE)), 3);
            $out[] = [
                'code'        => $t['code'],
                'name'        => $t['name'],
                'image_url'   => $t['image_url'],
                'description' => $t['description'],
                'score'       => $score,
                'match_type'  => 'phash',
                'phash_dist'  => $t['phash_dist'],
            ];
        }

        // 补全产品资料，供提示词使用
        return self::enrich_with_product_data($out);
    }

    /**
     * Enrich matched products with full data from products.json.
     */
    private static function enrich_with_product_data($matches) {
        if (empty($matches)) return $matches;

        $json_path = LISUN_ONLINE_CHAT_DIR . 'data/products.json';
        if (!file_exists($json_path)) return $matches;

        $data = json_decode(file_get_contents($json_path), true);
        if (!is_array($data)) return $matches;

        // Build lookup by code
        $lookup = [];
        foreach ($data as $p) {
            $code = strtoupper(trim($p['code'] ?? ''));
            if ($code) $lookup[$code] = $p;
        }

        foreach ($matches as &$m) {
            $code = strtoupper(trim($m['code']));
            if (isset($lookup[$code])) {
                $p = $lookup[$code];
                $m['nameEn']         = $p['nameEn'] ?? $m['name'];
                $m['nameCn']         = $p['nameCn'] ?? '';
                $m['categoryName']   = $p['categoryName'] ?? '';
                $m['descriptionCn']  = $p['descriptionCn'] ?? '';
                $m['searchText']     = $p['searchText'] ?? '';
            }
        }
        unset($m);

        return $matches;
    }

    /* ══════════════════════════════════════════════════════════════
       Stats & Admin
       ══════════════════════════════════════════════════════════════ */

    /**
     * 确保查询需要的列已经存在。
     *
     * search_by_embedding() 要读 image_slot、match_by_phash() 要读 phash/dhash。
     * 老库升级上来时这些列没有，查询会直接 "Unknown column" 返回空 ——
     * 而 create_table() 只在激活、批处理、显式工具里被调到；一个已经嵌满的
     * 老库 remaining=0，cron 永远不会跑，也就永远走不到迁移。
     *
     * 用 option 记 schema 版本，跑过就不再查；没跑过才做一次 dbDelta。
     * 读取 option 走 WP object cache，对每个请求的额外开销可以忽略。
     */
    public static function ensure_schema() {
        static $done = false;
        if ($done) return;
        $done = true;

        if ((int) get_option(self::SCHEMA_OPTION, 0) >= self::SCHEMA_VERSION) return;

        self::create_table();
        update_option(self::SCHEMA_OPTION, self::SCHEMA_VERSION, false);
    }

    /** 表结构版本，配合 ensure_schema() 用。改结构时 +1。 */
    const SCHEMA_OPTION  = 'lisun_online_image_schema_version';
    const SCHEMA_VERSION = 2;

    /**
     * Get processing stats.
     *
     * 刻意**不**调用 collect_product_images()。这个函数挂在 admin_init 上
     * （maybe_start_cron → schedule_if_pending → 这里），也就是每个后台请求
     * 都会进来；而 collect_product_images() 要为 748 个产品各查 4 次 ACF meta
     * 再取附件 URL，一次就是几千条查询。2026-11 那次 502 就是插件在普通后台
     * 请求里反复扫全站产品图把 PHP 工人占满 —— 换成扫 meta 是同一个坑。
     *
     * 分母用表里的行数（由 sync-image-rows-from-acf.php 同步），两次查询就够了。
     *
     * @return array
     */
    public static function get_stats() {
        $counts = self::count_stored();

        // 分母用 ACF 里登记的图片总数，**不能**用索引表行数。
        // 表行数只反映"已经插进来多少"：新装站点第一批插入并嵌入后，行数就等于
        // 已处理数，remaining 立刻变 0，cron_process_batch() 会把自己停掉，
        // 剩下的目录永远不处理；同理，后台新加的产品图也没法让已完成的索引重新启动。
        $total = self::count_expected_images();
        if ($total === 0) {
            // ACF 里没有产品图（或不是产品站）→ 退回表行数，至少反映现有索引
            $total = (int) $counts['rows'];
        }

        return self::build_stats($total, $counts);
    }

    /**
     * ACF 里一共有多少张"该建索引"的图。
     *
     * 必须按 (型号, 槽位) 去重，不能直接数 meta 行：同一个 product-no 可能对应
     * 多个产品 post，每个 post 都挂了一份 ACF 图。demo1 实测原始 1224 行，
     * 去重后 1145 —— 直接用 1224 会让 remaining 永远停在 79，cron 空转。
     *
     * 只做一次聚合查询，不取产品、不解析 meta 值 —— 这个函数会被 admin_init 路径调到。
     *
     * @return int
     */
    public static function count_expected_images() {
        global $wpdb;

        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM (
                SELECT DISTINCT m_no.meta_value AS code, m_img.meta_key AS slot_key
                  FROM {$wpdb->postmeta} m_img
                  JOIN {$wpdb->postmeta} m_no
                    ON m_no.post_id = m_img.post_id AND m_no.meta_key = 'product-no'
                 WHERE m_img.meta_key LIKE 'product-image\\_%\\_product-image-item'
                   AND m_img.meta_key NOT LIKE '\\_product-image%'
                   AND m_img.meta_value <> ''
                   AND m_no.meta_value <> ''
             ) t"
        );
    }

    /**
     * Row/vector counters straight from the table (no WordPress calls).
     *
     * "Processed" means there is a vector we can actually compare against.
     * Counting rows instead of vectors reported 607/607 (100%) on demo1 on
     * 2026-12-10 while every row held the ingest-time placeholder
     * "[SKIPPED] Multimodal embedding API failed" and no vector at all —
     * which is how a completely non-functional image search looked healthy.
     *
     * @return array {rows, processed, skipped_rows, last_updated}
     */
    public static function count_stored() {
        global $wpdb;
        $table = self::get_table();

        $vec_where = self::has_binary_column()
            ? "(embedding IS NOT NULL OR embedding_bin IS NOT NULL)"
            : "embedding IS NOT NULL";

        return [
            'rows'         => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}"),
            'processed'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE {$vec_where}"),
            'skipped_rows' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE image_description LIKE %s",
                '[SKIPPED]%'
            )),
            'last_updated' => $wpdb->get_var("SELECT MAX(updated_at) FROM {$table}"),
        ];
    }

    /**
     * Compose the admin stats payload from a product total and stored counts.
     *
     * Kept pure so the 607/607-while-zero-vectors regression stays testable.
     *
     * @param int   $total_products
     * @param array $counts  Output of count_stored()
     * @return array
     */
    public static function build_stats($total_products, array $counts) {
        $total_products = (int) $total_products;
        $processed      = (int) ($counts['processed'] ?? 0);

        return [
            'total_products' => $total_products,
            'processed'      => $processed,
            'rows'           => (int) ($counts['rows'] ?? 0),
            'skipped_rows'   => (int) ($counts['skipped_rows'] ?? 0),
            'remaining'      => max(0, $total_products - $processed),
            'percent'        => $total_products > 0 ? round($processed / $total_products * 100, 1) : 0,
            'last_updated'   => $counts['last_updated'] ?? null,
        ];
    }

    /**
     * Clear all image descriptions.
     */
    public static function clear_all() {
        global $wpdb;
        $table = self::get_table();
        $wpdb->query("TRUNCATE TABLE {$table}");
    }

    /* ══════════════════════════════════════════════════════════════
       AJAX Handlers
       ══════════════════════════════════════════════════════════════ */

    public static function ajax_process_batch() {
        check_ajax_referer('lisun_image_embed_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        // Use stored offset if not explicitly provided (syncs with cron progress)
        $offset = isset($_POST['offset']) ? (int) $_POST['offset'] : (int) get_option('lisun_image_embed_offset', 0);
        $batch_size = (int) ($_POST['batch_size'] ?? 3);

        // Ensure table exists
        self::create_table();

        $result = self::process_batch($batch_size, $offset);

        // Sync offset with cron state
        update_option('lisun_image_embed_offset', $result['offset']);
        update_option('lisun_image_embed_last_run', time());

        if ($result['done']) {
            delete_option('lisun_image_embed_offset');
        }

        wp_send_json_success($result);
    }

    public static function ajax_clear() {
        check_ajax_referer('lisun_image_embed_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        self::clear_all();
        delete_option('lisun_image_embed_offset');
        delete_option('lisun_image_embed_last_run');

        // Re-schedule cron to start fresh
        $timestamp = wp_next_scheduled('lisun_image_embed_cron');
        if ($timestamp) wp_unschedule_event($timestamp, 'lisun_image_embed_cron');
        wp_schedule_event(time() + 15, 'every_2_minutes', 'lisun_image_embed_cron');

        wp_send_json_success(['ok' => true]);
    }

    public static function ajax_stats() {
        check_ajax_referer('lisun_image_embed_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        wp_send_json_success(self::get_stats());
    }
}
