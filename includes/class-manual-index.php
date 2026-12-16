<?php
/**
 * Manual (使用说明书) section index for after-sales answers.
 *
 * Source of truth is the `manual` post type managed by the LISUN Manual plugin.
 * We do NOT copy manuals or change them: this only builds a derived, section
 * level index (h2/h3/h4 structure → chunks) so the chat can retrieve the right
 * part of the *purchased model's* manual instead of guessing from catalogue
 * marketing text.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Manual_Index {

    const TABLE      = 'lisun_manual_chunks';
    const CHUNK_SIZE = 1400;

    /** Words that carry no retrieval signal in manual questions. */
    const STOPWORDS = [
        'the','and','for','are','but','not','you','your','with','this','that','have','has','had',
        'was','were','will','would','can','could','should','from','they','them','their','there',
        'then','than','when','where','which','what','how','why','who','whom','its','into','onto',
        'about','after','before','under','over','above','below','please','help','need','want',
        'problem','issue','does','did','doing','done','not','any','all','some','more','most',
        'one','two','our','out','off','also','just','very','too','such','same','only','own',
        'been','being','am','is','as','at','by','in','on','of','to','it','my','me','we','us',
        'i','a','an','or','if','so','no','up','down','do','be','he','she','his','her','they',
        'manual','instructions','instruction','user','guide','lisun',
    ];

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    public static function ensure_table() {
        global $wpdb;
        $t = self::table();
        $charset = $wpdb->get_charset_collate();
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS {$t} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                manual_id BIGINT UNSIGNED NOT NULL,
                manual_title VARCHAR(255) NOT NULL DEFAULT '',
                manual_url VARCHAR(512) NOT NULL DEFAULT '',
                section VARCHAR(300) NOT NULL DEFAULT '',
                chunk_index INT UNSIGNED NOT NULL DEFAULT 0,
                content MEDIUMTEXT NOT NULL,
                content_hash CHAR(32) NOT NULL DEFAULT '',
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                KEY idx_manual (manual_id),
                FULLTEXT KEY ft_search (section, content)
            ) ENGINE=InnoDB {$charset}"
        );
        self::ensure_embedding_columns();
    }

    /** Vector columns for semantic recall (idempotent, existing installs). */
    public static function ensure_embedding_columns() {
        global $wpdb;
        $t = self::table();
        $cols = $wpdb->get_col("SHOW COLUMNS FROM {$t}");
        if (!$cols) return;
        if (!in_array('embedding', $cols, true)) {
            $wpdb->query("ALTER TABLE {$t} ADD COLUMN embedding LONGTEXT NULL");
        }
        if (!in_array('embedding_bin', $cols, true)) {
            $wpdb->query("ALTER TABLE {$t} ADD COLUMN embedding_bin LONGBLOB NULL");
        }
    }

    /** @return array{total:int,embedded:int,remaining:int} */
    public static function embedding_stats() {
        global $wpdb;
        $t = self::table();
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}");
        $done  = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE embedding_bin IS NOT NULL");
        return ['total' => $total, 'embedded' => $done, 'remaining' => $total - $done];
    }

    /* ── index build ─────────────────────────────────────────── */

    /**
     * Index one manual post. Returns number of chunks written.
     */
    public static function index_manual($post_id) {
        global $wpdb;
        $post = get_post($post_id);
        $t = self::table();
        if (!$post || $post->post_type !== 'manual' || $post->post_status !== 'publish') {
            $wpdb->delete($t, ['manual_id' => (int) $post_id]);
            return 0;
        }

        self::ensure_embedding_columns();
        // Reuse vectors for chunks whose content hash is unchanged: a typo fix
        // must not wipe the whole manual back to keyword-only retrieval.
        $old = $wpdb->get_results($wpdb->prepare(
            "SELECT content_hash, embedding, embedding_bin FROM {$t} WHERE manual_id = %d",
            (int) $post_id
        ), ARRAY_A) ?: [];
        $reuse = [];
        foreach ($old as $o) {
            if ($o['content_hash'] !== '' && ($o['embedding_bin'] !== null || $o['embedding'] !== null)) {
                $reuse[$o['content_hash']] = $o;
            }
        }

        $chunks = self::chunks_for_post($post);
        $wpdb->delete($t, ['manual_id' => (int) $post_id]);
        $now = current_time('mysql');
        $url = get_permalink($post_id);
        $title = self::plain_text($post->post_title);
        $pending = 0;

        foreach ($chunks as $i => $c) {
            $content = $c['content'];
            $hash = md5($content);
            $row = [
                'manual_id'    => (int) $post_id,
                'manual_title' => mb_substr($title, 0, 255),
                'manual_url'   => mb_substr((string) $url, 0, 512),
                'section'      => mb_substr($c['section'], 0, 300),
                'chunk_index'  => (int) $i,
                'content'      => $content,
                'content_hash' => $hash,
                'updated_at'   => $now,
            ];
            $formats = ['%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s'];
            if (isset($reuse[$hash])) {
                $row['embedding'] = $reuse[$hash]['embedding'];
                $row['embedding_bin'] = $reuse[$hash]['embedding_bin'];
                $formats[] = '%s';
                $formats[] = '%s';
            } else {
                $pending++;
            }
            $wpdb->insert($t, $row, $formats);
        }

        // Changed/new chunks get their vectors in the background (cron batch).
        if ($pending > 0 && function_exists('wp_schedule_single_event')
            && !wp_next_scheduled('lisun_manual_embed_cron')) {
            update_option('lisun_manual_embed_fail_count', 0, false);
            wp_schedule_single_event(time() + 20, 'lisun_manual_embed_cron');
        }
        return count($chunks);
    }

    /** Background worker: embed manual chunks that have no vector yet. */
    public static function cron_embed_pending() {
        global $wpdb;
        $t = self::table();
        if (!class_exists('LISUN_Online_Chat_Text_Embedding') || !class_exists('LISUN_Online_Chat_Vector_Codec')) return;
        if (class_exists('LISUN_Online_Chat_Doubao_Provider')) {
            $p = new LISUN_Online_Chat_Doubao_Provider();
            if (!$p->has_credentials()) return;
        }
        $rows = $wpdb->get_results("SELECT id, content FROM {$t} WHERE embedding_bin IS NULL ORDER BY id LIMIT 8", ARRAY_A) ?: [];
        if (!$rows) return;
        $done = 0;
        foreach ($rows as $r) {
            $vec = LISUN_Online_Chat_Text_Embedding::get_text_embedding((string) $r['content']);
            if (!is_array($vec) || count($vec) !== 2048) continue;
            $bin = LISUN_Online_Chat_Vector_Codec::encode($vec);
            if ($bin === '') continue;
            $wpdb->update($t, ['embedding_bin' => $bin], ['id' => (int) $r['id']], ['%s'], ['%d']);
            $done++;
        }
        $left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE embedding_bin IS NULL");
        if ($left > 0) {
            // Always retry while work remains — including an all-failed batch.
            // Consecutive no-progress batches back off exponentially (cap 1h).
            $fails = (int) get_option('lisun_manual_embed_fail_count', 0);
            $fails = ($done > 0) ? 0 : min(8, $fails + 1);
            update_option('lisun_manual_embed_fail_count', $fails, false);
            $delay = $fails > 0 ? (int) min(3600, 30 * pow(2, $fails - 1)) : 30;
            wp_schedule_single_event(time() + $delay, 'lisun_manual_embed_cron');
        } else {
            update_option('lisun_manual_embed_fail_count', 0, false);
        }
    }

    /**
     * Index all published manuals (optionally limited).
     * @return array{manuals:int,chunks:int}
     */
    public static function index_all($limit = 0) {
        global $wpdb;
        $ids = $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_type='manual' AND post_status='publish' ORDER BY ID");
        if ($limit > 0) $ids = array_slice($ids, 0, $limit);
        $manuals = 0; $chunks = 0;
        foreach ((array) $ids as $id) {
            $n = self::index_manual($id);
            $manuals++;
            $chunks += $n;
        }
        return ['manuals' => $manuals, 'chunks' => $chunks];
    }

    /**
     * Build section-level chunks for a post.
     *
     * @param WP_Post $post
     * @return array<int,array{section:string,content:string}>
     */
    public static function chunks_for_post($post) {
        $sections = self::split_sections($post->post_content);
        $out = [];
        foreach ($sections as $sec) {
            $text = trim($sec['text']);
            if ($text === '') continue;
            $section = trim($sec['section']);
            foreach (self::chunk_text($text, self::CHUNK_SIZE) as $piece) {
                $out[] = ['section' => $section, 'content' => $piece];
            }
        }
        return $out;
    }

    /**
     * Split manual HTML into sections at h1–h4 boundaries.
     * Returns [['section' => '2. Safety › 2.1 Environment', 'text' => '…'], …].
     * Pure function (no WordPress calls) so it can be unit-tested.
     */
    public static function split_sections($html) {
        $html = (string) $html;
        $html = preg_replace('#<(style|script)\b[^>]*>.*?</\1>#is', ' ', $html);
        $html = preg_replace('/<!--.*?-->/s', ' ', $html);

        $parts = preg_split('/(<h[1-4]\b[^>]*>.*?<\/h[1-4]>)/is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        $stack = [];
        $sections = [];
        $current = -1;

        foreach ((array) $parts as $part) {
            $trim = trim($part);
            if ($trim === '') continue;
            if (preg_match('/^<h([1-4])\b[^>]*>(.*?)<\/h\1>$/is', $trim, $m)) {
                $level = (int) $m[1];
                $title = self::plain_text($m[2]);
                foreach (array_keys($stack) as $lvl) {
                    if ($lvl >= $level) unset($stack[$lvl]);
                }
                $stack[$level] = $title;
                $path = implode(' › ', array_filter($stack, 'strlen'));
                $sections[] = ['section' => $path, 'text' => ''];
                $current = count($sections) - 1;
                continue;
            }
            $text = self::html_to_text($part);
            if ($text === '') continue;
            if ($current < 0) {
                $sections[] = ['section' => '', 'text' => ''];
                $current = 0;
            }
            $sections[$current]['text'] .= ($sections[$current]['text'] === '' ? '' : "\n") . $text;
        }
        return $sections;
    }

    /** HTML fragment → readable plain text (keeps paragraph/table boundaries). */
    public static function html_to_text($html) {
        $html = preg_replace('/<(br|\/p|\/div|\/li|\/tr|\/h[1-6]|\/table)\b[^>]*>/i', "\n", $html);
        $html = preg_replace('/<\/t[dh]>/i', ' | ', $html);
        $html = preg_replace('/<img\b[^>]*\balt=["\']([^"\']*)["\'][^>]*>/i', ' [Image: $1] ', $html);
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text);
        $text = preg_replace('/\n[ \t]*\n[\s]*\n*/u', "\n", $text);
        return trim($text);
    }

    /** Re-index a single manual when it is saved/updated in the Manual plugin. */
    public static function on_save_manual($post_id, $post = null) {
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) return;
        $post = $post ?: get_post($post_id);
        if (!$post || $post->post_type !== 'manual') return;
        self::index_manual($post_id);
    }

    /** Collapse HTML/entities in a heading to a single line. */
    public static function plain_text($s) {
        $s = strip_tags((string) $s);
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    /** Split long text into chunks of at most ~$max characters, on paragraph boundaries. */
    public static function chunk_text($text, $max = self::CHUNK_SIZE) {
        $text = trim((string) $text);
        if ($text === '') return [];
        if (mb_strlen($text) <= $max) return [$text];

        // Expand oversized paragraphs into sentence-sized units.
        $units = [];
        foreach (preg_split('/\n+/u', $text) as $para) {
            $para = trim($para);
            if ($para === '') continue;
            if (mb_strlen($para) <= $max) { $units[] = $para; continue; }
            foreach (preg_split('/(?<=[.!?。！？])\s+/u', $para) as $sent) {
                $sent = trim($sent);
                if ($sent === '') continue;
                while (mb_strlen($sent) > $max) {
                    $units[] = mb_substr($sent, 0, $max);
                    $sent = mb_substr($sent, $max);
                }
                if ($sent !== '') $units[] = $sent;
            }
        }

        $out = [];
        $buf = '';
        foreach ($units as $u) {
            if ($buf !== '' && mb_strlen($buf) + 1 + mb_strlen($u) > $max) {
                $out[] = $buf;
                $buf = '';
            }
            $buf = ($buf === '') ? $u : $buf . "\n" . $u;
        }
        if ($buf !== '') $out[] = $buf;
        return array_values(array_filter($out, 'strlen'));
    }

    /* ── retrieval ───────────────────────────────────────────── */

    /**
     * Map ERP product codes → published manual IDs.
     *
     * @return array<int,string[]> manual_id => [codes]
     */
    public static function manual_map(array $codes) {
        global $wpdb;
        $codes = array_values(array_unique(array_filter(array_map('strval', $codes), 'strlen')));
        if (!$codes) return [];
        $ph = implode(',', array_fill(0, count($codes), '%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT r.object_id, t.name
               FROM {$wpdb->term_relationships} r
               JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id
               JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
               JOIN {$wpdb->posts} p ON p.ID = r.object_id
                    AND p.post_type = 'manual' AND p.post_status = 'publish'
              WHERE tt.taxonomy IN ('post_tag','manual_model')
                AND t.name IN ({$ph})",
            $codes
        ), ARRAY_A);
        $map = [];
        foreach ((array) $rows as $r) {
            $map[(int) $r['object_id']][] = strtoupper((string) $r['name']);
        }
        return $map;
    }

    /**
     * Software download links stored on the manual (meta `_lisun_manual_software`).
     * The manual page renders these too, but they are NOT in post content, so the
     * chunk index never saw them. Return one text line per link.
     *
     * @return string[]
     */
    public static function software_links(array $codes) {
        $map = self::manual_map($codes);
        if (!$map) return [];
        $out = [];
        foreach (array_keys($map) as $mid) {
            $raw = get_post_meta((int) $mid, '_lisun_manual_software', true);
            if (!$raw) continue;
            $arr = is_string($raw) ? json_decode($raw, true) : $raw;
            if (!is_array($arr)) continue;
            foreach ($arr as $s) {
                if (!is_array($s)) continue;
                $name = trim((string) ($s['name'] ?? ''));
                $url  = trim((string) ($s['url'] ?? ''));
                $url2 = trim((string) ($s['url2'] ?? ''));
                if ($url === '' && $url2 === '') continue;
                $line = '- ' . ($name !== '' ? $name . ': ' : '') . $url;
                if ($url2 !== '') $line .= ($url !== '' ? ' (mirror: ' : '') . $url2 . ($url !== '' ? ')' : '');
                $out[] = $line;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Search manual chunks for the given product codes.
     *
     * @return array<int,array{manual_id:int,manual_title:string,manual_url:string,section:string,content:string,score:float,codes:string[]}>
     */
    public static function search($query, array $codes, $limit = 5) {
        global $wpdb;
        $t = self::table();
        $map = self::manual_map($codes);
        if (!$map) return [];
        $ids = array_map('intval', array_keys($map));
        $terms = self::query_terms($query);
        if (!$terms) return [];

        $in = implode(',', array_fill(0, count($ids), '%d'));
        $match = implode(' ', $terms);
        $fetch = max(30, (int) $limit * 10);
        $sql = "SELECT id, manual_id, manual_title, manual_url, section, chunk_index, content,
                       MATCH(section, content) AGAINST (%s IN BOOLEAN MODE) AS rel
                  FROM {$t}
                 WHERE manual_id IN ({$in})
                   AND MATCH(section, content) AGAINST (%s IN BOOLEAN MODE)
                 ORDER BY rel DESC, id ASC LIMIT %d";
        $params = array_merge([$match], $ids, [$match, $fetch]);
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);

        if (empty($rows)) {
            // Fallback for short phrases / CJK (default FULLTEXT parser does not
            // segment Chinese) — LIKE on up to two longest terms.
            $like = array_slice($terms, 0, 2);
            $ors = [];
            $lparams = [];
            foreach ($like as $term) {
                $ors[] = 'content LIKE %s';
                $lparams[] = '%' . $wpdb->esc_like($term) . '%';
            }
            $lsql = "SELECT id, manual_id, manual_title, manual_url, section, chunk_index, content, 0 AS rel
                       FROM {$t} WHERE manual_id IN ({$in}) AND (" . implode(' OR ', $ors) . ")
                      ORDER BY CHAR_LENGTH(content) ASC LIMIT %d";
            $rows = $wpdb->get_results($wpdb->prepare($lsql, ...array_merge($ids, $lparams, [$fetch])), ARRAY_A);
        }

        // MySQL relevance favours long sections that repeat common words. Fetch a
        // wider net (above) and re-rank by how many distinct query terms the chunk
        // actually contains: the exact fault-table row then comes first (CD-626
        // "The color density values are significantly low" matched all 6 terms but
        // was #7 by raw rel). Ties keep the FULLTEXT order.
        if (!empty($rows)) {
            foreach ($rows as $i => $r) {
                $hay = mb_strtolower($r['section'] . ' ' . $r['content']);
                $cov = 0;
                foreach ($terms as $term) {
                    $tm = mb_strtolower($term);
                    if (preg_match('/[^\x00-\x7F]/', $tm)) {
                        if (mb_strpos($hay, $tm) !== false) $cov++;
                    } elseif (preg_match('/\b' . preg_quote($tm, '/') . '/i', $hay)) {
                        $cov++;
                    }
                }
                $rows[$i]['_cov'] = $cov;
            }
            usort($rows, function ($a, $b) {
                if ($a['_cov'] !== $b['_cov']) return $b['_cov'] <=> $a['_cov'];
                if ((float) $a['rel'] !== (float) $b['rel']) return (float) $b['rel'] <=> (float) $a['rel'];
                return (int) $a['id'] <=> (int) $b['id'];
            });
            $rows = array_slice($rows, 0, (int) $limit);
        }

        $out = [];
        foreach ((array) $rows as $r) {
            $mid = (int) $r['manual_id'];
            $rel = (float) ($r['rel'] ?? 0);
            $out[] = [
                'id'           => (int) $r['id'],
                'manual_id'    => $mid,
                'manual_title' => $r['manual_title'],
                'manual_url'   => $r['manual_url'],
                'section'      => $r['section'],
                'content'      => $r['content'],
                'score'        => $rel > 0 ? min(1.0, 0.4 + $rel / 50) : 0.4,
                'coverage'     => count($terms) ? round((int) ($r['_cov'] ?? 0) / count($terms), 3) : 0,
                'codes'        => $map[$mid] ?? [],
            ];
        }
        return $out;
    }

    /** Query embedding (cached 6h by query text). */
    private static function query_vector($query) {
        $key = 'lisun_mq_emb_' . md5(mb_strtolower(trim((string) $query)));
        $cached = get_transient($key);
        if (is_array($cached) && $cached) return $cached;
        if (!class_exists('LISUN_Online_Chat_Text_Embedding')) return [];
        $v = LISUN_Online_Chat_Text_Embedding::get_text_embedding((string) $query);
        if (!is_array($v) || !$v) return [];
        set_transient($key, $v, 6 * HOUR_IN_SECONDS);
        return $v;
    }

    /**
     * Semantic recall over the manual chunks of these codes (cosine similarity).
     * Same result shape as search(); `score` is the cosine similarity.
     */
    public static function search_semantic($query, array $codes, $limit = 5) {
        global $wpdb;
        $map = self::manual_map($codes);
        if (!$map) return [];
        if (self::embedding_stats()['embedded'] === 0) return [];
        $qv = self::query_vector($query);
        if (!$qv) return [];
        $ids = array_map('intval', array_keys($map));
        $in = implode(',', array_fill(0, count($ids), '%d'));
        $t = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, manual_id, manual_title, manual_url, section, chunk_index, content, embedding, embedding_bin
               FROM {$t}
              WHERE manual_id IN ({$in}) AND (embedding_bin IS NOT NULL OR embedding IS NOT NULL)",
            ...$ids
        ), ARRAY_A);
        $out = [];
        foreach ((array) $rows as $r) {
            $v = LISUN_Online_Chat_Vector_Codec::decode_row($r, count($qv));
            if (!$v) continue;
            $score = (float) LISUN_Online_Chat_Image_Embedding::cosine_similarity($qv, $v);
            if ($score < 0.25) continue;
            $mid = (int) $r['manual_id'];
            $out[] = [
                'id'           => (int) $r['id'],
                'manual_id'    => $mid,
                'manual_title' => $r['manual_title'],
                'manual_url'   => $r['manual_url'],
                'section'      => $r['section'],
                'content'      => $r['content'],
                'score'        => round($score, 4),
                'codes'        => $map[$mid] ?? [],
            ];
        }
        usort($out, function ($a, $b) { return $b['score'] <=> $a['score']; });
        return array_slice($out, 0, $limit);
    }

    /**
     * Top-level section headings of the manuals for these codes (h2/h3 level).
     * Used when a question retrieves no chunk: the model can then ask a targeted
     * question based on the manual's own table of contents.
     *
     * @return string[]
     */
    public static function outline(array $codes, $max = 30) {
        global $wpdb;
        $map = self::manual_map($codes);
        if (!$map) return [];
        $ids = array_map('intval', array_keys($map));
        $in = implode(',', array_fill(0, count($ids), '%d'));
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT section FROM " . self::table() . " WHERE manual_id IN ({$in}) AND section <> '' ORDER BY id",
            ...$ids
        ));
        $out = [];
        foreach ((array) $rows as $s) {
            if (substr_count((string) $s, '›') > 1) continue;
            if (in_array($s, $out, true)) continue;
            $out[] = $s;
            if (count($out) >= $max) break;
        }
        return $out;
    }

    /** Extract meaningful search terms (English words + CJK runs), stopwords removed. */
    public static function query_terms($query) {
        $q = mb_strtolower((string) $query);
        $terms = [];
        if (preg_match_all('/[a-z0-9]+/u', $q, $m)) {
            foreach ($m[0] as $w) {
                if (strlen($w) < 2) continue;
                if (in_array($w, self::STOPWORDS, true)) continue;
                $terms[] = $w;
            }
        }
        if (preg_match_all('/[\x{4e00}-\x{9fff}]{2,}/u', $q, $m2)) {
            foreach ($m2[0] as $w) $terms[] = $w;
        }
        $terms = array_values(array_unique($terms));
        // longest / most specific terms first
        usort($terms, function ($a, $b) { return mb_strlen($b) <=> mb_strlen($a); });
        return array_slice($terms, 0, 8);
    }
}
