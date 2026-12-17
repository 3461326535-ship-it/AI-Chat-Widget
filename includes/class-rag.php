<?php
require_once __DIR__ . '/class-mail-text.php';
/**
 * RAG (Retrieval-Augmented Generation) Engine
 *
 * Searches lisun_knowledge_chunks + products.json for relevant context,
 * returns ranked results with source URLs for citation.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_RAG {

    private static $table_exists = null;

    /**
     * Check whether the knowledge chunks table exists (cached).
     */
    private static function has_table() {
        if (self::$table_exists !== null) return self::$table_exists;
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        self::$table_exists = (bool) $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        return self::$table_exists;
    }

    /**
     * Search knowledge base for relevant content.
     *
     * @param string $query      User query
     * @param int    $top_k      Max results to return
     * @param bool   $skip_clean 跳过邮件引用清理（评测要测"整封 vs 清理后"的差异时必须关掉）
     * @return array Array of ['content', 'source_url', 'source_title', 'source_type', 'score']
     */
    public static function search($query, $top_k = 0, $skip_clean = false) {
        global $wpdb;
        if ($top_k <= 0) {
            $top_k = (int) get_option('lisun_online_search_top_k', 5);
        }

        // 客户会把整封邮件（含引用历史、签名，甚至我方上一封的营销模板）粘进聊天框。
        // 那些模板文本和 cases_single 案例块高度相似，会在同一 tier 里把产品行挤掉
        // （实测：EMI-9KB 整封查询命中 cases_single，切分后稳居第 1）。所以检索前先
        // 只留客户本轮写的内容。
        //
        // 下限只取 4 个字符：客户可能只回一句 "EMI-9KB?" 后面拖着整封历史，
        // 这恰恰是最有价值的查询。之前的 12 字符门槛会把它退回原查询，
        // 等于把历史又捡回来。latest_content() 已保证不会返回空串。
        if (!$skip_clean && class_exists('LISUN_Online_Chat_Mail_Text') && mb_strlen($query) > 400) {
            $latest = LISUN_Online_Chat_Mail_Text::latest_content($query);
            if ($latest !== '' && mb_strlen($latest) >= 4) {
                $query = $latest;
            }
        }

        $results = [];

        // Skip knowledge base queries if table doesn't exist yet
        if (!self::has_table()) {
            return self::search_products_json($query, $top_k);
        }

        // 1. Try MySQL FULLTEXT search on knowledge chunks
        $ft_results = self::fulltext_search($query, $top_k);

        // 2. Fallback to LIKE search if FULLTEXT returns nothing
        if (empty($ft_results)) {
            $ft_results = self::like_search($query, $top_k);
        }

        // 3. Product search from products.json (existing logic)
        $product_results = LISUN_Online_Chat_RAG::search_products_json($query, $top_k);

        // 4. Sales scripts search (pre-sale / after-sale talk scripts)
        $script_results = self::search_sales_scripts($query, $top_k);

        // 5. Semantic search via text embeddings (silently skipped until vectors exist)
        $semantic_results = LISUN_Online_Chat_Text_Embedding::is_ready()
            ? LISUN_Online_Chat_Text_Embedding::search_semantic($query, $top_k)
            : [];

        // 5b. Semantic search over products.json (covers the ~1,800 products that
        // lack a product_parent knowledge chunk and would otherwise be invisible
        // to semantic retrieval). Silently skipped until product vectors exist.
        $semantic_product_results = LISUN_Online_Chat_Product_Embedding::is_ready()
            ? self::search_products_semantic($query, $top_k)
            : [];

        // 5c. Exact standard match.
        // When the customer names a standard ("UL 94", "IEC 60598"), match it
        // directly against the standards each product declares. This is
        // deterministic and immune to embedding drift / stale chunk content —
        // see search_by_standard() for the UL 94 vs ZRS-3H case.
        $standard_results = self::search_by_standard($query, $top_k);

        // 6. Merge with source-aware ranking.
        //
        // Scores from different retrieval paths are NOT on the same scale:
        //   · FULLTEXT / LIKE  — BM25-ish, normalised upward, easily reaches 0.9+
        //   · Semantic         — true cosine similarity, 0.6-0.8 is already strong
        //   · products.json    — keyword overlap ratio
        //
        // Sorting them together (the previous behaviour) let keyword hits bury
        // every semantic hit, which is exactly why the bot recommended products
        // that merely *mentioned* the query string (IEC probe kits for an LED
        // luminaire question) and then hallucinated model numbers.
        //
        // We therefore rank by TIER first, then by score inside the tier.
        // Tier 1 = semantic (retrieval actually understood the question)
        // Tier 2 = keyword / product-catalogue (fallback signal)
        // Tier 3 = sales scripts (never a product answer)
        $tiered = [];
        $pushTier = function (array $rows, int $tierNo) use (&$tiered) {
            foreach ($rows as $r) {
                $r['_tier'] = $tierNo;
                $tiered[] = $r;
            }
        };

        $pushTier($standard_results, 0);           // exact standard match — strongest
        $pushTier($semantic_product_results, 1);   // product vectors — best for "which model"
        $pushTier($semantic_results, 1);           // chunk vectors — best for "what spec"
        $pushTier($product_results, 2);            // catalogue keyword match
        $pushTier($ft_results, 2);                 // FULLTEXT chunks
        $pushTier($script_results, 3);             // canned sales scripts

        usort($tiered, function ($a, $b) {
            $ta = $a['_tier'] ?? 9;
            $tb = $b['_tier'] ?? 9;
            if ($ta !== $tb) return $ta <=> $tb;
            return ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
        });

        $results = $tiered;

        // 7. Parent-child resolution: if a result is a child chunk, fetch its parent
        $resolved = [];
        foreach ($results as $r) {
            $type = $r['source_type'] ?? '';
            $url  = $r['source_url'] ?? '';

            // Child chunk → resolve to parent for complete context
            if ($type === 'product_child' && !empty($url)) {
                $parent = self::fetch_parent($url);
                if ($parent) {
                    $r['content']      = $parent['content'];       // replace with full parent
                    $r['source_type']  = 'product_parent';
                    $r['_resolved']    = true;                     // mark as resolved
                }
            }

            $resolved[] = $r;
        }

        // 8. Dedup (keep highest score). The same product shows up twice — once as
        // a "product" (products.json) and once as a "product_parent" knowledge
        // chunk — with different source_urls, so merge by product identity rather
        // than URL; everything else still dedups by source_url.
        $seen = [];
        $deduped = [];
        foreach ($resolved as $r) {
            $key = self::dedup_key($r);
            if ($key !== '' && in_array($key, $seen)) continue;
            if ($key !== '') $seen[] = $key;
            $deduped[] = $r;
            if (count($deduped) >= $top_k) break;
        }

        return $deduped;
    }

    /**
     * Canonical dedup key for a search result.
     *
     * The same physical product appears as a "product" result (title = "NameEn
     * (CODE)") and as a "product_parent" chunk (title = "NameEn"), with different
     * source_urls. Normalize both to the bare product name so they merge. Other
     * result types keep their source_url as the key (empty URL → no key, kept
     * as-is, e.g. sales scripts).
     *
     * @param array $r
     * @return string
     */
    private static function dedup_key($r) {
        $type  = $r['source_type'] ?? '';
        $title = $r['source_title'] ?? '';
        $url   = $r['source_url'] ?? '';

        if ($type === 'product' || $type === 'product_parent') {
            // Strip the trailing " (CODE)" that product results append to the name.
            $name = strtolower(trim(preg_replace('/\s*\([A-Z0-9][A-Z0-9\-\.]*\)\s*$/', '', $title)));
            if ($name !== '') return 'product:' . $name;
        }

        return $url !== '' ? 'url:' . $url : '';
    }

    /**
     * MySQL FULLTEXT search in knowledge chunks.
     */
    private static function fulltext_search($query, $top_k) {
        global $wpdb;

        if (!self::has_table()) return [];

        // OR-mode boolean query (bare terms, no leading "+") so a chunk matching
        // ANY query term is a candidate. MySQL's boolean relevance already does
        // tf×idf weighting, so a chunk where a rare term ("ppfd") appears many
        // times outranks one where it appears once. The old "+term" AND mode
        // required every term to be present, which hid strong single-term matches.
        $words = preg_split('/[^a-zA-Z0-9_-]+/', $query);
        $words = array_filter($words, function($w) { return strlen($w) >= 2; });
        $words = LISUN_Online_Chat_Engine::remove_stopwords($words);

        if (empty($words)) return [];

        $terms = array_map(function($w) { return $w . '*'; }, $words);
        $match_against = implode(' ', $terms);

        // Suppress errors so WP_DEBUG doesn't print MySQL warnings into JSON output
        $prev = $wpdb->suppress_errors(true);

        $sql = $wpdb->prepare(
            "SELECT content, source_url, source_title, source_type,
                    MATCH(content) AGAINST(%s IN BOOLEAN MODE) AS relevance
             FROM {$wpdb->prefix}lisun_knowledge_chunks
             WHERE is_active = 1
               AND MATCH(content) AGAINST(%s IN BOOLEAN MODE)
             ORDER BY relevance DESC
             LIMIT %d",
            $match_against, $match_against, $top_k
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        $wpdb->suppress_errors($prev);

        if (!is_array($rows)) return [];

        // MySQL boolean relevance is an unbounded tf×idf-style score. Map it to a
        // bounded [0,1] value with a saturation curve: strong matches (rel 20-40)
        // land ~0.6-0.8, weak single-hit matches (rel 5-10) land ~0.25-0.4. The old
        // relevance/max normalization always pinned the top result to 1.0 and let a
        // weak keyword hit dominate honest semantic scores.
        $K = 15.0;
        $results = [];
        foreach ($rows as $row) {
            $rel   = (float) ($row['relevance'] ?? 0);
            $score = $rel / ($rel + $K);
            if ($score < 0.20) continue;
            $results[] = [
                'content'      => $row['content'],
                'source_url'   => $row['source_url'],
                'source_title' => $row['source_title'],
                'source_type'  => $row['source_type'],
                'score'        => round($score, 3),
            ];
        }

        return $results;
    }

    /**
     * LIKE-based fallback search.
     */
    private static function like_search($query, $top_k) {
        global $wpdb;

        if (!self::has_table()) return [];

        $words = preg_split('/[^a-zA-Z0-9_-]+/', $query);
        $words = array_filter($words, function($w) { return strlen($w) >= 3; });
        $words = LISUN_Online_Chat_Engine::remove_stopwords($words);

        if (empty($words)) return [];

        $conditions = [];
        $params = [];
        foreach ($words as $w) {
            $conditions[] = 'content LIKE %s';
            $params[] = '%' . $wpdb->esc_like($w) . '%';
        }
        $where = implode(' AND ', $conditions);
        $params[] = $top_k;

        $prev = $wpdb->suppress_errors(true);
        $sql = $wpdb->prepare(
            "SELECT content, source_url, source_title, source_type
             FROM {$wpdb->prefix}lisun_knowledge_chunks
             WHERE is_active = 1 AND ({$where})
             LIMIT %d",
            $params
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        $wpdb->suppress_errors($prev);
        if (!is_array($rows)) return [];

        $results = [];
        foreach ($rows as $row) {
            $results[] = [
                'content'      => $row['content'],
                'source_url'   => $row['source_url'],
                'source_title' => $row['source_title'],
                'source_type'  => $row['source_type'],
                'score'        => 0.5,
            ];
        }
        return $results;
    }

    /**
     * Search products.json using token matching.
     * Delegates to LISUN_Online_Chat_Engine for the actual search logic.
     * Returns results in the unified format with constructed product URLs.
     */
    /**
     * Match products by an explicitly named standard (e.g. "UL 94", "IEC 60598").
     *
     * Business feedback (Cherry, 2026-07): asking "what about UL 94 tester"
     * returned ZRS-3H (glow-wire, IEC 60695-2-x) and claimed no UL 94 tester
     * existed — while HVR-LS explicitly declares UL 94 in its catalogue entry.
     *
     * Why retrieval missed it: the knowledge_chunks for that product were built
     * from post_content, which on the test site predates the UL 94 standard row.
     * products.json has it, but chunk vectors do not. Keyword search also failed
     * because "UL 94" is two tokens and FULLTEXT scores the phrase poorly.
     *
     * So: parse standard numbers out of the query, then match them against the
     * standards declared in products.json. This is exact, deterministic and does
     * not depend on embedding quality.
     *
     * @param string $query
     * @param int    $top_k
     * @return array Unified result shape (source_type "product")
     */
    private static function search_by_standard($query, $top_k) {
        $standards = self::extract_standards($query);
        if (empty($standards)) return [];

        // Engine::$products is private; use the public accessor.
        $products = LISUN_Online_Chat_Engine::get_all_products();
        if (empty($products) || !is_array($products)) return [];

        $site_url = get_site_url();
        $hits = [];

        foreach ($products as $p) {
            $haystack = ($p['searchText'] ?? '') . ' ' . ($p['nameEn'] ?? '') . ' ' . ($p['nameCn'] ?? '');
            $matched = [];
            $declared = 0;
            foreach ($standards as $std) {
                if (!preg_match($std['regex'], $haystack)) continue;
                $matched[] = $std['label'];
                // Distinguish "this product IS the tester for the standard"
                // from "this product merely mentions the standard".
                //
                // In the catalogue only a product's Standards block reads
                //   "<CODE>:<year> Standard for Tests for ..."
                // or          "<CODE> Standard for ..."
                // Application notes instead read
                //   "meeting UL 94:2024 ... requirements" / "(per UL 94)"
                // which describe a use case, not the instrument's own scope.
                // Testing spheres / test fingers mention UL 94 like that, which
                // is why a naive match ranked them above the actual flame tester.
                if (preg_match(
                    '/' . preg_quote($std['label'], '/') . '\s*(?::\s*\d{4})?\s*(?:Standard|Tests?|Test\s+Methods?)/i',
                    $haystack
                )) {
                    $declared++;
                }
            }
            if (empty($matched)) continue;

            $code = $p['code'] ?? '';
            $hits[] = [
                'content'      => ($p['nameEn'] ?? '') . ': ' . mb_substr($p['descriptionCn'] ?? '', 0, 800)
                                . "\nDeclared standards: " . implode(', ', $matched),
                'source_url'   => $code ? self::find_product_url($code, $site_url) : $site_url,
                'source_title' => ($p['nameEn'] ?? '') . ($code ? ' (' . $code . ')' : ''),
                'source_type'  => 'product',
                // Products whose standards block actually declares the standard
                // outrank products that only mention it in passing.
                'score'        => $declared > 0 ? 0.95 : 0.80,
                '_std_match'   => $matched,
                '_std_declared'=> $declared,
            ];
        }

        // Declared > merely-mentioned; then more standards matched; then code.
        usort($hits, function ($a, $b) {
            if (($b['_std_declared'] ?? 0) !== ($a['_std_declared'] ?? 0)) {
                return ($b['_std_declared'] ?? 0) <=> ($a['_std_declared'] ?? 0);
            }
            return count($b['_std_match']) <=> count($a['_std_match']);
        });

        return array_slice($hits, 0, $top_k);
    }

    /**
     * Extract standard references from free text.
     *
     * Handles the forms customers actually type:
     *   UL 94 / UL94 / UL-94 / UL 94:2024
     *   IEC 60598 / IEC60598-1 / IEC 60695-11-5
     *   GB/T 5169.15 / EN 55015 / ISO 11452-4 / CIE S 025
     *
     * @param string $query
     * @return array<int,array{label:string,regex:string}>
     */
    private static function extract_standards($query) {
        $found = [];
        $pattern = '/\b(IEC|ISO|UL|EN|GB\/?T?|CIE|ANSI|DIN|JIS|CISPR|IEEE|BS|ASTM)\s*[-]?\s*(\d[\d.\-]{0,12}(?:[A-Z]{1,3}\d{0,3})?)/i';

        if (preg_match_all($pattern, $query, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $org   = strtoupper(str_replace('/', '', $hit[1]));
                $num   = $hit[2];
                $label = $org . ' ' . $num;

                // Build a tolerant regex for the product's standards list:
                // "UL 94" must also match "UL 94:2024" and "UL94".
                $numEsc = preg_quote($num, '/');
                $orgEsc = preg_quote($org, '/');
                // GB/T -> also accept GB
                $orgAlt = $org === 'GBT' ? '(?:GB\/?T?|GBT)' : $orgEsc;

                $found[$label] = [
                    'label' => $label,
                    'regex' => '/\b' . $orgAlt . '\s*[-]?\s*' . $numEsc . '\b/i',
                ];
            }
        }

        return array_values($found);
    }

    private static function search_products_json($query, $top_k) {
        $sources = LISUN_Online_Chat_Engine::search_products($query, $top_k);
        $results = [];
        $site_url = get_site_url();

        foreach ($sources as $s) {
            if (($s['score'] ?? 0) < 0.35) continue;
            $code = $s['code'] ?? '';
            // Try to resolve to real WordPress permalink
            $url = $site_url;
            if ($code) {
                $url = self::find_product_url($code, $site_url);
            }
            $results[] = [
                'content'      => ($s['nameEn'] ?? '') . ': ' . ($s['descriptionCn'] ?? ''),
                'source_url'   => $url,
                'source_title' => ($s['nameEn'] ?? '') . ' (' . $code . ')',
                'source_type'  => 'product',
                'score'        => $s['score'] ?? 0,
            ];
        }
        return $results;
    }

    /**
     * Semantic product search over products.json embeddings.
     *
     * Wraps LISUN_Online_Chat_Product_Embedding and maps its matches into the
     * same unified result shape as search_products_json() (source_type "product",
     * title "nameEn (CODE)", constructed product URL), so the downstream dedup
     * merges semantic and keyword hits for the same product.
     */
    private static function search_products_semantic($query, $top_k) {
        $matches = LISUN_Online_Chat_Product_Embedding::search_semantic_products($query, $top_k);
        $results = [];
        $site_url = get_site_url();

        foreach ($matches as $m) {
            if (($m['score'] ?? 0) < 0.35) continue;
            $code = $m['code'] ?? '';
            $url = $code ? self::find_product_url($code, $site_url) : $site_url;
            $results[] = [
                'content'      => $m['content'] ?? '',
                'source_url'   => $url,
                'source_title' => ($m['name_en'] ?? '') . ($code ? ' (' . $code . ')' : ''),
                'source_type'  => 'product',
                'score'        => $m['score'] ?? 0,
            ];
        }
        return $results;
    }

    /**
     * Search sales scripts (pre-sale / after-sale talk scripts).
     *
     * Uses FULLTEXT on question+answer, with keyword boost for
     * exact trigger_keyword matches.
     *
     * @param string $query  User query
     * @param int    $top_k  Max results to return
     * @return array Array of ['content', 'source_url', 'source_title', 'source_type', 'score']
     */

    /**
     * Resolve a product model code to its real WordPress permalink.
     */
    public static function exact_product_url($code) {
        static $urls = [];
        if (!function_exists('get_posts') || !$code) return '';
        if (!isset($urls[$code])) {
            $ids = get_posts(['post_type'=>'products', 'post_status'=>'publish', 'fields'=>'ids',
                'posts_per_page'=>1, 'meta_key'=>'product-no', 'meta_value'=>$code]);
            $urls[$code] = $ids ? (string) get_permalink($ids[0]) : '';
        }
        return $urls[$code];
    }

    /**
     * Render the product page's specification tables with colspan/rowspan
     * expanded. searchText is produced by collapsing HTML cells to plain text,
     * which turns a 4-model table with two merged voltage cells into an
     * ambiguous list ("20kV 30kV"). The hosted HTML carries the actual column
     * structure, so resolve it here instead of asking the answer model to guess.
     */
    public static function exact_product_tables($code) {
        static $cache = [];
        if (!function_exists('get_posts') || !class_exists('DOMDocument')) return '';
        if (array_key_exists($code, $cache)) return $cache[$code];
        $posts = get_posts(['post_type'=>'products', 'post_status'=>'publish', 'posts_per_page'=>1,
            'meta_key'=>'product-no', 'meta_value'=>$code]);
        if (!$posts) return $cache[$code] = '';
        $html = (string) ($posts[0]->post_content ?? '');
        if (function_exists('apply_filters')) $html = (string) apply_filters('the_content', $html);
        $cache[$code] = self::expand_spec_tables($html);
        return $cache[$code];
    }

    private static function expand_spec_tables($html) {
        if (trim((string) $html) === '' || stripos($html, '<table') === false) return '';
        $old = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors(); libxml_use_internal_errors($old);
        if (!$loaded) return '';
        $xpath = new DOMXPath($doc);
        $tables = [];
        foreach ($xpath->query('//table') as $table) {
            $grid = [];
            $row_keys = [];
            $r = 0;
            foreach ($xpath->query('./tr|./thead/tr|./tbody/tr|./tfoot/tr', $table) as $tr) {
                $c = 0;
                foreach ($xpath->query('./th|./td', $tr) as $cell) {
                    while (isset($grid[$r][$c])) $c++;
                    $text = trim(preg_replace('/\s+/u', ' ', $cell->textContent));
                    $cs = max(1, min(30, (int) $cell->getAttribute('colspan')));
                    $rs = max(1, min(30, (int) $cell->getAttribute('rowspan')));
                    for ($ri = 0; $ri < $rs; $ri++) {
                        for ($ci = 0; $ci < $cs; $ci++) $grid[$r + $ri][$c + $ci] = $text;
                    }
                    $c += $cs;
                }
                if (!empty($grid[$r])) $row_keys[$r] = true;
                $r++;
            }
            if (count($grid) < 2) continue;
            $flat = implode(' ', array_map(static fn($vals) => implode(' ', $vals), $grid));
            if (stripos($flat, 'model') === false && strpos($flat, '型号') === false) continue;
            ksort($grid);
            foreach ($grid as &$vals) ksort($vals);
            unset($vals);
            $max = 0; foreach ($grid as $vals) $max = max($max, count($vals));
            if ($max < 2) continue;
            $lines = [];
            foreach ($grid as $ri => $vals) {
                if (!isset($row_keys[$ri])) continue;
                $row = [];
                for ($ci = 0; $ci < $max; $ci++) $row[] = trim((string) ($vals[$ci] ?? ''));
                $lines[] = implode(' | ', $row);
            }
            if ($lines) $tables[] = implode("\n", $lines);
        }
        return $tables ? "<expanded_source_tables>\n" . implode("\n\n", $tables) . "\n</expanded_source_tables>" : '';
    }

    private static function find_product_url($code, $site_url) {
        $exact = self::exact_product_url($code);
        if ($exact) return $exact;
        // First try: search by post title or content containing the model code
        $posts = get_posts([
            'post_type'      => 'products',
            'posts_per_page' => 1,
            's'              => $code,
            'post_status'    => 'publish',
        ]);
        if (!empty($posts)) {
            $url = get_permalink($posts[0]);
            if ($url) return $url;
        }

        // Fallback: search by post_name (slug) containing model code
        $posts = get_posts([
            'post_type'      => 'products',
            'posts_per_page' => 1,
            'post_status'    => 'publish',
            'meta_query'     => [[
                'key'     => '_product_code',
                'value'   => $code,
                'compare' => 'LIKE',
            ]],
        ]);
        if (!empty($posts)) {
            $url = get_permalink($posts[0]);
            if ($url) return $url;
        }

        // Last resort: guess URL from products.json data pattern
        return $site_url . '/product/' . strtolower($code) . '/';
    }

    /**
     * Fetch parent document for a product_child match.
     * When a child chunk (individual field) matches a search,
     * we resolve to the parent (complete product data) for full context.
     */
    private static function fetch_parent($url) {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT content, source_url, source_title FROM {$table}
             WHERE source_url = %s AND source_type = 'product_parent' AND is_active = 1 LIMIT 1",
            $url
        ), ARRAY_A);
        return $row ?: null;
    }

    public static function search_sales_scripts($query, $top_k = 3) {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';

        // Check table existence
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if (!$exists) return [];

        // 1. Try FULLTEXT search
        $results = self::sales_scripts_fulltext($query, $table, $top_k);

        // 2. Fallback to LIKE search
        if (empty($results)) {
            $results = self::sales_scripts_like($query, $table, $top_k);
        }

        // 3. Boost scores for trigger keyword matches
        $results = self::boost_by_keywords($results, $query);

        return $results;
    }

    /**
     * FULLTEXT search on sales scripts table.
     */
    private static function sales_scripts_fulltext($query, $table, $top_k) {
        global $wpdb;

        $words = preg_split('/[^a-zA-Z0-9_\x{4e00}-\x{9fff}\x{3400}-\x{4dbf}]+/u', $query);
        $words = array_filter($words, function($w) { return mb_strlen($w) >= 2; });

        if (empty($words)) return [];

        $terms = array_map(function($w) { return '+' . $w . '*'; }, $words);
        $match_against = implode(' ', $terms);

        $prev = $wpdb->suppress_errors(true);

        $sql = $wpdb->prepare(
            "SELECT id, question, answer, trigger_keywords, category,
                    MATCH(question, answer) AGAINST(%s IN BOOLEAN MODE) AS relevance
             FROM {$table}
             WHERE is_active = 1
               AND MATCH(question, answer) AGAINST(%s IN BOOLEAN MODE)
             ORDER BY relevance DESC
             LIMIT %d",
            $match_against, $match_against, $top_k
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        $wpdb->suppress_errors($prev);

        if (!is_array($rows)) return [];

        $results = [];
        $K = 15.0; // saturation constant (same as knowledge-chunk fulltext)
        foreach ($rows as $row) {
            $rel   = (float) ($row['relevance'] ?? 0);
            $score = $rel / ($rel + $K);
            if ($score < 0.20) continue;
            $results[] = [
                'content'      => $row['answer'],
                'source_url'   => '',
                'source_title' => ($row['category'] === 'presale' ? '[售前] ' : '[售后] ') . $row['question'],
                'source_type'  => 'sales_script',
                'score'        => round($score, 3),
                '_id'          => (int) $row['id'],
                '_keywords'    => $row['trigger_keywords'] ?? '',
            ];
        }

        return $results;
    }

    /**
     * LIKE fallback search for sales scripts.
     */
    private static function sales_scripts_like($query, $table, $top_k) {
        global $wpdb;

        $words = preg_split('/[^a-zA-Z0-9_\x{4e00}-\x{9fff}\x{3400}-\x{4dbf}]+/u', $query);
        $words = array_filter($words, function($w) { return mb_strlen($w) >= 2; });

        if (empty($words)) return [];

        $conditions = [];
        $params = [];
        foreach ($words as $w) {
            $conditions[] = '(question LIKE %s OR answer LIKE %s OR trigger_keywords LIKE %s)';
            $like = '%' . $wpdb->esc_like($w) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }
        $where = implode(' AND ', $conditions);
        $params[] = $top_k;

        $prev = $wpdb->suppress_errors(true);
        $sql = $wpdb->prepare(
            "SELECT id, question, answer, trigger_keywords, category
             FROM {$table}
             WHERE is_active = 1 AND ({$where})
             LIMIT %d",
            $params
        );

        $rows = $wpdb->get_results($sql, ARRAY_A);
        $wpdb->suppress_errors($prev);
        if (!is_array($rows)) return [];

        $results = [];
        foreach ($rows as $row) {
            $results[] = [
                'content'      => $row['answer'],
                'source_url'   => '',
                'source_title' => ($row['category'] === 'presale' ? '[售前] ' : '[售后] ') . $row['question'],
                'source_type'  => 'sales_script',
                'score'        => 0.45,
                '_id'          => (int) $row['id'],
                '_keywords'    => $row['trigger_keywords'] ?? '',
            ];
        }
        return $results;
    }

    /**
     * Boost scores for results whose trigger_keywords match the query.
     */
    private static function boost_by_keywords($results, $query) {
        if (empty($results)) return $results;

        $query_lower = mb_strtolower($query);

        foreach ($results as &$r) {
            $keywords = $r['_keywords'] ?? '';
            if (empty($keywords)) continue;

            $kw_list = array_map('trim', explode(',', $keywords));
            $matched = 0;
            foreach ($kw_list as $kw) {
                if (!empty($kw) && mb_stripos($query_lower, mb_strtolower($kw)) !== false) {
                    $matched++;
                }
            }

            if ($matched > 0) {
                // Boost: +0.2 per matched keyword, capped at 0.95
                $boost = min(0.2 * $matched, 0.5);
                $r['score'] = round(min($r['score'] + $boost, 0.95), 3);
            }
        }
        unset($r);

        // Remove internal fields before returning
        foreach ($results as &$r) {
            unset($r['_id'], $r['_keywords']);
        }
        unset($r);

        return $results;
    }

    /**
     * Build a context string for the AI system prompt from search results.
     *
     * @param array $results Search results from self::search()
     * @return string Context text with source annotations
     */
    public static function build_context($results) {
        if (empty($results)) return '';

        $parts = [];
        foreach ($results as $r) {
            $url   = $r['source_url'] ?? '';
            $title = $r['source_title'] ?? '';
            $content = $r['content'] ?? '';
            $type = $r['source_type'] ?? '';

            // Parent documents: give full content (they're structured, ~1500 chars)
            // Other results: truncate to ~300 chars
            if ($type === 'product_parent') {
                $short = $content; // full structured data
            } else {
                $short = mb_substr($content, 0, 300);
                if (mb_strlen($content) > 300) $short .= '...';
            }

            $parts[] = "<source url=\"{$url}\" title=\"{$title}\">\n{$short}\n</source>";
        }

        return "<knowledge_context>\n" . implode("\n", $parts) . "\n</knowledge_context>";
    }

    /**
     * Count knowledge base entries.
     *
     * @return int
     */
    public static function get_knowledge_count() {
        global $wpdb;
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}lisun_knowledge_chunks WHERE is_active = 1"
        );
    }
}
