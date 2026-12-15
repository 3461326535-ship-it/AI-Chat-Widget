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

    const VERIFICATION_TTL = 86400; // 24 hours, independent of message activity.
    const TABLE = 'lisun_pi_checks';

    /** Generic words in product names that must not drive device matching. */
    const NAME_STOPWORDS = [
        'test', 'tester', 'testing', 'apparatus', 'machine', 'equipment', 'device',
        'instrument', 'unit', 'with', 'from', 'for', 'and', 'the', 'of',
        'to', 'in', 'on', 'at', 'by', 'is', 'it', 'this', 'that', 'model', 'figure',
        'series', 'type', 'level', 'high', 'low', 'system', 'systems', 'digital',
        'auto', 'automatic', 'fixture', 'gauge', 'iec',
    ];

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
        if (!is_array($data) || empty($data['order']['items'])) return null;
        // checked_at is UTC, unlike the WordPress-local verified_at display field.
        $checked = !empty($data['checked_at']) ? strtotime($data['checked_at'] . ' UTC') : false;
        if (!$checked || $checked > time() || time() - $checked >= self::VERIFICATION_TTL) return null;
        $data['warranty'] = LISUN_Online_Chat_ERP::warranty_for($data['order']);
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
        $saved = $wpdb->replace(self::table(), [
            'session_id'  => $sid,
            'pi_number'   => $state['pi_number'],
            'order_id'    => $state['order_id'],
            'data'        => wp_json_encode($state),
            'verified_at' => $now,
            'updated_at'  => $now,
        ], ['%s', '%s', '%s', '%s', '%s', '%s']);
        return $saved ? $state : null;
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

        global $wpdb;
        unset($profile['piData']);
        $state = self::get_state($sid);
        $verified = $state !== null && !empty($state['verified']);

        $pi = self::extract_pi($query, !$verified);
        if ($pi !== '' && (!$verified || strcasecmp($state['pi_number'], $pi) !== 0)) {
            // Once a replacement PI is requested, never silently resume the old one.
            if ($verified && $wpdb->delete(self::table(), ['session_id' => $sid]) === false) {
                return self::reply(self::unavailable_text());
            }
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
            if (empty($res['order']['items'])) {
                return self::reply('I found the order, but there are no products listed on it. Could you double-check the PI number?');
            }
            $res['warranty'] = LISUN_Online_Chat_ERP::warranty_for($res['order']);
            $state = self::save_verified($sid, $res);
            if (!$state) return self::reply(self::unavailable_text());
            $profile['piData'] = $state;
            return self::reply(self::verified_text($state), self::order_sources($state), self::verified_messages($state));
        }

        if (!$verified) {
            // Hard gate: nothing about troubleshooting / warranty before a
            // verified PI. No LLM call, no RAG.
            return self::reply(self::ask_pi_text());
        }

        $items = $state['order']['items'];
        // Once a device is chosen, only an explicit model code or a multi-word
        // name match may switch it. A generic word from a symptom ("temperature")
        // must not jump to another instrument (it matched TMP-8 before).
        $focus = self::focus_codes($query, $items, !empty($state['selected_product_code']) ? 2 : 1);
        if (!$focus && preg_match('/^\s*(?:#|no\.?\s*)?\d{1,2}[.)]?\s*$/i', $query)) {
            return self::reply("I don't see a number like that on your order. Which instrument is it? The model name or a quick description is fine.");
        }
        if (count($focus) > 1) {
            $names = [];
            foreach ($items as $it) {
                if (in_array($it['code'], $focus, true)) $names[] = $it['name'] . ' (' . $it['code'] . ')';
            }
            return self::reply('Your order has ' . implode(' and ', $names) . ' — which one do you mean?');
        }
        if ($focus && ($state['selected_product_code'] ?? '') !== $focus[0]) {
            $state['selected_product_code'] = $focus[0];
            $saved = $wpdb->update(self::table(), [
                'data' => wp_json_encode($state), 'updated_at' => current_time('mysql'),
            ], ['session_id' => $sid, 'pi_number' => $state['pi_number']]);
            if (!$saved) return self::reply(self::unavailable_text());
        }
        if (count($items) > 1 && empty($state['selected_product_code'])) {
            return self::reply('Which instrument are you having trouble with? You can tell me the model, or just describe what it looks like.');
        }
        // The customer just picked the device — e.g. "Glow-Wire Test Apparatus" —
        // and has NOT described a symptom yet. Acknowledge and ask; do NOT call
        // the model / retrieve manuals (it used to dump eager troubleshooting tips).
        if (!empty($state['selected_product_code'])) {
            $sel = null;
            foreach ($items as $it) {
                if (($it['code'] ?? '') === $state['selected_product_code']) { $sel = $it; break; }
            }
            if ($sel && self::is_device_selection_only($query, $items, [$state['selected_product_code']])) {
                $profile['piData'] = $state;
                return self::reply("Got it — the {$sel['name']} ({$sel['code']}). What's it doing?");
            }
        }
        $profile['piData'] = $state;   // engine manual_context() reads this
        return null;
    }

    private static function reply($text, $sources = [], $messages = null) {
        if ($messages === null) $messages = self::text_to_messages($text);
        return ['response' => $text, 'source' => 'after_sale', 'sources' => $sources, 'messages' => $messages];
    }

    /* ── messages ───────────────────────────────────────────── */

    public static function ask_pi_text() {
        return "Could you send me the PI number from your Warranty Card?\n\nIt starts with PILS — I'll use it to pull up your order.";
    }

    public static function not_found_text($pi) {
        return "I couldn't find an order with that PI number ({$pi}).\n\nCould you check it again on your Warranty Card? It usually starts with PILS.";
    }

    public static function unavailable_text() {
        return "Sorry, I can't reach our order system right now.\n\nPlease try again in a few minutes — "
             . 'if it still doesn\'t work, email our service team at Sales@Lisungroup.com.';
    }

    /**
     * Stable opening line of the PI-verified message. handle_chat() uses it to
     * trim the model history after a PI switch, so keep it in one place.
     */
    public static function verification_marker($pi) {
        return 'Thanks — I found your order for PI ' . $pi;
    }

    /**
     * Confirmation after the PI was verified — one API response, several chat
     * bubbles (like a real person: "one moment…" → the order info → "which one?").
     *
     * @return array<int,array{type:string,content:string}>
     */
    public static function verified_messages(array $state) {
        $order = $state['order'] ?? [];
        $items = $order['items'] ?? [];
        $pi    = $state['pi_number'] ?? ($order['code'] ?? '');
        $n     = count($items);

        $messages = [['type' => 'status', 'content' => 'One moment — let me pull up your order.']];

        if (!$n) {
            $messages[] = ['type' => 'text', 'content' => "I found the order, but there are no products listed on it. Could you double-check the PI number on your Warranty Card?"];
            return $messages;
        }

        $fmt = function ($it) { return $it['name'] . ' (' . $it['code'] . ')'; };

        $reply = self::verification_marker($pi) . '.';
        if ($n === 1) {
            $reply .= " It's the " . $fmt($items[0]) . '.';
        } elseif ($n <= 3) {
            $parts = array_map($fmt, $items);
            $last = array_pop($parts);
            $reply .= " You've got the " . implode(', ', $parts) . ' and the ' . $last . '.';
        } else {
            $sample = array_map($fmt, array_slice($items, 0, 3));
            $reply .= " There are {$n} instruments on it, including the " . implode(', the ', $sample) . ' — and a few others.';
        }

        $reply .= ' ' . self::warranty_text($state['warranty'] ?? []);

        $messages[] = ['type' => 'text', 'content' => $reply];
        $messages[] = ['type' => 'text', 'content' => $n === 1
            ? "What's going on with it?"
            : 'Which one are you having trouble with?'];
        return $messages;
    }

    /** Plain-text form (stored as the assistant message / used for model history). */
    public static function verified_text(array $state) {
        $texts = [];
        foreach (self::verified_messages($state) as $m) {
            if (($m['type'] ?? 'text') !== 'status') $texts[] = $m['content'];
        }
        return implode("\n\n", $texts);
    }

    /**
     * Split plain text into chat bubbles on blank lines.
     * Very short parts (<60 chars) are glued to the following one so we don't
     * emit stray one-liners.
     *
     * @return array<int,array{type:string,content:string}>
     */
    public static function text_to_messages($text) {
        $text = trim((string) $text);
        if ($text === '') return [];
        $parts = preg_split('/\n[ \t]*\n+/', $text);
        $parts = array_values(array_filter(array_map('trim', (array) $parts), 'strlen'));
        if (count($parts) <= 1) return [['type' => 'text', 'content' => $text]];

        $out = [];
        $i = 0;
        $count = count($parts);
        while ($i < $count) {
            $p = $parts[$i];
            if (mb_strlen($p) < 60 && $i + 1 < $count) {
                $out[] = $p . "\n" . $parts[$i + 1];
                $i += 2;
            } else {
                $out[] = $p;
                $i++;
            }
        }
        return array_map(function ($p) { return ['type' => 'text', 'content' => $p]; }, $out);
    }

    public static function warranty_text(array $w) {
        $state = $w['state'] ?? 'unknown';
        $until = $w['until'] ?? '';
        $base  = $w['base_date'] ?? '';
        if ($state === 'active') {
            if (($w['basis'] ?? '') === 'ship_date') {
                return "It's covered by the 24-month warranty until {$until}.";
            }
            return "The 24-month warranty should run until {$until} — that's estimated from the contract date ({$base}), as the shipment date isn't recorded yet.";
        }
        if ($state === 'expired' && ($w['basis'] ?? '') === 'contract_date_estimate') {
            return "The estimated end of the 24-month warranty was {$until}, based on the contract date ({$base}). The shipment date is missing, so our service team needs to confirm whether it's still covered.";
        }
        if ($state === 'expired') {
            return "The 24-month warranty ended on {$until}.";
        }
        if ($state === 'not_started') {
            return "The order hasn't shipped yet, so the 24-month warranty hasn't started.";
        }
        return "The 24-month warranty runs from shipment — the shipment date isn't recorded on this order yet.";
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
        if (($w['basis'] ?? '') === 'contract_date_estimate' && $state === 'expired') {
            return self::warranty_text($w) . ' Do not state that coverage has expired.';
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
        if (preg_match('/\bPI\b\s*(?:NUMBER|NO\.?|#)?\s*[:#：-]?\s*(?:IS\s+)?([A-Z0-9][A-Z0-9-]{4,30})\b/', $up, $m)
            && preg_match('/\d/', $m[1])) return $m[1];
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
    public static function focus_codes($query, array $items, $min_name_hits = 1) {
        $q = strtoupper((string) $query);

        $hits = [];
        foreach ($items as $it) {
            $code = strtoupper((string) $it['code']);
            if ($code === '') continue;
            $cn = preg_replace('/[^A-Z0-9]/', '', $code);
            // Match whole models, allowing punctuation differences without matching a shorter prefix.
            if ($cn !== '' && preg_match('/(?<![A-Z0-9])' . implode('[ ._\\/-]*', str_split($cn)) . '(?![A-Z0-9])/', $q)) {
                $hits[] = $it['code'];
            }
        }
        if ($hits) return array_values(array_unique($hits));

        // Customers say "the glow wire tester", not the ERP code. Match the
        // distinctive words of the product name; the most specific name wins.
        $ql = strtolower((string) $query);
        $name_hits = [];
        foreach ($items as $it) {
            $name = strtolower((string) ($it['name'] ?? ''));
            if ($name === '') continue;
            $sig = [];
            foreach (preg_split('/[^a-z0-9]+/', $name) as $tok) {
                if (strlen($tok) < 3) continue;
                if (in_array($tok, self::NAME_STOPWORDS, true)) continue;
                $sig[$tok] = true;
            }
            $count = 0;
            foreach (array_keys($sig) as $tok) {
                if (preg_match('/(?<![a-z0-9])' . preg_quote($tok, '/') . '(?![a-z0-9])/i', $ql)) $count++;
            }
            if ($count > 0) $name_hits[$it['code']] = $count;
        }
        if ($name_hits) {
            arsort($name_hits);
            $max = reset($name_hits);
            if ($max < $min_name_hits) return [];
            return array_keys(array_filter($name_hits, function ($c) use ($max) { return $c === $max; }));
        }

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
     * Remove the already-known device name/code from a search query.
     * "About Glow-Wire Test Apparatus. What should I do if the temperature fails…"
     * ranks 5.3/5.2 above the exact 9.2.1 troubleshooting section because
     * "glow/wire/apparatus" matches procedure text everywhere. The device is
     * already locked, so strip it and let the symptom words drive the search.
     */
    public static function strip_device_terms($query, array $items, array $codes) {
        $q = mb_strtolower((string) $query);
        foreach ($items as $it) {
            if (!in_array($it['code'] ?? '', $codes, true)) continue;
            $cn = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) ($it['code'] ?? '')));
            if ($cn !== '') {
                $q = preg_replace('/' . implode('[^a-z0-9]*', str_split($cn)) . '/i', ' ', $q);
            }
            foreach (preg_split('/[^a-z0-9]+/', mb_strtolower((string) ($it['name'] ?? ''))) as $tok) {
                if (strlen($tok) < 3) continue;
                $q = preg_replace('/(?<![a-z0-9])' . preg_quote($tok, '/') . '(?![a-z0-9])/i', ' ', $q);
            }
        }
        $q = trim(preg_replace('/\s+/', ' ', $q));
        return $q !== '' ? $q : (string) $query;
    }

    /**
     * True when the message ONLY names the chosen device (no symptom/question):
     * "Glow-Wire Test Apparatus", "ZRS-3H", "the first one", "2", "about it".
     * In that case we just confirm the device and ask what is wrong.
     */
    public static function is_device_selection_only($query, array $items, array $focus_codes) {
        if (empty($focus_codes)) return false;
        $q = mb_strtolower((string) $query);
        foreach ($items as $it) {
            if (!in_array($it['code'], $focus_codes, true)) continue;
            $cn = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $it['code']));
            if ($cn !== '') {
                $q = preg_replace('/' . implode('[^a-z0-9]*', str_split($cn)) . '/i', ' ', $q);
            }
            $name = mb_strtolower((string) ($it['name'] ?? ''));
            foreach (preg_split('/[^a-z0-9]+/', $name) as $tok) {
                if ($tok === '' || strlen($tok) < 3) continue;
                $q = preg_replace('/(?<![a-z0-9])' . preg_quote($tok, '/') . '(?![a-z0-9])/i', ' ', $q);
            }
        }
        $q = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $q);
        $words = preg_split('/\s+/', trim($q));
        $allowed = ['the','a','an','is','it','its','this','that','one','first','second','third',
            'fourth','fifth','last','please','yes','ok','okay','thanks','my','i','have','with',
            'for','about','on','of','and','or','to','do','you','can','tell','me','model',
            'device','instrument','machine','unit','tester','equipment','apparatus','then','also'];
        foreach ($words as $w) {
            if ($w === '' || is_numeric($w)) continue;
            if (in_array($w, $allowed, true)) continue;
            return false;
        }
        return true;
    }

    /**
     * Short acknowledgements ("ok", "thanks", "ok i get it"): no manual lookup,
     * otherwise the last keywords (e.g. "get") match unrelated sections and
     * show nonsense references in the admin card.
     */
    public static function is_acknowledgement($query) {
        $q = mb_strtolower(trim((string) $query));
        $q = trim(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $q));
        if ($q === '') return true;
        $acks = ['ok','okay','ok thanks','thanks','thank you','got it','i get it','i got it','i see',
            'no','yes','sure','bye','good','great','alright','fine','no problem','noted',
            'understood','gotcha','cool','nice','thank you very much','ok got it',
            '好了','好的','谢谢','谢谢你','明白了','知道了','懂了','行','好','嗯','没有','没问题'];
        if (in_array($q, $acks, true)) return true;
        $words = preg_split('/\s+/', $q);
        if (count($words) > 4) return false;
        $ack_words = ['ok','okay','thanks','thank','you','got','it','i','get','see','no','yes','sure',
            'bye','good','great','alright','fine','noted','understood','gotcha','cool','nice'];
        foreach ($words as $w) { if (!in_array($w, $ack_words, true)) return false; }
        return true;
    }

    /** Last non-ack user message before the current one (for a follow-up lookup). */
    private static function previous_user_query(array $history, $current = '') {
        $ex = trim((string) $current);
        for ($i = count($history) - 1; $i >= 0; $i--) {
            if (($history[$i]['role'] ?? '') !== 'user') continue;
            $c = trim((string) ($history[$i]['content'] ?? ''));
            if ($c === '' || self::is_acknowledgement($c)) continue;
            if ($ex !== '' && $c === $ex) continue;   // the current message is already in the history tail
            if (preg_match('/^PILS[A-Z0-9-]+$/i', $c)) continue;
            return $c;
        }
        return '';
    }

    /**
     * Manual search for one query: strip the known device name, then search.
     * If nothing hits and the query is Chinese (the manuals are English-only),
     * translate it to an English search query and retry.
     */
    private static function search_manual_chunks($query, array $codes, array $items) {
        $q = self::strip_device_terms($query, $items, $codes);
        $kw = LISUN_Online_Chat_Manual_Index::search($q, $codes, 3);
        if (!$kw && preg_match('/\p{Han}/u', $q)) {
            $en = self::translate_search_query($q);
            if ($en !== '') $kw = LISUN_Online_Chat_Manual_Index::search($en, $codes, 3);
        }
        // Semantic recall on the original wording (works across Chinese/English
        // and paraphrases that share no keywords with the manual).
        $sem = method_exists('LISUN_Online_Chat_Manual_Index', 'search_semantic')
            ? LISUN_Online_Chat_Manual_Index::search_semantic($q, $codes, 5) : [];
        if (!$sem) return $kw;
        if (!$kw) return array_slice($sem, 0, 3);
        // If the keyword hit covers most of the query terms (after translation and
        // coverage rerank), trust it: semantic alone ranked the CD-626 settings page
        // (0.492) above the actual fault row (0.381, outside top 5). Semantic is
        // for paraphrases whose keywords miss.
        if ((float) ($kw[0]['coverage'] ?? 0) >= 0.6) return $kw;
        return self::fuse_chunks($kw, $sem, 3);
    }

    /** Fusion: a small keyword-rank bonus + the semantic cosine similarity. */
    private static function fuse_chunks(array $kw, array $sem, $limit = 3) {
        $bonus = [0.35, 0.20, 0.10];
        $pool = [];
        foreach ($kw as $i => $c) {
            $id = (int) ($c['id'] ?? 0);
            if (!$id) continue;
            $pool[$id] = $c;
            $pool[$id]['_fuse'] = $bonus[$i] ?? 0.05;
        }
        foreach ($sem as $c) {
            $id = (int) ($c['id'] ?? 0);
            if (!$id) continue;
            if (!isset($pool[$id])) $pool[$id] = $c;
            $pool[$id]['_fuse'] = ($pool[$id]['_fuse'] ?? 0) + (float) $c['score'];
        }
        uasort($pool, function ($a, $b) { return $b['_fuse'] <=> $a['_fuse']; });
        return array_slice(array_values($pool), 0, $limit);
    }

    /**
     * Translate a Chinese query to an English manual-search query (cached 12h).
     * Uses the same configured chat LLM failover; failures simply return ''.
     */
    public static function translate_search_query($query) {
        $query = (string) $query;
        if (!preg_match('/\p{Han}/u', $query)) return '';
        $key = 'lisun_as_xtr_' . md5(mb_strtolower(trim($query)));
        $hit = get_transient($key);
        if (is_string($hit)) return $hit;
        if (!class_exists('LISUN_Online_Chat_LLM_Failover')) return '';
        $llm = new LISUN_Online_Chat_LLM_Failover();
        if (!$llm->has_providers()) return '';
        $system = 'Translate the after-sales customer message into English for searching an English equipment manual. Keep model numbers and technical terms. Output ONLY the English search query — no explanation, no quotes.';
        $out = $llm->generate($system, [['role' => 'user', 'content' => $query]]);
        $en = trim((string) ($out['response'] ?? ''));
        $en = trim((string) strtok($en, "\n"));
        $en = trim($en, " \"'“”‘’");
        if ($en === '' || mb_strlen($en) > 300) return '';
        set_transient($key, $en, 12 * HOUR_IN_SECONDS);
        return $en;
    }

    /**
     * Manual excerpts (restricted to the verified order's products) for the LLM.
     *
     * @param array $history recent conversation — used as a fallback search query
     *                       when the user's follow-up ("staying low and steady")
     *                       has no keywords on its own.
     * @return array{context:string,sources:array}
     */
    public static function manual_context($profile, $query, $history = []) {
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
        if (self::is_acknowledgement($query)) return ['context' => '', 'sources' => []];

        $chosen = $state['selected_product_code'] ?? '';
        $search_codes = in_array($chosen, $codes, true) ? [$chosen] : self::focus_codes($query, $items);
        if (!$search_codes && count($codes) === 1) $search_codes = $codes;
        if (count($search_codes) !== 1) return ['context' => '', 'sources' => []];

        // Fewer excerpts = less material for the model to spill out. 3 still
        // covers the top troubleshooting section for a normal symptom. The known
        // device name is stripped from the query, and CJK queries are translated
        // to English before search (the manuals are English-only).
        $chunks = self::search_manual_chunks($query, $search_codes, $items);
        if (!$chunks && !empty($history)) {
            // Keyword-less follow-up — search together with the previous real question.
            $prev = self::previous_user_query($history, $query);
            if ($prev !== '') {
                $chunks = self::search_manual_chunks($prev . ' ' . $query, $search_codes, $items);
            }
        }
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
    /**
     * Facts the model needs, and nothing more. Tone comes from the short default
     * persona prompt — we don't stack a second wall of style rules here.
     */
    public static function prompt_block($profile) {
        $state = is_array($profile) ? ($profile['piData'] ?? null) : null;
        if (empty($state['verified'])) return '';

        $items = $state['order']['items'] ?? [];
        $selected = $state['selected_product_code'] ?? '';
        $chosen = null;
        foreach ($items as $it) {
            if (($it['code'] ?? '') === $selected) { $chosen = $it; break; }
        }
        if (!$chosen && count($items) === 1) $chosen = $items[0];

        $lines = ['AFTER-SALES — VERIFIED ORDER (LISUN ERP)'];
        $lines[] = 'PI: ' . ($state['pi_number'] ?? '') . ' — verified.';
        if ($chosen) $lines[] = 'This device: ' . $chosen['code'] . ' — ' . $chosen['name'] . '.';
        if (count($items) > 1) {
            $codes = array_map(function ($it) { return $it['code'] ?? ''; }, $items);
            $lines[] = 'Order items: ' . implode(', ', array_filter($codes)) . '. Only help with this device; if they ask about another one, ask which device they mean.';
        }
        $lines[] = 'Warranty: ' . self::warranty_desc($state['warranty'] ?? []);
        $lines[] = 'Never mention prices, costs or internal ERP details.';
        return implode("\n", $lines);
    }
}
