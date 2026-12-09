<?php
/**
 * Content Crawler for AI Knowledge Base
 *
 * Crawls published WordPress pages/posts, extracts clean main content,
 * splits into semantic chunks with overlap, and stores in lisun_knowledge_chunks.
 *
 * Key design decisions for accuracy:
 *   - Uses raw post_content + block parsing (NOT apply_filters('the_content'))
 *     to avoid widgets / related posts / dynamic sidebars polluting the corpus.
 *   - Content hash (MD5) per page so only changed pages are re-indexed.
 *   - Chunk at sentence boundaries; heading tags become natural break points.
 *   - Overlap ensures cross-chunk continuity.
 *   - Orphaned chunks (pages deleted since last crawl) are auto-removed.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Crawler {

    const CHUNK_SIZE    = 800;   // target chars per chunk
    const CHUNK_OVERLAP = 120;   // overlap between adjacent chunks
    const MIN_CONTENT_LEN = 60;  // skip pages shorter than this

    const CRON_HOOK = 'lisun_online_crawl_hook';

    /* ── Init & Scheduling ── */

    public static function init() {
        // Ensure DB enum is up-to-date
        add_action('admin_init', [__CLASS__, 'ensure_enum']);

        // Daily full crawl (safety net)
        add_action(self::CRON_HOOK, [__CLASS__, 'crawl_all']);
        add_filter('cron_schedules', [__CLASS__, 'register_cron_schedule']);
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(strtotime('02:00:00'), 'lisun_daily', self::CRON_HOOK);
        }

        // Real-time incremental: re-index a page immediately when published/updated
        add_action('save_post', [__CLASS__, 'on_save_post'], 20, 3);
        add_action('deleted_post', [__CLASS__, 'on_delete_post'], 20);
    }

    /**
     * Re-index a single post immediately after it's published or updated.
     */
    /**
     * Collect the vectors already stored for one URL, keyed by content hash.
     *
     * Used so a re-index can carry vectors over to unchanged chunks instead of
     * dropping them and forcing a full re-embed.
     *
     * @param string $table
     * @param string $url
     * @return array{0:array<string,array>,1:bool} [map, has_binary_column]
     */
    private static function existing_vectors_by_content($table, $url) {
        global $wpdb;

        $has_bin = (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'embedding_bin'",
            $table
        ));

        $cols = $has_bin ? 'content, embedding, embedding_bin' : 'content, embedding';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT {$cols} FROM `{$table}` WHERE source_url = %s AND embedding IS NOT NULL",
            $url
        ), ARRAY_A);

        $map = [];
        foreach ((array) $rows as $r) {
            $key = md5(trim((string) $r['content']));
            $entry = ['embedding' => $r['embedding']];
            if ($has_bin && isset($r['embedding_bin']) && $r['embedding_bin'] !== null) {
                $entry['embedding_bin'] = $r['embedding_bin'];
            }
            $map[$key] = $entry;
        }
        return [$map, $has_bin];
    }

    /**
     * Attach a previously computed vector to a row about to be inserted.
     *
     * @param array $row        Row data
     * @param array $vector_map md5(content) => vector payload
     * @param bool  $has_bin    Whether the binary column exists
     * @return array Row with embedding fields when the text is unchanged
     */
    private static function with_reused_vector(array $row, array $vector_map, $has_bin) {
        $key = md5(trim((string) ($row['content'] ?? '')));
        if (!isset($vector_map[$key])) return $row;

        $row['embedding']    = $vector_map[$key]['embedding'];
        $row['content_hash'] = $key;
        if ($has_bin && isset($vector_map[$key]['embedding_bin'])) {
            $row['embedding_bin'] = $vector_map[$key]['embedding_bin'];
        }
        return $row;
    }

    public static function on_save_post($post_id, $post, $update) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (wp_is_post_revision($post_id)) return;
        if ($post->post_status !== 'publish') return;

        // Only products, standards, cases
        $cpt_whitelist = ['products', 'standards', 'cases'];
        if (!in_array($post->post_type, $cpt_whitelist, true)) return;

        $url = get_permalink($post_id);
        if (self::should_exclude($url)) return;

        $content = self::extract_clean_content($post);
        if (mb_strlen(trim($content)) < self::MIN_CONTENT_LEN) return;

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        // ★ Reuse existing vectors.
        // Re-indexing used to DELETE the old chunks and INSERT fresh ones with no
        // embedding at all, so every edit of a product/standard/case page silently
        // threw away that page's vectors and it had to be re-embedded (measured:
        // 4969 chunks ≈ 20 min of API calls). Keep the vectors of chunks whose
        // text did not change.
        list($vector_map, $has_bin) = self::existing_vectors_by_content($table, $url);

        // Delete old chunks for this URL
        $wpdb->delete($table, ['source_url' => $url], ['%s']);

        // ★ Structured extraction for product pages (Parent-Child pattern)
        if ($post->post_type === 'products') {
            $result = self::structurize_product_content($content, $post->post_title);
            if ($result && is_array($result) && count($result) === 2) {
                list($parent, $children) = $result;

                $row = [
                    'source_url'   => $url,
                    'source_title' => $post->post_title,
                    'source_type'  => 'product_parent',
                    'content'      => $parent,
                    'chunk_index'  => 0,
                    'last_updated' => current_time('mysql'),
                    'is_active'    => 1,
                ];
                $wpdb->insert($table, self::with_reused_vector($row, $vector_map, $has_bin));

                foreach ($children as $i => $child) {
                    $row = [
                        'source_url'   => $url,
                        'source_title' => $post->post_title,
                        'source_type'  => 'product_child',
                        'content'      => $child,
                        'chunk_index'  => $i + 1,
                        'last_updated' => current_time('mysql'),
                        'is_active'    => 1,
                    ];
                    $wpdb->insert($table, self::with_reused_vector($row, $vector_map, $has_bin));
                }

                error_log("[lisun online chat] Real-time re-index (parent-child): {$post->post_title} → 1 parent + "
                    . count($children) . " children, reusable vectors: " . count($vector_map));
                self::schedule_embedding_backfill();
                return;
            }
        }

        // Insert fresh chunks (fallback for non-product or LLM failure)
        $fallback_type = ($post->post_type === 'products') ? 'product_parent' : $post->post_type . '_single';
        $chunks = self::chunk_text($content, $post->post_title);
        $chunk_idx = 0;
        foreach ($chunks as $chunk) {
            if (mb_strlen(trim($chunk)) < 20) continue;
            $row = [
                'source_url'   => $url,
                'source_title' => $post->post_title,
                'source_type'  => $fallback_type,
                'content'      => $chunk,
                'chunk_index'  => $chunk_idx,
                'last_updated' => current_time('mysql'),
                'is_active'    => 1,
            ];
            $wpdb->insert($table, self::with_reused_vector($row, $vector_map, $has_bin));
            $chunk_idx++;
        }

        error_log("[lisun online chat] Real-time re-index: {$post->post_title} → {$chunk_idx} chunks");
    }

    /**
     * Remove a post's chunks immediately when it's deleted.
     */
    public static function on_delete_post($post_id) {
        $type = get_post_type($post_id);
        if (!in_array($type, ['products', 'standards', 'cases'], true)) return;
        $url = get_permalink($post_id);
        if (empty($url)) return;

        global $wpdb;
        $wpdb->delete($wpdb->prefix . 'lisun_knowledge_chunks', ['source_url' => $url], ['%s']);
    }

    public static function register_cron_schedule($schedules) {
        $schedules['lisun_daily'] = [
            'interval' => DAY_IN_SECONDS,
            'display'  => 'Once Daily (LISUN AI)',
        ];
        return $schedules;
    }

    /* ── Main crawl loop ── */

    /**
     * Crawl all public posts/pages.
     *
     * @return array Stats: pages_crawled, chunks_created, pages_skipped, orphaned_removed
     */
    public static function crawl_all() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $exclude_patterns = self::get_exclude_patterns();
        $stats = [
            'pages_crawled'    => 0,
            'chunks_created'   => 0,
            'pages_skipped'    => 0,
            'orphaned_removed' => 0,
        ];

        // Only crawl: products (产品), standards (标准), cases (成功案例)
        $post_types = ['products', 'standards', 'cases'];

        $all_ids = get_posts([
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        // Also include manually-configured extra URLs (non-WP pages like /thank-you.html)
        $extra_urls = self::get_extra_urls();

        // Load existing hashes to skip unchanged pages
        $known_hashes = self::load_hash_map();

        // Track which URLs still exist after this crawl (for orphan cleanup)
        $seen_urls = [];

        foreach ($all_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post) continue;

            $url = get_permalink($post_id);
            if (self::should_exclude($url, $exclude_patterns)) continue;

            // ── Extract + clean content ──
            $raw = self::extract_clean_content($post);
            if (mb_strlen(trim($raw)) < self::MIN_CONTENT_LEN) continue;

            $hash = md5($raw);

            // Skip if content hasn't changed since last crawl
            // ...UNLESS this is a product page still in old chunked format
            $needs_restructure = ($post->post_type === 'products' && self::has_old_chunks($url));
            if (!$needs_restructure && isset($known_hashes[$url]) && $known_hashes[$url] === $hash) {
                // Touch existing chunks to keep them active
                $wpdb->update($table,
                    ['is_active' => 1, 'last_updated' => current_time('mysql')],
                    ['source_url' => $url],
                    ['%d', '%s'], ['%s']
                );
                $seen_urls[] = $url;
                $stats['pages_skipped']++;
                continue;
            }

            // ── Delete old chunks for this URL, then insert fresh ones ──
            // Carry over vectors of chunks whose text did not change.
            list($vector_map, $has_bin) = self::existing_vectors_by_content($table, $url);
            $wpdb->delete($table, ['source_url' => $url], ['%s']);

            // ★ Structured extraction for product pages (Parent-Child pattern)
            if ($post->post_type === 'products') {
                $result = self::structurize_product_content($raw, $post->post_title);
                if ($result && is_array($result) && count($result) === 2) {
                    list($parent, $children) = $result;
                    // Store parent (complete product data — used as context for LLM)
                    $wpdb->insert($table, self::with_reused_vector([
                        'source_url'   => $url,
                        'source_title' => $post->post_title,
                        'source_type'  => 'product_parent',
                        'content'      => $parent,
                        'chunk_index'  => 0,
                        'last_updated' => current_time('mysql'),
                        'is_active'    => 1,
                    ], $vector_map, $has_bin), ['%s', '%s', '%s', '%s', '%d', '%s', '%d']);
                    $stats['chunks_created']++;

                    // Store children (individual fields — used for precise search matching)
                    foreach ($children as $i => $child) {
                        $wpdb->insert($table, self::with_reused_vector([
                            'source_url'   => $url,
                            'source_title' => $post->post_title,
                            'source_type'  => 'product_child',
                            'content'      => $child,
                            'chunk_index'  => $i + 1,
                            'last_updated' => current_time('mysql'),
                            'is_active'    => 1,
                        ], $vector_map, $has_bin), ['%s', '%s', '%s', '%s', '%d', '%s', '%d']);
                        $stats['chunks_created']++;
                    }
                    $seen_urls[] = $url;
                    $stats['pages_crawled']++;
                    continue; // done with this product
                }
                // Fall through to generic chunking on LLM failure
            }

            // Fallback: generic chunking (LLM failed or non-product type)
            $fallback_type = ($post->post_type === 'products') ? 'product_parent' : $post->post_type . '_single';
            $chunks = self::chunk_text($raw, $post->post_title);
            $chunk_idx = 0;
            foreach ($chunks as $chunk) {
                if (mb_strlen(trim($chunk)) < 20) continue;
                $wpdb->insert($table, self::with_reused_vector([
                    'source_url'   => $url,
                    'source_title' => $post->post_title,
                    'source_type'  => $fallback_type,
                    'content'      => $chunk,
                    'chunk_index'  => $chunk_idx,
                    'last_updated' => current_time('mysql'),
                    'is_active'    => 1,
                ], $vector_map, $has_bin), ['%s', '%s', '%s', '%s', '%d', '%s', '%d']);
                $chunk_idx++;
                $stats['chunks_created']++;
            }

            $seen_urls[] = $url;
            $stats['pages_crawled']++;
        }

        // ── Extra URLs (non-WP pages) ──
        foreach ($extra_urls as $extra_url) {
            if (self::should_exclude($extra_url, $exclude_patterns)) continue;
            if (in_array($extra_url, $seen_urls, true)) continue;

            $extra_content = self::fetch_url_content($extra_url);
            if (empty($extra_content)) continue;

            $hash = md5($extra_content);
            if (isset($known_hashes[$extra_url]) && $known_hashes[$extra_url] === $hash) {
                $wpdb->update($table,
                    ['is_active' => 1, 'last_updated' => current_time('mysql')],
                    ['source_url' => $extra_url],
                    ['%d', '%s'], ['%s']
                );
                $seen_urls[] = $extra_url;
                $stats['pages_skipped']++;
                continue;
            }

            list($extra_vec_map, $extra_has_bin) = self::existing_vectors_by_content($table, $extra_url);
            $wpdb->delete($table, ['source_url' => $extra_url], ['%s']);

            $title = self::guess_title_from_url($extra_url);
            $chunks = self::chunk_text($extra_content, $title);
            $chunk_idx = 0;
            foreach ($chunks as $chunk) {
                if (mb_strlen(trim($chunk)) < 20) continue;
                $wpdb->insert($table, self::with_reused_vector([
                    'source_url'   => $extra_url,
                    'source_title' => $title,
                    'source_type'  => 'page',
                    'content'      => $chunk,
                    'chunk_index'  => $chunk_idx,
                    'last_updated' => current_time('mysql'),
                    'is_active'    => 1,
                ], $extra_vec_map, $extra_has_bin), ['%s', '%s', '%s', '%s', '%d', '%s', '%d']);
                $chunk_idx++;
                $stats['chunks_created']++;
            }
            $seen_urls[] = $extra_url;
            $stats['pages_crawled']++;
        }

        // ── Remove orphaned chunks (URLs deleted since last crawl) ──
        // Keep corrections (source_type = 'manual_correction')
        $orphan_sql = "DELETE FROM {$table} WHERE source_type != 'manual_correction'";
        if (!empty($seen_urls)) {
            $placeholders = implode(',', array_fill(0, count($seen_urls), '%s'));
            $orphan_sql .= " AND source_url NOT IN ({$placeholders})";
            $stmt = $wpdb->prepare($orphan_sql, $seen_urls);
        } else {
            $stmt = $orphan_sql;
        }
        $wpdb->query($stmt);
        $stats['orphaned_removed'] = $wpdb->rows_affected;

        // ── Deduplicate cross-page boilerplate ──
        // Identical content appearing on ≥3 different source URLs is likely
        // footer/nav/boilerplate text that gets extracted from every page.
        $dedup_sql = "
            DELETE c FROM {$table} c
            JOIN (
                SELECT SUBSTRING(content, 1, 200) AS fingerprint, COUNT(DISTINCT source_url) AS url_count
                FROM {$table}
                WHERE is_active = 1 AND source_type != 'manual_correction'
                GROUP BY fingerprint
                HAVING url_count >= 3
            ) dup ON SUBSTRING(c.content, 1, 200) = dup.fingerprint
            WHERE c.source_type != 'manual_correction'
        ";
        $wpdb->query($dedup_sql);
        $stats['boilerplate_removed'] = $wpdb->rows_affected;

        error_log("[lisun online chat] Crawl: {$stats['pages_crawled']} pages → {$stats['chunks_created']} chunks, {$stats['pages_skipped']} skipped, {$stats['orphaned_removed']} orphaned, {$stats['boilerplate_removed']} boilerplate");

        // Start the embedding backfill for the chunks just written.
        //
        // Without this, new chunks only get vectors after somebody opens
        // wp-admin (class-text-embedding hooks schedule_if_pending() on
        // admin_init). A site that only receives visitors -- the normal case --
        // keeps thousands of chunks unembedded and semantic product retrieval
        // quietly degrades to keyword matching. Measured on web1: 1749
        // product_parent chunks with no vector, crawl ran 2026-12-06 and the
        // embedding cron had never been scheduled.
        self::schedule_embedding_backfill();

        return $stats;
    }

    /**
     * Ask the embedding pipeline to resume if the crawl left work pending.
     *
     * schedule_if_pending() is a no-op when there is no API key or nothing is
     * pending, so calling it unconditionally is safe.
     */
    private static function schedule_embedding_backfill() {
        if (!class_exists('LISUN_Online_Chat_Text_Embedding')) return;
        LISUN_Online_Chat_Text_Embedding::schedule_if_pending();
    }

    /* ── Content extraction ── */

    /**
     * Extract clean readable text from a WordPress post.
     *
     * Strategy: work from raw post_content; parse blocks (Gutenberg) to extract
     * heading/paragraph/list text; strip shortcodes that don't render useful text.
     * Deliberately avoids apply_filters('the_content') which injects related-posts,
     * comments, sidebar widgets and other cruft.
     */
    private static function extract_clean_content($post) {
        $content = $post->post_content;

        // 1. Remove HTML comments
        $content = preg_replace('/<!--.*?-->/s', '', $content);

        // 2. Remove known noisy shortcodes (galleries, forms, embeds — keep their text if wrapped)
        //    First pass: strip self-closing shortcodes that are NEVER useful for QA
        $noise_shortcodes = [
            'gallery', 'caption', 'embed', 'audio', 'video', 'playlist',
            'contact-form-7', 'wpforms', 'fluentform', 'formidable',
        ];
        foreach ($noise_shortcodes as $tag) {
            $content = preg_replace('/\[' . $tag . '[^\]]*\/\]/i', '', $content);
            $content = preg_replace('/\[' . $tag . '[^\]]*\].*?\[\/' . $tag . '\]/is', '', $content);
        }

        // 3. Convert heading tags to newline-delimited headings (preserve structure)
        $content = preg_replace('/<h[1-6][^>]*>/i', "\n\n## ", $content);
        $content = preg_replace('/<\/h[1-6]>/i', "\n", $content);

        // 4. Convert <br> and <li>/</li> to newlines
        $content = preg_replace('/<br\s*\/?>/i', "\n", $content);
        $content = preg_replace('/<\/li>/i', "\n", $content);
        $content = preg_replace('/<\/p>/i', "\n\n", $content);
        $content = preg_replace('/<\/tr>/i', "\n", $content);
        $content = preg_replace('/<\/td><td[^>]*>/i', ' | ', $content);

        // 5. Strip remaining HTML tags
        $content = wp_strip_all_tags($content, false);

        // 6. Decode HTML entities
        $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // 7. Collapse whitespace (but preserve paragraph breaks)
        $content = preg_replace('/[ \t]+/', ' ', $content);
        $content = preg_replace('/\n{3,}/', "\n\n", $content);

        // 8. Strip lines that are obviously navigation / boilerplate
        $lines = explode("\n", $content);
        $lines = array_filter($lines, function($line) {
            $trimmed = trim($line);
            $len = mb_strlen($trimmed);
            // Keep lines with 3+ words or 20+ chars
            if ($len < 3) return false;
            $word_count = count(preg_split('/\s+/', $trimmed));
            if ($word_count < 3 && $len < 20) return false;
            return true;
        });

        return trim(implode("\n", $lines));
    }

    /**
     * Fetch content from an external URL (for non-WP pages).
     * Falls back gracefully on timeout / error.
     */
    private static function fetch_url_content($url) {
        $resp = wp_remote_get($url, ['timeout' => 10, 'sslverify' => false]);
        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
            return '';
        }
        $html = wp_remote_retrieve_body($resp);
        if (empty($html)) return '';

        // Extract <body> content only
        if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $html, $m)) {
            $html = $m[1];
        }

        // Aggressively strip scripts and non-content elements.
        // 1) Remove well-formed <script>...</script>, <style>...</style>, etc.
        $html = preg_replace('/<(script|style|nav|footer|header|iframe|noscript)[^>]*>.*?<\/\1>/is', '', $html);
        // 2) Remove self-closing or broken tags (no closing counterpart)
        $html = preg_replace('/<(script|style|nav|footer|header|iframe|noscript)[^>]*\/?>/is', '', $html);
        // 3) Strip inline event handlers (onclick, onload, etc.) and javascript: URLs
        $html = preg_replace('/\s+on\w+\s*=\s*"[^"]*"/is', '', $html);
        $html = preg_replace("/\s+on\w+\s*=\s*'[^']*'/is", '', $html);
        $html = preg_replace('/\s+on\w+\s*=\s*[^\s>]+/is', '', $html);
        $html = preg_replace('/href\s*=\s*"javascript:[^"]*"/is', 'href="#"', $html);
        $html = preg_replace("/href\s*=\s*'javascript:[^']*'/is", 'href="#"', $html);
        // 4) Remove all remaining HTML tags
        $html = preg_replace('/<[^>]+>/', ' ', $html);
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $html = preg_replace('/\s+/', ' ', $html);

        return trim($html);
    }

    /* ── Chunking ── */

    /**
     * Split text into overlapping semantic chunks.
     *
     * Rules (in order):
     *   1. Split at double-newline (paragraph break) whenever possible inside a chunk.
     *   2. Target CHUNK_SIZE, but never break mid-sentence.
     *   3. Each chunk starts with the page title as context anchor.
     *   4. Adjacent chunks overlap by CHUNK_OVERLAP chars.
     */
    private static function chunk_text($text, $page_title = '') {
        $chunks = [];
        $len = mb_strlen($text);
        $pos = 0;

        $title_prefix = $page_title ? "## {$page_title}\n\n" : '';

        while ($pos < $len) {
            $end = $pos + self::CHUNK_SIZE;
            if ($end >= $len) {
                // Last chunk: take everything remaining
                $chunk = $title_prefix . mb_substr($text, $pos);
                $chunks[] = trim($chunk);
                break;
            }

            // Try to find a sentence boundary near the target end
            $window = mb_substr($text, max($pos, $end - 200), 200);
            $best_break = self::find_sentence_boundary($window);

            if ($best_break !== false) {
                $actual_end = ($end - min(200, $end - $pos)) + $best_break;
            } else {
                // Fallback: paragraph break
                $search_region = mb_substr($text, $pos, self::CHUNK_SIZE);
                $para_break = mb_strrpos($search_region, "\n\n");
                if ($para_break !== false && $para_break > self::CHUNK_SIZE * 0.4) {
                    $actual_end = $pos + $para_break;
                } else {
                    // Last resort: word boundary
                    $space = mb_strrpos($search_region, ' ');
                    $actual_end = ($space !== false && $space > self::CHUNK_SIZE * 0.5)
                        ? $pos + $space
                        : $end;
                }
            }

            $chunk_text = mb_substr($text, $pos, $actual_end - $pos);
            $chunks[] = trim($title_prefix . $chunk_text);

            // Advance with overlap
            $pos = $actual_end - self::CHUNK_OVERLAP;
            if ($pos <= 0 || $pos >= $len) break;
            // Don't go backwards
            if ($pos < 0) $pos = 0;
        }

        return $chunks;
    }

    /**
     * Find the best sentence boundary within a text window.
     * Returns the byte/char position after the sentence terminator, or false.
     */
    private static function find_sentence_boundary($text) {
        // Priority: . followed by space/newline/end > ? > ! > ; > ．
        $terminators = [
            '. ', ".\n", '.',  // period
            '? ', "?\n", '?',  // question
            '! ', "!\n", '!',  // exclamation
            '；', '。', '．',   // CJK
        ];
        $best = false;
        foreach ($terminators as $term) {
            $pos = mb_strrpos($text, $term);
            if ($pos !== false) {
                $candidate = $pos + mb_strlen($term);
                if ($candidate > ($best ?: 0)) {
                    $best = $candidate;
                }
            }
        }
        return $best;
    }

    /* ── Old chunk detection ── */

    /**
     * Check if a URL still has old-format (non-structured) product chunks.
     * Returns true if ANY chunk for this URL has source_type != 'product'.
     */
    private static function has_old_chunks($url) {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        // New format types: product_parent, product_child, standards_single, cases_single, page_single, manual_correction
        $count = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE source_url = %s AND source_type NOT IN ('product_parent','product_child','standards_single','cases_single','page_single','manual_correction','pdf','video')",
            $url
        ));
        return $count > 0;
    }

    /**
     * Ensure the knowledge_chunks ENUM includes new *_single types.
     */
    public static function ensure_enum() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $suppress = $wpdb->suppress_errors(true);
        $wpdb->query("ALTER TABLE {$table} MODIFY COLUMN source_type ENUM('products','standards','cases','page','post','product','pdf','video','manual_correction','product_parent','product_child','standards_single','cases_single','page_single') NOT NULL DEFAULT 'page'");
        $wpdb->suppress_errors($suppress);
    }

    /* ── Hash map (content-change detection) ── */

    /**
     * Load existing URL→hash map from the knowledge table.
     * We compute hashes on-the-fly by concatenating all chunks for a URL.
     */
    private static function load_hash_map() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $rows = $wpdb->get_results(
            "SELECT source_url, content FROM {$table} WHERE is_active = 1 ORDER BY source_url, chunk_index",
            ARRAY_A
        );
        if (!is_array($rows)) return [];

        $map = [];
        $buffers = [];
        foreach ($rows as $row) {
            $url = $row['source_url'];
            if (!isset($buffers[$url])) $buffers[$url] = '';
            $buffers[$url] .= $row['content'];
        }
        foreach ($buffers as $url => $full) {
            $map[$url] = md5($full);
        }
        return $map;
    }

    /* ── URL helpers ── */

    /**
     * Get manually-configured extra URLs from settings.
     */
    private static function get_extra_urls() {
        $raw = get_option('lisun_online_crawler_extra_urls', '');
        if (empty(trim($raw))) return [];
        return array_filter(array_map('trim', explode("\n", $raw)));
    }

    private static function guess_title_from_url($url) {
        $path = parse_url($url, PHP_URL_PATH);
        if (!$path) return $url;
        $slug = trim($path, '/');
        $slug = str_replace(['-', '_', '.html', '.php'], ' ', $slug);
        return ucwords($slug);
    }

    private static function get_exclude_patterns() {
        $patterns = get_option('lisun_online_crawler_exclude_urls', '');
        if (empty($patterns)) {
            return ['/wp-admin/', '/search/', '?s='];
        }
        return array_filter(array_map('trim', explode("\n", $patterns)));
    }

    public static function should_exclude($url, $patterns = null) {
        if ($patterns === null) {
            $patterns = self::get_exclude_patterns();
        }
        foreach ($patterns as $pattern) {
            if ($pattern === '') continue;
            if (strpos($url, $pattern) !== false) {
                return true;
            }
        }
        return false;
    }

    /* ── LLM Structured Product Extraction (Parent-Child Pattern) ── */

    /**
     * Use DeepSeek to extract structured product data, then split into
     * parent (full record) + children (individual fields for precise matching).
     *
     * Parent: complete structured text → context for LLM response
     * Children: per-field chunks → high-precision vector/FULLTEXT matching
     *
     * Returns [$parent_chunk, $child_chunks[]] or null on failure.
     */
    private static function structurize_product_content($raw_content, $title) {
        // Try all enabled providers in configured order (not hardcoded to DeepSeek)
        $registry = [
            'deepseek'  => 'LISUN_Online_Chat_DeepSeek_Provider',
            'openai'    => 'LISUN_Online_Chat_OpenAI_Provider',
            'anthropic' => 'LISUN_Online_Chat_Anthropic_Provider',
            'gemini'    => 'LISUN_Online_Chat_Gemini_Provider',
            'grok'      => 'LISUN_Online_Chat_Grok_Provider',
            'doubao'    => 'LISUN_Online_Chat_Doubao_Provider',
        ];
        $order = get_option('lisun_online_provider_order', 'deepseek,openai,anthropic,gemini,grok,doubao');
        $ids = array_map('trim', explode(',', $order));

        $provider = null;
        foreach ($ids as $id) {
            if (!isset($registry[$id])) continue;
            $class = $registry[$id];
            $p = new $class();
            if ($p->is_enabled() && $p->has_credentials()) {
                $provider = $p;
                break;
            }
        }

        if (!$provider) {
            error_log('[lisun online chat] Structured crawl skipped: no LLM provider available');
            return null;
        }

        $truncated = mb_substr($raw_content, 0, 5000);

        $system = "You are a product data extractor for a lighting/electrical test instrument manufacturer.
Output MUST follow exactly this format (use ## for section headers):

## Product: [product title]
Model: [model number(s)]
Summary: [1-2 sentence overview]
Tests/Measures: [ALL measurement parameters — PPFD, CCT, CRI, lumens, lux, PAR, etc.]
Key Features: [ALL key features, comma-separated]
Applications: [ALL application areas and industries]
Specifications: [ALL specs — range, accuracy, standards, etc.]

Rules:
- Be EXHAUSTIVE. Every parameter, spec, standard, and feature must be included.
- Use English. Keep under 2000 chars. Omit fields with no data.";

        $user = "Page: {$title}\n\n{$truncated}\n\nExtract structured data:";

        error_log('[lisun online chat] Structured crawl: ' . $title);

        $result = $provider->call_api($system, [['role' => 'user', 'content' => $user]]);

        if (empty($result)) {
            error_log('[lisun online chat] Structured crawl FAILED: ' . $title);
            return null;
        }

        // Parse LLM output into parent + children
        return self::split_into_parent_child($result, $title);
    }

    /**
     * Split LLM-structured output into parent (full text) + children (per-section).
     *
     * Child chunks are optimized for search: each child inherits model numbers
     * from the parent header so that "LMS-6000P PPFD" can match "Tests/Measures: PPFD".
     *
     * @return array [parent_chunk, child_chunks[]]
     */
    private static function split_into_parent_child($structured_text, $title) {
        // Parent: the full structured text
        $parent = "## Product Knowledge: {$title}\n\n" . $structured_text;

        $children = [];

        // Extract model numbers for enriching child chunks
        $models = '';
        if (preg_match('/^Model:\s*(.+)$/m', $structured_text, $m)) {
            $models = '[' . trim($m[1]) . '] ';
        }

        // Parse sections: split on "## Section:" or "Key: value" patterns
        $sections = preg_split('/\n(?=##\s+\w|^\w[\w\s]*:)/m', $structured_text);
        $sections = array_filter($sections, function($s) { return mb_strlen(trim($s)) >= 10; });

        foreach ($sections as $section) {
            $trimmed = trim($section);
            // Each child inherits model prefix for better search matching
            $child_content = $models . $trimmed;
            if (mb_strlen($child_content) >= 15) {
                $children[] = $child_content;
            }
        }

        // Also add a combined "all params" child for maximum search coverage
        // This is a condensed version: Model + Tests + Applications
        $condensed = [];
        foreach ($sections as $s) {
            $s = trim($s);
            if (preg_match('/^(Tests\/Measures|Applications|Key Features|Summary):/mi', $s)) {
                $condensed[] = trim(preg_replace('/^[\w\/]+:\s*/', '', $s));
            }
        }
        if (!empty($condensed)) {
            $children[] = $models . 'Capabilities: ' . implode(' | ', $condensed);
        }

        // Ensure we have at least some children
        if (empty($children)) {
            $children[] = $parent; // fallback
        }

        error_log('[lisun online chat] Parent-child split: ' . $title . ' → 1 parent + ' . count($children) . ' children');
        return [$parent, $children];
    }

    /* ── Batch crawl for AJAX ── */

    /**
     * Migrate all content to "one page, one record" format.
     * Products: LLM parent-child structuring
     * Standards/Cases/Pages: single clean chunk (no splitting)
     */
    public static function crawl_batch($batch, $per_batch = 5) {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        // Only process posts that still have old-format chunks
        $all_ids = self::get_ids_needing_migration();

        $offset = ($batch - 1) * $per_batch;
        $batch_ids = array_slice($all_ids, $offset, $per_batch);

        if (empty($batch_ids)) {
            return ['pages' => 0, 'chunks' => 0, 'skipped' => 0, 'done' => true, 'msg' => 'All migrated.'];
        }

        $pages = 0; $chunks = 0; $skipped = 0;

        foreach ($batch_ids as $post_id) {
            $post = get_post($post_id);
            if (!$post) continue;
            $url = get_permalink($post_id);
            $raw = self::extract_clean_content($post);
            if (mb_strlen(trim($raw)) < self::MIN_CONTENT_LEN) continue;

            list($vector_map, $has_bin) = self::existing_vectors_by_content($table, $url);
            $wpdb->delete($table, ['source_url' => $url], ['%s']);

            if ($post->post_type === 'products') {
                // ★ LLM parent-child for products
                $result = self::structurize_product_content($raw, $post->post_title);
                if ($result && is_array($result) && count($result) === 2) {
                    list($parent, $children) = $result;
                    $wpdb->insert($table, self::with_reused_vector([
                        'source_url'=>$url, 'source_title'=>$post->post_title,
                        'source_type'=>'product_parent', 'content'=>$parent,
                        'chunk_index'=>0, 'last_updated'=>current_time('mysql'), 'is_active'=>1,
                    ], $vector_map, $has_bin), ['%s','%s','%s','%s','%d','%s','%d']);
                    $chunks++;
                    foreach ($children as $i => $child) {
                        $wpdb->insert($table, self::with_reused_vector([
                            'source_url'=>$url, 'source_title'=>$post->post_title,
                            'source_type'=>'product_child', 'content'=>$child,
                            'chunk_index'=>$i+1, 'last_updated'=>current_time('mysql'), 'is_active'=>1,
                        ], $vector_map, $has_bin), ['%s','%s','%s','%s','%d','%s','%d']);
                        $chunks++;
                    }
                    $pages++;
                } else {
                    // ★ Fallback: LLM failed or unavailable — store raw content as product_parent
                    error_log('[lisun online chat] Product structuring failed for: ' . $post->post_title . ' — using raw content fallback');
                    $content = "## {$post->post_title}\n\n{$raw}";
                    $wpdb->insert($table, self::with_reused_vector([
                        'source_url'=>$url, 'source_title'=>$post->post_title,
                        'source_type'=>'product_parent', 'content'=>$content,
                        'chunk_index'=>0, 'last_updated'=>current_time('mysql'), 'is_active'=>1,
                    ], $vector_map, $has_bin), ['%s','%s','%s','%s','%d','%s','%d']);
                    $chunks++;
                    $pages++;
                }
            } else {
                // ★ Single clean chunk for standards, cases, pages (no splitting, no LLM)
                $title = $post->post_title;
                $content = "## {$title}\n\n{$raw}";
                $wpdb->insert($table, self::with_reused_vector([
                    'source_url'=>$url, 'source_title'=>$title,
                    'source_type'=>$post->post_type . '_single', // 'standards_single', 'cases_single', 'page_single'
                    'content'=>$content,
                    'chunk_index'=>0, 'last_updated'=>current_time('mysql'), 'is_active'=>1,
                ], $vector_map, $has_bin), ['%s','%s','%s','%s','%d','%s','%d']);
                $chunks++;
                $pages++;
            }
        }

        $has_more = ($offset + $per_batch) < count($all_ids);
        return ['pages'=>$pages, 'chunks'=>$chunks, 'skipped'=>$skipped, 'done'=>!$has_more,
            'msg'=>"Batch {$batch}: {$pages}p→{$chunks}c" . ($has_more?' (more...)':' (done!)')];
    }

    /**
     * Get all post IDs that still have old-format chunks needing migration.
     */
    private static function get_ids_needing_migration() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        // Find URLs that still have old chunk types
        $old_urls = $wpdb->get_col("
            SELECT DISTINCT source_url FROM {$table}
            WHERE is_active = 1
              AND source_type NOT IN ('product_parent','product_child',
                                       'standards_single','cases_single','page_single',
                                       'manual_correction','pdf','video')
              AND source_url != ''
        ");

        if (empty($old_urls)) return [];

        $ids = [];
        foreach ($old_urls as $url) {
            $post_id = url_to_postid($url);
            if ($post_id) $ids[] = (int) $post_id;
        }

        return array_unique($ids);
    }

    /* ── Stats ── */

    public static function get_stats() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $total  = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE is_active = 1");
        $by_type = $wpdb->get_results("SELECT source_type, COUNT(*) as cnt FROM {$table} WHERE is_active = 1 GROUP BY source_type", ARRAY_A);
        $last   = $wpdb->get_var("SELECT MAX(last_updated) FROM {$table} WHERE is_active = 1");

        return [
            'total_chunks' => $total,
            'by_type'      => $by_type ?: [],
            'last_crawl'   => $last ?: 'never',
        ];
    }
}
