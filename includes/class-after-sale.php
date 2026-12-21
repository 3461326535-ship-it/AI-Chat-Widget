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

require_once __DIR__ . '/class-conversation.php';
require_once __DIR__ . '/class-model-tokens.php';

class LISUN_Online_Chat_After_Sale {

    const VERIFICATION_TTL = 86400; // 24 hours, independent of message activity.
    const TABLE = 'lisun_pi_checks';

    /** Attachments for the current handle() turn (images = URLs, documents = arrays). */
    private static $attachments = ['images' => [], 'documents' => []];
    private static $current_query = '';
    private static $current_history = [];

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

    /** True once a verified order has consumed the pre-chat form description. */
    private static function form_description_used($sid) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT data FROM " . self::table() . " WHERE session_id = %s", $sid
        ), ARRAY_A);
        if (!$row) return false;
        $data = json_decode((string) ($row['data'] ?? ''), true);
        return is_array($data) && !empty($data['form_used']);
    }

    /**
     * Replace a verified state with a small tombstone after a failed PI switch.
     * It is not a valid verification (get_state() returns null) but remembers
     * that the pre-chat form description was already used, so the next PI
     * attempt must not inherit the old order's problem.
     */
    private static function invalidate_verification($sid) {
        global $wpdb;
        return $wpdb->replace(self::table(), [
            'session_id' => $sid,
            'pi_number' => '',
            'order_id' => '',
            'data' => wp_json_encode(['form_used' => 1]),
            'verified_at' => null,
            'updated_at' => current_time('mysql'),
        ]);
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
            'form_used'  => 1,
        ];
        $items = $state['order']['items'] ?? [];
        // Conversation flow state machine (v1):
        //   choose_device → describe → confirm → guide → (handoff)
        if (count($items) === 1) {
            $state['selected_product_code'] = $items[0]['code'] ?? '';
            $state['flow'] = ['stage' => 'describe'];
        } else {
            $state['flow'] = ['stage' => 'choose_device'];
        }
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
    public static function handle($sid, $query, &$profile, $consult_type = '', $history = [], $images = [], $documents = []) {
        if ($consult_type !== 'after_sale') return null;
        self::$current_query = (string) $query;
        self::$current_history = is_array($history) ? $history : [];

        self::$attachments = [
            'images'    => is_array($images) ? array_values($images) : [],
            'documents' => is_array($documents) ? array_values($documents) : [],
        ];

        global $wpdb;
        unset($profile['piData']);
        $state = self::get_state($sid);
        $verified = $state !== null && !empty($state['verified']);
        if ($verified) $history = self::history_for_order($history, $state);
        self::$current_history = $history;
        $form_used_before = $verified || self::form_description_used($sid);

        $pi = self::extract_pi($query, false);
        if ($pi === '' && !$verified) $pi = self::llm_extract_pi($query, $history);
        $model_not_pi = '';
        if ($pi !== '' && stripos($pi, 'PILS') !== 0 && self::is_known_model_code($pi)) {
            $model_not_pi = $pi;
            $pi = '';
        }
        if ($pi !== '' && (!$verified || strcasecmp($state['pi_number'], $pi) !== 0)) {
            // Once a replacement PI is requested, never silently resume the old one.
            if ($verified && self::invalidate_verification($sid) === false) {
                return self::reply(self::unavailable_text());
            }
            $lookup = LISUN_Chat_Tools::read('verify_order', static fn() => LISUN_Online_Chat_ERP::lookup_pi($pi));
            $res = $lookup['data'] ?? [];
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
                return self::reply(self::fixed_text('no_products_text', 'I found the order, but there are no products listed on it. Could you double-check the PI number?'));
            }
            $res['warranty'] = LISUN_Online_Chat_ERP::warranty_for($res['order']);
            $state = self::save_verified($sid, $res);
            if (!$state) return self::reply(self::unavailable_text());
            $profile['piData'] = $state;
            // A replacement PI starts a new order — never let the planner/engine
            // see symptoms or advice from the previous order.
            $history = self::history_for_order($history, $state);
            self::$current_history = $history;

            // The pre-chat form often already describes the problem. Use it only
            // for the INITIAL verification. On a replacement PI the form message
            // belongs to the old order: use only the text of this message (after
            // the new PI number) or ask for a fresh description.
            $msg_desc = self::description_from_pi_message($query, $pi);
            if ($verified) {
                // Replacement PI: the old form application is not this order's problem.
                $form = $msg_desc;
            } else {
                // Initial verification: use the description supplied with the PI
                // first; fall back to the pre-chat form description only if it
                // was never consumed by an earlier verified order.
                $form = $msg_desc !== '' ? $msg_desc : ($form_used_before ? '' : self::form_problem_text($profile));
            }
            if ($form !== '') {
                $followup = self::start_from_form_text($sid, $state, $profile, $history, $form);
                if ($followup !== null) return self::merge_verified_followup($state, $followup);
            }
            return self::reply(self::verified_text($state), self::order_sources($state), self::verified_messages($state));
        }

        if (!$verified) {
            if ($model_not_pi !== '') return self::reply(self::model_not_pi_text($model_not_pi));
            // Public guidance is safe before verification and should answer all
            // of "where do I find PI", "I don't have it" and download requests
            // without keyword-detecting the customer's intent. No order-specific
            // troubleshooting, warranty, downloads or RAG before verification.
            $email = LISUN_Chat_Reply::public_email();
            return self::reply(preg_match('/\p{Han}/u', $query)
                ? "订单相关的支持或设备专用下载链接需要先核实订单。PI 号可以在形式发票或保修卡上查找；找不到时，请将设备铭牌照片和故障描述发到 {$email}，请技术人员协助。"
                : "Order-specific support or a device-specific software download link requires a verified order. You can find the PI number on your proforma invoice or warranty card. If you don't have it, email {$email} with a photo of the nameplate and a description of the issue and our technicians can help.");
        }

        $items = $state['order']['items'];
        $state = self::ensure_flow($state);
        $stage = $state['flow']['stage'] ?? 'describe';

        if ($stage === 'handoff') {
            $profile['piData'] = $state;
            return self::reply(self::handoff_text());
        }
        if ($stage === 'handoff_pending') {
            // Previous email delivery failed (or cron is still trying): retry now.
            $profile['piData'] = $state;
            return self::attempt_handoff_delivery($sid, $state, $profile);
        }

        // Experimental after-sales tool loop: after PI verification and the
        // terminal handoff states, let the model call order-bound tools directly.
        // A null result falls back to the established stage machine below.
        if (class_exists('LISUN_Chat_After_Sale_Tool_Loop') && LISUN_Chat_After_Sale_Tool_Loop::enabled()) {
            $profile['piData'] = $state;
            $loop_reply = LISUN_Chat_After_Sale_Tool_Loop::handle($sid, $query, $state, $profile, $history,
                self::$attachments['images'] ?? [], self::$attachments['documents'] ?? []);
            if (is_array($loop_reply)) return $loop_reply;
        }

        // Once a device is chosen, only an explicit model code or a multi-word
        // name match may switch it. A generic word from a symptom ("temperature")
        // must not jump to another instrument (it matched TMP-8 before).
        $has_device = !empty($state['selected_product_code']);
        $numeric_ok = !$has_device || $stage === 'choose_device';
        $focus = self::focus_codes($query, $items, $has_device ? 2 : 1, $numeric_ok);
        if (!$focus && $numeric_ok && preg_match('/^\s*(?:#|no\.?\s*)?\d{1,2}[.)]?\s*$/i', $query)) {
            return self::reply(self::fixed_text('invalid_number_text', "I don't see a number like that on your order. Which instrument is it? The model name or a quick description is fine."));
        }
        if (count($focus) > 1) {
            $names = [];
            foreach ($items as $it) {
                if (in_array($it['code'], $focus, true)) $names[] = $it['name'] . ' (' . $it['code'] . ')';
            }
            return self::reply('Your order has ' . implode(' and ', $names) . ' — which one do you mean?');
        }
        if ($focus && ($state['selected_product_code'] ?? '') !== $focus[0]) {
            $pending = $state['flow']['form_pending'] ?? '';
            $pending_att = $state['flow']['pending_attachments'] ?? null;
            $state['selected_product_code'] = $focus[0];
            // another device → start the clarification over (keep the verify boundary)
            $state = self::reset_flow_keeping_boundary($state, 'describe');
            if (!$has_device) {
                // First selection of this order: inherit what was said/uploaded
                // while the device was still unknown.
                if ($pending !== '') $state['flow']['form_pending'] = $pending;
                if (!empty($pending_att)) $state['flow']['pending_attachments'] = $pending_att;
            }
            // An active switch from device A to device B drops A's evidence.
            self::persist_state($sid, $state);
            $stage = 'describe';
        }
        if (empty($state['selected_product_code'])) {
            if (count($items) === 1) {
                $state['selected_product_code'] = $items[0]['code'] ?? '';
                $state = self::ensure_flow($state);
                $stage = $state['flow']['stage'] ?? 'describe';
            } else {
                // They wrote a symptom / uploaded evidence before picking a
                // device: keep both until the selection turn.
                $has_att = !empty(self::$attachments['images']) || !empty(self::$attachments['documents']);
                $pending_text = self::form_problem_text(['application' => $query]);
                $generic = ['help','support','assist','hello','hi','hey','thanks','thank','ok','okay','please','test'];
                $keep_text = $pending_text !== '' && ($has_att
                    || (!in_array(mb_strtolower(trim($pending_text)), $generic, true)
                        && (count(preg_split('/\s+/u', trim($pending_text))) >= 2 || mb_strlen(trim($pending_text)) >= 5)));
                if ($keep_text) {
                    $prev = trim((string) ($state['flow']['form_pending'] ?? ''));
                    $state['flow']['form_pending'] = $prev !== '' ? trim($prev . "\n" . $pending_text) : $pending_text;
                }
                if ($has_att) {
                    self::restore_pending_attachments($state);
                    $state['flow']['pending_attachments'] = self::$attachments;
                }
                if (!empty($state['flow']['form_pending']) || !empty($state['flow']['pending_attachments'])) {
                    self::persist_state($sid, $state);
                }
                $profile['piData'] = $state;
                return self::reply(self::fixed_text('which_device_text', 'Which instrument are you having trouble with? You can tell me the model, or just describe what it looks like.'));
            }
        }

        // Once a device is selected, consume any description saved while waiting
        // for the device choice. A mixed reply ("AA-12, only during startup")
        // also adds new symptom details — combine them instead of dropping the
        // earlier description.
        $pending = trim((string) ($state['flow']['form_pending'] ?? ''));
        // Only an actual device match in this message may take the selection-ack path;
        // a plain "yes" answering a diagnostic question must reach the planner.
        $selection_only = !empty($focus) && self::is_device_selection_only($query, $items, [$state['selected_product_code']], $numeric_ok);
        if ($stage === 'describe' && $pending !== '') {
            $sel = self::selected_device($state);
            $desc = $selection_only ? $pending : trim($pending . "\n" . $query);
            unset($state['flow']['form_pending']);
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            $followup = self::route_turn($sid, $desc, $state, $profile, $history) ?? self::flow_describe($sid, $desc, $state, $profile, $history);
            if ($selection_only) {
                $ack = 'Got it — the ' . ($sel['name'] ?? $state['selected_product_code'])
                     . ' (' . $state['selected_product_code'] . ').';
                $msgs = array_merge([['type' => 'text', 'content' => $ack]], $followup['messages'] ?? self::text_to_messages((string) $followup['response']));
                return self::reply($ack . "\n\n" . $followup['response'], $followup['sources'] ?? [], $msgs);
            }
            return $followup;
        }

        // A message that only names the device → acknowledge and ask what's wrong.
        if ($stage === 'describe' && $selection_only) {
            if (!empty(self::$attachments['images']) || !empty(self::$attachments['documents'])) {
                // Device selection + upload in the same turn: keep this evidence
                // for the description that follows.
                self::restore_pending_attachments($state);
                $state['flow']['pending_attachments'] = self::$attachments;
                self::persist_state($sid, $state);
            }
            $sel = self::selected_device($state);
            $profile['piData'] = $state;
            return self::reply('Got it — the ' . ($sel['name'] ?? $state['selected_product_code'])
                . ' (' . $state['selected_product_code'] . "). What's it doing?");
        }

        $planned = self::route_turn($sid, $query, $state, $profile, $history);
        if ($planned !== null) return $planned;

        switch ($stage) {
            case 'describe': return self::flow_describe($sid, $query, $state, $profile, $history);
            case 'confirm':  return self::flow_confirm($sid, $query, $state, $profile, $history);
            case 'guide':    return self::flow_guide($sid, $query, $state, $profile, $history);
        }
        $profile['piData'] = $state;
        return null;
    }

    /** One bounded decision per eligible turn. No replay of a completed action. */
    private static function route_turn($sid, $query, array $state, &$profile, $history) {
        if (LISUN_Chat_Orchestrator::mode('after_sale') === 'legacy') return null;
        if (empty($state['verified']) || !self::selected_device($state)) return null;
        $saved = self::$attachments;
        self::restore_pending_attachments($state);
        $context = LISUN_Chat_Context::turn($query, $history, $state, self::planner_documents_text());
        $plan = LISUN_Chat_Orchestrator::decide('after_sale', $context, $state, self::$attachments['images']);
        if (!$plan) {
            self::$attachments = $saved;
            return null;
        }

        // Re-check after the network round trip. A switch/expiry invalidates this plan.
        $current = self::get_state($sid);
        if (!$current || $current['pi_number'] !== $state['pi_number']
            || ($current['checked_at'] ?? '') !== ($state['checked_at'] ?? '')
            || ($current['selected_product_code'] ?? '') !== $state['selected_product_code']
            || ($current['flow'] ?? []) !== ($state['flow'] ?? [])) {
            return self::reply(self::unavailable_text());
        }
        // The model reads the customer's wording ("the first one", "actually
        // the ZRS-3H", "the SG61000-5 from another order"). It may only
        // propose a device code; this server validates it against the order.
        $order_items = $state['order']['items'] ?? [];
        $device_hint = isset($plan['device']) ? trim((string) $plan['device']) : '';
        $device_code = '';
        if ($device_hint !== '') {
            foreach ($order_items as $it) {
                $code = (string) ($it['code'] ?? '');
                if ($code !== '' && (LISUN_Online_Chat_Model_Tokens::normalise($code) === LISUN_Online_Chat_Model_Tokens::normalise($device_hint)
                    || strcasecmp((string) ($it['name'] ?? ''), $device_hint) === 0)) {
                    $device_code = $code;
                    break;
                }
            }
            if ($device_code === '') {
                return self::outside_order_reply($device_hint);
            }
        }
        if (method_exists('LISUN_Online_Chat_Engine', 'mentioned_product_codes')) {
            $on_order = array_map(static fn($code) => LISUN_Online_Chat_Model_Tokens::normalise($code), array_column($order_items, 'code'));
            $mentioned = LISUN_Online_Chat_Engine::mentioned_product_codes($query);
            foreach ($mentioned as $mention) {
                if (!in_array(LISUN_Online_Chat_Model_Tokens::normalise($mention), $on_order, true)) return self::outside_order_reply($mention);
            }
        }
        $device_changed = $device_code !== '' && $device_code !== ($state['selected_product_code'] ?? '');
        if ($device_changed) {
            $state['selected_product_code'] = $device_code;
            $profile['piData'] = $state;
            $current['selected_product_code'] = $device_code;
        }
        if ($device_changed || !$plan['continuation']) {
            // Only the planner needs to see both issues. Drop prior evidence even
            // from the history used by manual lookup and subsequent turns.
            self::$attachments = $saved;
            $state = self::reset_flow_keeping_boundary($state, 'describe');
            $context['pending'] = '';
            $last = end($history);
            if (($last['role'] ?? '') === 'user' && !empty($last['id'])) {
                $state['flow']['issue_msg_id'] = (int) $last['id'];
            }
            $history = [];
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
        }
        $profile['piData'] = $state;
        switch ($plan['action']) {
            case 'warranty':
                return self::reply(self::warranty_text($current['warranty']));
            case 'request_support':
                return self::request_support($sid, $state, $profile, $history, $query);
            case 'get_download_links':
                return self::software_links_reply($sid, $state, $profile, $history)
                    ?? self::handoff($sid, $state, $profile, 'no_manual_guidance');
            case 'resolved':
                $state = self::reset_flow_keeping_boundary($state, 'describe');
                self::persist_state($sid, $state);
                $profile['piData'] = $state;
                return self::reply(self::fixed_text('solved_text', 'Glad I could help.'));
            case 'clarify':
                $state['flow']['pending_description'] = mb_substr(trim($context['pending'] . "\n" . $query), -1500);
                $state['flow']['pending_attachments'] = self::$attachments;
                self::persist_state($sid, $state);
                $profile['piData'] = $state;
                return self::reply($plan['question']);
            case 'search_manual':
                $flow = $state['flow'];
                $attempts = $plan['continuation'] && ($flow['intent'] ?? '') !== 'download'
                    ? (int) ($flow['attempts'] ?? 0) : 0;
                if ($plan['step_failed'] && $attempts >= self::MAX_GUIDE_ATTEMPTS) {
                    return self::handoff($sid, $state, $profile, 'manual_steps_exhausted');
                }
                $previous = $plan['continuation'] ? self::summary_query($flow['summary'] ?? []) : '';
                $issue = mb_substr(trim($previous . "\n" . $context['pending'] . "\n" . $query), -2000);
                $state = self::reset_flow_keeping_boundary($state, 'guide');
                $state['flow'] += ['intent' => 'troubleshoot', 'summary' => ['symptoms' => [$issue]],
                    'attempts' => $attempts ? $attempts + (int) $plan['step_failed'] : 1, 'last_query' => $issue];
                self::persist_state($sid, $state);
                return self::engine_answer($sid, $state, $profile, $issue, $history);
        }
        return null;
    }

    public static function outside_order_reply($model) {
        $email = LISUN_Chat_Reply::public_email();
        return self::reply("I can only provide downloads and support for the products on the order verified by this PI. {$model} is not on this order. Please use the PI from its own order, or contact {$email}.");
    }

    /** Record a device explicitly resolved through an after-sales tool call. */
    public static function select_product_for_tool($sid, array &$state, $code) {
        foreach (($state['order']['items'] ?? []) as $it) {
            if (LISUN_Online_Chat_Model_Tokens::normalise((string) ($it['code'] ?? '')) !== LISUN_Online_Chat_Model_Tokens::normalise($code)) continue;
            $canonical = (string) $it['code'];
            if (($state['selected_product_code'] ?? '') === $canonical) return true;
            $state['selected_product_code'] = $canonical;
            $state = self::reset_flow_keeping_boundary($state, 'describe');
            self::persist_state($sid, $state);
            return true;
        }
        return false;
    }

    /* ── use the pre-chat form's message as the first description ── */

    /** The form message, or '' if neither a greeting nor a real description. */
    private static function form_problem_text($profile) {
        $form = trim((string) ($profile['application'] ?? ''));
        if ($form === '') return '';
        $norm = mb_strtolower(trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $form))));
        if ($norm === '' || mb_strlen($norm) < 3) return '';
        if (preg_match('/^(hi|hello|hey|hi there|hello there|good (morning|afternoon|evening)|dear\b.{0,20}|你好|您好|在吗)[ !.,]*$/u', $norm)) return '';
        return $form;
    }

    /** Text of a PI-switch message with the PI number removed ('' if no real description). */
    private static function description_from_pi_message($query, $pi) {
        $q = (string) $query;
        if ((string) $pi !== '') $q = preg_replace('/' . preg_quote((string) $pi, '/') . '/i', ' ', $q);
        // Every PI number in the message is an identifier, not a symptom description.
        $q = preg_replace('/\bPILS[A-Z0-9-]{3,30}\b/i', ' ', $q);
        $q = preg_replace('/\b(?:P\.?\s*I\.?)(?:\s*(?:NO\.?|NUMBER|#))?\s*[:#-]?\s*/i', ' ', $q);
        $q = trim(preg_replace('/\s+/u', ' ', $q));
        $q = preg_replace('/^(?:and|also|but|plus)\b[\s,;:\-–—]*/iu', '', $q);
        if (self::is_pi_boilerplate($q)) return '';
        return self::form_problem_text(['application' => $q]);
    }

    /** True when the leftover text is just PI/order intro filler, not a symptom. */
    private static function is_pi_boilerplate($q) {
        $q = trim(mb_strtolower((string) $q));
        if ($q === '') return true;
        if (preg_match('/\p{Han}/u', $q)) {
            $zh = preg_replace('/[^\p{Han}]/u', '', $q);
            $free = str_replace(['这是我的', '我的', '这个', '就是', '订单', '发票', '保修卡', '号码', '编号', '请', '帮我', '查一下', '看一下', '是', '的', '号'], '', $zh);
            return $free === '';
        }
        $tokens = preg_split('/[^a-z0-9]+/i', $q, -1, PREG_SPLIT_NO_EMPTY);
        $boiler = ['here','is','are','was','this','that','it','its','my','the','a','an','of','for','to','on','in','from','at','with','and','or',
            'pi','p','i','number','no','order','invoice','warranty','card','please','see','find','check','look','below','attached',
            'photo','picture','screenshot','thanks','thank','you','hi','hello','im','can','could','help','your','me','mine','have','has',
            'got','sent','send','note','as','about','regarding','am','new','old'];
        $content = 0;
        foreach ($tokens as $t) {
            if (in_array($t, $boiler, true)) continue;
            if (strlen($t) >= 2) $content++;
        }
        return $content === 0;
    }

    /** Feed the form message into the normal planner path straight after PI verification. */
    private static function start_from_form_text($sid, array $state, &$profile, $history, $form) {
        $items = $state['order']['items'] ?? [];
        if (empty($state['selected_product_code']) && count($items) > 1) {
            $focus = self::focus_codes($form, $items, 1);
            if (count($focus) !== 1) {
                // Device not clear from the form → still ask which device, but
                // remember the description so selecting it doesn't re-ask.
                $state['flow']['form_pending'] = $form;
                if (!empty(self::$attachments['images']) || !empty(self::$attachments['documents'])) {
                    $state['flow']['pending_attachments'] = self::$attachments;
                }
                self::persist_state($sid, $state);
                $profile['piData'] = $state;
                return null;
            }
            $state['selected_product_code'] = $focus[0];
            $state = self::reset_flow_keeping_boundary($state, 'describe');
            self::persist_state($sid, $state);
        }
        $profile['piData'] = $state;
        return self::route_turn($sid, $form, $state, $profile, $history) ?? self::flow_describe($sid, $form, $state, $profile, $history);
    }

    /** verified order bubbles (without the trailing question) + the planner's reply. */
    private static function merge_verified_followup(array $state, array $followup) {
        $msgs = self::verified_messages($state);
        array_pop($msgs); // drop the trailing "What's going on with it?" / "Which one…"
        $msgs = array_merge($msgs, $followup['messages'] ?? self::text_to_messages((string) ($followup['response'] ?? '')));
        $texts = [];
        foreach ($msgs as $m) { if (($m['type'] ?? 'text') !== 'status') $texts[] = $m['content']; }
        $sources = array_merge(self::order_sources($state), $followup['sources'] ?? []);
        return self::reply(implode("\n\n", $texts), $sources, $msgs);
    }

    /* ── after-sale conversation state machine (v1) ─────────── */

    const MAX_GUIDE_ATTEMPTS = 3;

    private static function persist_state($sid, array $state) {
        global $wpdb;
        $where = ['session_id' => $sid];
        if (isset($state['pi_number'])) $where['pi_number'] = $state['pi_number'];
        $saved = $wpdb->update(self::table(), [
            'data' => wp_json_encode($state), 'updated_at' => current_time('mysql'),
        ], $where);
        return $saved !== false;
    }

    private static function ensure_flow(array $state) {
        if (empty($state['flow']) || !is_array($state['flow']) || empty($state['flow']['stage'])) {
            $items = $state['order']['items'] ?? [];
            $sel = $state['selected_product_code'] ?? '';
            if ($sel === '' && count($items) === 1) $sel = $items[0]['code'] ?? '';
            $state['selected_product_code'] = $sel;
            $state['flow'] = ['stage' => $sel !== '' ? 'describe' : 'choose_device'];
        }
        return $state;
    }

    /** Restore evidence saved from the description turn when this turn carries none. */
    private static function restore_pending_attachments(array $state) {
        if (empty($state['flow']['pending_attachments'])) return;
        $pa = $state['flow']['pending_attachments'];

        // Merge earlier evidence with what was uploaded this turn — never discard
        // one set just because the other is non-empty (images are capped at 3).
        $pa_imgs = array_values(array_filter((array) ($pa['images'] ?? []), 'is_string'));
        $cur_imgs = array_values(array_filter((array) (self::$attachments['images'] ?? []), 'is_string'));
        self::$attachments['images'] = array_slice(array_values(array_unique(array_merge($pa_imgs, $cur_imgs))), 0, 3);

        $pa_docs = is_array($pa['documents'] ?? null) ? $pa['documents'] : [];
        $cur_docs = is_array(self::$attachments['documents'] ?? null) ? self::$attachments['documents'] : [];
        $seen = [];
        $docs = [];
        foreach (array_merge($pa_docs, $cur_docs) as $doc) {
            $key = is_scalar($doc) ? (string) $doc : md5((string) json_encode($doc));
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $docs[] = $doc;
        }
        self::$attachments['documents'] = $docs;
    }

    /** Reset flow for a new stage while keeping this order's verification boundary. */
    private static function reset_flow_keeping_boundary(array $state, $stage) {
        $boundary = (int) ($state['flow']['verify_msg_id'] ?? 0);
        $issue = (int) ($state['flow']['issue_msg_id'] ?? 0);
        $state['flow'] = ['stage' => $stage];
        if ($boundary > 0) $state['flow']['verify_msg_id'] = $boundary;
        if ($issue > 0) $state['flow']['issue_msg_id'] = $issue;
        return $state;
    }

    // Fail closed for old sessions without message IDs. Never parse display text.
    private static function history_for_order(array $history, array $state) {
        return LISUN_Chat_Context::for_order($history, $state);
    }

    /** Record the assistant message id that starts this verified order's segment. */
    public static function note_verification_boundary($sid, $message_id) {
        $state = self::get_state($sid);
        if (!$state || empty($state['verified']) || (int) $message_id <= 0) return;
        if (!empty($state['flow']['verify_msg_id'])) return;
        $state['flow']['verify_msg_id'] = (int) $message_id;
        self::persist_state($sid, $state);
    }

    private static function selected_device(array $state) {
        $sel = $state['selected_product_code'] ?? '';
        foreach (($state['order']['items'] ?? []) as $it) {
            if (($it['code'] ?? '') === $sel) return $it;
        }
        return null;
    }

    /** Call the failover LLM and return the raw text reply ('' on failure). */
    private static function llm_text($system, $user, $images = []) {
        if (!class_exists('LISUN_Online_Chat_LLM_Failover')) return '';
        try {
            $llm = new LISUN_Online_Chat_LLM_Failover();
            if (!$llm->has_providers()) return '';
            $out = $llm->generate($system, [['role' => 'user', 'content' => $user]], $images);
        } catch (\Throwable $e) {
            return '';
        }
        return trim((string) ($out['response'] ?? ''));
    }

    /** Extracted text of this turn's uploaded documents, for the planner prompt. */
    private static function planner_documents_text($max_chars = 3000) {
        if (empty(self::$attachments['documents'])) return '';
        $parts = [];
        foreach (self::$attachments['documents'] as $doc) {
            if (!is_array($doc)) continue;
            $text = trim((string) ($doc['text'] ?? ''));
            if ($text === '') continue;
            $parts[] = '[Document: ' . ($doc['filename'] ?? 'document') . ']' . "\n" . mb_substr($text, 0, 2000);
        }
        if (!$parts) return '';
        return "\n\nAttached document text:\n" . mb_substr(implode("\n\n", $parts), 0, $max_chars);
    }

    /** Call the failover LLM and parse a JSON reply, or null on failure. */
    private static function llm_json($system, $user, $images = []) {
        $txt = self::llm_text($system, $user, $images);
        if ($txt === '') return null;
        $txt = preg_replace('/^```(?:json)?\s*|\s*```\s*$/m', '', $txt);
        $j = json_decode($txt, true);
        if (!is_array($j) && preg_match('/\{.*\}/s', $txt, $m)) $j = json_decode($m[0], true);
        return is_array($j) ? $j : null;
    }

    /** True when the recent customer messages are English (Latin, no Han). */
    private static function customer_language_is_english(array $history, $query = '') {
        $sample = (string) $query;
        $n = 0;
        for ($i = count($history) - 1; $i >= 0 && $n < 6; $i--) {
            if (($history[$i]['role'] ?? '') !== 'user') continue;
            $sample .= ' ' . (string) ($history[$i]['content'] ?? '');
            $n++;
        }
        return $sample !== '' && !preg_match('/\p{Han}/u', $sample) && preg_match('/[A-Za-z]{2,}/', $sample);
    }

    /** If the customer writes English but the reply contains Chinese, rewrite it in English. */
    private static function enforce_reply_language($text, array $history, $query = '', $fallback = '') {
        $text = (string) $text;
        if ($text === '') return $text;
        if ($query === '') $query = self::$current_query;
        $query = (string) $query;
        $reply_has_han = (bool) preg_match('/\p{Han}/u', $text);
        if (preg_match('/\p{Han}/u', $query) && !$reply_has_han) {
            $translated = self::llm_text(
                'Translate the customer-service message below into Chinese. Preserve URLs, model numbers and line breaks. Output only the translation.',
                $text
            );
            if ($translated !== '' && preg_match('/\p{Han}/u', $translated)) return trim($translated, " \t\n\r\0\x0B\"'");
            return $fallback !== '' ? $fallback : $text;
        }
        if (!$reply_has_han) return $text;
        if (!self::customer_language_is_english($history, $query)) return $text;
        $translated = self::llm_text(
            'Rewrite the following message in natural English. Keep the same meaning, tone and brevity. Output only the rewritten message, no quotes, no notes.',
            $text
        );
        if ($translated !== '' && !preg_match('/\p{Han}/u', $translated)) {
            return trim($translated, " \t\n\r\0\x0B\"'");
        }
        return $fallback;
    }

    private static function planner_history(array $history, $max = 10) {
        $out = [];
        foreach (array_slice($history, -$max) as $m) {
            $role = ($m['role'] ?? '') === 'user' ? 'Customer' : 'Assistant';
            $text = trim(preg_replace('/\s+/u', ' ', (string) ($m['content'] ?? '')));
            if ($text === '') continue;
            $out[] = $role . ': ' . mb_substr($text, 0, 500);
        }
        return implode("\n", $out);
    }

    /** describe → 从客户零散的话里归纳 {symptoms,goal}，然后必须反问确认。 */
    private static function flow_describe($sid, $query, array $state, &$profile, $history) {
        self::restore_pending_attachments($state);
        $device = self::selected_device($state);
        $dev = $device ? ($device['name'] . ' (' . $device['code'] . ')') : '';
        $sys = "You are the after-sales dialogue planner for LISUN. The customer's device is: {$dev}.\n"
             . "You must understand their problem before anyone answers. Read the conversation. "
             . "Return ONLY JSON (no markdown):\n"
             . '{"ready": true|false, "need_confirm": true|false, "intent": "download|troubleshoot|unclear", "symptoms": ["..."], "goal": "...", "confirmation": "...", "question": "..."}' . "\n"
             . "Also set intent = what the customer wants THIS turn: download = they explicitly want a software/driver download link; troubleshoot = they want help fixing or handling a problem; unclear = you cannot tell. Decide from the latest message with the conversation context, not keywords alone. A fault description such as software won't open is troubleshoot; where can I download it is download. If a short follow-up like and the driver? cannot be resolved from the previous message, use unclear. intent must be one of these English values.\n"
             . "ready=true when you have enough to restate their problem. "
             . "need_confirm=true ONLY when the request is ambiguous, incomplete, or you might have misread something. "
             . "If the request is already clear and specific (you can state the device + symptom/goal with no doubt), set need_confirm=false — do NOT ask for confirmation. "
             . "When need_confirm=true: confirmation = a SHORT natural message restating the device/symptom/goal and asking whether you understood correctly. Keep it brief; don't repeat the PI or warranty details. "
             . "Do NOT give advice or next steps. Write in the customer's language. Do not invent anything. "
             . "If not ready, ask a short question in 'question'.\n";
        // Description collected before a clarification question (usually the
        // pre-chat form text) must survive into the next planner call.
        $pending_desc = trim((string) ($state['flow']['pending_description'] ?? ''));
        $j = self::llm_json($sys, "Conversation:\n" . self::planner_history($history)
            . ($pending_desc !== '' ? "\n\nEarlier description from the customer: {$pending_desc}" : '')
            . "\n\nCustomer's latest message: {$query}" . self::planner_documents_text(),
            self::$attachments['images']);

        if (!$j) {  // planner unavailable — still ask for confirmation in simple words
            $j = ['ready' => true, 'need_confirm' => true, 'symptoms' => [$query], 'goal' => '',
                  'confirmation' => "Just to make sure I've got this right — {$query}. Is that correct?"];
        }

        $intent = self::normalize_intent($j['intent'] ?? '');
        $state['flow']['intent'] = $intent;
        if ($intent === 'download') {
            $sym = array_values(array_filter(array_map('trim', (array) ($j['symptoms'] ?? [$query])), 'strlen'));
            if (!$sym) $sym = [$query];
            $state['flow']['summary'] = ['symptoms' => $sym, 'goal' => trim((string) ($j['goal'] ?? ''))];
            $dl = self::software_links_reply($sid, $state, $profile, $history);
            if ($dl !== null) return $dl;
            return self::handoff($sid, $state, $profile, 'no_manual_guidance');
        }
        if ($intent === 'unclear' && self::selected_software_links($state)) {
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            return self::reply(self::fixed_text('download_clarify_text', 'Just to check — are you asking for the download link, or are you having trouble installing it?'));
        }

        if (empty($j['ready'])) {
            $q = trim((string) ($j['question'] ?? ''));
            $clarify = self::fixed_text('clarify_text', "Could you tell me a little more about what's happening with it?");
            if ($q === '') $q = $clarify;
            $q = self::enforce_reply_language($q, $history, $query, $clarify);
            $pending = trim($pending_desc !== '' ? $pending_desc . ' ' . $query : $query);
            if ($pending !== '') $state['flow']['pending_description'] = $pending;
            if (!empty(self::$attachments['images']) || !empty(self::$attachments['documents'])) {
                $state['flow']['pending_attachments'] = self::$attachments;
            }
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            return self::reply($q);
        }

        $symptoms = array_values(array_filter(array_map('trim', (array) ($j['symptoms'] ?? [$query])), 'strlen'));
        if (!$symptoms) $symptoms = [$query];
        $state['flow']['summary'] = ['symptoms' => $symptoms, 'goal' => trim((string) ($j['goal'] ?? ''))];
        if (isset($state['flow']['pending_description'])) unset($state['flow']['pending_description']);
        if (!empty(self::$attachments['images']) || !empty(self::$attachments['documents'])) {
            // Keep the uploaded evidence for the confirmation turn (it usually
            // has no attachments of its own).
            $state['flow']['pending_attachments'] = self::$attachments;
        }
        $profile['piData'] = $state;

        // 用户 2026-12-15：「说清楚了不需要问，不清楚才确认」
        $need_confirm = !isset($j['need_confirm']) ? true : !empty($j['need_confirm']);
        if (!$need_confirm) {
            return self::answer_confirmed_issue($sid, $state, $profile, $history);
        }

        $confirm = trim((string) ($j['confirmation'] ?? ''));
        if ($confirm === '') $confirm = 'I understand: ' . implode('; ', $symptoms) . '. Is that right?';
        $confirm = self::enforce_reply_language($confirm, $history, $query, 'I understand: ' . implode('; ', $symptoms) . '. Is that right?');
        $state['flow']['confirmation'] = $confirm;
        $state['flow']['stage'] = 'confirm';
        self::persist_state($sid, $state);
        $profile['piData'] = $state;
        return self::reply($confirm);
    }

    /** confirm → 只有客户确认“对”才回答；纠正就更新归纳再确认。 */
    private static function flow_confirm($sid, $query, array $state, &$profile, $history) {
        $flow = $state['flow'];
        // Bring back evidence uploaded while describing the problem: the
        // confirmation turn itself usually carries no new attachments.
        self::restore_pending_attachments($state);
        if (!empty(self::$attachments['images']) || !empty(self::$attachments['documents'])) {
            // Persist the merged set (pending + newly uploaded this turn).
            $state['flow']['pending_attachments'] = self::$attachments;
            self::persist_state($sid, $state);
        }
        $sys = "You are the after-sales dialogue planner for LISUN.\n"
             . "The assistant sent this message asking the customer to confirm its understanding:\n<<<\n"
             . ($flow['confirmation'] ?? '') . "\n>>>\n"
             . "Decide whether the customer: confirms it (confirm), corrects it (correct), or neither (unclear).\n"
             . "Return ONLY JSON: {\"decision\":\"confirm|correct|unclear\", \"intent\":\"download|troubleshoot|unclear\", \"symptoms\":[\"...\"], \"goal\":\"...\", \"message\":\"...\"}.\n"
             . "Also set intent for the customer's latest reply: download = explicitly wants a software/driver download link; troubleshoot = wants help fixing or handling a problem; unclear = cannot tell. If they just confirm, keep the intent of the request being confirmed (previous intent: " . ($flow['intent'] ?? '') . "). Judge meaning from the conversation, not keywords alone.\n"
             . "If correct: give corrected symptoms/goal and a fresh natural confirmation question in message. "
             . "If unclear: message = one short clarifying question; if unsure whether they want a download link or installation help, ask exactly that. Write in the customer's language.\n";
        $j = self::llm_json($sys,
            "Customer replied: {$query}" . self::planner_documents_text(),
            self::$attachments['images']);

        if (!$j) {
            if (self::looks_affirmative($query)) {
                return self::answer_confirmed_issue($sid, $state, $profile, $history);
            }
            $profile['piData'] = $state;
            return self::reply(($flow['confirmation'] ?? "Is my understanding correct?"));
        }

        $intent = self::normalize_intent($j['intent'] ?? '');
        if ($intent === '') $intent = (string) ($state['flow']['intent'] ?? '');
        $state['flow']['intent'] = $intent;
        if ($intent === 'download') {
            $dl = self::software_links_reply($sid, $state, $profile, $history);
            if ($dl !== null) return $dl;
        }
        if ($intent === 'unclear' && self::selected_software_links($state)) {
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            return self::reply(self::fixed_text('download_clarify_text', 'Just to check — are you asking for the download link, or are you having trouble installing it?'));
        }

        $decision = strtolower(trim((string) ($j['decision'] ?? '')));
        if ($decision === 'confirm') {
            return self::answer_confirmed_issue($sid, $state, $profile, $history);
        }
        if ($decision === 'correct') {
            $sum = $state['flow']['summary'] ?? [];
            $sy = array_values(array_filter(array_map('trim', (array) ($j['symptoms'] ?? [])), 'strlen'));
            if ($sy) $sum['symptoms'] = $sy;
            if (isset($j['goal']) && trim((string) $j['goal']) !== '') $sum['goal'] = trim((string) $j['goal']);
            $state['flow']['summary'] = $sum;
            $msg = trim((string) ($j['message'] ?? ''));
            if ($msg === '') $msg = "Thanks — let me make sure I've got this right: " . implode('; ', $sum['symptoms'] ?? []) . '. Is that correct?';
            $msg = self::enforce_reply_language($msg, $history, $query, "Thanks — let me make sure I've got this right: " . implode('; ', $sum['symptoms'] ?? []) . '. Is that correct?');
            $state['flow']['confirmation'] = $msg;
            $state['flow']['stage'] = 'confirm';
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            return self::reply($msg);
        }
        $msg = trim((string) ($j['message'] ?? ''));
        $confirm_unclear = self::fixed_text('confirm_unclear_text', 'Sorry — could you confirm whether what I described is right?');
        if ($msg === '') $msg = $confirm_unclear;
        $msg = self::enforce_reply_language($msg, $history, $query, $confirm_unclear);
        self::persist_state($sid, $state);
        $profile['piData'] = $state;
        return self::reply($msg);
    }

    private static function looks_affirmative($q) {
        $q = mb_strtolower(trim((string) $q));
        if ($q === '') return false;
        return (bool) preg_match('/^(yes|yeah|yep|yup|correct|right|confirmed|sure|ok|okay|对的?|是的?|嗯|没错|正确|对|是这样|好的|可以)$/u', $q)
            || (bool) preg_match('/(is correct|that\'s right|that is right|说得对|没错|完全正确|就是这样)/u', $q);
    }

    private static function summary_query(array $sum) {
        $parts = [];
        foreach ((array) ($sum['symptoms'] ?? []) as $s) if (trim((string) $s) !== '') $parts[] = trim((string) $s);
        if (trim((string) ($sum['goal'] ?? '')) !== '') $parts[] = trim((string) $sum['goal']);
        return implode('; ', $parts);
    }

    /** 客户已确认真实问题 → 先查手册：没有对症指引就直接转人工；有才回答。 */
    /**
     * Download links are their own branch: reply directly with the selected
     * device's link(s), without calling the troubleshooting model.
     */
    private static function software_links_reply($sid, array $state, &$profile, $history = []) {
        $links = self::selected_software_links($state);
        if (!$links) return null;
        $code = (string) ($state['selected_product_code'] ?? '');
        $text = self::fixed_text('download_text', "Here is the software download link for {code}:\n{links}");
        $text = str_replace(['{code}', '{links}'], [$code, implode("\n", $links)], $text);
        $url = '';
        if (preg_match('#https?://[^\s)]+#', implode(' ', $links), $m)) $url = $m[0];
        $state['flow']['stage'] = 'guide';
        $state['flow']['attempts'] = 1;
        $state['flow']['last_query'] = 'software download link';
        $state['flow']['last_answer'] = $text;
        $state['flow']['intent'] = 'download';
        self::persist_state($sid, $state);
        $profile['piData'] = $state;
        return self::reply($text, [[
            'nameEn'       => 'Manual: ' . $code . ' — Software download link',
            'code'         => $code,
            'categoryName' => 'Manual',
            'score'        => 1.0,
            'url'          => $url,
        ]], self::text_to_messages($text));
    }

    private static function answer_confirmed_issue($sid, array $state, &$profile, $history) {
        self::restore_pending_attachments($state);
        $q = self::summary_query($state['flow']['summary'] ?? []);
        if ($q === '') $q = 'the reported problem';
        $profile['piData'] = $state;
        $state['flow']['stage'] = 'guide';
        $state['flow']['attempts'] = 1;
        $state['flow']['last_query'] = $q;
        // Consumed: self::$attachments still holds them for this answer call.
        unset($state['flow']['pending_attachments']);
        self::persist_state($sid, $state);
        $profile['piData'] = $state;
        return self::engine_answer($sid, $state, $profile, $q, $history);
    }

    private static function engine_answer($sid, array $state, &$profile, $query, $history) {
        if (!class_exists('LISUN_Online_Chat_Engine') || !class_exists('LISUN_Online_Chat_Session')) {
            return self::reply(LISUN_Chat_Reply::message('aftersale_manual_unavailable_text'));
        }
        $profile['piData'] = $state;
        $intent = (string) ($state['flow']['intent'] ?? '');

        // Download is a separate branch: a clear per-turn request gets the link
        // directly, with no troubleshooting model call.
        if ($intent === 'download') {
            $dl = self::software_links_reply($sid, $state, $profile, $history);
            if ($dl !== null) return $dl;
            return self::handoff($sid, $state, $profile, 'no_manual_guidance');
        }
        // The planner could not tell download vs troubleshooting: ask one short
        // clarifying question instead of guessing or calling the model.
        if ($intent === 'unclear' && self::selected_software_links($state)) {
            return self::reply(self::fixed_text('download_clarify_text', 'Just to check — are you asking for the download link, or are you having trouble installing it?'));
        }

        // Shared gate for the first answer and follow-up steps: only an actual
        // manual body excerpt can support troubleshooting guidance.
        $lookup = LISUN_Chat_Tools::read('search_manual', static fn() => self::manual_context($profile, $query, $history));
        $ctx = $lookup['data'] ?? [];
        if (!self::manual_context_has_body($ctx)) {
            return self::handoff($sid, $state, $profile, 'manual_cannot_answer');
        }
        $res = LISUN_Online_Chat_Engine::generate_response(
            $query, $history,
            LISUN_Online_Chat_Session::build_profile_context($profile),
            'after_sale', self::$attachments['images'], self::$attachments['documents'], $profile,
            null, $ctx
        );
        $text = (string) ($res['response'] ?? '');
        if (($res['source'] ?? '') === 'fallback' || $text === '' || strpos($text, '[[HANDOFF]]') !== false) {
            return self::handoff($sid, $state, $profile, 'manual_cannot_answer');
        }
        $text = self::enforce_reply_language($text, $history, $query, self::fixed_text('clarify_text', "Could you tell me a little more about what's happening with it?"));
        if (self::needs_security_review($text)) {
            return self::handoff($sid, $state, $profile, 'technical_review_required');
        }
        $state['flow']['last_answer'] = $text;
        self::persist_state($sid, $state);
        $profile['piData'] = $state;
        return self::reply($text, $res['sources'] ?? [], self::text_to_messages($text));
    }

    private static function needs_security_review($text) {
        return (bool) preg_match('/\b(?:disable|turn\s+off|deactivate|bypass)\b.{0,50}\b(?:driver.{0,20}signature|signature\s+enforcement)\b|(?:禁用|关闭|绕过|取消).{0,12}(?:驱动.{0,6}签名|签名强制)/iu', (string) $text);
    }

    /** guide → 客户说还没好就继续按手册下一步；手册步骤走完仍不行 → 人工。 */
    private static function flow_guide($sid, $query, array $state, &$profile, $history) {
        $last = (string) ($state['flow']['last_answer'] ?? '');
        $sys = "You are the after-sales dialogue planner for LISUN.\n"
             . "The assistant gave the customer this manual-based guidance:\n<<<\n" . mb_substr($last, 0, 4000) . "\n>>>\n"
             . "Read the customer's reply and classify it: solved | still | question | new | unclear.\n"
             . "solved = it worked / they thank you; still = they tried but it did not help; question = asks something about the guidance; "
             . "new = describes a different problem; unclear = anything else.\n"
             . "Return ONLY JSON: {\"outcome\":\"...\", \"intent\":\"download|troubleshoot|unclear\", \"message\":\"...\"} (message only for unclear: a short clarifying question). Write in the customer's language.\n"
             . "Set intent = what the customer wants THIS turn: download = explicitly asks for a software/driver download link; troubleshoot = wants help fixing or handling a problem; unclear = cannot tell. Use the conversation context, not keywords alone. A previous mention of downloading does NOT make this turn a download request; for example, a symptom or an installation problem such as software won't open is troubleshoot. If a short follow-up cannot be resolved from the previous message, use unclear.\n";
        $j = self::llm_json($sys, "Conversation:\n" . self::planner_history($history)
            . "\n\nCustomer replied: {$query}");
        $intent = self::normalize_intent($j['intent'] ?? '');
        $state['flow']['intent'] = $intent;
        $outcome = strtolower(trim((string) ($j['outcome'] ?? '')));

        if ($outcome === '') {
            // Conservative fallback (模型没给有效结果时): only an explicit
            // "it worked / solved" counts as solved. Ambiguous replies stay
            // unclear (we ask), and "it won't work / doesn't work" is still.
            $ql = mb_strtolower(trim($query));
            $neg = '/(?:\b(?:still|no luck|failed|same|nothing changed|no change|not working|not work|'
                . 'won\'t work|wont work|won\'t|wont|doesn\'t work|does not work|didn\'t work|did not work|'
                . 'can\'t|cannot|unable|not fixed|not solved)\b|'
                . '没(有)?(用|好|效)|还是不行|还不行|不行|没变化|没有变化)/u';
            $pos = '/(?:\b(?:it works|it worked|that works|that worked|it\'s working|it is working|'
                . 'working now|works now|solved|solved it|fixed it|that fixed|all good|resolved)\b|'
                . '好了|可以了|解决了|成功了|正常了)/u';
            if (preg_match($neg, $ql)) $outcome = 'still';
            elseif (preg_match($pos, $ql)) $outcome = 'solved';
            else $outcome = 'unclear';
        }

        if ($outcome === 'solved') {
            $state = self::reset_flow_keeping_boundary($state, 'describe');
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            return self::reply(self::fixed_text('solved_text', 'Great — glad that sorted it. If anything else comes up, just message me here.'));
        }

        if ($intent === 'download') {
            $dl = self::software_links_reply($sid, $state, $profile, $history);
            if ($dl !== null) return $dl;
            return self::handoff($sid, $state, $profile, 'no_manual_guidance');
        }
        if ($intent === 'unclear' && self::selected_software_links($state)) {
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            return self::reply(self::fixed_text('download_clarify_text', 'Just to check — are you asking for the download link, or are you having trouble installing it?'));
        }

        if ($outcome === 'new') {
            // New problem: clear the old guide state first (also persisted) so a
            // ready=false planner reply continues in describe, not guide.
            $state = self::reset_flow_keeping_boundary($state, 'describe');
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            return self::flow_describe($sid, $query, $state, $profile, $history);
        }

        if ($outcome === 'question') {
            $state['flow']['stage'] = 'guide';
            self::persist_state($sid, $state);
            return self::engine_answer($sid, $state, $profile, $query, $history);
        }

        if ($outcome === 'still') {
            $attempts = (int) ($state['flow']['attempts'] ?? 1);
            if ($attempts >= self::MAX_GUIDE_ATTEMPTS) {
                return self::handoff($sid, $state, $profile, 'manual_steps_exhausted');
            }
            $state['flow']['attempts'] = $attempts + 1;
            $state['flow']['stage'] = 'guide';
            self::persist_state($sid, $state);
            $q = self::summary_query($state['flow']['summary'] ?? []);
            // Keep the customer's actual new details (error code, reading, what
            // happened next): generate_response() replaces the last user message
            // with this synthetic query, so it must be included here.
            $q .= "\nCustomer's latest reply: " . $query;
            $q .= "\n(The customer tried your previous suggestion and it did not work. Give the next step from the manual excerpts only. "
                . "Do not repeat what they already tried. If the manual has no further step, reply exactly [[HANDOFF]] and nothing else.)";
            return self::engine_answer($sid, $state, $profile, $q, $history);
        }

        $msg = trim((string) ($j['message'] ?? ''));
        $guide_unclear = self::fixed_text('guide_unclear_text', 'Sorry — what happened when you tried it? Did it help or not?');
        if ($msg === '') $msg = $guide_unclear;
        $msg = self::enforce_reply_language($msg, $history, $query, $guide_unclear);
        $profile['piData'] = $state;
        return self::reply($msg);
    }

    /** Configurable copy under 客服管理 → 售后通知与备用文案. */
    private static function fixed_text($key, $default) {
        $v = get_option('lisun_online_aftersale_' . $key, null);
        return (is_string($v) && trim($v) !== '') ? $v : $default;
    }

    public static function handoff_text() {
        return self::fixed_text('handoff_text', "Thanks — I've passed this to our after-sales team.");
    }

    /** Confirm a technical handoff only after the internal notification succeeds. */
    private static function request_support($sid, array $state, &$profile, $history, $query) {
        $result = self::handoff($sid, $state, $profile, 'customer_requested');
        $fresh = self::get_state($sid);
        if (($fresh['flow']['stage'] ?? '') !== 'handoff') return $result;

        $system = 'You are the LISUN after-sales support assistant. The customer explicitly asked for a technical specialist, and the request has been passed to the after-sales team. '
            . 'Reply in the customer\'s language, in one or two short natural sentences. '
            . 'Say the request has been passed to the technical team. Explain that our technical specialists usually prefer email or phone for detailed technical questions, so a specialist may follow up through those channels. '
            . 'Do not promise to stop emails, calls or follow-up. '
            . 'Never promise an immediate reply or a response time, never give technical advice, and do not call yourself an AI. Output only the customer-facing reply.';
        $input = json_encode([
            'customer_message' => $query,
            'conversation' => self::planner_history($history, 6),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $text = trim(self::llm_text($system, (string) $input));
        if ($text === '') return $result;
        if (mb_strlen($text) > 600) $text = mb_substr($text, 0, 600);
        $text = LISUN_Chat_Reply::without_contact_promises($text);
        $fresh['flow']['last_answer'] = $text;
        self::persist_state($sid, $fresh);
        $profile['piData'] = $fresh;
        return self::reply($text);
    }

    /** Public bridge for the experimental after-sales tool loop. */
    public static function request_support_for_tool($sid, array $state, &$profile, $history, $query) {
        return self::request_support($sid, $state, $profile, $history, $query);
    }

    public static function handoff_pending_text() {
        return LISUN_Chat_Reply::message('aftersale_handoff_pending_text');
    }

    /** 转人工：先置 handoff_pending，邮件发送成功后才进入正式 handoff；失败保留重试。 */
    private static function handoff($sid, array $state, &$profile, $reason = '') {
        $state['flow']['stage'] = 'handoff_pending';
        $state['flow']['handoff_reason'] = $reason;
        $state['flow']['handoff_at'] = current_time('mysql');
        $state['flow']['handoff_at_ms'] = round(microtime(true) * 1000);
        if (!self::persist_state($sid, $state)) return self::reply(LISUN_Chat_Reply::fallback());
        $profile['piData'] = $state;

        return self::attempt_handoff_delivery($sid, $state, $profile);
    }

    /** Try (again) to send the handoff email; promote to handoff only after success. */
    private static function attempt_handoff_delivery($sid, array $state, &$profile) {
        // If something else (e.g. the cron retry) already sent it after we went
        // pending, don't send twice — just promote the state to handoff.
        if (!empty($profile['emailSent'])
            && (int) ($profile['emailSentAt'] ?? 0) >= (int) ($state['flow']['handoff_at_ms'] ?? 0)) {
            $state['flow']['stage'] = 'handoff';
            self::persist_state($sid, $state);
            $profile['piData'] = $state;
            return self::reply(self::handoff_text());
        }

        $sent = false;
        if (class_exists('LISUN_Online_Chat_Email') && class_exists('LISUN_Online_Chat_Session')) {
            $messages = LISUN_Online_Chat_Session::get_messages($sid);
            $sent = LISUN_Online_Chat_Email::send_lead_notification($sid, $profile, $messages);
            if ($sent) {
                $last_uid = 0;
                foreach ($messages as $m) {
                    if (($m['role'] ?? '') === 'user') $last_uid = max($last_uid, (int) ($m['id'] ?? 0));
                }
                $profile['emailSent'] = true;
                $profile['emailSentAt'] = round(microtime(true) * 1000);
                $profile['emailMsgCount'] = LISUN_Online_Chat_Session::get_message_count($sid);
                $profile['emailLastUserMsgId'] = $last_uid;
                LISUN_Online_Chat_Session::save_profile($sid, $profile);
                $state['flow']['stage'] = 'handoff';
                $state['flow']['handoff_sent_at'] = current_time('mysql');
                self::persist_state($sid, $state);
                $profile['piData'] = $state;

                // A customer who leaves without closing never triggers the close
                // recap: schedule the still-unsent recap once handoff succeeded.
                if (!empty($profile['email']) && empty($profile['customerEmailSent'])
                    && class_exists('LISUN_Online_Chat_API')
                    && method_exists('LISUN_Online_Chat_API', 'defer_customer_recap')) {
                    LISUN_Online_Chat_API::defer_customer_recap($sid, $profile, $messages);
                }
            }
        }
        return self::reply($sent ? self::handoff_text() : self::handoff_pending_text());
    }

    /**
     * Called by the background resend worker after it successfully delivers a
     * pending handoff notification -> promote so the worker stops selecting it.
     */
    public static function mark_handoff_delivered($sid) {
        global $wpdb;
        // Read the stored row directly: get_state() applies the 24h verification
        // TTL, but a delayed delivery must still be recorded after it expires.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT data FROM " . self::table() . " WHERE session_id = %s", $sid
        ), ARRAY_A);
        if (!$row) return;
        $state = json_decode((string) $row['data'], true);
        if (!is_array($state) || ($state['flow']['stage'] ?? '') !== 'handoff_pending') return;
        $state['flow']['stage'] = 'handoff';
        $state['flow']['handoff_sent_at'] = current_time('mysql');
        self::persist_state($sid, $state);
    }

    private static function reply($text, $sources = [], $messages = null) {
        $original = (string) $text;
        $text = self::enforce_reply_language($text, self::$current_history, self::$current_query, $text);
        if ($messages === null) {
            $messages = self::text_to_messages($text);
        } elseif (is_array($messages) && $text !== $original) {
            if (count($messages) === 1 && ($messages[0]['type'] ?? 'text') === 'text') {
                // A single bubble (e.g. the download-link reply) is exactly the
                // translated text; no second translation call is needed.
                $messages[0]['content'] = $text;
            } else {
                // Multi-bubble replies (verified order, ack + followup, ...)
                // must keep their types, order and bubble count while showing
                // the same language as the full response.
                foreach ($messages as $i => $m) {
                    if (!is_array($m) || !array_key_exists('content', $m)) continue;
                    $content = (string) $m['content'];
                    if ($content === '') continue;
                    $translated = self::enforce_reply_language($content, self::$current_history, self::$current_query, $content);
                    if ($translated !== '') $messages[$i]['content'] = $translated;
                }
            }
        }
        return ['response' => $text, 'source' => 'after_sale', 'sources' => $sources, 'messages' => $messages];
    }

    /* ── messages ───────────────────────────────────────────── */

    public static function ask_pi_text() {
        return self::fixed_text('ask_pi_text', "Could you send me the PI number from your Warranty Card?\n\nIt starts with PILS — I'll use it to pull up your order.");
    }

    public static function not_found_text($pi) {
        $text = self::fixed_text('not_found_text', "I couldn't find an order with that PI number ({pi}).\n\nCould you check it again on your Warranty Card? It usually starts with PILS.");
        return str_replace('{pi}', (string) $pi, $text);
    }

    public static function unavailable_text() {
        return LISUN_Chat_Reply::message('aftersale_unavailable_text');
    }

    /**
     * Presentation only. The verified message ID isolates each order.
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
                'url'          => self::product_url_for_code((string) ($it['code'] ?? '')),
            ];
        }
        return $out;
    }

    /** Product page permalink for a model code (products meta product-no). */
    public static function product_url_for_code($code) {
        static $cache = [];
        if ($code === '') return '';
        if (isset($cache[$code])) return $cache[$code];
        $url = '';
        if (function_exists('get_posts')) {
            $ids = get_posts([
                'post_type'   => 'products',
                'post_status' => 'publish',
                'numberposts' => 1,
                'fields'      => 'ids',
                'meta_key'    => 'product-no',
                'meta_value'  => $code,
                'no_found_rows' => true,
            ]);
            if (!empty($ids)) { $link = get_permalink((int) $ids[0]); if ($link) $url = (string) $link; }
        }
        $cache[$code] = $url;
        return $url;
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
                if (preg_match('/\d/', $cand) && preg_match('/[A-Z]/', $cand) && !self::is_known_model_code($cand)) return $cand;
            }
        }
        return '';
    }

    /** A known ERP or current WordPress product model must never be sent as an order PI. */
    private static function is_known_model_code($code) {
        $norm = LISUN_Online_Chat_Model_Tokens::normalise($code);
        if ($norm === '') return false;
        $erp = LISUN_Online_Chat_Model_Tokens::erp_codes();
        if (isset($erp[$norm]) || isset($erp[strtoupper((string) $code)])) return true;
        return self::wp_current_product_has_code($norm);
    }

    /**
     * Current WordPress truth, not the stale bundled products.json.
     * Checks the published product's ACF product-no and the title/body, where
     * sibling model variants live (e.g. LSG-1800A on the LSG-1890B page).
     */
    private static function wp_current_product_has_code($norm) {
        global $wpdb;
        if (!is_object($wpdb) || !isset($wpdb->posts) || !method_exists($wpdb, 'get_col')) return false;
        static $known = null;
        if ($known === null) {
            $known = [];
            $codes = $wpdb->get_col("SELECT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID=pm.post_id WHERE pm.meta_key='product-no' AND p.post_type='products' AND p.post_status='publish'");
            foreach ((array) $codes as $c) {
                $n = LISUN_Online_Chat_Model_Tokens::normalise($c);
                if ($n !== '') $known[$n] = true;
            }
        }
        if (isset($known[$norm])) return true;
        if (!method_exists($wpdb, 'get_var')) return false;
        $title = 'UPPER(post_title)';
        $body = 'UPPER(post_content)';
        foreach (['-', ' ', '/', '(', ')', '.', ',', '+', '_'] as $ch) {
            $title = "REPLACE({$title}, '{$ch}', '')";
            $body = "REPLACE({$body}, '{$ch}', '')";
        }
        // $norm is strictly A-Z0-9 (Model_Tokens::normalise), safe to inline.
        $like = '%' . $norm . '%';
        $sql = "SELECT ID FROM {$wpdb->posts} WHERE post_type='products' AND post_status='publish'"
            . " AND ({$title} LIKE '{$like}' OR {$body} LIKE '{$like}') LIMIT 1";
        return (bool) $wpdb->get_var($sql);
    }

    /**
     * Infer an order number supplied by the customer. Product model codes look
     * similar to order numbers, so this semantic distinction belongs to the
     * model, not to a generic letters+digits regex. Only a candidate that the
     * server accepts as identifier-shaped is returned.
     */
    private static function llm_extract_pi($query, array $history) {
        $sys = 'You extract a proforma-invoice/order number only when the customer is supplying one for order verification. '
             . 'A product model code such as LMS-6000 or ESD61000-2 is a model, NOT a PI/order number. '
             . 'Questions about where to find the PI, or statements that the customer does not have it, have no PI. '
             . 'Return only JSON: {"pi":"the supplied identifier or empty string"}. Never invent an identifier.';
        $user = "Conversation:\n" . self::planner_history($history, 4)
              . "\n\nCustomer's latest message: {$query}";
        $j = self::llm_json($sys, $user);
        $pi = is_array($j) && is_string($j['pi'] ?? null) ? strtoupper(trim($j['pi'])) : '';
        if ($pi === '' || !preg_match('/^[A-Z0-9][A-Z0-9-]{3,39}$/', $pi)
            || !preg_match('/\d/', $pi) || !preg_match('/[A-Z]/', $pi)) return '';
        return $pi;
    }

    private static function model_not_pi_text($model) {
        $email = LISUN_Chat_Reply::public_email();
        if (preg_match('/\p{Han}/u', self::$current_query)) {
            return "{$model} 是产品型号，不是订单的 PI 号。要核实订单，需要形式发票或保修卡上的 PI 号（通常以 PILS 开头）。如果找不到，请把设备铭牌照片和故障描述发到 {$email}，请技术人员协助。";
        }
        return "{$model} is a product model, not a PI number. To verify the order I need the PI from your proforma invoice or warranty card (it starts with PILS). If you can't find it, email your nameplate photo and issue description to {$email} and our technicians can help.";
    }

    /* ── manual context for the engine ──────────────────────── */

    /**
     * Find which purchased product the customer is talking about.
     * Matches an explicit model code, a list number ("2"), or "the first one".
     *
     * @return string[] codes
     */
    public static function focus_codes($query, array $items, $min_name_hits = 1, $allow_numeric = true) {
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

        if ($allow_numeric) {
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
    public static function is_device_selection_only($query, array $items, array $focus_codes, $allow_numeric = true) {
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
            if ($w === '') continue;
            if (is_numeric($w)) {
                // A reading like "220" is not a device choice once a device is fixed.
                if (!$allow_numeric) return false;
                continue;
            }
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
    /** Normalise the existing planner's per-turn intent field. */
    private static function normalize_intent($value) {
        $v = strtolower(trim((string) $value));
        return in_array($v, ['download', 'troubleshoot', 'unclear'], true) ? $v : '';
    }

    /** Software/download links for the selected device (one text line each). */
    private static function selected_software_links(array $state) {
        $code = (string) ($state['selected_product_code'] ?? '');
        if ($code === '' || !class_exists('LISUN_Online_Chat_Manual_Index')
            || !method_exists('LISUN_Online_Chat_Manual_Index', 'software_links')) return [];
        $lookup = LISUN_Chat_Tools::read('get_download_links', static fn() => LISUN_Online_Chat_Manual_Index::software_links([$code]));
        $links = $lookup['data'];
        return is_array($links) ? array_values(array_filter(array_map('strval', $links), 'strlen')) : [];
    }

    /** True when the context has an actual manual excerpt (not just links/outline). */
    private static function manual_context_has_body(array $ctx) {
        return strpos((string) ($ctx['context'] ?? ''), '<manual_excerpt') !== false;
    }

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
        // Software links come from the manual's own software meta (shown on the
        // manual page) — they belong to the manual and must be given verbatim.
        $links = ($state['flow']['intent'] ?? '') === 'download'
            && method_exists('LISUN_Online_Chat_Manual_Index', 'software_links')
            ? LISUN_Online_Chat_Manual_Index::software_links($search_codes) : [];

        if (!$chunks) {
            // No keyword hit: give the model the manual's outline so it can ask
            // a targeted question instead of guessing.
            $outline = LISUN_Online_Chat_Manual_Index::outline($search_codes, 30);
            $ctx = $outline ? "<manual_outline>\n" . implode("\n", $outline) . "\n</manual_outline>\n\n" : '';
            if ($links) {
                // A manual software link is authoritative manual content even
                // when no chunk matched. Let it through the answer gate.
                $ctx .= "<manual_software_links>\n" . implode("\n", $links) . "\n</manual_software_links>\n";
                $link_url = '';
                if (preg_match('#https?://[^\s)]+#', implode(' ', $links), $lm)) $link_url = $lm[0];
                return ['context' => $ctx, 'sources' => [[
                    'nameEn'       => 'Manual: ' . ($search_codes[0] ?? '') . ' — Software download link',
                    'code'         => $search_codes[0] ?? '',
                    'categoryName' => 'Manual',
                    'score'        => 1.0,
                    'url'          => $link_url,
                ]]];
            }
            return ['context' => $ctx, 'sources' => []];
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
        $ctx .= "</context>\n";
        if ($links) {
            $ctx .= "\n<manual_software_links>\n" . implode("\n", $links) . "\n</manual_software_links>\n";
        }
        $ctx .= "\n";
        return ['context' => $ctx, 'sources' => $sources];
    }

    /**
     * Extra system-prompt block added once a PI is verified.
     */
    /* ── after-sale greeting (semi-fixed) ───────────────────── */

    /** URLs of the two PI-location sample pictures (uploaded to wp-content/uploads/lisun-chat/). */
    public static function pi_help_images() {
        $up = wp_upload_dir();
        $base = trailingslashit((string) ($up['baseurl'] ?? '')) . 'lisun-chat/';
        return [$base . 'pi-location-invoice.png', $base . 'pi-location-warranty.png'];
    }

    /**
     * 售后 greeting: 自我介绍固定；一句承接表单信息（LLM，自由发挥）；然后问 PI；
     * 再带两张“PI 在哪里”的示意图（作为 [Image] 图片气泡，跟客户自己发的图同一渲染）。
     *
     * @return array<int,array{type:string,content:string}>
     */
    public static function greeting_messages($profile) {
        $name  = trim((string) ($profile['name'] ?? ''));
        $agent = get_option('lisun_online_aftersale_agent_name', 'Jacky');
        $title = get_option('lisun_online_aftersale_agent_title', 'Service Support Engineer');
        $intro = $name !== ''
            ? "Hi {$name}, this is {$agent}, the {$title} here."
            : "Hi, this is {$agent}, the {$title} here.";

        $ack = self::greeting_ack_line($profile);
        $first = trim($intro . ($ack !== '' ? ' ' . $ack : ''));
        $ask = 'To get started, could you please share your PI number? You can find it on the Warranty Card — the two pictures below show where to look.';

        $msgs = [['type' => 'text', 'content' => $first], ['type' => 'text', 'content' => $ask]];
        foreach (self::pi_help_images() as $u) $msgs[] = ['type' => 'text', 'content' => '[Image](' . $u . ')'];
        return $msgs;
    }

    /** One natural sentence acknowledging the form info (company / message). '' if nothing to say. */
    private static function greeting_ack_line($profile) {
        $company = trim((string) ($profile['company'] ?? ''));
        $message = trim((string) ($profile['application'] ?? ''));
        $interest = $profile['productInterest'] ?? [];
        if (is_array($interest)) $interest = implode(', ', array_filter(array_map('strval', $interest)));
        $interest = trim((string) $interest);
        if ($message !== '' && !preg_match('/[\p{L}\p{N}]/u', $message)) $message = '';
        if ($company === '' && $message === '' && $interest === '') return '';

        $sys = 'You write ONE short friendly sentence for the end of a LISUN after-sales chat greeting. '
             . 'The customer just submitted the pre-chat form. Acknowledge that you have seen their form info — naturally reflect the company and/or what they wrote. '
             . 'Never mention PI, manuals or next steps. Never ask a question. Use the same language the customer wrote in (default English). '
             . 'If their message is just a greeting like "hi", just say thanks for reaching out. Output only the sentence, no quotes.';
        $user = 'Name: ' . ($profile['name'] ?? '') . "\nCompany: {$company}\nMessage: {$message}\nInterested in: {$interest}";
        $line = self::llm_text($sys, $user);
        $line = trim(str_replace(["\r", "\n"], ' ', $line));
        $line = trim($line, " \"'“”");
        if (mb_strlen($line) > 300) $line = mb_substr($line, 0, 300);
        $line = self::enforce_reply_language($line, [], trim($message . ' ' . $company . ' ' . $interest), '');
        if ($line !== '') return $line;

        if ($company !== '') return "Thanks for reaching out — I can see you're with {$company}.";
        return 'Thanks for reaching out.';
    }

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
        $lines[] = 'Never mention warranty, warranty dates or coverage — LISUN provides after-sales support regardless of warranty status.';
        $lines[] = 'Never mention prices, costs or internal ERP details.';
        $lines[] = 'Ground EVERY statement ONLY in the manual excerpts / manual_software_links above. Never use general knowledge, personal experience, assumptions or typical settings that are not written there. If the excerpts do not explicitly say it, do not say it.';
        $lines[] = 'If the manual provides a software/download link and the customer asks for the software, give the link exactly as written.';
        $lines[] = 'If the manual excerpts above cannot answer the confirmed question (or there is no next step after what was already tried), reply with exactly [[HANDOFF]] and nothing else. Do not guess.';
        $lines[] = 'Never promise to check with a colleague or to pass the case to the service team in the customer-visible reply: words alone do not create a handoff. Output [[HANDOFF]] so the system actually performs it.';
        $lines[] = 'Do not tell the customer to disable or bypass operating-system security controls such as Windows driver-signature enforcement. If that is the only next step in the manual, output [[HANDOFF]]; our technical team must review it.';
        return implode("\n", $lines);
    }
}
