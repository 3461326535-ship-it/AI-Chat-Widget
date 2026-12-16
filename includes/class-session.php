<?php
/**
 * Session & Customer Profile Manager
 * Ported from app/server/sessionManager.ts
 *
 * - Cookie-based session per visitor (UUID v4 via wp_generate_uuid4)
 * - Conversation history persisted in WP custom tables
 * - Customer profile auto-extracted from chat messages
 * - Profile fed back into system prompt so AI doesn't re-ask known info
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Session {
    private static $pending_hosts = [];

    /* ── Product keywords for interest detection ── */

    const PRODUCT_KEYWORDS = [
        'goniophotometer', 'integrating sphere', 'spectroradiometer',
        'emi', 'emc', 'esd', 'surge', 'environmental', 'chamber',
        'salt spray', 'ip test', 'waterproof', 'dustproof',
        'battery tester', 'safety tester', 'glow wire',
        'led driver', 'power supply', 'plug', 'switch',
        'lsg', 'lpce', 'lms', 'emi-9k', 'ls995', 'ls556', 'zrs',
        'photometry', 'colorimetry', 'lumen', 'cct', 'cri',
    ];

    /* ── Regex extractors (ported from sessionManager.ts EXTRACTORS) ── */

    const EXTRACTORS = [
        [
            'field'    => 'email',
            'patterns' => [
                '/\b([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})\b/',
                '/(?:email|e-mail|mail)[:\s]+([a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,})/i',
            ],
            'transform' => 'lowercase',
        ],
        [
            'field'    => 'phone',
            'patterns' => [
                '/(?:\+?\d{1,3}[-\s]?)?\(?\d{2,4}\)?[-\s]?\d{2,4}[-\s]?\d{3,6}/',
            ],
            'transform' => 'trim_spaces',
        ],
        [
            'field'    => 'company',
            'patterns' => [
                '/([A-Za-z0-9 &().,-]{2,40})\s+(?:company|corp|inc|ltd|co\.)\b/i',
                '/(?:company|organization|org|firm|business)(?:\s+name)?(?:\s+is|\s+are)?[:\s]+(.+?)(?:\.|,|，|\n|$)/i',
                '/(?:I (?:am|work) (?:at|for|with) )([A-Za-z][A-Za-z0-9 &.,()-]{2,40})(?:\.|,|，|\n|$)/',
                '/(?:company|organization)(?:\s+is)?[:\s]+"?([A-Za-z][A-Za-z0-9 &.,()-]{2,40})"?/i',
            ],
            'transform' => 'first_group_trim',
        ],
        [
            'field'    => 'name',
            'patterns' => [
                '/(?:my name is|I am|I\'m|this is|name:)\s+([A-Za-z]+(?:[-\s][A-Za-z]+){1,4})(?:\.|,|，|\n|$)/i',
                '/(?:name)[:\s]+([A-Za-z]+(?:[-\s][A-Za-z]+){1,4})(?:\.|,|，|\n|$)/i',
            ],
            'transform' => 'first_group_trim',
        ],
        [
            'field'    => 'country',
            'patterns' => [
                '/(?:country|region|located in|from)[:\s]+([A-Za-z][A-Za-z ]{2,30})(?:\.|,|，|\n|$)/i',
                '/(?:I(?:\'m| am) (?:in|from) )([A-Za-z][A-Za-z ]{2,30})(?:\.|,|，|\n|$)/i',
            ],
            'transform' => 'first_group_trim',
        ],
        [
            'field'    => 'quantity',
            'patterns' => [
                '/(?:quantity|qty|amount|units|pieces?)[:\s]+(\d+[\s-]?\d*)\s*(?:units?|pieces?|pcs?)?/i',
                '/(?:need|want|require|order)\s+(\d+[\s-]?\d*)\s*(?:units?|pieces?|pcs?)?/i',
            ],
            'transform' => 'first_group_trim',
        ],
    ];

    /* ── Model number pattern (e.g. LSG-1800B, EMI-9KB, LPCE-2) ── */

    const MODEL_PATTERN = '/\b(LSG-\d{3,4}[A-Z]?|LPCE-\d|LMS-\d{4}|EMI-\d[A-Z]{1,2}|LS\d{4}|ZRS-\d[A-Z]?|WT\d{4}|LMF-\d{4}|LS\d{3}X)\b/i';

    /* ══════════════════════════════════════════════════════════════
       Session ID (Cookie-based)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Get existing session ID from cookie, or create a new one.
     *
     * @return string Session UUID v4
     */
    public static function get_or_create_session_id($source = null) {
        global $wpdb;

        // Auto-ensure table exists (for fresh server installations)
        self::ensure_tables();

        $cookie_name = LISUN_ONLINE_CHAT_COOKIE;

        // Check for existing valid session
        if (!empty($_COOKIE[$cookie_name])) {
            $sid = sanitize_text_field($_COOKIE[$cookie_name]);

            // Validate UUID v4 format
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $sid)) {
                // Check session exists in DB
                $exists = $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}lisun_sessions WHERE id = %s",
                    $sid
                ));

                if ($exists) {
                    // Touch last_access, and update source if provided
                    $update_data = ['last_access' => current_time('mysql')];
                    $update_fmt  = ['%s'];
                    if ($source !== null) {
                        // Chat always overwrites, form only sets if still NULL
                        // (chat is a stronger signal — FAB flow calls /lead then /chat)
                        if ($source === 'chat') {
                            $update_data['source'] = $source;
                            $update_fmt[] = '%s';
                        } else {
                            $current_source = $wpdb->get_var($wpdb->prepare(
                                "SELECT source FROM {$wpdb->prefix}lisun_sessions WHERE id = %s",
                                $sid
                            ));
                            if (empty($current_source)) {
                                $update_data['source'] = $source;
                                $update_fmt[] = '%s';
                            }
                        }
                    }
                    $wpdb->update(
                        "{$wpdb->prefix}lisun_sessions",
                        $update_data,
                        ['id' => $sid],
                        $update_fmt,
                        ['%s']
                    );
                    return $sid;
                }
            }
        }

        // Create new session
        $sid = wp_generate_uuid4();
        $now = current_time('mysql');

        $insert_data = [
            'id'          => $sid,
            'created_at'  => $now,
            'last_access' => $now,
        ];
        $insert_fmt = ['%s', '%s', '%s'];
        if ($source !== null) {
            $insert_data['source'] = $source;
            $insert_fmt[] = '%s';
        }

        $wpdb->insert(
            "{$wpdb->prefix}lisun_sessions",
            $insert_data,
            $insert_fmt
        );

        // Set 24-hour cookie (httpOnly: false for JS access, SameSite: Lax for cross-page)
        $cookie_opts = [
            'expires'  => time() + 86400,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
        ];
        setcookie($cookie_name, $sid, $cookie_opts);

        // Also set in $_COOKIE so it's available this request
        $_COOKIE[$cookie_name] = $sid;

        return $sid;
    }

    /* ══════════════════════════════════════════════════════════════
       Profile CRUD
       ══════════════════════════════════════════════════════════════ */

    /**
     * Load profile for a session.
     *
     * @param string $session_id
     * @return array|null Profile array or null if not found
     */
    public static function set_chat_preference($sid, $choice, $previous = '') {
        global $wpdb;
        // A late response or profile save must never undo an opt-out.
        return $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}lisun_profiles SET chat_preference = %s WHERE session_id = %s AND chat_preference <> 'no_followup'
             AND (chat_preference <> 'no_quote' OR %s = 'no_quote' OR %s = 'no_followup')",
            $choice, $sid, $previous, $choice
        )) !== false;
    }

    public static function get_profile($session_id) {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}lisun_profiles WHERE session_id = %s",
            $session_id
        ), ARRAY_A);

        if (!$row) {
            return null;
        }

        return self::row_to_profile($row);
    }

    /**
     * A lead's own UUID (independent of the session id). Using a local fallback
     * keeps save_profile() usable in the standalone unit tests (no WP loaded).
     */
    private static function new_lead_id() {
        if (function_exists('wp_generate_uuid4')) return wp_generate_uuid4();
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * Save/update profile for a session.
     *
     * @param string $session_id
     * @param array  $profile   Profile data with camelCase keys
     */
    public static function save_profile($session_id, $profile) {
        global $wpdb;

        $now = current_time('mysql');
        $product_interest = isset($profile['productInterest']) ? json_encode($profile['productInterest']) : '[]';

        // Map camelCase profile keys to snake_case DB columns
        $data = [
            'name'             => mb_substr($profile['name'] ?? '', 0, 100),
            'company'          => mb_substr($profile['company'] ?? '', 0, 150),
            'email'            => mb_substr($profile['email'] ?? '', 0, 150),
            'phone'            => mb_substr($profile['phone'] ?? '', 0, 50),
            'country'          => !empty($profile['country']) ? mb_substr($profile['country'], 0, 60) : null,
            'product_interest' => $product_interest,
            'quantity'         => mb_substr($profile['quantity'] ?? '', 0, 60),
            'application'       => mb_substr($profile['application'] ?? '', 0, 500),
            'consultation_type' => mb_substr($profile['consultationType'] ?? '', 0, 20),
            'lead_status'      => $profile['leadStatus'] ?? 'new',
            'conversation_stage'    => (int) ($profile['conversationStage'] ?? 0),
            'stage_questions_asked' => (int) ($profile['stageQuestionsAsked'] ?? 0),
            'stage_pending_questions' => is_array($profile['stagePendingQuestions'] ?? null)
                ? json_encode($profile['stagePendingQuestions'])
                : (string) ($profile['stagePendingQuestions'] ?? ''),
            'email_sent'       => !empty($profile['emailSent']) ? 1 : 0,
            'email_msg_count'  => (int) ($profile['emailMsgCount'] ?? 0),
            'email_last_user_msg_id' => (int) ($profile['emailLastUserMsgId'] ?? 0),
            'customer_email_sent'       => !empty($profile['customerEmailSent']) ? 1 : 0,
            'customer_email_open_count' => (int) ($profile['customerEmailOpenCount'] ?? 0),
            'customer_email_opened'     => !empty($profile['customerEmailOpened']) ? 1 : 0,
            'last_seen'        => $now,
            // Visitor tracking fields
            'landing_url'      => mb_substr($profile['landingUrl'] ?? '', 0, 1024),
            'source_url'       => mb_substr($profile['sourceUrl'] ?? '', 0, 1024),
            'referrer'         => mb_substr($profile['referrer'] ?? '', 0, 1024),
            'entry_source'     => mb_substr($profile['entrySource'] ?? '', 0, 50),
            'utm_source'       => mb_substr($profile['utmSource'] ?? '', 0, 200),
            'utm_medium'       => mb_substr($profile['utmMedium'] ?? '', 0, 200),
            'utm_campaign'     => mb_substr($profile['utmCampaign'] ?? '', 0, 200),
            'geo_city'         => !empty($profile['geoCity']) ? mb_substr($profile['geoCity'], 0, 100) : null,
            'geo_region'       => !empty($profile['geoRegion']) ? mb_substr($profile['geoRegion'], 0, 100) : null,
            'geo_country'      => !empty($profile['geoCountry']) ? mb_substr($profile['geoCountry'], 0, 60) : null,
            'geo_latitude'     => isset($profile['geoLatitude']) ? (float) $profile['geoLatitude'] : null,
            'geo_longitude'    => isset($profile['geoLongitude']) ? (float) $profile['geoLongitude'] : null,
            'ip_address'       => mb_substr($profile['ipAddress'] ?? '', 0, 45),
            'user_agent'       => $profile['userAgent'] ?? null,
            'page_visits'      => isset($profile['pageVisits']) ? (is_array($profile['pageVisits']) ? json_encode($profile['pageVisits']) : $profile['pageVisits']) : null,
        ];

        // abandoned_at: 放弃线索的时间。之前这个值只在 profile 数组里赋过，
        // 没有对应写入列，于是永久丢失（后台/邮件都看不出什么时候走的）。
        if (!empty($profile['abandonedAt'])) {
            $aa = $profile['abandonedAt'];
            if (is_numeric($aa) && $aa > 1000000000000) {
                $data['abandoned_at'] = gmdate('Y-m-d H:i:s', (int) ($aa / 1000));
            } elseif (is_numeric($aa)) {
                $data['abandoned_at'] = gmdate('Y-m-d H:i:s', (int) $aa);
            } else {
                $data['abandoned_at'] = $aa;
            }
        }

        // email_sent_at: always set (NULL if not available)
        if (!empty($profile['emailSentAt'])) {
            $esa = $profile['emailSentAt'];
            if (is_numeric($esa) && $esa > 1000000000000) {
                $data['email_sent_at'] = gmdate('Y-m-d H:i:s', (int) ($esa / 1000));
            } else {
                $data['email_sent_at'] = $esa;
            }
        } else {
            $data['email_sent_at'] = null;
        }

        // customer_email_sent_at
        if (!empty($profile['customerEmailSentAt'])) {
            $cesa = $profile['customerEmailSentAt'];
            if (is_numeric($cesa) && $cesa > 1000000000000) {
                $data['customer_email_sent_at'] = gmdate('Y-m-d H:i:s', (int) ($cesa / 1000));
            } else {
                $data['customer_email_sent_at'] = $cesa;
            }
        } else {
            $data['customer_email_sent_at'] = null;
        }

        // customer_email_opened_at
        if (!empty($profile['customerEmailOpenedAt'])) {
            $ceoa = $profile['customerEmailOpenedAt'];
            if (is_numeric($ceoa) && $ceoa > 1000000000000) {
                $data['customer_email_opened_at'] = gmdate('Y-m-d H:i:s', (int) ($ceoa / 1000));
            } else {
                $data['customer_email_opened_at'] = $ceoa;
            }
        } else {
            $data['customer_email_opened_at'] = null;
        }

        // customer_email_error
        $data['customer_email_error'] = !empty($profile['customerEmailError']) ? mb_substr($profile['customerEmailError'], 0, 500) : null;

        // Check if profile already exists
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}lisun_profiles WHERE session_id = %s",
            $session_id
        ));

        // Partial callers (['name'=>...] etc.) must not wipe mail status.
        if ($existing) {
            $mail_status = [
                'emailSent' => 'email_sent', 'emailSentAt' => 'email_sent_at', 'emailMsgCount' => 'email_msg_count',
                'emailLastUserMsgId' => 'email_last_user_msg_id',
                'customerEmailSent' => 'customer_email_sent', 'customerEmailSentAt' => 'customer_email_sent_at',
                'customerEmailError' => 'customer_email_error', 'customerEmailOpenCount' => 'customer_email_open_count',
                'customerEmailOpened' => 'customer_email_opened', 'customerEmailOpenedAt' => 'customer_email_opened_at',
            ];
            foreach ($mail_status as $camel => $col) {
                if (!array_key_exists($camel, $profile)) unset($data[$col]);
            }
        }

        // 线索 ID 是独立于 session_id 的正式字段，第一次建 profile 时生成；
        // 部分调用方传的是不含 leadId 的旧数组，不能因此把已有的值清掉。
        $lead_id = trim((string) ($profile['leadId'] ?? ''));
        if ($existing) {
            if ($lead_id !== '') $data['lead_id'] = $lead_id;
        } else {
            $data['lead_id'] = $lead_id !== '' ? $lead_id : self::new_lead_id();
        }

        if ($existing) {
            // Build formats dynamically to match $data
            $fmts = [];
            foreach ($data as $val) {
                if (is_int($val)) {
                    $fmts[] = '%d';
                } elseif (is_float($val)) {
                    $fmts[] = '%f';
                } elseif (is_null($val)) {
                    $fmts[] = '%s';
                } else {
                    $fmts[] = '%s';
                }
            }
            $wpdb->update(
                "{$wpdb->prefix}lisun_profiles",
                $data,
                ['session_id' => $session_id],
                $fmts,
                ['%s']
            );
        } else {
            // New profile — add session_id and first_seen
            $data['session_id'] = $session_id;
            $data['first_seen'] = $now;
            $data['site_host'] = self::$pending_hosts[$session_id] ?? ($profile['siteHost'] ?? '');
            if (empty($data['lead_status'])) {
                $data['lead_status'] = 'new';
            }

            // Build formats array dynamically to match $data count
            $fmts = [];
            foreach ($data as $val) {
                if (is_int($val)) {
                    $fmts[] = '%d';
                } elseif (is_null($val)) {
                    $fmts[] = '%s'; // NULL will be converted by wpdb
                } else {
                    $fmts[] = '%s';
                }
            }

            $result = $wpdb->insert("{$wpdb->prefix}lisun_profiles", $data, $fmts);
            if ($result === false) {
                error_log('[lisun online chat] Failed to insert profile for session ' . $session_id . ': ' . $wpdb->last_error);
            }
        }
    }

    /**
     * Update lead status.
     *
     * @param string $session_id
     * @param string $status     new | contacted | converted
     */
    public static function update_lead_status($session_id, $status) {
        global $wpdb;

        $wpdb->update(
            "{$wpdb->prefix}lisun_profiles",
            ['lead_status' => $status],
            ['session_id' => $session_id],
            ['%s'],
            ['%s']
        );
    }

    /* ══════════════════════════════════════════════════════════════
       Messages CRUD
       ══════════════════════════════════════════════════════════════ */

    /**
     * Add a message to the session.
     *
     * @param string $session_id
     * @param string $role       'user' or 'assistant'
     * @param string $content
     */
    public static function add_message($session_id, $role, $content, $sources = null, $bubbles = null) {
        global $wpdb;

        // Assistant messages start as unread; user messages are always read
        $is_read = ($role === 'assistant') ? 0 : 1;

        $sources_json = is_array($sources) ? json_encode($sources) : null;
        // Bubbles the widget actually shows for this response (messages[]).
        // Stored so the email transcript can show the same separate bubbles.
        $bubbles_json = is_array($bubbles) && $bubbles ? json_encode($bubbles) : null;

        $wpdb->insert(
            "{$wpdb->prefix}lisun_messages",
            [
                'session_id' => $session_id,
                'role'       => $role,
                'content'    => $content,
                'sources'    => $sources_json,
                'bubbles'    => $bubbles_json,
                'created_at' => current_time('mysql'),
                'is_read'    => $is_read,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%d']
        );
        $inserted_id = (int) $wpdb->insert_id;

        // Prune: keep only last 200 messages per session
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}lisun_messages WHERE session_id = %s AND id NOT IN (
                SELECT id FROM (
                    SELECT id FROM {$wpdb->prefix}lisun_messages WHERE session_id = %s ORDER BY id DESC LIMIT 200
                ) AS t
            )",
            $session_id,
            $session_id
        ));
        return $inserted_id;
    }

    /**
     * Get recent messages for a session (for AI context).
     *
     * @param string $session_id
     * @param int    $count       Number of recent messages to return
     * @return array Array of ['role', 'content', 'created_at']
     */
    public static function get_recent_history($session_id, $count = 20) {
        global $wpdb;

        // 取**最近**的 N 条，不是最早的 N 条。
        // 之前是 ORDER BY id ASC LIMIT 20：会话超过 20 条以后，拿到的永远是
        // 开头那 20 条，最新几轮反而看不到，上下文和追问判定都会失效。
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, role, content, created_at FROM {$wpdb->prefix}lisun_messages
             WHERE session_id = %s ORDER BY id DESC LIMIT %d",
            $session_id,
            $count
        ), ARRAY_A);

        return $rows ? array_reverse($rows) : [];
    }

    /**
     * Get all messages for a session (for transcript display).
     *
     * @param string $session_id
     * @return array Array of ['role', 'content', 'created_at']
     */
    public static function get_messages($session_id) {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare(
            "SELECT id, role, content, sources, bubbles, created_at FROM {$wpdb->prefix}lisun_messages
             WHERE session_id = %s ORDER BY id ASC LIMIT 200",
            $session_id
        ), ARRAY_A) ?: [];
    }

    /**
     * Get message count for a session (used for dedup email logic).
     *
     * @param string $session_id
     * @return int
     */
    public static function get_message_count($session_id) {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}lisun_messages WHERE session_id = %s",
            $session_id
        ));
    }

    /**
     * Get session state for cross-page restore.
     *
     * @param string $session_id
     * @return array ['profile' => ..., 'recent_messages' => ..., 'unread_count' => int]
     */
    public static function get_session_state($session_id) {
        global $wpdb;

        $profile = self::get_profile($session_id);
        // Restore must return the whole conversation, and each stored message's
        // bubble split — otherwise a reload loses everything before the last 5
        // messages and collapses multi-bubble answers into one blob.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT role, content, bubbles, created_at FROM {$wpdb->prefix}lisun_messages
             WHERE session_id = %s ORDER BY id ASC LIMIT 200",
            $session_id
        ), ARRAY_A) ?: [];
        $recent = [];
        foreach ($rows as $row) {
            $item = ['role' => $row['role'], 'content' => $row['content'], 'created_at' => $row['created_at']];
            if (!empty($row['bubbles'])) {
                $b = json_decode($row['bubbles'], true);
                if (is_array($b) && $b) $item['bubbles'] = $b;
            }
            $recent[] = $item;
        }
        $unread = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}lisun_messages
             WHERE session_id = %s AND role = 'assistant' AND is_read = 0",
            $session_id
        ));

        return [
            'profile'        => $profile,
            'recentMessages' => $recent,
            'unreadCount'    => $unread,
        ];
    }

    /**
     * Mark all assistant messages as read for a session.
     *
     * @param string $session_id
     */
    public static function mark_as_read($session_id) {
        global $wpdb;
        $wpdb->update(
            "{$wpdb->prefix}lisun_messages",
            ['is_read' => 1],
            ['session_id' => $session_id, 'role' => 'assistant', 'is_read' => 0],
            ['%d'],
            ['%s', '%s', '%d']
        );
    }

    /* ══════════════════════════════════════════════════════════════
       Table Auto-Creation
       ══════════════════════════════════════════════════════════════ */

    private static $tables_checked = false;

    /**
     * Ensure database tables exist — safe to call on every request.
     * Runs at most once per request; cached in static flag.
     */
    private static function ensure_tables() {
        if (self::$tables_checked) return;
        self::$tables_checked = true;

        global $wpdb;
        // Lightweight check only — defer heavy creation to avoid premature translation loading
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if (!$exists) {
            // Schedule creation for next admin request; don't run activate() now
            // because it loads wp-admin/includes/upgrade.php and triggers
            // _load_textdomain_just_in_time warnings in WP 6.7+
            update_option('lisun_online_needs_table_creation', '1');
        }
    }

    /* ══════════════════════════════════════════════════════════════
       Session Maintenance
       ══════════════════════════════════════════════════════════════ */

    /**
     * Update session last_access timestamp.
     *
     * @param string $session_id
     */
    public static function touch_session($session_id) {
        global $wpdb;

        $wpdb->update(
            "{$wpdb->prefix}lisun_sessions",
            ['last_access' => current_time('mysql')],
            ['id' => $session_id],
            ['%s'],
            ['%s']
        );
    }

    /* ══════════════════════════════════════════════════════════════
       Profile Extraction (ported from sessionManager.ts)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Extract profile info (name, email, company, etc.) from a user message.
     * Modifies $profile in-place.
     *
     * @param string $user_message
     * @param array  &$profile     Modified in-place
     * @return array ['updated' => bool, 'changes' => string[]]
     */
    public static function extract_profile_info($user_message, &$profile) {
        $changes = [];

        foreach (self::EXTRACTORS as $extractor) {
            $field = $extractor['field'];

            // Skip if already filled
            if (!empty($profile[$field]) && is_string($profile[$field]) && strlen($profile[$field]) > 0) {
                continue;
            }

            foreach ($extractor['patterns'] as $pattern) {
                if (preg_match($pattern, $user_message, $match)) {
                    $value = self::apply_transform($match, $extractor['transform']);
                    if ($value !== null) {
                        $profile[$field] = $value;
                        $changes[] = "{$field}: {$value}";
                        break;
                    }
                }
            }
        }

        $lower = mb_strtolower($user_message);

        // Exact model number detection (e.g. LSG-1800B, EMI-9KB, LPCE-2)
        if (preg_match_all(self::MODEL_PATTERN, $user_message, $model_matches)) {
            foreach ($model_matches[0] as $m) {
                $upper = strtoupper($m);
                if (!in_array($upper, $profile['productInterest'] ?? [])) {
                    $profile['productInterest'][] = $upper;
                    if (!self::has_change($changes, 'productInterest')) {
                        $changes[] = "productInterest: {$upper}";
                    }
                }
            }
        }

        // Ensure productInterest array exists
        if (!isset($profile['productInterest'])) {
            $profile['productInterest'] = [];
        }

        // Normalize: deduplicate productInterest (model pattern matches only)
        if (!empty($profile['productInterest'])) {
            $seen = [];
            $clean = [];
            foreach ($profile['productInterest'] as $item) {
                $upper = strtoupper(trim($item));
                if ($upper === '' || strlen($upper) < 2) continue;
                if (!in_array($upper, $seen)) {
                    $seen[] = $upper;
                    $clean[] = $upper;
                }
            }
            $profile['productInterest'] = $clean;
        }

        $updated = !empty($changes);
        return [
            'updated' => $updated,
            'changes' => $changes,
        ];
    }

    /* ══════════════════════════════════════════════════════════════
       Profile Context Builder (ported from sessionManager.ts)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Build the "already collected" profile context string for the AI system prompt.
     *
     * @param array $profile
     * @return string
     */
    public static function build_profile_context($profile) {
        $filled = [];

        if (!empty($profile['name']))    $filled[] = "Name: {$profile['name']}";
        if (!empty($profile['company'])) $filled[] = "Company: {$profile['company']}";
        if (!empty($profile['email']))   $filled[] = "Email: {$profile['email']}";
        if (!empty($profile['phone']))   $filled[] = "Phone: {$profile['phone']}";
        if (!empty($profile['country'])) $filled[] = "Country: {$profile['country']}";
        if (!empty($profile['productInterest'])) {
            $interest = is_array($profile['productInterest'])
                ? implode(', ', $profile['productInterest'])
                : $profile['productInterest'];
            $filled[] = "Product interest: {$interest}";
        }
        if (!empty($profile['quantity'])) $filled[] = "Quantity: {$profile['quantity']}";

        if (empty($filled)) {
            return '';
        }

        $missing = [];
        if (empty($profile['name']))    $missing[] = 'name';
        if (empty($profile['company'])) $missing[] = 'company';
        if (empty($profile['email']))   $missing[] = 'email';
        if (empty($profile['country'])) $missing[] = 'country';
        if (empty($profile['productInterest'])) $missing[] = 'product interest';

        $ctx = "=== CUSTOMER PROFILE (already collected) ===\n" . implode("\n", $filled) . "\n";
        if (!empty($missing)) {
            $ctx .= "\nStill needed: " . implode(', ', $missing) . ". Only ask for missing info when relevant — don't interrogate.";
        }

        return $ctx;
    }

    /* ══════════════════════════════════════════════════════════════
       Lead Listing (for admin page)
       ══════════════════════════════════════════════════════════════ */

    /**
     * Get paginated leads for the admin list table.
     *
     * @param int    $page        Page number (1-based)
     * @param int    $per_page    Items per page
     * @param array  $filters {
     *     Optional filters.
     *     @type string $status         Filter by lead_status (new|contacted|converted|abandoned)
     *     @type string $consult_type   Filter by consultation_type (pre_sale|after_sale)
     *     @type string $source         Filter by source (chat|form) — chat=has messages, form=no messages
     *     @type string $search         Search keyword (matches name, email, company)
     *     @type string $date_from      Start date (Y-m-d)
     *     @type string $date_to        End date (Y-m-d)
     *     @type string $orderby        Sort column
     *     @type string $order          Sort direction (ASC|DESC)
     * }
     * @return array ['items' => [...], 'total' => int, 'pages' => int]
     */
    public static function get_all_leads($page, $per_page, $filters = []) {
        global $wpdb;

        $page     = max(1, (int) $page);
        $per_page = max(1, (int) $per_page);
        $offset   = ($page - 1) * $per_page;

        $t_sessions    = $wpdb->prefix . 'lisun_sessions';
        $t_profiles    = $wpdb->prefix . 'lisun_profiles';
        $t_messages    = $wpdb->prefix . 'lisun_messages';
        $t_corrections = $wpdb->prefix . 'lisun_corrections';

        // Backward compatibility: accept string status as second filter param
        if (is_string($filters)) {
            $filters = ['status' => $filters];
        }

        $status       = $filters['status'] ?? '';
        $consult_type = $filters['consult_type'] ?? '';
        $source       = $filters['source'] ?? '';
        $search       = $filters['search'] ?? '';
        $date_from    = $filters['date_from'] ?? '';
        $date_to      = $filters['date_to'] ?? '';
        $country      = $filters['country'] ?? '';
        $send_status  = $filters['send_status'] ?? '';
        $orderby      = $filters['orderby'] ?? 's.created_at';
        $order        = strtoupper($filters['order'] ?? 'DESC');
        if (!in_array($order, ['ASC', 'DESC'], true)) $order = 'DESC';

        // Sanitize orderby to prevent SQL injection
        $allowed_orderby = [
            's.created_at'     => 's.created_at',
            'session_created'  => 's.created_at',
            'date'             => 's.created_at',
            'name'             => 'p.name',
            'email'            => 'p.email',
            'correction_count' => 'correction_count',
        ];
        $orderby = $allowed_orderby[$orderby] ?? 's.created_at';

        // Build WHERE clauses and params array
        $where   = [];
        $params  = [];

        // Lead status filter
        if (!empty($status) && in_array($status, ['new', 'contacted', 'converted', 'abandoned'], true)) {
            $where[]  = 'p.lead_status = %s';
            $params[] = $status;
        }

        // Consultation type filter
        if (!empty($consult_type) && in_array($consult_type, ['pre_sale', 'after_sale'], true)) {
            $where[]  = 'p.consultation_type = %s';
            $params[] = $consult_type;
        }

        // Source filter: use s.source field directly
        if ($source === 'chat') {
            $where[] = "s.source = 'chat'";
        } elseif ($source === 'form') {
            $where[] = "(s.source = 'form' OR s.source IS NULL)";
        }

        // Search filter
        if (!empty($search)) {
            $where[]  = '(p.name LIKE %s OR p.company LIKE %s OR p.email LIKE %s OR p.phone LIKE %s OR p.lead_id LIKE %s)';
            $like     = '%' . $wpdb->esc_like($search) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        // Date range filter
        if (!empty($date_from)) {
            $where[]  = 'DATE(s.created_at) >= %s';
            $params[] = $date_from;
        }
        if (!empty($date_to)) {
            $where[]  = 'DATE(s.created_at) <= %s';
            $params[] = $date_to;
        }

        // Country filter — match against both user-selected and geo-detected
        if (!empty($country)) {
            $where[]  = '(p.country = %s OR p.geo_country = %s)';
            $params[] = $country;
            $params[] = $country;
        }

        // Send status filter
        if (!empty($send_status)) {
            if ($send_status === 'sent') {
                $where[] = 'p.email_sent = 1';
            } elseif ($send_status === 'retry') {
                $where[] = '(p.email_sent = 0 OR p.email_sent IS NULL) AND p.email_msg_count > 0';
            } elseif ($send_status === 'unsent') {
                $where[] = '(p.email_sent = 0 OR p.email_sent IS NULL) AND (p.email_msg_count = 0 OR p.email_msg_count IS NULL)';
            }
        }

        // Apply before pagination so the total and the displayed rows agree.
        $correction = $filters['correction_count'] ?? '';
        if (in_array($correction, ['0', '1', '2'], true)) {
            $operator = $correction === '0' ? '=' : '>=';
            $where[] = "(SELECT COUNT(*) FROM {$t_corrections} c WHERE c.session_id = s.id) {$operator} %d";
            $params[] = (int) $correction;
        }

        // 来源站筛选（www / ru / de …）。存的是完整 host，
        // 按第一个子域段匹配，这样传 "ru" 也能筛出 ru.lisungroup.com。
        $site = trim((string) ($filters['site'] ?? ''));
        if ($site !== '') {
            $site = strtolower(preg_replace('/[^a-z0-9.-]/', '', $site));
            if ($site !== '') {
                $where[]  = "(p.site_host = %s OR p.site_host LIKE %s)";
                $params[] = $site;
                $params[] = $wpdb->esc_like($site) . '.%';
            }
        }

        $where_sql = '';
        if (!empty($where)) {
            $where_sql = 'AND ' . implode(' AND ', $where);
        }

        // Source indicator + correction count subqueries
        $source_sql = "s.source AS session_source";
        $corr_sql   = "(SELECT COUNT(*) FROM {$t_corrections} c WHERE c.session_id = s.id) AS correction_count";
        $msg_sql    = "(SELECT COUNT(*) FROM {$t_messages} m WHERE m.session_id = s.id) AS msg_count";

        $base_sql = "FROM {$t_sessions} s
                     LEFT JOIN {$t_profiles} p ON s.id = p.session_id
                     WHERE 1=1 {$where_sql}";

        // Total count
        if (!empty($params)) {
            $count_sql = $wpdb->prepare("SELECT COUNT(*) {$base_sql}", $params);
        } else {
            $count_sql = "SELECT COUNT(*) {$base_sql}";
        }
        $total = (int) $wpdb->get_var($count_sql);

        // Items
        $select = "SELECT
            s.id AS session_id,
            s.created_at AS session_created,
            p.lead_id,
            p.name,
            p.email,
            p.company,
            p.phone,
            COALESCE(NULLIF(p.country, ''), p.geo_country) AS country,
            p.product_interest,
            p.application,
            p.consultation_type,
            p.lead_status, p.chat_preference,
            p.email_sent,
            p.email_msg_count,
            p.site_host,
            p.abandoned_at,
            p.page_visits,
            {$source_sql},
            {$corr_sql},
            {$msg_sql}";

        $all_params = array_merge($params, [$per_page, $offset]);
        $items_sql = $wpdb->prepare(
            "{$select} {$base_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
            $all_params
        );
        $rows = $wpdb->get_results($items_sql, ARRAY_A);

        if (!is_array($rows)) {
            error_log('[lisun online chat] get_all_leads query failed: ' . ($wpdb->last_error ?? 'unknown'));
            $rows = [];
        }

        // Post-process
        $items = [];
        foreach ($rows as $row) {
            $pi = [];
            if (!empty($row['product_interest'])) {
                $decoded = json_decode($row['product_interest'], true);
                if (is_array($decoded)) {
                    $pi = $decoded;
                }
            }
            $row['product_interest'] = $pi;
            $row['correction_count'] = (int) ($row['correction_count'] ?? 0);
            $row['msg_count']        = (int) ($row['msg_count'] ?? 0);
            $row['is_chat']          = ($row['session_source'] ?? '') === 'chat';
            $items[] = $row;
        }

        return [
            'items' => $items,
            'total' => $total,
            'pages' => $per_page > 0 ? (int) ceil($total / $per_page) : 1,
        ];
    }

    /* ══════════════════════════════════════════════════════════════
       Internal Helpers
       ══════════════════════════════════════════════════════════════ */

    /**
     * Convert a DB row to the profile array format (camelCase keys).
     *
     * @param array $row DB row (ARRAY_A)
     * @return array
     */
    private static function row_to_profile($row) {
        $product_interest = [];
        if (!empty($row['product_interest'])) {
            $decoded = json_decode($row['product_interest'], true);
            if (is_array($decoded)) {
                $product_interest = $decoded;
            }
        }

        $page_visits = [];
        if (!empty($row['page_visits'])) {
            $decoded_pv = json_decode($row['page_visits'], true);
            if (is_array($decoded_pv)) $page_visits = $decoded_pv;
        }

        return [
            'name'            => $row['name'] ?? '',
            'company'         => $row['company'] ?? '',
            'email'           => $row['email'] ?? '',
            'phone'           => $row['phone'] ?? '',
            'country'         => $row['country'] ?? '',
            'productInterest' => $product_interest,
            'quantity'        => $row['quantity'] ?? '',
            'application'      => $row['application'] ?? '',
            'consultationType' => $row['consultation_type'] ?? '',
            'leadId'          => $row['lead_id'] ?? '',
            'leadStatus'      => $row['lead_status'] ?? 'new',
            'chatPreference' => $row['chat_preference'] ?? '',
            'conversationStage'    => (int) ($row['conversation_stage'] ?? 0),
            'stageQuestionsAsked'  => (int) ($row['stage_questions_asked'] ?? 0),
            'stagePendingQuestions' => $row['stage_pending_questions'] ?? '',
            'emailSent'       => !empty($row['email_sent']),
            'emailSentAt'     => $row['email_sent_at'] ? strtotime($row['email_sent_at']) * 1000 : 0,
            'emailMsgCount'   => (int) ($row['email_msg_count'] ?? 0),
            'emailLastUserMsgId' => (int) ($row['email_last_user_msg_id'] ?? 0),
            // These were saved by save_profile() but NEVER read back — so every
            // profile save (e.g. sending the internal mail) reset the customer
            // recap status to 未发送. Read them all here.
            'customerEmailSent'    => !empty($row['customer_email_sent']),
            'customerEmailSentAt'  => !empty($row['customer_email_sent_at']) ? strtotime($row['customer_email_sent_at']) * 1000 : 0,
            'customerEmailError'   => $row['customer_email_error'] ?? '',
            'customerEmailOpenCount' => (int) ($row['customer_email_open_count'] ?? 0),
            'customerEmailOpened'   => !empty($row['customer_email_opened']),
            'customerEmailOpenedAt' => !empty($row['customer_email_opened_at']) ? strtotime($row['customer_email_opened_at']) * 1000 : 0,
            'firstSeen'       => !empty($row['first_seen']) ? strtotime($row['first_seen']) * 1000 : (time() * 1000),
            'lastSeen'        => !empty($row['last_seen']) ? strtotime($row['last_seen']) * 1000 : (time() * 1000),
            // Visitor tracking
            'landingUrl'      => $row['landing_url'] ?? '',
            'siteHost'        => $row['site_host'] ?? '',
            'abandonedAt'     => $row['abandoned_at'] ?? '',
            'sourceUrl'       => $row['source_url'] ?? '',
            'referrer'        => $row['referrer'] ?? '',
            'entrySource'     => $row['entry_source'] ?? '',
            'utmSource'       => $row['utm_source'] ?? '',
            'utmMedium'       => $row['utm_medium'] ?? '',
            'utmCampaign'     => $row['utm_campaign'] ?? '',
            'geoCity'         => $row['geo_city'] ?? '',
            'geoRegion'       => $row['geo_region'] ?? '',
            'geoCountry'      => $row['geo_country'] ?? '',
            'geoLatitude'     => isset($row['geo_latitude']) ? (float) $row['geo_latitude'] : null,
            'geoLongitude'    => isset($row['geo_longitude']) ? (float) $row['geo_longitude'] : null,
            'ipAddress'       => $row['ip_address'] ?? '',
            'userAgent'       => $row['user_agent'] ?? '',
            'pageVisits'      => $page_visits,
        ];
    }

    /**
     * Apply a transform to a regex match.
     *
     * @param array  $match     Regex match array
     * @param string $transform Transform type
     * @return string|null
     */
    private static function apply_transform($match, $transform) {
        switch ($transform) {
            case 'lowercase':
                return strtolower($match[1]);
            case 'trim_spaces':
                return trim(preg_replace('/\s+/', ' ', $match[0]));
            case 'first_group_trim':
                $val = $match[1] ?? $match[0];
                return trim($val);
            default:
                return trim($match[1] ?? $match[0]);
        }
    }

    /**
     * Check if a change with a given prefix already exists.
     *
     * @param array  $changes
     * @param string $prefix
     * @return bool
     */
    private static function has_change($changes, $prefix) {
        foreach ($changes as $c) {
            if (strpos($c, $prefix) === 0) {
                return true;
            }
        }
        return false;
    }

    /* ── Visitor Tracking ── */

    /**
     * Capture visitor tracking data from cookies and $_SERVER.
     * Called on any chat API interaction. Stores to profile.
     *
     * @param string $session_id
     */
    public static function capture_tracking_data($session_id) {
        global $wpdb;
        $profile = self::get_profile($session_id);

        // Only a visitor request can supply the initial site. Do not create
        // an empty lead just because a visitor opened the widget.
        if (empty($profile['siteHost'])) {
            $host = self::detect_site_host();
            if ($host !== '' && !$profile) {
                self::$pending_hosts[$session_id] = $host;
            } elseif ($host !== '') {
                // WPForms may already have saved the contact before this hook.
                $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->prefix}lisun_profiles SET site_host = %s
                     WHERE session_id = %s AND (site_host IS NULL OR site_host = '')",
                    $host, $session_id
                ));
            }
        }

        // Check if we already have geo — skip only that part
        $has_geo = $profile && !empty($profile['geoCountry']);

        $analytics = LISUN_Lead_Attribution::enabled('analytics');
        if (!$analytics && !LISUN_Lead_Attribution::enabled()) return;
        $touches = LISUN_Lead_Attribution::touches();
        $landing = $touches['last'] ?? null;
        $visits = LISUN_Lead_Attribution::visits();

        $referrer = '';
        $entry_source = 'direct';
        if (is_array($landing)) {
            $referrer = $landing['referrer'] ?? '';
            $entry_source = self::classify_entry_source($referrer);
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwarded = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($forwarded[0]);
        }

        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? mb_substr($_SERVER['HTTP_USER_AGENT'], 0, 500) : '';

        // Source URL = the page where chat was actually opened (last visit entry)
        $source_url = '';
        if (is_array($visits) && !empty($visits)) {
            $last_visit = end($visits);
            $source_url = $last_visit['url'] ?? '';
        }

        $tracking = [
            'landingUrl'   => is_array($landing) ? ($landing['url'] ?? '') : '',
            'sourceUrl'    => $source_url,
            'referrer'     => $referrer,
            'entrySource'  => $entry_source,
            'utmSource'    => is_array($landing) && !empty($landing['utm']['utm_source']) ? $landing['utm']['utm_source'] : '',
            'utmMedium'    => is_array($landing) && !empty($landing['utm']['utm_medium']) ? $landing['utm']['utm_medium'] : '',
            'utmCampaign'  => is_array($landing) && !empty($landing['utm']['utm_campaign']) ? $landing['utm']['utm_campaign'] : '',
            'ipAddress'    => $ip,
            'userAgent'    => $ua,
            'pageVisits'   => $visits ? json_encode($visits) : null,
        ];

        // Geo lookup (skip if already captured — cached per IP)
        if (!$analytics) unset($tracking['ipAddress'], $tracking['userAgent']);
        if ($analytics && !$has_geo) {
            // 1. Cloudflare header — instant, free, no API key needed
            if (!empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
                $cc = strtoupper(trim($_SERVER['HTTP_CF_IPCOUNTRY']));
                if (strlen($cc) === 2) {
                    $tracking['geoCountry'] = $cc;
                }
            }

            // 2. ipgeolocation.io (requires API key)
            if (empty($tracking['geoCountry'])) {
                $api_key = get_option('lisun_online_geo_api_key', '');
                if (!empty($api_key) && !empty($ip)) {
                    $geo = self::lookup_geo($ip);
                    if ($geo) {
                        $tracking['geoCity']      = $geo['city'] ?? '';
                        $tracking['geoRegion']    = $geo['region'] ?? '';
                        $tracking['geoCountry']   = $geo['country'] ?? '';
                        $tracking['geoLatitude']  = $geo['latitude'] ?? null;
                        $tracking['geoLongitude'] = $geo['longitude'] ?? null;
                    }
                }
            }

            // 3. ipapi.co fallback — free, server-side, no API key needed
            if (empty($tracking['geoCountry']) && !empty($ip) && !in_array($ip, ['127.0.0.1', '::1'])) {
                $cc = self::ipapi_country_lookup($ip);
                if ($cc) {
                    $tracking['geoCountry'] = $cc;
                }
            }
        }

        // Merge tracking into existing profile or create minimal profile
        if (!$profile) {
            $profile = [
                'name' => '', 'company' => '', 'email' => '', 'phone' => '',
                'country' => '', 'productInterest' => [], 'quantity' => '', 'application' => '',
                'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0,
            ];
        }
        // Missing cookies on a subsequent request must not erase the original visit.
        if (!$landing && !empty($profile['entrySource'])) unset($tracking['entrySource']);
        if (!$landing) {
            foreach (['landingUrl','referrer','utmSource','utmMedium','utmCampaign'] as $key) unset($tracking[$key]);
        }
        if (!$visits) unset($tracking['sourceUrl'], $tracking['pageVisits']);
        $merged = array_merge($profile, $tracking);
        self::save_profile($session_id, $merged);
    }

    /**
     * 识别客户这次访问落在哪个站。
     *
     * gtranslate 的小语种站是**虚拟子域**：ru.lisungroup.com 指向同一个
     * WordPress 实例，`siteurl`/`home` 配置始终是 www，所以 `home_url()`
     * 永远返回 www —— 用 home_url() 记录来源的程序（例如 WPForms）正是
     * 因此分不清子域。
     *
     * 唯一可靠的是请求头 `Host`。这里做格式校验（Host 是客户端可控的），
     * 只保留合法 hostname，丢弃端口和畸形值。
     *
     * @return string 例如 "ru.lisungroup.com"；拿不到时返回空串
     */
    public static function detect_site_host() {
        $host = '';
        if (!empty($_SERVER['HTTP_HOST'])) {
            $host = (string) $_SERVER['HTTP_HOST'];
        } elseif (!empty($_SERVER['SERVER_NAME'])) {
            $host = (string) $_SERVER['SERVER_NAME'];
        }

        $host = strtolower(trim($host));
        if (($pos = strpos($host, ':')) !== false) {   // 去掉端口
            $host = substr($host, 0, $pos);
        }
        if ($host === '' || strlen($host) > 100) return '';
        if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host)) return '';

        return $host;
    }

    /**
     * 把 host 转成邮件标题里的站点标签：ru.lisungroup.com → RU，
     * www.lisungroup.com → WWW，裸域名也归 WWW。
     *
     * @param string $host
     * @return string
     */
    public static function site_label($host) {
        $host = strtolower(trim((string) $host));
        if ($host === '') return 'UNKNOWN';

        $parts = explode('.', $host);
        if (count($parts) < 3) return 'WWW';     // 裸域名 = 主站
        $sub = $parts[0];
        if ($sub === '' || $sub === 'www') return 'WWW';

        return strtoupper(preg_replace('/[^a-z0-9]/', '', $sub));
    }

    /**
     * Classify traffic source from referrer URL.
     *
     * @param string $referrer
     * @return string  direct | search | social | referral
     */
    private static function classify_entry_source($referrer) {
        if (empty($referrer)) return 'direct';

        $host = parse_url($referrer, PHP_URL_HOST);
        if (empty($host)) return 'direct';

        $host = strtolower($host);
        // Strip www. prefix for matching
        $host = preg_replace('/^www\./', '', $host);

        // Search engines
        $search_domains = ['google.com','google.','bing.com','yahoo.com','baidu.com',
                          'duckduckgo.com','yandex.com','yandex.ru','ecosia.org',
                          'search.yahoo.com','sogou.com','so.com','naver.com',
                          'seznam.cz','ask.com','aol.com'];
        foreach ($search_domains as $sd) {
            if (strpos($host, $sd) !== false) return 'search';
        }

        // Social media
        $social_domains = ['facebook.com','twitter.com','x.com','linkedin.com',
                          'instagram.com','youtube.com','pinterest.com','tiktok.com',
                          'reddit.com','t.co','weibo.com','wechat.com','whatsapp.com',
                          'telegram.org','snapchat.com','tumblr.com','flickr.com'];
        foreach ($social_domains as $sd) {
            if (strpos($host, $sd) !== false) return 'social';
        }

        // Any other external referrer
        return 'referral';
    }

    /**
     * Lookup geo location via ipgeolocation.io API.
     * Results cached in transients for 30 days per IP.
     *
     * @param string $ip
     * @return array|null  {city, region, country, latitude, longitude} or null
     */
    public static function lookup_geo($ip) {
        if (empty($ip) || $ip === '127.0.0.1' || $ip === '::1') return null;

        $cache_key = 'lisun_geo_' . md5($ip);
        $cached = get_transient($cache_key);
        if ($cached !== false) return $cached;

        $api_key = get_option('lisun_online_geo_api_key', '');
        if (empty($api_key)) return null;

        $url = add_query_arg([
            'apiKey' => $api_key,
            'ip'     => $ip,
        ], 'https://api.ipgeolocation.io/ipgeo');

        $resp = wp_remote_get($url, ['timeout' => 6]);
        if (is_wp_error($resp)) {
            error_log('[lisun online chat] Geo lookup failed for IP ' . $ip . ': ' . $resp->get_error_message());
            return null;
        }

        $code = wp_remote_retrieve_response_code($resp);
        if ($code !== 200) {
            error_log('[lisun online chat] Geo lookup HTTP ' . $code . ' for IP ' . $ip);
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body) || !empty($body['message'])) {
            error_log('[lisun online chat] Geo lookup error: ' . ($body['message'] ?? 'unknown'));
            return null;
        }

        $geo = [
            'city'        => $body['city'] ?? null,
            'region'      => $body['state_prov'] ?? null,
            'country'     => $body['country_name'] ?? null,
            'countryCode' => $body['country_code2'] ?? null,
            'latitude'    => isset($body['latitude']) ? (float) $body['latitude'] : null,
            'longitude'   => isset($body['longitude']) ? (float) $body['longitude'] : null,
        ];

        // Cache for 30 days (IP→geo rarely changes)
        set_transient($cache_key, $geo, 30 * DAY_IN_SECONDS);
        return $geo;
    }

    /**
     * Lookup country code via ipapi.co (free, no API key, server-side).
     *
     * @param string $ip
     * @return string|null  ISO 3166-1 alpha-2 code, or null
     */
    private static function ipapi_country_lookup($ip) {
        if ($ip === '127.0.0.1' || $ip === '::1') return null;

        $cache_key = 'lisun_ipapi_' . md5($ip);
        $cached = get_transient($cache_key);
        if ($cached !== false) return $cached ?: null;

        $url = 'https://ipapi.co/' . urlencode($ip) . '/json/';
        $resp = wp_remote_get($url, ['timeout' => 5]);

        if (is_wp_error($resp)) return null;

        $code = wp_remote_retrieve_response_code($resp);
        if ($code !== 200) return null;

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        $cc = null;
        if (is_array($body) && !empty($body['country_code']) && !isset($body['error'])) {
            $cc = strtoupper(trim($body['country_code']));
            if (strlen($cc) !== 2) $cc = null;
        }

        set_transient($cache_key, $cc ?: '', $cc ? DAY_IN_SECONDS : HOUR_IN_SECONDS);
        return $cc;
    }

    /**
     * Compute session duration from profile's first_seen and last_seen.
     *
     * @param array $profile
     * @return int Seconds
     */
    public static function get_session_duration($profile) {
        $first = $profile['firstSeen'] ?? 0; // milliseconds
        $last  = $profile['lastSeen'] ?? 0;
        if ($first > 0 && $last > 0) {
            return max(0, (int) (($last - $first) / 1000));
        }
        return 0;
    }
}
