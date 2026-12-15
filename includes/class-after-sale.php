<?php
/**
 * After-sales flow: PI → ERP verification → purchased products → LISUN Manual.
 *
 * Hard gate (server-side): an after-sale conversation gets NO troubleshooting
 * answer until the PI number was actually verified against ERP. Not just prompt
 * text — handle_chat() returns this class's reply without calling the LLM.
 *
 * After verification, the model receives the order's product list plus manual
 * excerpts restricted to those products (see manual_context()).
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_After_Sale {

    const TABLE = 'lisun_pi_checks';

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /**
     * Create the PI verification table and the manual-chunk index (idempotent).
     */
    public static function ensure_schema() {
        global $wpdb;
        $t = self::table();
        $charset = $wpdb->get_charset_collate();
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS {$t} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                session_id VARCHAR(36) NOT NULL,
                pi_number VARCHAR(60) NOT NULL,
                order_id VARCHAR(20) NOT NULL DEFAULT '',
                data MEDIUMTEXT NULL,
                verified_at DATETIME NULL,
                updated_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY session_id (session_id)
            ) ENGINE=InnoDB {$charset}"
        );
        if (class_exists('LISUN_Online_Chat_Manual_Index')) {
            LISUN_Online_Chat_Manual_Index::ensure_table();
        }
    }

    /* ── verification state ─────────────────────────────────── */

    /** Current verified PI state for a session, or null. */
    public static function get_state($sid) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::table() . " WHERE session_id = %s", $sid
        ), ARRAY_A);
        if (!$row) return null;
        $data = json_decode((string) $row['data'], true);
        if (!is_array($data)) return null;
        $data['verified'] = 1;
        $data['pi_number'] = $row['pi_number'];
        $data['order_id'] = $row['order_id'];
        $data['verified_at'] = $row['verified_at'];
        return $data;
    }

    private static function save_verified($sid, array $res) {
        global $wpdb;
        $state = [
            'verified'   => 1,
            'pi_number'  => $res['order']['code'],
            'order_id'   => $res['order']['id'],
            'order'      => $res['order'],
            'warranty'   => $res['warranty'],
            'checked_at' => $res['checked_at'] ?? gmdate('Y-m-d H:i:s'),
        ];
        $now = current_time('mysql');
        $wpdb->replace(self::table(), [
            'session_id'  => $sid,
            'pi_number'   => $state['pi_number'],
            'order_id'    => $state['order_id'],
            'data'        => wp_json_encode($state),
            'verified_at' => $now,
            'updated_at'  => $now,
        ], ['%s', '%s', '%s', '%s', '%s', '%s']);
        return $state;
    }

    public static function is_verified($profile) {
        return is_array($profile) && !empty($profile['piData']['verified']);
    }

    /* ── conversation gate ──────────────────────────────────── */

    /**
     * Called from handle_chat() before the LLM.
     *
     * Returns an array response (and handle_chat returns it directly) when the
     * turn was handled here; returns null when the turn should go to the engine
     * (only possible after PI verification).
     *
     * @param string $sid
     * @param string $query
     * @param array  $profile  by reference — piData is attached for the engine
     * @param string $consult_type
     * @param array  $history
     * @return array|null
     */
    public static function handle($sid, $query, &$profile, $consult_type = '', $history = []) {
        if ($consult_type !== 'after_sale') return null;

        $state = self::get_state($sid);
        $verified = $state !== null && !empty($state['verified']);

        $pi = self::extract_pi($query, !$verified);
        if ($pi !== '' && (!$verified || strcasecmp($state['pi_number'], $pi) !== 0)) {
            $res = LISUN_Online_Chat_ERP::lookup_pi($pi);
            if (empty($res['ok'])) {
                $err = $res['error'] ?? 'unavailable';
                if ($err === 'invalid_format') {
                    return self::reply(self::ask_pi_text());
                }
                return self::reply(self::unavailable_text());
            }
            if (empty($res['found'])) {
                return self::reply(self::not_found_text($pi));
            }
            $state = self::save_verified($sid, $res);
            $profile['piData'] = $state;
            return self::reply(self::verified_text($state), self::order_sources($state));
        }

        if (!$verified) {
            // Hard gate: nothing about troubleshooting / warranty before a
            // verified PI. No LLM call, no RAG.
            return self::reply(self::ask_pi_text());
        }

        $profile['piData'] = $state;   // engine manual_context() reads this
        return null;
    }

    private static function reply($text, $sources = []) {
        return ['response' => $text, 'source' => 'after_sale', 'sources' => $sources];
    }

    /* ── messages ───────────────────────────────────────────── */

    public static function ask_pi_text() {
        return 'To help with your after-sales issue, please send me the PI number shown on your Warranty Card. '
             . 'It lets me look up your order and the products covered by it.';
    }

    public static function not_found_text($pi) {
        return "I couldn't find an order with the PI number {$pi}. Please check the number on your Warranty Card "
             . 'and send it again (it usually starts with PILS).';
    }

    public static function unavailable_text() {
        return "I'm sorry — the order verification system is temporarily unavailable, so I can't check the PI number right now. "
             . 'Please try again in a few minutes. If it still fails, contact our service team at Sales@Lisungroup.com.';
    }

    public static function verified_text(array $state) {
        $order = $state['order'] ?? [];
        $items = $order['items'] ?? [];
        $pi    = $state['pi_number'] ?? ($order['code'] ?? '');
        $lines = ["Thank you — PI number {$pi} has been verified against our order records."];

        if (!$items) {
            $lines[] = "No products are listed on this order. Please check the PI number on your Warranty Card.";
            return implode("\n\n", $lines);
        }

        $lines[] = "Products on this order:";
        $i = 1;
        foreach ($items as $it) {
            $lines[] = $i . '. ' . $it['code'] . ' — ' . $it['name']
                     . ($it['quantity'] > 0 ? ' (qty ' . self::fmt_qty($it['quantity']) . ')' : '');
            $i++;
        }

        $lines[] = self::warranty_text($state['warranty'] ?? []);

        if (count($items) > 1) {
            $lines[] = "Which of these products do you need help with? Please also tell me what is happening and any error message shown.";
        } else {
            $lines[] = "What is happening with your {$items[0]['name']}? Please describe the problem and any error message shown.";
        }
        return implode("\n", $lines);
    }

    public static function warranty_text(array $w) {
        $state = $w['state'] ?? 'unknown';
        $until = $w['until'] ?? '';
        $base  = $w['base_date'] ?? '';
        if ($state === 'active') {
            if (($w['basis'] ?? '') === 'ship_date') {
                return "Warranty: covered by the 24-month warranty until {$until} (from the shipment date {$base}).";
            }
            return "Warranty: the 24-month warranty period runs until {$until} (estimated from the contract date {$base}; the shipment date is not recorded).";
        }
        if ($state === 'expired') {
            return "Warranty: the 24-month warranty period ended on {$until}.";
        }
        if ($state === 'not_started') {
            return "Warranty: the 24-month warranty period starts when the order ships. This order has not shipped yet.";
        }
        return "Warranty: 24 months from shipment. The shipment date is not recorded on this order, so I can't calculate the end date.";
    }

    /** Short warranty description for the model context. */
    private static function warranty_desc(array $w) {
        $state = $w['state'] ?? 'unknown';
        $until = $w['until'] ?? '';
        $base  = $w['base_date'] ?? '';
        if ($state === 'active') {
            return '24-month warranty — active until ' . $until
                 . (($w['basis'] ?? '') === 'ship_date' ? " (shipment date {$base})." : " (estimated from contract date {$base}; shipment date not recorded).");
        }
        if ($state === 'expired') return '24-month warranty — expired on ' . $until . '.';
        if ($state === 'not_started') return '24-month warranty — not started (order has not shipped yet).';
        return '24-month warranty — start date not recorded.';
    }

    public static function fmt_qty($q) {
        $q = (float) $q;
        if (abs($q - round($q)) < 0.00001) return (string) (int) round($q);
        return rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.');
    }

    private static function order_sources(array $state) {
        $out = [];
        foreach (($state['order']['items'] ?? []) as $it) {
            $out[] = [
                'nameEn'       => $it['name'],
                'code'         => $it['code'],
                'categoryName' => 'Order item',
                'score'        => 1,
                'url'          => '',
            ];
        }
        return $out;
    }

    /* ── PI extraction from the customer message ────────────── */

    /**
     * Find a PI number in a free-text message.
     *
     * @param string $text
     * @param bool   $scan_generic  also accept a PI-like token (letters+digits)
     *                              when no PILS/“PI …” pattern is present
     * @return string
     */
    public static function extract_pi($text, $scan_generic = true) {
        $up = strtoupper((string) $text);
        if (preg_match('/\b(PILS[A-Z0-9-]{3,30})\b/', $up, $m)) return $m[1];
        if (preg_match('/\bPI\b\s*(?:NUMBER|NO\.?|#)?\s*[:#：-]?\s*([A-Z0-9][A-Z0-9-]{4,30})\b/', $up, $m)) return $m[1];
        if (!$scan_generic) return '';
        if (preg_match_all('/\b[A-Z0-9][A-Z0-9-]{4,30}\b/', $up, $mm)) {
            foreach ($mm[0] as $cand) {
                if (preg_match('/\d/', $cand) && preg_match('/[A-Z]/', $cand)) return $cand;
            }
        }
        return '';
    }

    /* ── manual context for the engine ──────────────────────── */

    /**
     * Find which purchased product the customer is talking about.
     * Matches an explicit model code, a list number ("2"), or "the first one".
     *
     * @return string[] codes
     */
    public static function focus_codes($query, array $items) {
        $q = strtoupper((string) $query);
        $qn = preg_replace('/[^A-Z0-9]/', '', $q);
        $hits = [];
        foreach ($items as $it) {
            $code = strtoupper((string) $it['code']);
            if ($code === '') continue;
            $cn = preg_replace('/[^A-Z0-9]/', '', $code);
            if (strpos($q, $code) !== false || ($cn !== '' && strpos($qn, $cn) !== false)) {
                $hits[] = $it['code'];
            }
        }
        if ($hits) return array_values(array_unique($hits));

        $trim = trim((string) $query);
        if (preg_match('/^\s*(?:#|no\.?\s*)?(\d{1,2})\s*[.)]?\s*$/i', $trim, $m)) {
            $idx = (int) $m[1] - 1;
            if (isset($items[$idx])) return [$items[$idx]['code']];
        }
        $words = ['first' => 0, 'second' => 1, 'third' => 2, 'fourth' => 3, 'fifth' => 4];
        if (preg_match('/^\s*(?:the\s+)?(first|second|third|fourth|fifth)(?:\s+one)?\s*[.!?]?\s*$/i', $trim, $m)) {
            $idx = $words[strtolower($m[1])];
            if (isset($items[$idx])) return [$items[$idx]['code']];
        }
        if (preg_match('/^\s*the\s+last(?:\s+one)?\s*[.!?]?\s*$/i', $trim) && $items) {
            return [$items[count($items) - 1]['code']];
        }
        return [];
    }

    /**
     * Manual excerpts (restricted to the verified order's products) for the LLM.
     *
     * @return array{context:string,sources:array}
     */
    public static function manual_context($profile, $query) {
        $state = is_array($profile) ? ($profile['piData'] ?? null) : null;
        if (empty($state['verified'])) return ['context' => '', 'sources' => []];
        $items = $state['order']['items'] ?? [];
        $codes = [];
        foreach ($items as $it) {
            if (!empty($it['code'])) $codes[] = (string) $it['code'];
        }
        $codes = array_values(array_unique($codes));
        if (!$codes) return ['context' => '', 'sources' => []];

        if (!class_exists('LISUN_Online_Chat_Manual_Index')) return ['context' => '', 'sources' => []];

        $focus = self::focus_codes($query, $items);
        $search_codes = $focus ?: $codes;

        $chunks = LISUN_Online_Chat_Manual_Index::search($query, $search_codes, 5);
        if (!$chunks) {
            // No keyword hit: give the model the manual's outline so it can ask
            // a targeted question instead of guessing.
            $outline = LISUN_Online_Chat_Manual_Index::outline($search_codes, 30);
            if ($outline) {
                $ctx = "<manual_outline>\n" . implode("\n", $outline) . "\n</manual_outline>\n\n";
                return ['context' => $ctx, 'sources' => []];
            }
            return ['context' => '', 'sources' => []];
        }

        $ctx = "<context type=\"after_sales_manual\">\n";
        $sources = [];
        foreach ($chunks as $ch) {
            $ctx .= '<manual_excerpt manual="' . esc_attr($ch['manual_title']) . '" section="'
                  . esc_attr($ch['section']) . "\">\n" . $ch['content'] . "\n</manual_excerpt>\n";
            $sources[] = [
                'nameEn'       => 'Manual: ' . $ch['manual_title'] . ($ch['section'] !== '' ? ' — ' . $ch['section'] : ''),
                'code'         => $ch['codes'][0] ?? '',
                'categoryName' => 'Manual',
                'score'        => $ch['score'],
                'url'          => $ch['manual_url'],
            ];
        }
        $ctx .= "</context>\n\n";
        return ['context' => $ctx, 'sources' => $sources];
    }

    /**
     * Extra system-prompt block added once a PI is verified.
     */
    public static function prompt_block($profile) {
        $state = is_array($profile) ? ($profile['piData'] ?? null) : null;
        if (empty($state['verified'])) return '';

        $order = $state['order'] ?? [];
        $items = $order['items'] ?? [];
        $lines = [
            'AFTER-SALES — VERIFIED ORDER (LISUN ERP)',
            'PI number: ' . ($state['pi_number'] ?? '') . ' — verified against our order records.',
            'Products purchased on this order:',
        ];
        foreach ($items as $i => $it) {
            $lines[] = ($i + 1) . '. ' . $it['code'] . ' — ' . $it['name']
                     . ' (qty ' . self::fmt_qty($it['quantity'] ?? 0) . ')';
        }
        $lines[] = 'Warranty: ' . self::warranty_desc($state['warranty'] ?? []);
        $lines[] = '';
        $lines[] = 'HOW TO TALK TO THIS CUSTOMER (this overrides any earlier style instruction):';
        $lines[] = '- Sound like a real LISUN service engineer chatting with a customer: warm, plain English, short sentences. Not a report, not a manual quote.';
        $lines[] = '- The manual excerpts in Reference data are your own working knowledge. NEVER mention "manual", "section", "chapter", "excerpt", "reference data", or any document/section number. Customers never talk like that. Just say what to check or do.';
        $lines[] = '- Do NOT open with "The possible causes are ...". Lead with the single most likely thing to try, in plain words (for example: "First, try turning the current knob ..."). Then 1-2 more checks only if they help.';
        $lines[] = '- Do not fire a numbered questionnaire. Ask at most 1-2 short questions, at the end, only if you really need them to narrow it down.';
        $lines[] = '- Keep it under about 120 words unless the customer asks for more detail. Plain text only: no bold, no headings. A simple numbered list is fine for steps.';
        $lines[] = '- Only give advice supported by the excerpts; never invent steps, part names or numbers. If the excerpts do not cover the question, say naturally that you will check with a colleague and get back to them.';
        $lines[] = '- The customer\'s PI is verified. Only support the products listed above. If they ask about a different product, ask them to confirm the PI number.';
        $lines[] = '- Do not mention prices, costs or internal ERP details, and do not read the products list back verbatim.';
        $lines[] = '- If the customer refers to a product by its number in the list above, use that product.';
        return implode("\n", $lines);
    }
}
