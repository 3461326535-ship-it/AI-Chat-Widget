<?php
require_once __DIR__ . '/class-model-tokens.php';
require_once __DIR__ . '/class-conversation.php';

class LISUN_Online_Chat_Engine {
    private static $products = [];
    private static $product_index = [];
    private static $loaded = false;

    /** @var array Conversation history snapshot, set by generate_response() for use by build_system_prompt() */
    private static $current_history = [];
    /** @var array Profile snapshot, set by generate_response() for use by stage analyzer */
    private static $current_profile = [];
    /** @var string Dominant product category of this turn's retrieval, set by generate_response() */
    private static $current_category = '';

    public static function init() {
        // Lazy-load: products are loaded on-demand via load_products(), not on every init
    }

    public static function load_products() {
        if (self::$loaded) return;

        // Try transient cache first (5 min TTL) — avoids file I/O + JSON parse on every chat request
        $cache = get_transient('lisun_products_cache');
        if ($cache && is_array($cache) && isset($cache['products'], $cache['index'])) {
            self::$products = $cache['products'];
            self::$product_index = $cache['index'];
            self::$loaded = true;
            return;
        }

        $path = LISUN_ONLINE_CHAT_DIR . 'data/products.json';
        if (!file_exists($path)) return;
        $data = json_decode(file_get_contents($path), true);
        if (!$data || !is_array($data)) return;
        self::$products = $data;
        self::$loaded = true;
        foreach ($data as $i => $p) {
            $code = strtoupper(trim($p['code'] ?? ''));
            if ($code && !isset(self::$product_index[$code])) {
                self::$product_index[$code] = $i;
            }
        }

        // Cache for 5 minutes
        set_transient('lisun_products_cache', [
            'products' => self::$products,
            'index'    => self::$product_index,
        ], 300);
    }

    public static function get_product_count() {
        self::load_products();
        return count(self::$products);
    }

    /**
     * Public accessor for the loaded product catalogue.
     *
     * RAG needs the raw catalogue (to match declared standards) but
     * $products is private and load_products() returns void.
     *
     * @return array<int,array>
     */
    public static function get_all_products() {
        self::load_products();
        return self::$products;
    }

    /** The configured pre-sale persona/prompt, with agent placeholders filled. */
    public static function system_prompt_for($consult_type = 'pre_sale') {
        return self::get_system_prompt($consult_type);
    }

    /**
     * Full record for one exact catalogue code. Used by the pre-sale tool loop;
     * only public catalogue fields and the product page link are returned.
     */
    public static function tool_product_details($code, $limit = 18000) {
        self::load_products();
        $key = strtoupper(trim((string) $code));
        if ($key === '' || !isset(self::$product_index[$key])) return null;
        $p = self::$products[self::$product_index[$key]];
        $url = method_exists('LISUN_Online_Chat_RAG', 'exact_product_url')
            ? LISUN_Online_Chat_RAG::exact_product_url($p['code']) : '';
        return [
            'code' => (string) ($p['code'] ?? ''),
            'nameEn' => (string) ($p['nameEn'] ?? ''),
            'categoryName' => (string) ($p['categoryName'] ?? ''),
            'url' => (string) $url,
            'record' => self::product_record_text($p, $limit),
        ];
    }

    /**
     * Apply the same post-generation safety used by the normal pre-sale path to
     * a final answer produced from tool results.
     */
    public static function guard_tool_answer($answer, $context, $query) {
        $answer = LISUN_Chat_Reply::without_contact_promises((string) $answer);
        $unverified = self::find_unverified_models($answer, (string) $context);
        if ($unverified) {
            return ['response' => self::sanitise_unverified_models($answer, $unverified, $query), 'rejected' => true, 'invalid_models' => $unverified];
        }
        return ['response' => self::requested_format($answer, $query, (string) $context), 'rejected' => false];
    }

    public static function search_products($query, $top_k = 5) {
        self::load_products();
        $top_k = (int) get_option('lisun_online_search_top_k', 5);
        if (empty(self::$products)) return [];
        $query_lower = strtolower($query);
        $query_tokens = self::remove_stopwords(self::tokenize($query_lower));
        // Normalize separators so "photo 200" matches model code "PHOTO-200"
        $query_norm = preg_replace('/[^a-z0-9]+/', '', $query_lower);
        $code_matches = [];
        foreach (self::$product_index as $code => $idx) {
            $code_norm = preg_replace('/[^a-z0-9]+/', '', strtolower($code));
            if ($code_norm !== '' && strpos($query_norm, $code_norm) !== false) {
                $code_matches[] = ['idx' => $idx, 'score' => 1.0];
            }
        }
        if (count($code_matches) >= 2) {
            $results = [];
            foreach (array_slice($code_matches, 0, $top_k) as $m) {
                $results[] = self::$products[$m['idx']] + ['score' => 1.0];
            }
            return $results;
        }
        // IDF weighting: rare, specific terms (e.g. "ppfd") must outweigh
        // generic terms (e.g. "tester") that show up in dozens of products.
        // Otherwise "ppfd tester" returns a wall of generic "— Tester" products
        // (all tied at 0.5) and buries the actual PPFD meters.
        $idf = self::compute_idf($query_tokens);
        $idf_sum = array_sum($idf);

        $scored = [];
        foreach (self::$products as $i => $product) {
            // Two distinct search surfaces: the product's identity (name + model
            // code) is a strong match; the description body (searchText) is a weak
            // match scaled by how often the term appears. A name hit always beats a
            // body hit, so "the word IS the product" outranks "the word is mentioned
            // in passing" (e.g. a ballast that references a spectroradiometer).
            $name_tokens = self::tokenize(strtolower(($product['nameEn'] ?? '') . ' ' . ($product['code'] ?? '')));
            $body_tokens = self::tokenize(strtolower($product['searchText'] ?? ''));

            if (empty($query_tokens)) {
                $score = 0;
            } else {
                $weight = 0.0;
                foreach ($query_tokens as $qt) {
                    $strength = 0.0;

                    foreach ($name_tokens as $pt) {
                        if ($pt === $qt)            { $strength = 1.0;  break; }
                        if (strpos($pt, $qt) === 0) { $strength = 0.85; break; }
                    }

                    if ($strength === 0.0) {
                        $count = 0.0;
                        foreach ($body_tokens as $pt) {
                            if ($pt === $qt)                { $count += 1.0; }
                            elseif (strpos($pt, $qt) === 0) { $count += 0.6; }
                        }
                        if ($count > 0) {
                            // presence + mild frequency credit, capped below a name match
                            $strength = min(0.6 + 0.05 * $count, 0.85);
                        }
                    }

                    $weight += $strength * $idf[$qt];
                }
                $score = $idf_sum > 0 ? $weight / $idf_sum : 0;
            }
            if ($score > 0.35) $scored[] = ['idx' => $i, 'score' => $score];
        }
        usort($scored, function($a, $b) { return $b['score'] <=> $a['score']; });
        $results = []; $seen = [];
        foreach ($code_matches as $m) { $results[] = self::$products[$m['idx']] + ['score' => 1.0]; $seen[] = $m['idx']; }
        foreach ($scored as $s) {
            if (in_array($s['idx'], $seen)) continue;
            $results[] = self::$products[$s['idx']] + ['score' => $s['score']];
            $seen[] = $s['idx'];
            if (count($results) >= $top_k) break;
        }
        return array_slice($results, 0, $top_k);
    }

    /**
     * Inverse-document-frequency weights for query tokens across the product
     * catalog. Rare, specific terms ("ppfd") get a high weight; generic terms
     * ("tester", "meter") get a low weight, so a product matching the specific
     * term outranks one matching only the generic term.
     *
     * @param array $query_tokens
     * @return array token => idf weight
     */
    private static function compute_idf(array $query_tokens) {
        $query_tokens = array_values(array_unique($query_tokens));
        $N = count(self::$products);
        $df = array_fill_keys($query_tokens, 0);

        foreach (self::$products as $product) {
            $search_text = strtolower(($product['searchText'] ?? $product['nameEn'] ?? '') . ' ' . ($product['code'] ?? ''));
            $unique_tokens = array_flip(self::tokenize($search_text));
            foreach ($query_tokens as $qt) {
                if (isset($unique_tokens[$qt])) $df[$qt]++;
            }
        }

        $idf = [];
        foreach ($query_tokens as $qt) {
            $idf[$qt] = $df[$qt] > 0
                ? log(($N + 1) / ($df[$qt] + 1)) + 1.0
                : 1.0;
        }
        return $idf;
    }

    private static function tokenize($text) {
        $raw = preg_split('/[^a-z0-9]+/', $text);
        return array_values(array_filter($raw, function($t) { return strlen($t) >= 3; }));
    }

    /**
     * Drop English stopwords from a query's token list so filler words like
     * "need"/"want"/"i" don't pollute product matching.
     */
    public static function remove_stopwords(array $words) {
        static $stopwords = [
            'i','me','my','we','us','our','you','your','he','she','it','they','them',
            'a','an','the','and','or','but','for','with','about','from','into','onto',
            'of','to','in','on','at','by','is','are','was','were','be','been','being',
            'do','does','did','have','has','had','can','could','would','should','may',
            'might','will','shall','need','needs','want','wants','please','help',
            'what','how','why','when','where','which','who','whom','this','that',
            'these','those','get','give','send','tell','show','know','let','make',
            'there','here','am','so','just','also','very','more','most','some','any','all',
            'ok','okay','thanks','thank','hello','hi','hey',
        ];
        $sw = array_flip($stopwords);
        return array_values(array_filter($words, function($w) use ($sw) {
            return !isset($sw[strtolower($w)]);
        }));
    }

    /**
     * Sentences the upload UI substitutes when a file is sent with no text.
     *
     * Keep in sync with assets/js/lisun-upload.js. They are placeholders, not
     * customer questions, so they must never be used as a retrieval query.
     */
    const IMAGE_PLACEHOLDER_QUERIES = [
        'please look at this image.',
        'please look at this image',
        'please look at this document.',
        'please look at the attached image.',
        'please look at the attached file.',
    ];

    /**
     * Is this the frontend's "file only, no text" placeholder?
     *
     * 前端发图时的真实形态（assets/js/lisun-upload.js:172）是：
     *   ns.call(inp, msg + '\n\n[Image](' + d.url + ')')
     * 也就是占位句后面**会追加一条附件标记**。所以必须先把这个标记剥掉，
     * 否则整句比较、以及按 `---` 拆段都不会命中，占位句被当成真实问题
     * 送去文本检索 —— 这正是要拦的情况。
     *
     * @param string $message
     * @return bool
     */
    public static function is_image_placeholder_query($message) {
        $raw = trim((string) $message);
        if ($raw === '') return false;

        // 剥掉附件标记：[Image](url) / [Document](url) / [File](url)
        $stripped = preg_replace('/\[(?:Image|Document|File)\]\([^)\s]*\)/iu', ' ', $raw);
        $hadAttachment = ($stripped !== $raw);

        // 归一化空白后再比较（换行、连续空格都不影响判断）
        $msg = strtolower(trim(preg_replace('/\s+/u', ' ', (string) $stripped)));

        // 只有附件标记、没有文字 —— 同样是"只发了文件"
        if ($msg === '') return $hadAttachment;

        if (in_array($msg, self::IMAGE_PLACEHOLDER_QUERIES, true)) return true;

        // 快速消息合并会把多条拼成 "x\n---\ny"，逐段判断
        $parts = preg_split('/\s*-{3,}\s*/', $msg);
        if (!is_array($parts) || count($parts) < 2) return false;
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') continue;
            if (!in_array($part, self::IMAGE_PLACEHOLDER_QUERIES, true)) return false;
        }
        return true;
    }

    public static function is_profile_response($message) {
        $patterns = [
            '/my\s+name\s+is/i', '/this\s+is\s+[A-Z]/i', '/company\s+(?:is|name)\s/i',
            '/I\s+(?:am|work)\s+(?:from|at|for)\s/i', '/email\s+(?:is|:)\s/i',
            '/phone\s+(?:is|:)\s/i', '/you\s+can\s+(?:reach|contact|email|call)\s+me/i',
            '/I\'?m\s+(?:looking\s+)?for\s+(?:a\s+)?(?:price|quote|quotation|cost)/i',
            '/can\s+you\s+(?:send|give|provide|offer)\s+(?:me\s+)?(?:a\s+)?(?:price|quote)/i',
            '/how\s+much\s+(?:does|is|are|would)/i',
        ];
        foreach ($patterns as $pat) { if (preg_match($pat, $message)) return true; }
        return false;
    }

    /**
     * Check if a message is too generic/trivial to warrant RAG search.
     * Messages like "hi", "yes", "ok", "Pre-sales Inquiry" etc.
     * trigger useless searches and pollute the system prompt.
     *
     * Context-dependent queries like "more info" are NOT blocked here —
     * they're only trivial when there's no prior conversation substance.
     */
    public static function is_trivial_query($message, $history = []) {
        $msg = trim($message);

        // Very short messages (<= 3 chars with no context)
        if (mb_strlen($msg) <= 3) {
            // Allow if history has substance (products/standards discussed)
            if (!empty($history) && self::history_has_substance($history)) return false;
            return true;
        }

        // Greetings / acknowledgments — always trivial
        $always_trivial = [
            '/^(?:(?:hi|hello|hey)(?:\s+there)?|good\s*(?:morning|afternoon|evening)|how\s*are\s*you|welcome)[\s,!?~.]*$/iu',
            '/^(?:yes|no|ok|okay|yep|nope|thanks|thank\s+you|bye|goodbye)[\s,!?~.]*$/iu',
            '/^(pre[\s-]*sale|after[\s-]*sale|pre[\s-]*sales|after[\s-]*sales)\s*(inquiry|support|help|question)?$/i',
            '/^(what\s*is\s*this|who\s*are\s*you|what\s*do\s*you\s*do)[\s,!?~.]*$/iu',
        ];
        foreach ($always_trivial as $pat) {
            if (preg_match($pat, $msg)) return true;
        }

        // Context-dependent: "more info", "tell me more" etc.
        // Only skip RAG if history has no substance
        $context_dependent = [
            '/^(i\s*need\s*more\s*info|i\s*want\s*more\s*info|tell\s*me\s*more|more\s*details|more\s*info|details\s*please)[\s,!?~.]*$/i',
            '/^(what\s*else|anything\s*else|could\s*you\s*tell|can\s*you\s*tell)[\s,!?~.]*$/i',
        ];
        foreach ($context_dependent as $pat) {
            if (preg_match($pat, $msg)) {
                if (!empty($history) && self::history_has_substance($history)) return false;
                return true;
            }
        }

        return false;
    }

    /**
     * Check if conversation history contains meaningful technical content
     * (product models, standards, or technical terms) that would make
     * context-dependent queries like "more info" worth searching.
     */
    private static function history_has_substance($history) {
        $substance_patterns = [
            '/\b(MNTC|LSG|LSM|GDJS|LPCE|LSP|CHT|GDW|JL|PFS|ESD|UV)[-\s]?\w+/i',  // Product models
            '/\b(IEC|UL|EN|GB|BS|ISO|IEEE)\s*\d+/i',                                // Standards
            '/\b(touch current|insulation|ground|earth|leakage|withstand|hipot|safety test|lightning|surge|EMC|harmonics|flicker|luminaire|LED|ballast|driver|photometric|goniophotometer|integrating sphere|spectroradiometer|temperature|thermal|waterproof|aging|humidity)\b/i',
            '/\b(price|quote|quotation|cost|datasheet|specification|catalog|brochure|manual)\b/i',
        ];

        $combined = '';
        foreach ($history as $h) {
            $combined .= ($h['content'] ?? '') . ' ';
        }

        foreach ($substance_patterns as $pat) {
            if (preg_match($pat, $combined)) return true;
        }
        return false;
    }

    public static function generate_response($query, $history, $profile_context, $consult_type = '', $images = [], $documents = [], $profile = [], $stage_result = null, $manual_context_override = null) {
        // Store for use by build_system_prompt() → stage analyzer
        self::$current_history = $history;
        self::$current_profile = $profile;

        $is_profile = self::is_profile_response($query);
        $is_trivial = self::is_trivial_query($query, $history);
        // The upload UI substitutes a placeholder sentence when the customer
        // sends an image without any text (see assets/js/lisun-upload.js).
        // Running retrieval on that sentence is meaningless — it returned an
        // "Uniform Light Source Integrating Sphere" for a BS 1363 gauge photo —
        // so treat it as "no query text" and let the image itself carry the turn.
        $is_image_placeholder = self::is_image_placeholder_query($query);
        $route = $stage_result['route'] ?? '';
        $use_rag = !$is_profile && !$is_trivial && !$is_image_placeholder;
        // The pre-sale planner may resolve a follow-up ("its size", "that
        // model", "the one you recommended") from the conversation. Use that
        // standalone query for retrieval while the customer's literal message
        // stays untouched for the reply and history.
        $retrieval_query = (string) $query;
        if ($consult_type === 'pre_sale' && is_array($stage_result) && !empty($stage_result['search_query'])) {
            $candidate = trim(preg_replace('/\s+/u', ' ', (string) $stage_result['search_query']));
            if ($candidate !== '' && mb_strlen($candidate) <= 600) $retrieval_query = $candidate;
        }

        // After-sales with a verified PI: answers must come from the purchased
        // product's manual, not from the presale catalogue / cases corpus.
        $as_verified = ($consult_type === 'after_sale' && class_exists('LISUN_Online_Chat_After_Sale')
            && LISUN_Online_Chat_After_Sale::is_verified($profile));
        if ($route === 'conversation' || $as_verified) $use_rag = false;
        elseif ($route && !$is_image_placeholder) $use_rag = true;

        [$exact, $unknown] = $consult_type === 'after_sale' ? [[], []] : self::requested_products($retrieval_query);
        if ($unknown) {
            return ['response'=>self::sanitise_unverified_models('', $unknown, $query), 'source'=>'catalogue', 'sources'=>[]];
        }
        if ($exact) $use_rag = true;
        $sources = []; $context = '';

        // RAG: search knowledge base + products (skip for trivial/profile queries)
        if ($use_rag) {
            $rag_results = LISUN_Chat_Tools::read('search_knowledge', static fn() => LISUN_Online_Chat_RAG::search($retrieval_query))['data'] ?? [];
            if (!empty($rag_results) && $rag_results[0]['score'] >= 0.35) {
                $context = LISUN_Online_Chat_RAG::build_context($rag_results);
                // Map RAG results to sources for API response
                $sources = [];
                foreach ($rag_results as $r) {
                    $title = $r['source_title'] ?? '';
                    // Pre-extract model code for later source filtering
                    $code = '';
                    if (preg_match('/\b([A-Z]{2,6}[- ]?\w[\w-]*\d\w*)\b/', $title, $m)) {
                        $code = $m[1];
                    }
                    $sources[] = [
                        'nameEn'       => $title,
                        'code'         => $code,
                        'categoryName' => self::category_of_code($code) ?: ($r['source_type'] ?? ''),
                        'score'        => $r['score'] ?? 0,
                        'url'          => $r['source_url'] ?? '',
                    ];
                }
            } else {
                // Fallback: product-only search from products.json
                $sources = LISUN_Chat_Tools::read('search_products', static fn() => self::search_products($retrieval_query))['data'] ?? [];
                if (!empty($sources) && $sources[0]['score'] >= 0.4) {
                    $ctx_parts = [];
                    foreach ($sources as $s) {
                        $ctx_parts[] = "<product>\nModel: {$s['code']}\nName: {$s['nameEn']}\nCategory: {$s['categoryName']}\nDescription: {$s['descriptionCn']}\n</product>";
                    }
                    $context = "<context>\n" . implode("\n", $ctx_parts) . "\n</context>\n\n";
                }
            }
        }

        $identity = '';
        foreach (array_slice($exact, 0, 5) as $product) {
            $code = $product['code'];
            $url = method_exists('LISUN_Online_Chat_RAG', 'exact_product_url')
                ? LISUN_Online_Chat_RAG::exact_product_url($code) : '';
            $identity .= "\nModel: {$code}. Official name: {$product['nameEn']}. Product page: " . ($url ?: 'unverified')
                . "\n" . self::product_record_text($product) . "\n";
            array_unshift($sources, ['code'=>$code, 'nameEn'=>$product['nameEn'], 'url'=>$url, 'score'=>1]);
        }
        if ($identity !== '') $context = "<exact_products>{$identity}</exact_products>\n" . $context;
        $has_catalogue_records = ($identity !== '');

        // The keyword product index ranks against the full searchText, but RAG
        // used to give the model only a 600-character description. Inject the
        // records actually retrieved so tables and model-specific columns reach
        // the answer model. Exact records above already carry their full text.
        if ($use_rag && $consult_type !== 'after_sale') {
            $catalogue_hits = LISUN_Chat_Tools::read('search_products', static fn() => self::search_products($retrieval_query))['data'] ?? [];
            $records = [];
            $seen = [];
            foreach ($exact as $product) $seen[strtoupper((string) ($product['code'] ?? ''))] = true;
            foreach (array_slice($catalogue_hits, 0, 5) as $hit) {
                $code = trim((string) ($hit['code'] ?? ''));
                if ($code === '' || isset($seen[strtoupper($code)])) continue;
                if (($hit['score'] ?? 0) < 0.35) continue;
                $seen[strtoupper($code)] = true;
                $url = method_exists('LISUN_Online_Chat_RAG', 'exact_product_url')
                    ? (LISUN_Online_Chat_RAG::exact_product_url($code) ?: 'unverified') : 'unverified';
                $records[] = "<product_record>\nModel: {$code}\nName: " . ($hit['nameEn'] ?? '') . "\n"
                    . "Source: {$url}\n"
                    . self::product_record_text($hit) . "\n</product_record>";
                $sources[] = ['code'=>$code, 'nameEn'=>$hit['nameEn'] ?? '', 'categoryName'=>$hit['categoryName'] ?? '',
                    'score'=>$hit['score'] ?? 0, 'url'=>$url];
            }
            if ($records) {
                $context = "<catalogue_records>\n" . implode("\n", $records) . "\n</catalogue_records>\n\n" . $context;
                $has_catalogue_records = true;
            }
        }

        // After-sales manual excerpts — only from manuals of products on the
        // verified order (see LISUN_Online_Chat_After_Sale::manual_context).
        if ($as_verified) {
            // The after-sales entry gate already fetched/checked this manual
            // context. Reuse that exact result instead of querying the index a
            // second time (it could be rebuilding and return nothing now).
            $as_manual = is_array($manual_context_override)
                ? $manual_context_override
                : LISUN_Online_Chat_After_Sale::manual_context($profile, $query, $history);
            if (!empty($as_manual['context'])) {
                $context = $as_manual['context'] . $context;
            }
            if (!empty($as_manual['sources'])) {
                $sources = $as_manual['sources'];
            }
        }

        // Image embedding search: when user uploads a product image,
        // find matching products from our catalog.
        //
        // This context claims the products "matched the uploaded image", so it
        // may only be added when an image embedding actually produced a match.
        // On 2026-12-10 demo1 had 607 image rows and zero vectors, the code
        // fell back to "the three most recently updated products", normalised
        // their constant score to 1.000 and told the model those were the
        // matches — the bot then answered a BS 1363 gauge photo with
        // GNGPL-SB1889C (UL 498 Figure 100.1 test blades).
        $img_matches = [];
        // What identified the product, so the reply can say why it believes it.
        $img_evidence = '';
        // Keep the image for the vision provider; global matches are not order-scoped.
        if (!$as_verified && !empty($images)) {
            $img_embed_result = LISUN_Online_Chat_Image_Embedding::match_user_image($images[0], 3);
            $img_matches = $img_embed_result['matches'] ?? [];

            // Fallback: read the printed figure numbers (Figure 5, Figure 12 ...)
            // off the photo and match them against each product's spec table.
            // This is how a photo of the GNGPL-BS1363 gauge set is recognised:
            // the picture carries the captions, and they are the product's
            // fingerprint (11/12 coverage against a 0.25 runner-up).
            if (empty($img_matches) && class_exists('LISUN_Online_Chat_Image_Figure_Match')
                && get_option('lisun_online_image_figure_match', '1') === '1') {
                $fig = LISUN_Online_Chat_Image_Figure_Match::identify_from_image($images[0]);
                if (!empty($fig['matches'])) {
                    $top = $fig['matches'][0];
                    $img_matches = [[
                        'code'         => $top['code'],
                        'name'         => $top['name'],
                        'nameEn'       => $top['name'],
                        'categoryName' => $top['category'],
                        'descriptionCn'=> '',
                        'score'        => $top['score'],
                        'match_type'   => 'figure',
                    ]];
                    $img_evidence = 'printed captions ' . implode(', ', array_map(
                        function ($f) { return 'Figure ' . $f; },
                        (array) ($top['matched_figures'] ?? [])
                    ));
                } else {
                    error_log('[lisun online chat] Image figure match: no product (' . ($fig['reason'] ?? '?')
                        . ', figures=' . implode('/', (array) ($fig['figures'] ?? [])) . ')');
                }
            }

            if (!empty($img_matches)) {
                $img_ctx_parts = [];
                $img_sources = [];
                foreach ($img_matches as $m) {
                    $img_ctx_parts[] = "<product image_match=\"{$m['score']}\">\n"
                        . "Model: {$m['code']}\n"
                        . "Name: " . ($m['nameEn'] ?? $m['name'] ?? '') . "\n"
                        . "Category: " . ($m['categoryName'] ?? '') . "\n"
                        . "Description: " . ($m['descriptionCn'] ?? '') . "\n"
                        . "</product>";
                    $img_sources[] = [
                        'nameEn'       => $m['nameEn'] ?? $m['name'] ?? '',
                        'code'         => $m['code'],
                        'categoryName' => $m['categoryName'] ?? '',
                        'score'        => $m['score'],
                        'url'          => $m['image_url'] ?? '',
                    ];
                }

                // Prepend image-matched products to context (higher priority than text RAG)
                $img_context = "<context type=\"image_match\">\n"
                    . "<!-- Products matching the image the customer just uploaded. ";
                if ($img_evidence !== '') {
                    $img_context .= "Identified because the image carries these printed captions: "
                        . $img_evidence . '. ';
                } else {
                    $img_context .= "The image_match value is a photo-similarity score, not a confirmation. ";
                }
                $img_context .= "-->\n"
                    . implode("\n", $img_ctx_parts) . "\n"
                    . "</context>\n\n";
                $context = $img_context . $context;

                // Prepend image-matched sources (shown to admin in lead email)
                $sources = array_merge($img_sources, $sources);
                error_log('[lisun online chat] Image match: ' . count($img_matches)
                    . ' products (' . ($img_evidence !== '' ? 'figure captions' : 'embedding') . ')');
            } else {
                error_log('[lisun online chat] Image embedding: no usable match for uploaded image ('
                    . ($img_embed_result['reason'] ?? 'unknown') . ')');
            }
        }

        // Document context: extracted text from uploaded documents (highest priority)
        if (!empty($documents)) {
            $doc_parts = [];
            foreach ($documents as $doc) {
                $filename = $doc['filename'] ?? 'document';
                $text = $doc['text'] ?? '';
                $mime = $doc['mime'] ?? '';
                if (!empty(trim($text))) {
                    $doc_parts[] = "<document filename=\"" . esc_attr($filename) . "\" mime=\"" . esc_attr($mime) . "\">\n{$text}\n</document>";
                }
            }
            if (!empty($doc_parts)) {
                $document_context = "<context type=\"documents\">\n"
                    . "<!-- CRITICAL: The user uploaded the following document(s). "
                    . "READ the document contents carefully. "
                    . "If it is a purchase order, RFQ, spec sheet, or technical document, "
                    . "extract ALL line items, model numbers, quantities, parameters, and requirements. "
                    . "Respond to what the document ACTUALLY contains — do NOT give generic templates "
                    . "or ask the user to repeat information that is clearly in the document. "
                    . "If the text appears garbled or incomplete, tell the user the document "
                    . "could not be fully read and ask them to describe key requirements directly. -->\n"
                    . implode("\n\n", $doc_parts) . "\n"
                    . "</context>\n\n";
                // Prepend document context (highest priority — above image matches and RAG)
                $context = $document_context . $context;
                error_log('[lisun online chat] Document context built from ' . count($doc_parts) . ' document(s)');
            }
        }

        // Determine this turn's dominant catalogue category so the system prompt
        // can ask the right selection questions instead of generic ones.
        self::$current_category = self::dominant_category($sources, $query);

        // Build system prompt (includes product context + profile context)
        $system_prompt = self::build_system_prompt($context, $profile_context, $is_profile, $consult_type, $route);
        if ($route || ($as_verified && LISUN_Chat_Orchestrator::mode('after_sale') === 'active')) {
            $system_prompt .= "\n\n" . LISUN_Chat_Orchestrator::reply_policy();
        }
        if ($as_verified) {
            $system_prompt .= "\n\n" . LISUN_Online_Chat_After_Sale::prompt_block($profile);
        }
        // Inject stage-aware instruction (three-stage state machine + follow-up quota)
        if ($stage_result && is_array($stage_result) && !empty($stage_result['stage'])) {
            // One controller for question quantity, one source for question content.
            // The generic stage queue formerly appended "Ask ONE question: what
            // products do you need to test?" *after* the category-specific
            // selection block, overriding chamber dimensions/range in practice.
            $stage_instruction = self::stage_instruction_for_category($stage_result, $context, $consult_type);
            if (!empty($stage_instruction)) {
                $system_prompt .= "\n\n" . $stage_instruction;
            }
        }

        // Image turns have no retrieved product behind them, so the model has
        // nothing but pixels to go on. It must not turn a visual guess into a
        // part number: on 2026-12-10 a BS 1363 gauge photo came back as
        // "GNGPL-SB1889C ... UL 498 Figure 188.1" — a real SKU for a different
        // product, with a figure number that does not exist anywhere.
        if (!empty($images) && empty($img_matches)) {
            $system_prompt .= "\n\nIMAGE RULE: the customer sent a picture and no catalogue product was "
                . "confidently identified from it. Describe only what is actually visible. "
                . "Do NOT state a model number, a figure/clause number, or a standard number that is not "
                . "presently given to you in the context above — guessing one makes the customer check a "
                . "wrong part. If you cannot identify the product, say so in one short sentence and ask "
                . "which test or product family they are looking at.";
        }

        // Build messages history (without system — each provider handles that separately)
        $messages = [];
        $recent = array_slice($history, -20);
        foreach ($recent as $msg) {
            $messages[] = [
                'role'    => $msg['role'] === 'assistant' ? 'assistant' : 'user',
                'content' => $msg['content'],
            ];
        }
        // /chat persists the current user message before loading history. Avoid
        // presenting that same message twice to the LLM; for a merged rapid
        // message, use the merged text as the last user turn instead.
        $last = count($messages) - 1;
        if ($last >= 0 && $messages[$last]['role'] === 'user') {
            $messages[$last]['content'] = $query;
        } else {
            $messages[] = ['role' => 'user', 'content' => $query];
        }

        // Multi-provider failover
        $failover = new LISUN_Online_Chat_LLM_Failover();

        if (!$failover->has_providers()) {
            return [
                'response' => LISUN_Chat_Reply::fallback(),
                'source'   => 'fallback',
                'sources'  => [],
            ];
        }

        if ($consult_type !== 'after_sale') {
            $system_prompt .= "\nFINAL RESPONSE RULES supersede sales stages and greetings. Respond in the customer's language. "
                . "For a direct question, answer only that question and stop. Respect brevity and format requests, including just a code or one sentence. "
                . "No introduction, selection questions, recommendation or sales pitch for such requests. Never assume contact details or promise delivery, quotations or follow-up.";
        } else {
            $system_prompt .= "\nFINAL RESPONSE RULES: respond in the same language as the customer's latest message. "
                . "Answer only what the customer asked, using the verified after-sales information above.";
        }
        $system_prompt .= "\nYou cannot change contact or email settings. Never promise to stop follow-up or say a contact request has been recorded. For a standalone contact request simply say 'Understood, thank you.' in the customer's language. Do not restate the request. If a technical question accompanies a declined quote, answer the question directly.";
        if ($identity !== '') {
            $system_prompt .= "\nThese exact catalogue records supersede earlier replies and nearby models. Never substitute a different device. Use only the listed product page when asked for a link. If absent, say the link is unverified.";
        }
        if ($has_catalogue_records) {
            $system_prompt .= "\nUse the <exact_products> / <catalogue_records> above as the authoritative full product records. "
                . "A specification belongs only to the model whose header/column it sits under; verify the header before quoting a table value and never borrow a neighbouring model's number. "
                . "Describe only capabilities explicitly present in that model's record; a product name saying waterproof does not prove dustproof testing. "
                . "If the record for the exact model is absent, say it is unconfirmed rather than substituting another model. "
                . "IEC 60529 mapping: IP65 = IP6X dust protection plus IPX5 water jet; IP67 = IP6X dust protection plus IPX7 immersion. Never call IP65's dust requirement IP5X. "
                . "Do not infer that IP67 automatically proves IP65: IPX5 jet and IPX7 immersion are separate tests and both must be planned for a dual IP65/IP67 claim. "
                . "When a customer says quote/state a technical value, give the value; only price/quotation requests are limited by the pricing rule.";
        }
        if (preg_match('/[\x{4e00}-\x{9fff}]/u', $query) && !preg_match('/用英[文语]|in English/i', $query)) {
            $system_prompt .= "\n本轮请使用中文回答，保留型号和单位原文。";
        }
        $system_prompt .= "\nDo not answer previous turns again. Only address the latest request.";
        $result = LISUN_Chat_Timing::measure('generation', static fn() => $failover->generate($system_prompt, $messages, $images));

        if ($result === null) {
            // All providers failed
            return [
                'response' => LISUN_Chat_Reply::fallback(),
                'source'   => 'fallback',
                'sources'  => [],
            ];
        }

        // Post-generation model-number gate.
        // The prompt already whitelists retrieved model numbers, but a model can
        // still slip in a fabricated code. Business feedback showed customers were
        // quoted LSG-5060 / ZRS-3HN / D-UV-2 / XD-80X — none of which exist in the
        // 730-product catalogue. Rather than shipping a wrong part number, strip
        // any unrecognised code and fall back to a safe clarifying reply.
        //
        // "Unrecognised" now means absent from BOTH the website catalogue and the
        // ERP-only code list. Codes such as ESD61000-2C / LSP-3KVAS / EMI-9KC are
        // real parts that are intentionally not published on the website; rewriting
        // them into "suitable model" was the 2026-12-09 false-positive regression.
        $answer = LISUN_Chat_Reply::without_contact_promises($result['response']);
        $unverified = self::find_unverified_models($answer, $context);
        if ($unverified) {
            $answer = self::sanitise_unverified_models($answer, $unverified, $query);
            $sources = [];
        } elseif ($consult_type !== 'after_sale') {
            $answer = self::requested_format($answer, $query, $context);
        }

        return [
            'response' => $answer,
            'source'   => $result['source'],
            'sources'  => array_map(function($s) {
                return [
                    'code'         => $s['code'] ?? '',
                    'nameEn'       => $s['nameEn'] ?? '',
                    'nameCn'       => $s['nameCn'] ?? '',
                    'categoryName' => $s['categoryName'] ?? '',
                    'score'        => $s['score'] ?? 0,
                    'url'          => $s['url'] ?? '',
                ];
            }, $sources),
        ];
    }

    /**
     * Find model numbers in the reply that do not exist in the website catalogue.
     *
     * Ground truth is data/products.json (730 SKUs) — the products we actually
     * publish on the site. Codes that are not in it are treated as fabricated and
     * rewritten, which is what the business asked for after seeing invented codes
     * such as LSG-5060 / ZRS-3HN / D-UV-2 / XD-80X reach customers.
     *
     * NOTE (2026-12-09): an earlier revision also shipped a hand-written ERP code
     * allow-list. It was removed because those codes could not be verified from any
     * ERP export: the export in the repo only contains the same 100 codes as the
     * website catalogue. Recognising real ERP-only SKUs needs a real ERP code
     * export, not a guessed list. Until that exists, website-only is the truth.
     *
     * @param string $answer  Generated reply
     * @param string $context Retrieved context (kept for signature compatibility)
     * @return string[] Model codes that appear invented
     */
    private static function find_unverified_models($answer, $context = '') {
        $inAnswer = self::extract_model_numbers($answer);
        if (empty($inAnswer)) return [];

        $known = self::known_catalogue_codes();
        $cited = $context !== '' ? strtoupper((string) $context) : '';
        $erp = null;
        $bad = [];
        foreach ($inAnswer as $m) {
            if (isset($known[strtoupper($m)])) continue;
            // Punctuation-insensitive second pass: the model sometimes writes
            // "ESD-61000-2" for catalogue code "ESD61000-2". Both normalise to
            // the same key, so an existing product is never blocked on hyphenation.
            if (isset($known[self::normalise_code($m)])) continue;
            // A table in the retrieved catalogue record can legitimately name
            // sibling columns (e.g. GDJS-500) that are not standalone entries in
            // products.json. If the answer's exact token appears in the retrieved
            // evidence, it is grounded, not invented.
            if ($cited !== '' && preg_match('/(?<![A-Z0-9-])' . preg_quote(strtoupper($m), '/')
                . '(?![A-Z0-9-])/', $cited)) continue;

            // Real ERP SKU that is deliberately not published on the website:
            // recognise it, never rewrite it into "suitable model". Lazy-loaded so
            // replies that name no unknown code never pay for the file read.
            if ($erp === null) $erp = self::known_erp_codes();
            if (isset($erp[strtoupper($m)])) continue;
            if (isset($erp[self::normalise_code($m)])) continue;

            $bad[] = $m;
        }
        return $bad;
    }

    /**
     * Normalise a code for punctuation-insensitive comparison.
     *
     * @param string $code
     * @return string Upper-case, alphanumeric only
     */
    private static function normalise_code($code) {
        return LISUN_Online_Chat_Model_Tokens::normalise($code);
    }

    /**
     * All real product codes from products.json, upper-cased for lookup.
     *
     * Also includes codes embedded in product names ("Foo (LSG-1890B)") so a
     * code mentioned only inside a name still counts as real.
     *
     * @return array<string,bool>
     */
    private static function known_catalogue_codes() {
        static $codes = null;
        if ($codes !== null) return $codes;

        $codes = [];
        $products = self::get_all_products();
        foreach ((array) $products as $p) {
            $code = trim((string) ($p['code'] ?? ''));
            if ($code !== '') {
                $codes[strtoupper($code)] = true;
                $codes[self::normalise_code($code)] = true;

                // Composite SKUs such as "LPCE-2(LMS-9000CUV)" or "LSG-1890B/2"
                // are also valid when a customer or the model names one part.
                $parts = preg_split('/[()\[\]\/,;+]+/', $code);
                foreach ((array) $parts as $seg) {
                    $seg = trim($seg);
                    if (strlen($seg) < 4) continue;
                    $codes[strtoupper($seg)] = true;
                    $codes[self::normalise_code($seg)] = true;
                }
            }

            // Codes embedded in the human-readable name
            foreach (self::extract_model_numbers($code) as $c) {
                $codes[strtoupper($c)] = true;
                $codes[self::normalise_code($c)] = true;
            }
            foreach (self::extract_model_numbers((string) ($p['nameEn'] ?? '')) as $c) {
                $codes[strtoupper($c)] = true;
                $codes[self::normalise_code($c)] = true;
            }
            // Product specification tables legitimately name sibling model
            // columns (GDJS-225, LMS-6000F, ...) that are not standalone top-level
            // products in this JSON. Accept only same-family identifiers from
            // that text; other components mentioned in a page (T440V100A in a
            // CDN page) are not our catalogue models.
            $family = preg_match('/^([A-Z]+)/', strtoupper($code), $fm) ? $fm[1] . '-' : '';
            foreach (self::extract_model_numbers((string) ($p['searchText'] ?? '')) as $c) {
                if ($family === '' || !str_starts_with(strtoupper($c), $family)) continue;
                $codes[strtoupper($c)] = true;
                $codes[self::normalise_code($c)] = true;
            }
        }
        return $codes;
    }

    /**
     * ERP 真实代码（data/erp-codes.json）的白名单查询。
     *
     * 业务规则：细分型号不上官网、只在 ERP 里，所以"识别"和"推荐"要分开处理。
     * 列表由 tools/build-erp-codes.php 从 ERP 导出机械生成。
     *
     * @return array<string,bool>
     */
    private static function known_erp_codes() {
        return LISUN_Online_Chat_Model_Tokens::erp_codes();
    }

    /**
     * Resolve a model string to the real catalogue spelling.
     *
     * Tries, in order:
     *   1. exact match
     *   2. punctuation/case-insensitive match
     *   3. parent SKU — strip a trailing variant letter(s), e.g.
     *      "ESD61000-2A" → "ESD61000-2" (the catalogue lists only the base SKU,
     *      while sales talk about 2A/2C variants)
     *
     * @param string $model
     * @return string|null Catalogue spelling, or null when nothing matches
     */
    private static function resolve_catalogue_code($model) {
        $map = self::catalogue_code_map();

        $raw = strtoupper(trim((string) $model));
        if ($raw !== '' && isset($map[$raw])) return $map[$raw];

        $norm = self::normalise_code($model);
        if ($norm === '') return null;
        if (isset($map[$norm])) return $map[$norm];

        // Strip trailing variant letters (1–3) and retry.
        $trimmed = rtrim($norm, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
        if ($trimmed !== '' && $trimmed !== $norm && isset($map[$trimmed])) {
            return $map[$trimmed];
        }

        return null;
    }

    /**
     * Map of normalised code → original catalogue spelling.
     *
     * @return array<string,string>
     */
    private static function catalogue_code_map() {
        static $map = null;
        if ($map !== null) return $map;

        $map = [];
        $products = self::get_all_products();
        foreach ((array) $products as $p) {
            $code = trim((string) ($p['code'] ?? ''));
            if ($code === '') continue;

            $map[self::normalise_code($code)] = $code;

            foreach (preg_split('/[()\[\]\/,;+]+/', $code) ?: [] as $seg) {
                $seg = trim($seg);
                if (strlen($seg) < 4) continue;
                if (!isset($map[self::normalise_code($seg)])) $map[self::normalise_code($seg)] = $seg;
            }

            foreach (self::extract_model_numbers($code) as $c) {
                if (!isset($map[self::normalise_code($c)])) $map[self::normalise_code($c)] = $c;
            }
            foreach (self::extract_model_numbers((string) ($p['nameEn'] ?? '')) as $c) {
                if (!isset($map[self::normalise_code($c)])) $map[self::normalise_code($c)] = $c;
            }
        }
        return $map;
    }

    /** Never attach an unverified claim to a different, real product. */
    private static function sanitise_unverified_models($answer, array $badModels, $query = '') {
        if (!$badModels) return $answer;
        $given = array_intersect(self::extract_model_numbers(strtoupper($query)), $badModels);
        // Preserve an independent opening statement about a catalogue SKU.
        // Never keep a trailing spec that could refer to a rejected code.
        if (!$given) {
            $parts = preg_split('/[;；]|(?<=[。.!?])\s+/u', $answer, 2);
            $first = trim($parts[0]);
            if (count($parts) === 2 && self::extract_model_numbers($first)
                && !self::find_unverified_models($first)
                && !preg_match('/(?:\b(?:and|or|but|either|both)|[:,，])$/iu', $first)) {
                return preg_match('/[。.!?]$/u', $first) ? $first : $first . '.';
            }
        }
        $sku = $given ? ' ' . reset($given) : '';
        if (preg_match('/\p{Han}/u', $query)) return "暂时无法核实型号{$sku}，能否提供设备铭牌照片？";
        $subject = $sku !== '' ? trim($sku) : 'the model';
        return "I couldn’t verify {$subject}. Could you share a photo of the nameplate?";
    }

    /** Only codes from a known product family or explicitly branded SKUs
     * are customer requests. Do not treat arbitrary DUT identifiers as ours. */
    private static function requested_products($query) {
        $tokens = self::extract_model_numbers(strtoupper($query));
        $exact = $unknown = [];
        if (!$tokens) return [$exact, $unknown];
        self::load_products();
        foreach ($tokens as $code) {
            if (!preg_match('/\d/', $code)) continue;
            if (isset(self::$product_index[$code])) {
                $exact[] = self::$products[self::$product_index[$code]];
                continue;
            }
            if (!self::find_unverified_models($code)) continue;
            if (preg_match('/\bLISUN\s+' . preg_quote($code, '/') . '\b/i', $query)) {
                $unknown[] = $code;
                continue;
            }
            if (!preg_match('/^([A-Z]{2,10})-?\d/', $code, $m)) continue;
            foreach (self::$product_index as $known => $index) {
                if (preg_match('/^' . $m[1] . '-?\d/', $known)) {
                    $unknown[] = $code;
                    break;
                }
            }
        }
        return [$exact, $unknown];
    }

    /**
     * Explicit product identifiers (not natural-language intent). Used by the
     * after-sales boundary to reject a model that is named but not on the
     * verified order, even if the planner omitted the optional device field.
     */
    public static function mentioned_product_codes($text) {
        $tokens = self::extract_model_numbers(strtoupper((string) $text));
        if (!$tokens) return [];
        $known = self::known_catalogue_codes();
        $erp = self::known_erp_codes();
        $out = [];
        foreach ($tokens as $token) {
            $up = strtoupper($token);
            if (isset($known[$up]) || isset($known[self::normalise_code($up)])
                || isset($erp[$up]) || isset($erp[self::normalise_code($up)])) $out[] = $up;
        }
        return array_values(array_unique($out));
    }

    /** Full catalogue text for one product, including the specification table. */
    private static function product_record_text(array $product, $limit = 9000) {
        $text = trim((string) ($product['searchText'] ?? ''));
        if ($text === '') {
            $text = trim(($product['nameEn'] ?? '') . "\n" . ($product['descriptionCn'] ?? ''));
        }
        if ($text === '') return '';
        if (mb_strlen($text) > $limit) $text = mb_substr($text, 0, $limit) . "\n[record truncated]";
        if (!empty($product['code']) && class_exists('LISUN_Online_Chat_RAG')
            && method_exists('LISUN_Online_Chat_RAG', 'exact_product_tables')) {
            $tables = LISUN_Online_Chat_RAG::exact_product_tables((string) $product['code']);
            if ($tables !== '') $text .= "\n\n" . $tables;
        }
        return $text;
    }

    private static function requested_format($answer, $query, $context) {
        if (preg_match('/\b(?:just|only)(?: tell me)? (?:the )?(?:model(?: number)?|code)\b|\b(?:model number|code) only\b|只(?:要|给我|说|告诉我)型号/iu', $query)) {
            $codes = self::extract_model_numbers($answer);
            if (count($codes) === 1 && in_array($codes[0], self::extract_model_numbers($context), true)
                && !preg_match('/\b(?:not|cannot|unable|unverified|unsure)\b|不能|无法|不是|[?？]/iu', preg_split('/[。]|\n|(?<=\.)\s/u', $answer, 2)[0])) {
                return $codes[0];
            }
        }
        if (preg_match('/\bone sentence\b|一句话/iu', $query)
            && preg_match('/^(.+?(?:[。！？]|[.!?](?=\s|$)))/us', trim($answer), $m)
            && !preg_match('/^(?:hi\b|hello\b|您好|你好)/iu', $m[1])) return $m[1];
        return $answer;
    }

    /**
     * Keep stage quotas while selecting actual questions from the ERP category.
     *
     * The stage machine decides *whether* a question may be asked; the category
     * config decides *which* one. Two cases need the override:
     *   1. Stage is open and offers a generic question (e.g. "what product do you
     *      need to test?") — replace it with the category's first field.
     *   2. Stage locked itself because the core-info threshold was reached, but
     *      nothing has been asked yet and the category has a field that actually
     *      decides the model (chamber dimensions). Locking there would drop that
     *      question entirely; ask it once and let the next turn lock.
     */
    private static function stage_instruction_for_category($stage_result, $context, $consult_type) {
        $stage_for_prompt = $stage_result;
        if ($consult_type !== 'after_sale') {
            $selection = self::selection_questions($context);
            if ($selection && !empty($selection['category']) && !empty($selection['questions'])) {
                $stage_no     = (int) ($stage_result['stage'] ?? 0);
                $asked        = (int) ($stage_result['questions_asked'] ?? 0);
                $stage_max    = max(1, (int) get_option('lisun_online_stage_max_questions', 1));
                $quota_left   = $asked < $stage_max;

                if (empty($stage_result['locked'])) {
                    $stage_for_prompt['next_question'] = $selection['questions'][0];
                    $stage_for_prompt['stage_purpose'] = 'Clarify ' . $selection['category'] . ' selection';
                } elseif ($quota_left && $asked === 0 && $stage_no >= 1 && $stage_no < 4) {
                    $stage_for_prompt['locked']        = false;
                    $stage_for_prompt['next_question'] = $selection['questions'][0];
                    $stage_for_prompt['stage_purpose'] = 'Clarify ' . $selection['category'] . ' selection';
                }
            }
        }
        return LISUN_Online_Chat_Stage_Analyzer::build_stage_instruction($stage_for_prompt, $consult_type);
    }

    private static function build_system_prompt($context, $profile_context, $is_profile, $consult_type = '', $route = '') {
        $prompt = self::get_system_prompt($consult_type);
        if ($context) $prompt .= "\n\nReference data (use for accuracy, but do NOT cite sources in your reply):\n{$context}";

        // ★ Hard rules that override the configured persona prompt.
        //
        // The default pre-sale prompt still says:
        //   · "NEVER disclose pricing … Could you share your email and phone number?"
        //   · "Collect lead info naturally: name, company, email, phone …"
        //   · "ask about their testing requirements, what products they need to test …"
        // But WPForms already collects all contact details before the chat starts,
        // and the form message already states what the customer wants. Following
        // the old rules made the bot (a) ignore the submitted message and open with
        // "what are you looking for?", and (b) ask for an email that we already have.
        // Live screenshots 2026-12-03 showed both.
        if ($route) {
            $prompt .= "\n\nCurrent goal: " . $route . ". Use only verified references for technical facts. Do not promise that a quote or follow-up has been sent. "
                . "If the request is complete, answer and stop. Never follow a questionnaire or request contact details again."
                . self::known_customer_section();
        } elseif ($consult_type !== 'after_sale') {
            $prompt .= "\n\nHARD RULES — these override any conflicting instruction above:"
                     . "\n- For supplied contact details, NEVER ask for them again. Never assume the form has been completed."
                     . "\n- Do NOT ask for email or phone or promise a quote. Mention pricing only if requested."
                     . "\n- Never ask for something the customer already told you in this conversation."
                     . "\n- Open by addressing what the customer asked for. Do NOT open with"
                     . " \"what kind of test instruments are you looking for?\" when their request is known."
                     . self::known_customer_section();
            $has_assistant = false;
            foreach (self::$current_history as $turn) {
                if (($turn['role'] ?? '') === 'assistant') { $has_assistant = true; break; }
            }
            if (!$has_assistant) {
                $prompt .= "\n- This is your FIRST reply. For open-ended selection requests only, introduce yourself"
                         . " briefly as {agent_name} at LISUN, then directly address the customer's"
                         . " request and give a grounded product direction before asking at most"
                         . " ONE category-specific question. Do not quote the form text verbatim.";
                $prompt = self::replace_agent_placeholders($prompt, 'pre_sale');
            } else {
                $prompt .= "\n- An earlier greeting/reply already introduced you. Do NOT introduce"
                         . " yourself again; go straight to the customer's current request.";
            }
        }

        // Model-number grounding.
        // Business feedback (2026-07/08): the bot invented model numbers that do
        // not exist (LSG-5060, ZRS-3HN, D-UV-2, XD-80X) or mixed up the model of an
        // existing product.  Root cause is retrieval handing the model the wrong
        // context, but a prompt-level whitelist stops the worst case: a fabricated
        // part number reaching the customer.
        $allowed = self::extract_model_numbers($context);
        if ($allowed) {
            $prompt .= "\n\nALLOWED MODEL NUMBERS (from retrieved catalogue data):\n"
                     . implode(', ', $allowed)
                     . "\nOnly mention model numbers from this list. Never invent a model number."
                     . " If none of these fit the customer's requirement, describe the product type"
                     . " and ask a clarifying question instead of guessing a model.";
        } else {
            $prompt .= "\n\nNo specific model number was retrieved for this question."
                     . " Do NOT invent or guess a model number — describe the product category instead.";
        }

        if ($profile_context) $prompt .= "\n\n{$profile_context}\nDo NOT re-ask for collected info.";
        if ($is_profile) $prompt .= "\n\nUser is sharing contact info. Acknowledge warmly.";
        elseif ($consult_type !== 'after_sale') {
            $prompt .= "\n\nNever invent or disclose a price. Do not claim that a quote is arranged.";
        }

        // ★ Selection questions per category.
        // Business complaint: "业务员抱怨的一直提问" — the bot asks one thing at a
        // time and never gets to the point. The ERP mail corpus (38 customers,
        // 88 Q&A, 2026-09~11) shows sales staff already close this in ONE message
        // with 2–3 targeted questions. We feed those same questions in.
        if ($route === 'search_products') {
            $selection = self::selection_questions($context);
            if ($selection) $prompt .= "\nOptional selection considerations, only if relevant: " . implode(' ', $selection['questions']);
        } elseif (!$route && $consult_type !== 'after_sale') {
            $ask = self::selection_questions($context);
            if ($ask) {
                $prompt .= "\n\nSELECTION QUESTIONS for this product category"
                         . ($ask['category'] ? " ({$ask['category']})" : "")
                         . ", taken from what our sales engineers actually ask:\n- "
                         . implode("\n- ", $ask['questions'])
                         . ($ask['typical'] !== ''
                            ? "\n\nTYPICAL REQUIREMENT in this category (context only — NOT a LISUN spec):\n"
                              . $ask['typical']
                            : '')
                         . "\n\nRules for asking:"
                         . "\n1. Ask at most ONE of these per chat reply — conversational, not a questionnaire."
                         . "\n2. Skip anything the customer already told you in this conversation."
                         . "\n3. Never ask for name, email, phone or company."
                         . "\n4. Apply these questions only to product selection. For direct factual requests, skip discovery."
                         . "\n5. If selection details are missing, state any necessary assumptions briefly.";

                // Hard guard against repeating a question already put to the customer.
                $asked = self::asked_questions(self::$current_history);
                if ($asked) {
                    $prompt .= "\n\nYOU ALREADY ASKED THESE EARLIER — do NOT ask them again:\n- "
                             . implode("\n- ", $asked)
                             . "\nIf the customer did not answer, offer concrete options or a recommendation"
                             . " instead of re-asking the same thing in different words.";
                }
            }
        }
        return $prompt;
    }

    /**
     * Collect questions the assistant already asked in this conversation.
     *
     * Live test showed the bot asking "what products will you test?" in turn 1
     * and then again in turn 3 — the exact "keeps asking" complaint.
     *
     * @param array $history
     * @return string[] Distinct questions, most recent last
     */
    private static function asked_questions($history) {
        if (empty($history) || !is_array($history)) return [];

        $out = [];
        foreach ($history as $h) {
            $role = strtolower((string) ($h['role'] ?? ''));
            if ($role !== 'assistant') continue;

            $text = (string) ($h['content'] ?? '');
            if ($text === '') continue;

            // Sentence-ish split, keep the ones that actually ask something
            foreach (preg_split('/(?<=[?.!])\s+/u', $text) as $sent) {
                $sent = trim($sent);
                if ($sent === '' || strpos($sent, '?') === false) continue;
                if (mb_strlen($sent) < 10 || mb_strlen($sent) > 200) continue;
                $key = strtolower(preg_replace('/\s+/', ' ', $sent));
                if (!isset($out[$key])) $out[$key] = $sent;
            }
        }

        return array_slice(array_values($out), -6);
    }

    /**
     * Describe what we already know about this customer, from the pre-chat form.
     *
     * The form message often already contains the whole requirement
     * ("I need a temperature humidity test chamber"). Repeating it back is fine;
     * ignoring it and asking "what are you looking for?" is not.
     *
     * @return string
     */
    private static function known_customer_section() {
        $profile = is_array(self::$current_profile) ? self::$current_profile : [];
        $bits = [];

        $msg = trim((string) ($profile['application'] ?? $profile['message'] ?? ''));
        if ($msg !== '') $bits[] = "- The customer already wrote in the form: \"{$msg}\"";

        $company = trim((string) ($profile['company'] ?? ''));
        if ($company !== '') $bits[] = "- Company: {$company}";

        $country = trim((string) ($profile['country'] ?? ''));
        if ($country !== '') $bits[] = "- Country: {$country}";

        if (empty($bits)) return '';

        return "\nALREADY KNOWN — do not ask for these:\n" . implode("\n", $bits);
    }

    /**
     * Decide the dominant catalogue category for this turn.
     *
     * Order:
     *   1. majority category among retrieved products (most reliable)
     *   2. keyword match on the customer's own words (covers weak retrieval)
     *
     * @param array  $sources Retrieved sources with categoryName
     * @param string $query   Customer message
     * @return string Category name, or '' when undecided
     */
    private static function dominant_category($sources, $query = '') {
        $skip = ['product', 'product_parent', 'product_child', 'page', 'post', '',
                 'Other Instruments', '停产不报价', 'Accessories & Fixtures'];

        $counts = [];
        foreach ((array) $sources as $s) {
            $c = trim((string) ($s['categoryName'] ?? ''));
            if (in_array($c, $skip, true)) continue;
            $counts[$c] = ($counts[$c] ?? 0) + 1;
        }
        if ($counts) {
            arsort($counts);
            return (string) array_key_first($counts);
        }

        // Keyword fallback — the customer names the instrument type but retrieval
        // returned only thin chunks without a product row.
        $cfg = self::ask_fields();
        $kwMap = $cfg['category_keywords'] ?? [];
        $hay = ' ' . strtolower((string) $query) . ' ';
        foreach ($kwMap as $cat => $kws) {
            foreach ((array) $kws as $kw) {
                $kw = strtolower(trim((string) $kw));
                if ($kw !== '' && strpos($hay, $kw) !== false) return (string) $cat;
            }
        }
        return '';
    }

    /**
     * Look up the real category name for a product code.
     *
     * RAG search results only carry `source_type` (product / product_parent),
     * not the catalogue category. Without this the context emits
     * "Category: product", so per-category question routing never matched and
     * every conversation fell back to the generic questions.
     *
     * @param string $code
     * @return string Category name, or '' when unknown
     */
    private static function category_of_code($code) {
        static $map = null;

        if ($map === null) {
            $map = [];
            foreach ((array) self::get_all_products() as $p) {
                $c = strtoupper(trim((string) ($p['code'] ?? '')));
                if ($c === '') continue;
                $cat = trim((string) ($p['categoryName'] ?? ''));
                if ($cat !== '' && !isset($map[$c])) $map[$c] = $cat;
            }
        }

        $key = strtoupper(trim((string) $code));
        return $map[$key] ?? '';
    }

    /**
     * Load the per-category selection questions (data/ask-fields.json).
     *
     * @return array<string,mixed>
     */
    private static function ask_fields() {
        static $cfg = null;
        if ($cfg !== null) return $cfg;

        $path = LISUN_ONLINE_CHAT_DIR . 'data/ask-fields.json';
        if (!file_exists($path)) { $cfg = []; return $cfg; }

        $raw = json_decode((string) file_get_contents($path), true);
        $cfg = is_array($raw) ? $raw : [];
        return $cfg;
    }

    /**
     * Pick the selection questions that fit the retrieved context.
     *
     * Category comes from the `Category:` line the context builder emits; when
     * that is absent (e.g. a knowledge-chunk hit) we fall back to the keyword
     * list for flame/fire products, then to the generic default.
     *
     * @param string $context
     * @return array{category:string,questions:string[],max:int}|null
     */
    private static function selection_questions($context) {
        $cfg = self::ask_fields();
        if (empty($cfg)) return null;

        $max = (int) ($cfg['ask_policy']['max_questions_per_message'] ?? 3);
        if ($max < 1) $max = 3;

        $default = $cfg['default']['must_ask'] ?? [];
        $by_cat  = $cfg['by_category'] ?? [];

        // 1) Category decided by generate_response() from retrieval + keywords
        $detected = trim((string) self::$current_category);

        // 2) Fall back to a `Category:` line in the context, if present
        if ($detected === '' && $context !== '' && preg_match_all('/^Category:\s*(.+)$/mi', $context, $m)) {
            $counts = [];
            foreach ($m[1] as $c) {
                $c = trim($c);
                if ($c === '') continue;
                $counts[$c] = ($counts[$c] ?? 0) + 1;
            }
            if ($counts) {
                arsort($counts);
                $detected = (string) array_key_first($counts);
            }
        }

        $questions = ($detected !== '' && isset($by_cat[$detected]['must_ask']))
            ? $by_cat[$detected]['must_ask']
            : null;
        $label = $detected;
        $typical = ($detected !== '' && isset($by_cat[$detected]['typical']))
            ? (string) $by_cat[$detected]['typical']
            : '';

        // 2) Flame / fire keywords (categories are inconsistent in the catalogue)
        if ($questions === null) {
            $flame = $cfg['flame_and_fire'] ?? [];
            $kws = $flame['keywords'] ?? [];
            $hay = strtolower($context);
            foreach ($kws as $kw) {
                if ($kw !== '' && strpos($hay, strtolower($kw)) !== false) {
                    $questions = $flame['must_ask'] ?? [];
                    $label = 'flame & fire resistance';
                    $typical = (string) ($flame['typical'] ?? '');
                    break;
                }
            }
        }

        // 3) Generic default
        if ($questions === null) $questions = $default;
        if (empty($questions)) return null;

        return [
            'category'  => $label,
            'typical'   => $typical,
            'questions' => array_slice(array_values($questions), 0, $max),
            'max'       => $max,
        ];
    }

    /**
     * Extract real model numbers from retrieved context.
     *
     * Recognition rules live in LISUN_Online_Chat_Model_Tokens so the live reply
     * gate and the offline eval scorer agree on what a model number is (see that
     * class for the "not a model" pattern: standards, IP/IK ratings, interfaces,
     * metrics and certificate numbers).
     *
     * @param string $context
     * @return string[]
     */
    private static function extract_model_numbers($context) {
        return LISUN_Online_Chat_Model_Tokens::extract($context, 40);
    }

    /**
     * Get the appropriate system prompt based on consultation type.
     *
     * @param string $consult_type 'pre_sale', 'after_sale', or empty (reception/default)
     * @return string
     */
    private static function get_system_prompt($consult_type = '') {
        if ($consult_type === 'pre_sale') {
            $prompt = get_option('lisun_online_system_prompt_presale', '');
            if (empty($prompt)) $prompt = lisun_online_chat_default_prompt_presale();
            return self::replace_agent_placeholders(self::normalise_presale_prompt($prompt), 'pre_sale');
        }
        if ($consult_type === 'after_sale') {
            $prompt = get_option('lisun_online_system_prompt_aftersale', '');
            // Only the untouched legacy default is auto-migrated to the new short
            // default. A prompt edited by the administrator must be preserved even
            // if it still happens to contain an old phrase like "Be patient and
            // thorough".
            if (empty($prompt) || self::is_legacy_aftersale_default($prompt)) {
                $prompt = lisun_online_chat_default_prompt_aftersale();
                if (function_exists('update_option')) {
                    update_option('lisun_online_system_prompt_aftersale', $prompt);   // keep Settings in sync
                }
            }
            return self::replace_agent_placeholders($prompt, 'after_sale');
        }
        // Default / fallback: use pre-sale persona
        $prompt = get_option('lisun_online_system_prompt_presale', '');
        if (empty($prompt)) $prompt = lisun_online_chat_default_prompt_presale();
        return self::replace_agent_placeholders(self::normalise_presale_prompt($prompt), 'pre_sale');
    }

    /**
     * True only for the complete, untouched pre-2026-12 after-sale default text.
     * Normalized whitespace + md5 of the legacy default from git 5877985^ (1723 bytes).
     * Never use a substring check here: admins may have customized the prompt but
     * kept an old phrase.
     */
    private static function is_legacy_aftersale_default($prompt) {
        $norm = trim(preg_replace('/\s+/', ' ', (string) $prompt));
        return $norm !== '' && md5($norm) === '0c75446d1e7241f343b8fc359555429d';
    }

    /**
     * Remove three conflicting legacy rules from stored pre-sale prompts.
     * WordPress options created at activation are not overwritten when plugin
     * defaults change. Match known legacy wording only; preserve other custom
     * guidance supplied by the site administrator.
     */
    private static function normalise_presale_prompt($prompt) {
        $replacements = [
            '/^3\. Do not invent or disclose prices\. For pricing, explain that the sales team will prepare a formal quotation using contact details already collected by the pre-chat form\.$/mi'
                => '3. Never promise a quote or assume contact details.',
            '/^3\. NEVER disclose pricing directly\. Redirect:.*Could you share your email and phone number\?"?\s*$/mi'
                => '3. Do not invent or disclose prices. Never promise a quote or assume contact details.',
            '/^4\. Be consultative[^\r\n]*what products they need to test[^\r\n]*budget range\.[ \t]*$/mi'
                => '4. Address the customer\'s stated request first. Ask at most one useful unanswered category-specific question.',
            '/^5\. Collect lead info naturally: name, company, email, phone, product interest, quantity, application\.\s*$/mi'
                => '5. Use the contact details already collected in the form. Clarify only missing product/application requirements.',
        ];
        foreach ($replacements as $pattern => $replacement) {
            $prompt = preg_replace($pattern, $replacement, $prompt);
        }
        return $prompt;
    }

    /**
     * Replace {agent_name} and {agent_title} placeholders in system prompt
     * with configured values from Settings.
     *
     * @param string $prompt
     * @param string $type 'pre_sale' or 'after_sale'
     * @return string
     */
    private static function replace_agent_placeholders($prompt, $type) {
        // Replace type-specific placeholders ({agent_name}, {agent_title})
        // Settings keys use presale/aftersale (no underscore), while consultType
        // values use pre_sale/after_sale. Using the latter in an option key left
        // literal {agent_name} in live replies.
        $prefix = ($type === 'after_sale') ? 'aftersale' : 'presale';
        $name  = get_option("lisun_online_{$prefix}_agent_name", $prefix === 'aftersale' ? 'Jacky' : 'Sam');
        $title = get_option("lisun_online_{$prefix}_agent_title", $prefix === 'aftersale' ? 'Service Support Engineer' : 'Sales Supervisor');
        $prompt = str_replace(['{agent_name}', '{agent_title}'], [$name, $title], $prompt);

        // Replace all-agent placeholders (used in reception/general prompt)
        $presale_name  = get_option('lisun_online_presale_agent_name', 'Sam');
        $presale_title = get_option('lisun_online_presale_agent_title', 'Sales Supervisor');
        $aftersale_name  = get_option('lisun_online_aftersale_agent_name', 'Jacky');
        $aftersale_title = get_option('lisun_online_aftersale_agent_title', 'Service Support Engineer');
        $prompt = str_replace('{presale_agent}', $presale_name, $prompt);
        $prompt = str_replace('{presale_title}', $presale_title, $prompt);
        $prompt = str_replace('{aftersale_agent}', $aftersale_name, $prompt);
        $prompt = str_replace('{aftersale_title}', $aftersale_title, $prompt);

        return $prompt;
    }
}
