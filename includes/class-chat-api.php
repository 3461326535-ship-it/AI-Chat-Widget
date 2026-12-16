<?php
/**
 * REST API Endpoints
 * Ported from app/server/index.ts
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_API {

    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'register_routes']);
        add_action('rest_api_init', [__CLASS__, 'add_cors_headers']);
        add_action('lisun_abandoned_notify', [__CLASS__, 'send_abandoned_notification']);
    }

    /**
     * Allow GTranslate subdomains to access the REST API.
     */
    public static function add_cors_headers() {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if (empty($origin)) return;

        $main_host = parse_url(home_url(), PHP_URL_HOST);
        // Allow same origin + any subdomain of the main domain
        if (strpos($origin, $main_host) !== false) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Headers: Content-Type');
        }
    }

    public static function register_routes() {
        // POST /wp-json/lisun/v1/chat
        register_rest_route('lisun/v1', '/chat', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_chat'],
            'permission_callback' => '__return_true',
        ]);

        // POST /wp-json/lisun/v1/lead
        register_rest_route('lisun/v1', '/lead', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_lead'],
            'permission_callback' => '__return_true',
        ]);

        // POST /wp-json/lisun/v1/lead/partial — auto-save abandoned form data
        register_rest_route('lisun/v1', '/lead/partial', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_lead_partial'],
            'permission_callback' => '__return_true',
        ]);

        // POST /wp-json/lisun/v1/chat/close
        register_rest_route('lisun/v1', '/chat/close', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_close'],
            'permission_callback' => '__return_true',
        ]);

        // POST /wp-json/lisun/v1/chat/transcript — record a client-rendered
        // assistant text (nudge / close fallback / API-failure fallback).
        register_rest_route('lisun/v1', '/chat/transcript', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_transcript_note'],
            'permission_callback' => '__return_true',
        ]);

        // GET /wp-json/lisun/v1/health
        register_rest_route('lisun/v1', '/health', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'handle_health'],
            'permission_callback' => '__return_true',
        ]);

        // GET /wp-json/lisun/v1/geo — client-side country detection (no cache)
        register_rest_route('lisun/v1', '/geo', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'handle_geo'],
            'permission_callback' => '__return_true',
        ]);

        // GET /wp-json/lisun/v1/country
        register_rest_route('lisun/v1', '/country', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'handle_country'],
            'permission_callback' => '__return_true',
        ]);

        // GET /wp-json/lisun/v1/session/restore
        register_rest_route('lisun/v1', '/session/restore', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'handle_session_restore'],
            'permission_callback' => '__return_true',
        ]);

        // GET /wp-json/lisun/v1/email/open — tracking pixel for customer recap
        register_rest_route('lisun/v1', '/email/open', [
            'methods'             => 'GET',
            'callback'            => [__CLASS__, 'handle_email_open'],
            'permission_callback' => '__return_true',
        ]);

        // POST /wp-json/lisun/v1/messages/read
        // POST /wp-json/lisun/v1/upload
        register_rest_route('lisun/v1', '/upload', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_upload'],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route('lisun/v1', '/messages/read', [
            'methods'             => 'POST',
            'callback'            => [__CLASS__, 'handle_messages_read'],
            'permission_callback' => '__return_true',
        ]);
    }

    /* ── POST /upload ── */

    public static function handle_upload($request) {
        $files = $request->get_file_params();
        $file = $files['file'] ?? null;

        if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
            return new WP_REST_Response(['error' => 'No file uploaded.'], 400);
        }

        $image_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $doc_types = [
            'application/pdf',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain',
            // Additional MIME types commonly reported for these formats
            'application/octet-stream',             // generic binary (check extension)
            'application/vnd.ms-excel',             // legacy XLS
            'application/msword',                   // legacy DOC
        ];
        $all_allowed = array_merge($image_types, $doc_types);

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mime, $all_allowed, true)) {
            // Also check by extension if MIME is generic
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowed_exts = ['jpg','jpeg','png','gif','webp','pdf','docx','doc','xlsx','xls','txt','csv'];
            if (!in_array($ext, $allowed_exts, true)) {
                return new WP_REST_Response(['error' => 'Only JPG, PNG, GIF, WebP, PDF, DOCX, XLSX, TXT allowed.'], 400);
            }
            // Allow by extension — MIME detection can be unreliable for some files
        }

        // Safety: always reject executable extensions regardless of MIME
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $blocked_exts = ['exe','com','bat','cmd','sh','php','phtml','php3','php4','php5','pl','py','rb','js','vbs','ps1','msi','scr','jar'];
        if (in_array($ext, $blocked_exts, true)) {
            return new WP_REST_Response(['error' => 'File type not allowed.'], 400);
        }

        $is_doc = in_array($mime, $doc_types, true);
        // Also treat as document if MIME is generic but extension is a document type
        if (!$is_doc) {
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $is_doc = in_array($ext, ['pdf','docx','doc','xlsx','xls','txt','csv']);
        }
        $is_image = in_array($mime, $image_types, true);

        $max_size = $is_doc ? 20 * 1024 * 1024 : 10 * 1024 * 1024;
        if ($file['size'] > $max_size) {
            $max_mb = $is_doc ? '20MB' : '10MB';
            return new WP_REST_Response(['error' => "File too large. Max {$max_mb} for " . ($is_doc ? 'documents' : 'images') . '.'], 400);
        }

        $upload_dir = wp_upload_dir();
        $lisun_dir = $upload_dir['basedir'] . '/lisun-chat/' . date('Y/m');
        if (!is_dir($lisun_dir)) wp_mkdir_p($lisun_dir);

        $ext = pathinfo($file['name'], PATHINFO_EXTENSION) ?: ($is_doc ? 'pdf' : 'jpg');
        $prefix = $is_doc ? 'doc_' : 'img_';
        $filename = uniqid($prefix) . '.' . $ext;
        $dest = $lisun_dir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            return new WP_REST_Response(['error' => 'Failed to save file.'], 500);
        }

        $url = $upload_dir['baseurl'] . '/lisun-chat/' . date('Y/m') . '/' . $filename;

        // Document: extract text
        if ($is_doc) {
            require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-document-parser.php';
            $extracted_text = LISUN_Online_Chat_Document_Parser::extract_text($dest, $mime);
            return new WP_REST_Response([
                'type'     => 'document',
                'url'      => $url,
                'filename' => $file['name'],
                'mime'     => $mime,
                'text'     => $extracted_text,
                'size'     => $file['size'],
            ], 200);
        }

        // Image response (existing behavior)
        $size = @getimagesize($dest);

        // 记到本会话的上传清单：/chat 只接受这份清单里的图，
        // 否则客户可以把任意一张本站 uploads 地址（比如别的客户上传的图、
        // 或者目录产品图）塞进 images 让服务端去读。
        $sid = LISUN_Online_Chat_Session::get_or_create_session_id('chat');
        self::remember_upload($sid, $url);

        return new WP_REST_Response([
            'url'    => $url,
            'width'  => $size[0] ?? 0,
            'height' => $size[1] ?? 0,
            'mime'   => $mime,
        ], 200);
    }

    /**
     * 记住"这个会话上传过这张图"。
     *
     * 写 per-session option（保留 7 天，与上传附件保留期一致）+ 1 小时 transient 缓存。
     *
     * @param string $sid
     * @param string $url
     * @return void
     */
    private static function remember_upload($sid, $url) {
        if ($sid === '' || $url === '') return;
        $key  = 'lisun_uploads_' . md5($sid);
        $list = self::load_upload_whitelist($key);
        $list[$url] = time();
        // Keep ownership for the upload-retention period (files are cleaned at 7 days).
        $cutoff = time() - 7 * DAY_IN_SECONDS;
        foreach ($list as $u => $t) {
            if ((int) $t < $cutoff) unset($list[$u]);
        }
        if (count($list) > 20) {
            $list = array_slice($list, -20, null, true);
        }
        // Persistent (DB option) for delayed email embedding/resends; transient is a cache.
        update_option($key, $list, false);
        set_transient($key, $list, HOUR_IN_SECONDS);
    }

    private static function load_upload_whitelist($key) {
        $list = get_transient($key);
        if (!is_array($list) || !$list) $list = get_option($key, []);
        return is_array($list) ? $list : [];
    }

    /**
     * 这张图是不是本会话上传的。
     *
     * @param string $sid
     * @param string $url
     * @return bool
     */
    private static function is_remembered_upload($sid, $url) {
        if ($sid === '' || $url === '') return false;
        $list = self::load_upload_whitelist('lisun_uploads_' . md5($sid));
        $t = isset($list[$url]) ? (int) $list[$url] : 0;
        return $t > 0 && $t >= time() - 7 * DAY_IN_SECONDS;
    }

    /** Public wrapper for the per-session upload whitelist (email inline validation). */
    public static function is_session_upload($sid, $url) {
        return self::is_remembered_upload($sid, $url);
    }

    /* ── POST /chat ── */

    /**
     * 校验客户端上传的图片地址。
     *
     * `/chat` 的 images 直接来自请求体。之前原样传给图片匹配，而匹配端会
     * 读本地文件或发 HTTP 请求 —— 等于把服务器当代理用（SSRF：可以指向内网、
     * 云元数据地址），而且不限大小。
     *
     * 两道条件缺一不可：
     *   1. `is_allowed_image_source()` 挡协议/host/路径/大小；
     *   2. `is_remembered_upload()` 要求这张图确实是**本会话**通过 /upload 传上来的。
     *      只做第 1 条是不够的 —— 本站 uploads 下还有别人的图、目录产品图，
     *      只校验 host+路径的话，客户随便拼一个地址就能让服务端去读。
     * 内联 data URL 不走 /upload，内容即字节，靠大小限制兜住。
     *
     * @param mixed  $images
     * @param string $sid     当前会话 ID
     * @return array 通过校验的地址（最多 3 张）
     */
    private static function sanitize_image_urls($images, $sid = '') {
        if (!is_array($images)) return [];

        $site_host = wp_parse_url(home_url(), PHP_URL_HOST);
        $out = [];

        foreach ($images as $url) {
            if (!LISUN_Online_Chat_Image_Embedding::is_allowed_image_source($url, $site_host)) {
                error_log('[lisun online chat] image rejected (source not allowed): '
                    . (is_string($url) ? mb_substr($url, 0, 120) : gettype($url)));
                continue;
            }

            $clean = trim($url);
            $is_inline = (strpos($clean, 'data:') === 0);
            if (!$is_inline && !self::is_remembered_upload($sid, $clean)) {
                error_log('[lisun online chat] image rejected (not uploaded in this session): '
                    . mb_substr($clean, 0, 120));
                continue;
            }

            $out[] = $clean;
            if (count($out) >= 3) break;
        }

        return $out;
    }

    /**
     * The introduction greeting the widget shows client-side (same template the
     * embed config passes to JS as presaleGreeting / aftersaleGreeting).
     */
    private static function intro_greeting_text($profile, $consult_type) {
        if ($consult_type === 'after_sale') {
            $template = get_option('lisun_online_aftersale_greeting', 'Hi {name}, this is {agent_name}, the {agent_title} here. To get started, could you please provide your PI number? You can find it on the Warranty Card. Thanks!');
            $agent    = get_option('lisun_online_aftersale_agent_name', 'Jacky');
            $title    = get_option('lisun_online_aftersale_agent_title', 'Service Support Engineer');
        } else {
            $template = get_option('lisun_online_presale_greeting', 'Good day {name}, this is {agent_name}, the {agent_title} here. What kind of test instruments are you looking for? Also, what specific products do you need to test?');
            $agent    = get_option('lisun_online_presale_agent_name', 'Sam');
            $title    = get_option('lisun_online_presale_agent_title', 'Sales Supervisor');
        }
        $name = trim((string) ($profile['name'] ?? ''));
        return trim(str_replace(['{name}', '{agent_name}', '{agent_title}'], [$name, $agent, $title], $template));
    }

    public static function handle_chat($request) {
        return LISUN_Chat_Timing::request(static fn() => self::run_chat($request));
    }

    private static function run_chat($request) {
        $sid    = LISUN_Online_Chat_Session::get_or_create_session_id('chat');
        LISUN_Online_Chat_Session::capture_tracking_data($sid);
        $params = $request->get_json_params();
        $query  = trim(sanitize_text_field($params['message'] ?? ''));
        $images = self::sanitize_image_urls($params['images'] ?? [], $sid);
        $documents = $params['documents'] ?? [];
        $consult_type = sanitize_text_field($params['consultType'] ?? '');

        // Store consultType in session profile if provided
        if ($consult_type && in_array($consult_type, ['pre_sale', 'after_sale'], true)) {
            $profile = LISUN_Online_Chat_Session::get_profile($sid);
            if ($profile) {
                $profile['consultationType'] = $consult_type;
                LISUN_Online_Chat_Session::save_profile($sid, $profile);
            }
        }

        // ── Rate limiting: max 10 messages per minute per session ──
        if (self::is_rate_limited($sid)) {
            return new WP_REST_Response([
                'response' => 'You are sending messages too quickly. Please wait a moment before your next message.',
                'source'   => 'fallback',
                'sources'  => [],
            ], 429);
        }

        if (empty($query)) {
            return new WP_REST_Response([
                'response' => 'Please enter your question.',
                'source'   => 'fallback',
                'sources'  => [],
            ], 200);
        }

        $query = mb_substr($query, 0, (int) get_option('lisun_online_chat_max_query_len', 2000));

        // Spam filter — block promotional URLs, gambling/SEO spam, etc.
        if (self::is_spam($query)) {
            error_log('[lisun online chat] Spam blocked for session ' . $sid . ': ' . mb_substr($query, 0, 120));
            return new WP_REST_Response([
                'response' => "Sorry, I couldn't process that. How can I help you with our lighting and testing instruments?",
                'source'   => 'fallback',
                'sources'  => [],
            ], 200);
        }

        // Load profile
        $profile = LISUN_Online_Chat_Session::get_profile($sid);
        if (!$profile) {
            $profile = [
                'name' => '', 'company' => '', 'email' => '', 'phone' => '',
                'country' => '', 'productInterest' => [], 'quantity' => '', 'application' => '',
                'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0,
            ];
        }

        $last_reply = '';
        if (($consult_type ?: ($profile['consultationType'] ?? '')) === 'pre_sale') {
            $recent = LISUN_Online_Chat_Session::get_recent_history($sid, 1);
            $last = end($recent);
            if (($last['role'] ?? '') === 'assistant') $last_reply = mb_substr($last['content'] ?? '', -600);
        }
        [$choice, $closing] = LISUN_Chat_Preference::turn($query, $profile['chatPreference'] ?? '', $last_reply);
        if ($choice !== ($profile['chatPreference'] ?? '')) {
            if (!isset($profile['chatPreference'])) LISUN_Online_Chat_Session::save_profile($sid, $profile);
            if (!LISUN_Online_Chat_Session::set_chat_preference($sid, $choice, $profile['chatPreference'] ?? '')
                || (LISUN_Online_Chat_Session::get_profile($sid)['chatPreference'] ?? null) !== $choice) {
                return new WP_REST_Response(['response' => 'Please retry your request.', 'sources' => [], 'source' => 'fallback'], 503);
            }
            $profile['chatPreference'] = $choice;
        }
        if ($closing !== null && !$images && !$documents) {
            LISUN_Online_Chat_Session::add_message($sid, 'user', $query);
            LISUN_Online_Chat_Session::add_message($sid, 'assistant', $closing);
            LISUN_Online_Chat_Session::touch_session($sid);
            return new WP_REST_Response(['response' => $closing, 'source' => 'closing', 'sources' => [], 'quiet' => true], 200);
        }

        // Extract profile info from message
        $had_contact = !empty($profile['email']) || !empty($profile['phone']);
        $extract = LISUN_Online_Chat_Session::extract_profile_info($query, $profile);
        if ($extract['updated']) {
            LISUN_Online_Chat_Session::save_profile($sid, $profile);
        }

        if (!$had_contact && (!empty($profile['email']) || !empty($profile['phone']))) {
            LISUN_Lead_Attribution::record($sid, 'chat');
        }

        // The widget shows the intro greeting client-side ("Hi …, this is Jacky…",
        // ai:jacky_intro) right after the form/type choice; it was never stored so
        // the email transcript lost its first message. On the very first message of
        // a fresh after-sale session, save the same configured greeting.
        $greet_type = $consult_type ?: (string) ($profile['consultationType'] ?? '');
        if ($greet_type === 'after_sale' && LISUN_Online_Chat_Session::get_message_count($sid) === 0) {
            $intro = self::intro_greeting_text($profile, 'after_sale');
            if ($intro !== '') {
                LISUN_Online_Chat_Session::add_message($sid, 'assistant', $intro);
            }
        }

        // Save user message
        LISUN_Online_Chat_Session::add_message($sid, 'user', $query);

        // Build profile context
        $profile_ctx = LISUN_Online_Chat_Session::build_profile_context($profile);

        // Get history
        $history = LISUN_Online_Chat_Session::get_recent_history($sid, 20);

        // Resolve consultType: prefer from request, fallback to stored profile
        if (empty($consult_type) && $profile && !empty($profile['consultationType'])) {
            $consult_type = $profile['consultationType'];
        }

        // ── After-sales gate: PI must be verified against ERP before any
        // troubleshooting. This runs before the LLM; when it returns a response
        // the engine is never called (no RAG, no manual, no warranty guess).
        if ($consult_type === 'after_sale' && class_exists('LISUN_Online_Chat_After_Sale')) {
            $as_reply = LISUN_Online_Chat_After_Sale::handle($sid, $query, $profile, $consult_type, $history, $images, $documents);
            if (is_array($as_reply)) {
                $reply_messages = $as_reply['messages'] ?? LISUN_Online_Chat_After_Sale::text_to_messages($as_reply['response']);
                // Persist the bubbles too, so the emails show the same separated
                // bubbles (incl. the 'One moment — let me pull up your order.' one).
                $new_msg_id = LISUN_Online_Chat_Session::add_message($sid, 'assistant', $as_reply['response'], $as_reply['sources'] ?? [], $reply_messages);
                // Store the message id that starts this order's verified segment,
                // so history stays intact after its marker leaves the 20-msg window.
                LISUN_Online_Chat_After_Sale::note_verification_boundary($sid, $new_msg_id);
                LISUN_Online_Chat_Session::touch_session($sid);
                return new WP_REST_Response([
                    'quiet' => $choice !== '',
                    'response' => $as_reply['response'],
                    'source'   => $as_reply['source'] ?? 'after_sale',
                    'sources'  => $as_reply['sources'] ?? [],
                    // One API response = several chat bubbles, rendered in order.
                    'messages' => $reply_messages,
                ], 200);
            }
        }

        // Exclude previous orders from model history after a successful PI change.
        // The database transcript stays intact for the support team.
        if ($consult_type === 'after_sale' && !empty($profile['piData']['pi_number'])) {
            $history = LISUN_Chat_Context::for_order($history, $profile['piData']);
        }

        // Log attachments
        if (!empty($documents)) {
            $doc_names = array_map(function($d) { return $d['filename'] ?? 'unknown'; }, $documents);
            error_log('[lisun online chat] Documents attached: ' . implode(', ', $doc_names));
        }

        // Merge only consecutive unanswered turns in the same WordPress timezone.
        $merged_query = $consult_type === 'after_sale' ? $query : LISUN_Chat_Preference::merge(
            $query, $history, current_time('mysql'), (int) get_option('lisun_online_message_buffer_ms', 8000)
        );
        $effective_query = $merged_query;
        $stage_result = null;
        if ($consult_type !== 'after_sale' && LISUN_Chat_Orchestrator::mode('pre_sale') !== 'legacy') {
            $context = LISUN_Chat_Context::turn($effective_query, $history, []);
            $context['request'] = mb_substr((string) ($profile['application'] ?? ''), 0, 1200);
            $context['has_attachment'] = !empty($documents) || !empty($images);
            // Greetings and acknowledgements can carry a real request
            // ("Hello, what is the power supply?"). Let the existing planner
            // read the whole latest message and decide the route instead of
            // short-circuiting on the opening word.
            $plan = LISUN_Chat_Orchestrator::decide('pre_sale', $context);
            if ($plan) $stage_result = ['route' => $plan['action']];
        }
        if (!$stage_result) {
            // ★ Run stage analysis BEFORE generating response
            // This determines: current stage, whether quota is exhausted, and what (if any)
            // question the AI should ask next. Prevents 过度追问 (excessive questioning).
            $stage_result = LISUN_Online_Chat_Stage_Analyzer::analyze($profile, $history);

            // Persist stage state back to profile so it survives across requests
            $profile_stage_changed = false;
            $new_stage = $stage_result['stage'];
            if ($new_stage !== (int) ($profile['conversationStage'] ?? 0)) {
                $profile['conversationStage'] = $new_stage;
                $profile_stage_changed = true;
            }
            // If we have a next question (not locked), increment questions_asked
            // (the count reflects questions already asked, so we pre-increment when
            // we're about to send a new question)
            if (!$stage_result['locked'] && !empty($stage_result['next_question'])) {
                $profile['stageQuestionsAsked'] = $stage_result['questions_asked'] + 1;
                $profile['conversationStage'] = $new_stage;
                $profile_stage_changed = true;
            } elseif ($profile_stage_changed) {
                $profile['stageQuestionsAsked'] = $stage_result['questions_asked'];
            }

            // Save pending questions (funnel queue — items still to ask this stage)
            if (!empty($stage_result['pending'])) {
                $profile['stagePendingQuestions'] = $stage_result['pending'];
                $profile_stage_changed = true;
            } elseif (empty($stage_result['pending']) && isset($profile['stagePendingQuestions']) && !empty($profile['stagePendingQuestions'])) {
                $profile['stagePendingQuestions'] = [];
                $profile_stage_changed = true;
            }

            if ($profile_stage_changed) {
                LISUN_Online_Chat_Session::save_profile($sid, $profile);
            }

        }

        $result = LISUN_Online_Chat_Engine::generate_response($effective_query, $history, $profile_ctx, $consult_type, $images, $documents, $profile, $stage_result);

        // After-sales: the reply the widget actually shows is several short bubbles.
        $bubbles = null;
        if ($consult_type === 'after_sale' && class_exists('LISUN_Online_Chat_After_Sale')) {
            $bubbles = !empty($result['messages']) && is_array($result['messages'])
                ? $result['messages']
                : LISUN_Online_Chat_After_Sale::text_to_messages($result['response']);
        }

        // Save AI response (with sources for admin review; bubbles for the emails)
        LISUN_Online_Chat_Session::add_message($sid, 'assistant', $result['response'], $result['sources'], $bubbles);

        // Touch session
        LISUN_Online_Chat_Session::touch_session($sid);

        $resp = [
            'quiet' => $choice !== '',
            'response' => $result['response'],
            'source'   => $result['source'],
            'sources'  => $result['sources'],
        ];
        if ($bubbles) $resp['messages'] = $bubbles;
        return new WP_REST_Response($resp, 200);
    }

    /* ── POST /lead ── */

    public static function handle_lead($request) {
        $sid    = LISUN_Online_Chat_Session::get_or_create_session_id('form');
        LISUN_Online_Chat_Session::capture_tracking_data($sid);
        $params = $request->get_json_params();

        // ── Detect payload format ──
        // Legacy: has firstName/lastName keys (FAB panel, old standalone form)
        // Dynamic: flat field_name keys from dynamic form rendering
        $is_legacy = isset($params['firstName']) || isset($params['lastName']);

        if ($is_legacy) {
            // ── Legacy path: direct named fields ──
            $last_name    = sanitize_text_field($params['lastName'] ?? '');
            $first_name   = sanitize_text_field($params['firstName'] ?? '');
            $company      = sanitize_text_field($params['company'] ?? '');
            $phone        = sanitize_text_field($params['phone'] ?? '');
            $email        = sanitize_email($params['email'] ?? '');
            $message      = sanitize_textarea_field($params['message'] ?? '');
            $consult_type = sanitize_text_field($params['consultType'] ?? 'pre_sale');

            if (empty($email) || empty($last_name) || empty($first_name) || empty($company) || empty($phone)) {
                return new WP_REST_Response(['error' => 'All fields are required.'], 400);
            }

            $full_name = trim("{$first_name} {$last_name}");
        } else {
            // ── Dynamic path: flat field names → WPForms-like extraction ──
            // Build WPForms-style fields array for extract_profile_from_fields()
            $wpforms_fields = [];
            foreach ($params as $key => $value) {
                if (in_array($key, ['captcha', 'captcha_key', 'consultType'], true)) continue;
                if (!is_string($value) || empty($value)) continue;
                $wpforms_fields[] = [
                    'name'  => sanitize_text_field($key),
                    'value' => sanitize_text_field($value),
                ];
            }

            $extracted = LISUN_Online_Chat_WPForms::extract_profile_from_fields($wpforms_fields);

            // Build from extracted + direct fields
            $first_name   = sanitize_text_field($params['first_name'] ?? '');
            $last_name    = sanitize_text_field($params['last_name'] ?? $params['family_name'] ?? '');
            $company      = sanitize_text_field($params['company'] ?? ($extracted['company'] ?? ''));
            $phone        = sanitize_text_field($params['phone'] ?? ($extracted['phone'] ?? ''));
            $email        = sanitize_email($params['email'] ?? ($extracted['email'] ?? ''));
            $message      = sanitize_textarea_field($params['message'] ?? ($extracted['application'] ?? ''));
            $consult_type = sanitize_text_field($params['consultType'] ?? 'pre_sale');

            // Build name from extracted or direct fields
            if (!empty($first_name) || !empty($last_name)) {
                $full_name = trim("{$first_name} {$last_name}");
            } else {
                $full_name = $extracted['name'] ?? '';
            }

            // Build company/phone/email from extracted if not directly provided
            if (empty($company) && !empty($extracted['company'])) $company = $extracted['company'];
            if (empty($phone) && !empty($extracted['phone'])) $phone = $extracted['phone'];
            if (empty($email) && !empty($extracted['email'])) $email = $extracted['email'];
            if (empty($message) && !empty($extracted['application'])) $message = $extracted['application'];

            // Validate minimum required fields
            if (empty($email) && empty($full_name) && empty($company)) {
                return new WP_REST_Response(['error' => 'Please fill in all required fields.'], 400);
            }
        }

        // ── Phone validation (libphonenumber) ──
        if (!empty($phone)) {
            // Extract country ISO from params, profile, or infer from phone dialing code
            $country_iso = '';
            if (!empty($params['country_iso'])) {
                $country_iso = strtoupper(trim($params['country_iso']));
            } elseif (!empty($params['country'])) {
                // May be full name or ISO code
                $country_iso = strtoupper(trim($params['country']));
                if (strlen($country_iso) !== 2) {
                    $country_iso = self::dialing_code_to_iso($phone);
                }
            } else {
                $country_iso = self::dialing_code_to_iso($phone);
            }
            if (empty($country_iso) || strlen($country_iso) !== 2) {
                $country_iso = 'CN'; // default fallback
            }

            $phone_result = LISUN_Online_Chat_Validator::validate_phone($phone, $country_iso);
            if (!$phone_result['valid']) {
                error_log('[lisun online chat] Phone validation failed: ' . $phone . ' (ISO: ' . $country_iso . ') — ' . $phone_result['error']);
                return new WP_REST_Response(['error' => $phone_result['error']], 400);
            }
            // Use the E.164 formatted number going forward
            $phone = $phone_result['formatted'];
        }

        // ── Email validation (RFC 5322 + MX check) ──
        if (!empty($email)) {
            $email_result = LISUN_Online_Chat_Validator::validate_email($email, true);
            if (!$email_result['valid']) {
                error_log('[lisun online chat] Email validation failed: ' . $email . ' — ' . $email_result['error']);
                return new WP_REST_Response(['error' => $email_result['error']], 400);
            }
            $email = $email_result['sanitized'];
        }

        // Math captcha verification (only when captcha fields are present — standalone form)
        $captcha_key = sanitize_text_field($params['captcha_key'] ?? '');
        if ($captcha_key !== '') {
            $captcha_answer = sanitize_text_field($params['captcha'] ?? '');
            if (!LISUN_Lead_Form::verify_captcha($captcha_key, $captcha_answer)) {
                return new WP_REST_Response(['error' => 'Incorrect captcha answer. Please try again.'], 400);
            }
        }

        // Load or create profile
        $profile = LISUN_Online_Chat_Session::get_profile($sid) ?: [
            'name' => '', 'company' => '', 'email' => '', 'phone' => '',
            'country' => '', 'productInterest' => [], 'quantity' => '', 'application' => '',
            'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0,
        ];

        $profile['name']             = mb_substr($full_name, 0, 100);
        $profile['email']            = mb_substr(strtolower($email), 0, 150);
        $profile['company']          = mb_substr($company, 0, 150);
        $profile['phone']            = mb_substr($phone, 0, 50);
        $profile['consultationType'] = mb_substr($consult_type, 0, 20);
        if ($message) $profile['application'] = mb_substr($message, 0, 500);

        // Also save country + product if extracted
        if (!$is_legacy && isset($extracted)) {
            if (!empty($extracted['country'])) $profile['country'] = mb_substr($extracted['country'], 0, 60);
            if (!empty($extracted['productInterest'])) $profile['productInterest'] = $extracted['productInterest'];
        }

        // Spam check on lead form
        $spam_check = trim($full_name . ' ' . $company . ' ' . $message);
        if (self::is_spam($spam_check)) {
            error_log('[lisun online chat] Spam lead blocked for session ' . $sid . ': ' . mb_substr($spam_check, 0, 120));
            return new WP_REST_Response([
                'ok'       => true,
                'response' => "Thanks for getting in touch.",
            ], 200);
        }

        // Track abandoned → converted
        $was_abandoned = ($profile['leadStatus'] ?? '') === 'abandoned';
        if ($was_abandoned) {
            wp_clear_scheduled_hook('lisun_abandoned_notify', [$sid]);
        }
        $profile['leadStatus'] = 'new';
        if ($was_abandoned) {
            $profile['wasAbandoned'] = true;
        }
        LISUN_Online_Chat_Session::save_profile($sid, $profile);

        if ($message) {
            [$choice] = LISUN_Chat_Preference::turn($message, $profile['chatPreference'] ?? '');
            if ($choice !== ($profile['chatPreference'] ?? '')) {
                if (!LISUN_Online_Chat_Session::set_chat_preference($sid, $choice, $profile['chatPreference'] ?? '')
                    || (LISUN_Online_Chat_Session::get_profile($sid)['chatPreference'] ?? null) !== $choice) {
                    return new WP_REST_Response(['ok' => false, 'response' => 'Please retry your request.'], 503);
                }
                $profile['chatPreference'] = $choice;
            }
        }
        LISUN_Lead_Attribution::record($sid, 'widget');

        // For pre-sale enquiries with a form message, /chat will generate the
        // FIRST assistant reply using RAG and the customer's actual request.
        // The frontend replays that message once after /lead; sending a canned
        // greeting here would pre-empt the LLM and ask generic questions.
        // Keep the existing fixed greeting for after-sales (PI first) and for
        // forms without a message (no automatic /chat call to answer them).
        if ($consult_type === 'pre_sale' && trim($message) !== '') {
                $display_name  = $first_name ?: ($full_name ?: 'valued customer');
            return new WP_REST_Response([
                'ok'       => true,
                'response' => "Thank you, {$display_name}! We’ve received your message.",
            ], 200);
        }

        // Add personalized AI greeting for after-sale and blank-message forms.
        $agent_name   = ($consult_type === 'after_sale')
            ? get_option('lisun_online_aftersale_agent_name', 'Jacky')
            : get_option('lisun_online_presale_agent_name', 'Sam');
        $agent_title  = ($consult_type === 'after_sale')
            ? get_option('lisun_online_aftersale_agent_title', 'Service Support Engineer')
            : get_option('lisun_online_presale_agent_title', 'Sales Supervisor');

        $greeting_name = $first_name ?: ($full_name ?: '');
        // Load greeting template from settings, with placeholder substitution
        $greeting_template = ($consult_type === 'after_sale')
            ? get_option('lisun_online_aftersale_greeting', "Hi {name}, this is {agent_name}, the {agent_title} here.")
            : get_option('lisun_online_presale_greeting', "Good day {name}, this is {agent_name}, the {agent_title} here.");
        $greeting = str_replace(
            ['{name}', '{agent_name}', '{agent_title}'],
            [$greeting_name, $agent_name, $agent_title],
            $greeting_template
        );

        $lead_messages = null;
        $lead_greeting = $greeting;
        if ($consult_type === 'after_sale' && class_exists('LISUN_Online_Chat_After_Sale')) {
            // Semi-fixed after-sale greeting: fixed intro + LLM line based on the
            // submitted form + PI request + the two PI-location pictures.
            $lead_messages = LISUN_Online_Chat_After_Sale::greeting_messages($profile);
            $lead_greeting = implode("\n\n", array_map(function ($m) { return $m['content']; }, $lead_messages));
            LISUN_Online_Chat_Session::add_message($sid, 'assistant', $lead_greeting, null, $lead_messages);
        } else {
            // The customer already told us what they need in the pre-chat form.
            // Reflect it back so the first message is not a blind "what are you
            // looking for?" that ignores their submission (live feedback 2026-12-03).
            if ($message && strlen($message) > 2) {
                $quoted = mb_strlen($message) > 120 ? mb_substr($message, 0, 120) . '…' : $message;
                $greeting .= " I can see your enquiry about \"{$quoted}\" — let me help you with that.";
            }
            LISUN_Online_Chat_Session::add_message($sid, 'assistant', $greeting);
        }

        // NOTE: user message is NOT added here. The frontend JS will
        // send it through the chat input after remount, triggering a
        // real AI response via /chat API.

        $display_email = $email ?: 'your email';
        $display_name  = $greeting_name ?: 'valued customer';
        $lead_resp = [
            'ok'       => true,
            'response' => "Thank you, {$display_name}! Your inquiry has been received. Our sales team will reach out to you at **{$display_email}** within 24 hours. Please keep an eye on your inbox!",
        ];
        if ($lead_messages) {
            $lead_resp['greeting'] = $lead_greeting;
            $lead_resp['messages'] = $lead_messages;
        }
        return new WP_REST_Response($lead_resp, 200);
    }

    /* ── POST /lead/partial ── */

    /**
     * Auto-save partial form data when user fills pre-chat form but hasn't submitted yet.
     * Called on field blur with debounce from the frontend.
     */
    public static function handle_lead_partial($request) {
        $sid    = LISUN_Online_Chat_Session::get_or_create_session_id('form');
        LISUN_Online_Chat_Session::capture_tracking_data($sid);
        $params = $request->get_json_params();
        $fields = $params['fields'] ?? [];

        // Only save if at least one meaningful field has content
        $has_content = !empty(trim(($fields['firstName'] ?? '') . ($fields['lastName'] ?? '') . ($fields['email'] ?? '') . ($fields['company'] ?? '')));
        if (!$has_content) {
            return new WP_REST_Response(['ok' => true, 'saved' => false], 200);
        }

        // Load or create profile
        $profile = LISUN_Online_Chat_Session::get_profile($sid) ?: [
            'name' => '', 'company' => '', 'email' => '', 'phone' => '',
            'country' => '', 'productInterest' => [], 'quantity' => '', 'application' => '',
            'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0,
        ];

        // Only save if not already completed
        $current_status = $profile['leadStatus'] ?? ($profile['lead_status'] ?? '');
        if (in_array($current_status, ['emailed', 'contacted'])) {
            return new WP_REST_Response(['ok' => true, 'saved' => false], 200);
        }

        // Merge partial fields
        if (!empty($fields['firstName'])) $profile['firstName'] = mb_substr(sanitize_text_field($fields['firstName']), 0, 50);
        if (!empty($fields['lastName']))  $profile['lastName']  = mb_substr(sanitize_text_field($fields['lastName']), 0, 50);
        if (!empty($fields['company']))   $profile['company']   = mb_substr(sanitize_text_field($fields['company']), 0, 150);
        if (!empty($fields['phone']))     $profile['phone']     = mb_substr(sanitize_text_field($fields['phone']), 0, 50);
        if (!empty($fields['email']))     $profile['email']     = mb_substr(strtolower(sanitize_email($fields['email'])), 0, 150);
        if (!empty($fields['message']))   $profile['application'] = mb_substr(sanitize_textarea_field($fields['message']), 0, 500);

        $full_name = trim(($profile['firstName'] ?? '') . ' ' . ($profile['lastName'] ?? ''));
        if (!empty($full_name)) $profile['name'] = $full_name;

        // Mark as abandoned (unless already completed) and schedule notification
        $was_already_abandoned = ($current_status === 'abandoned');
        if ($current_status !== 'emailed') {
            $profile['leadStatus'] = 'abandoned';
        }

        // Schedule abandoned notification on FIRST abandon (not every keystroke)
        if (!$was_already_abandoned && $profile['leadStatus'] === 'abandoned') {
            $delay_min = (int) get_option('lisun_online_abandoned_delay', 30);
            if ($delay_min > 0) {
                $profile['abandonedAt'] = time();
                if (!wp_next_scheduled('lisun_abandoned_notify', [$sid])) {
                    wp_schedule_single_event(time() + ($delay_min * 60), 'lisun_abandoned_notify', [$sid]);
                }
            }
        }

        LISUN_Online_Chat_Session::save_profile($sid, $profile);

        return new WP_REST_Response(['ok' => true, 'saved' => true], 200);
    }

    /**
     * Send abandoned lead notification via cron.
     * Only sends if the lead is still abandoned (wasn't converted before the cron fired).
     *
     * @param string $sid  Session ID
     */
    public static function send_abandoned_notification($sid) {
        $profile = LISUN_Online_Chat_Session::get_profile($sid);
        if (!$profile) return;

        if (in_array($profile['chatPreference'] ?? '', ['no_followup', 'no_quote'], true)) return;
        // Only send if still abandoned (user hasn't come back and submitted)
        $current_status = $profile['leadStatus'] ?? ($profile['lead_status'] ?? '');
        if ($current_status !== 'abandoned') {
            error_log('[lisun online chat] Abandoned notify skipped: lead ' . $sid . ' is now ' . $current_status);
            return;
        }

        // Don't send if already notified
        if (!empty($profile['abandonedNotified'])) {
            return;
        }

        // Need at least email or phone to be actionable
        $name  = $profile['name'] ?? '';
        $email = $profile['email'] ?? '';
        $phone = $profile['phone'] ?? '';
        if (empty($email) && empty($phone)) {
            error_log('[lisun online chat] Abandoned notify skipped: no email or phone for ' . $sid);
            return;
        }

        $to = get_option('lisun_online_email_recipient_to', '');
        if (empty($to)) return;

        $from_name  = get_option('lisun_online_email_sender_name', 'lisun online bot');
        $from_email = get_option('lisun_online_email_sender_email', '');
        if (empty($from_email)) return;

        // Build a simple abandoned lead notification
        $company = $profile['company'] ?? '';
        $phone   = $profile['phone'] ?? '';
        $app     = $profile['application'] ?? '';
        $country = $profile['country'] ?? '';
        $delay   = (int) get_option('lisun_online_abandoned_delay', 30);

        $subject = "[lisun online chat] Abandoned Lead - {$name}";

        $body = "<h2>Abandoned Form Notification</h2>";
        $body .= "<p>A visitor started filling the pre-chat form but <strong>left without submitting</strong> ({$delay}+ minutes ago).</p>";
        $body .= "<table style='border-collapse:collapse;width:100%;'>";
        if ($name)    $body .= "<tr><td style='padding:6px;font-weight:bold;'>Name</td><td>{$name}</td></tr>";
        if ($email)   $body .= "<tr><td style='padding:6px;font-weight:bold;'>Email</td><td>{$email}</td></tr>";
        if ($company) $body .= "<tr><td style='padding:6px;font-weight:bold;'>Company</td><td>{$company}</td></tr>";
        if ($phone)   $body .= "<tr><td style='padding:6px;font-weight:bold;'>Phone</td><td>{$phone}</td></tr>";
        if ($country) $body .= "<tr><td style='padding:6px;font-weight:bold;'>Country</td><td>{$country}</td></tr>";
        if ($app)     $body .= "<tr><td style='padding:6px;font-weight:bold;'>Message</td><td>{$app}</td></tr>";
        $body .= "</table>";

        // Customer Journey section (abandoned — shows page visits + "widget abandoned" final label)
        $tracking_html = LISUN_Online_Chat_Email::build_tracking_html($profile, true);
        if (!empty($tracking_html)) {
            $body .= $tracking_html;
        }

        $body .= "<p style='margin-top:16px;font-size:12px;color:#888;'>Session: {$sid} | Delayed: {$delay} min</p>";

        // Send via SMTP or fallback to wp_mail
        $headers = ["Content-Type: text/html; charset=UTF-8", "From: {$from_name} <{$from_email}>"];
        $sent = wp_mail($to, $subject, $body, $headers);

        // Mark as notified so we don't resend
        $profile['abandonedNotified'] = true;
        $profile['abandonedNotifiedAt'] = time();
        LISUN_Online_Chat_Session::save_profile($sid, $profile);

        if ($sent) {
            error_log('[lisun online chat] Abandoned lead notification sent for ' . $sid . ' to ' . $to);
        } else {
            error_log('[lisun online chat] Abandoned lead notification FAILED for ' . $sid);
        }
    }

    /* ── POST /chat/close ── */

    /** Record a client-rendered assistant text so admin + emails include it. */
    public static function handle_transcript_note($request) {
        $sid = LISUN_Online_Chat_Session::get_or_create_session_id('chat');
        $params = $request->get_json_params();
        $kind = sanitize_key((string) ($params['kind'] ?? ''));
        $content = trim(wp_strip_all_tags((string) ($params['content'] ?? '')));
        if ($content === '' || mb_strlen($content) > 4000 || !in_array($kind, ['nudge', 'close', 'fallback'], true)) {
            return new WP_REST_Response(['ok' => false], 400);
        }
        self::record_visible_message($sid, $content);
        return new WP_REST_Response(['ok' => true], 200);
    }

    /** Add an assistant message unless it is already the last stored message. */
    private static function record_visible_message($sid, $content) {
        $content = trim((string) $content);
        if ($sid === '' || $content === '') return false;
        $messages = LISUN_Online_Chat_Session::get_messages($sid);
        $last = (is_array($messages) && $messages) ? end($messages) : null;
        if ($last && ($last['role'] ?? '') === 'assistant' && trim((string) ($last['content'] ?? '')) === $content) {
            return false;
        }
        LISUN_Online_Chat_Session::add_message($sid, 'assistant', $content);
        return true;
    }

    private static function close_text_for($consult_type) {
        return LISUN_Chat_Reply::message($consult_type === 'after_sale' ? 'widget_close_msg_aftersale' : 'widget_close_msg');
    }

    public static function handle_close($request) {
        $sid = LISUN_Online_Chat_Session::get_or_create_session_id('chat');
        LISUN_Online_Chat_Session::capture_tracking_data($sid);
        $params = $request->get_json_params();

        $profile  = LISUN_Online_Chat_Session::get_profile($sid);
        $messages = LISUN_Online_Chat_Session::get_messages($sid);
        $msg_count = LISUN_Online_Chat_Session::get_message_count($sid);

        if (in_array($profile['chatPreference'] ?? '', ['no_followup', 'no_quote'], true)) {
            return new WP_REST_Response(['response' => 'Thanks for getting in touch.', 'quiet' => true, 'sent' => false], 200);
        }

        // Dedupe on the last customer message id (not total msg count): an AI
        // reply added after a sent notification must not look like new content.
        $last_user_id = 0;
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'user') $last_user_id = max($last_user_id, (int) ($m['id'] ?? 0));
        }

        // Store consultation type from request if provided
        $consult_type = sanitize_text_field($params['consultType'] ?? '');
        if ($consult_type && $profile) {
            $profile['consultationType'] = $consult_type;
            LISUN_Online_Chat_Session::save_profile($sid, $profile);
        }
        $close_ctype = $consult_type !== '' ? $consult_type : (string) ($profile['consultationType'] ?? '');
        $close_msg = self::close_text_for($close_ctype);
        $dup_close_msg = 'Thanks for getting in touch.';
        if (empty($profile['email']) && empty($profile['phone'])) $close_msg = $dup_close_msg;

        // Guard against empty submissions: if the visitor never actually chatted
        // (no user message) AND left no contact info, there is nothing to notify.
        // This also makes the page-unload auto-close (beforeunload) safe to fire
        // without spamming the sales inbox with blank leads.
        $has_user_msg = false;
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'user') { $has_user_msg = true; break; }
        }
        $has_contact = !empty($profile['email']) || !empty($profile['name']) || !empty($profile['phone']);
        if (!$has_user_msg && !$has_contact) {
            self::record_visible_message($sid, $close_msg);
            return new WP_REST_Response([
                'ok'       => true,
                'response' => $close_msg,
            ], 200);
        }

        // Duplicate prevention — only when a notification was actually sent.
        // Prefer the last customer message id: an assistant reply added after
        // the notification would otherwise make msg_count look like new content.
        if ($profile && !empty($profile['emailSent'])) {
            $processed_last_user = (int) ($profile['emailLastUserMsgId'] ?? 0);
            $dup = $processed_last_user > 0
                ? ($last_user_id <= $processed_last_user)
                : ($msg_count <= ($profile['emailMsgCount'] ?? 0));
            if ($dup) {
                // The internal notification is already handled, but a handoff
                // leaves the customer recap unsent (it only sends the internal
                // mail). Don't skip the recap just because dedupe matched.
                self::record_visible_message($sid, $dup_close_msg);
                $messages = LISUN_Online_Chat_Session::get_messages($sid);
                if (!empty($profile['email']) && empty($profile['customerEmailSent'])) {
                    self::defer_customer_recap($sid, $profile, $messages);
                }
                return new WP_REST_Response([
                    'ok'       => true,
                    'response' => $dup_close_msg,
                ], 200);
            }
        }

        // The close message is shown in the widget too — store it and include it
        // in the transcripts sent by the shutdown email worker.
        self::record_visible_message($sid, $close_msg);
        $messages = LISUN_Online_Chat_Session::get_messages($sid);
        $msg_count = LISUN_Online_Chat_Session::get_message_count($sid);

        // Update tracking immediately (prevent resend)
        if ($profile) {
            $profile['emailMsgCount'] = $msg_count;
            LISUN_Online_Chat_Session::save_profile($sid, $profile);
        }

        // Defer email to after the HTTP response is sent to the client.
        // fastcgi_finish_request() flushes the response immediately, then the
        // shutdown callback runs with the connection already closed — the user
        // sees the close message instantly regardless of SMTP speed.
        add_action('shutdown', function() use ($sid, $profile, $messages, $msg_count, $last_user_id) {
            // Flush response to client now, before slow SMTP
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            // Fallback: force-flush output buffers
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            if (!function_exists('fastcgi_finish_request') && function_exists('flush')) {
                flush();
            }

            // Extract real requirements from conversation using LLM
            // (replaces raw message → application mapping which gave "hi" as requirement)
            if (empty($profile['application']) || strlen($profile['application'] ?? '') < 10) {
                $extracted_app = LISUN_Online_Chat_Email::extract_requirements_llm($profile, $messages);
                if (!empty($extracted_app)) {
                    $profile['application'] = $extracted_app;
                    LISUN_Online_Chat_Session::save_profile($sid, $profile);
                }
            }

            $sent = LISUN_Online_Chat_Email::send_lead_notification($sid, $profile, $messages);
            if ($profile) {
                if ($sent) {
                    $profile['emailSent']  = true;
                    $profile['emailSentAt'] = round(microtime(true) * 1000);
                    $profile['emailLastUserMsgId'] = $last_user_id;
                }
                LISUN_Online_Chat_Session::save_profile($sid, $profile);
            }
            if ($sent && class_exists('LISUN_Online_Chat_After_Sale')) {
                // Close delivery succeeded for a handoff_pending case: promote it,
                // otherwise the background retry worker would send it again.
                LISUN_Online_Chat_After_Sale::mark_handoff_delivered($sid);
            }
            if (!$sent) {
                error_log('[lisun online chat] Lead email FAILED for session ' . $sid);
            }

            // Send conversation recap to customer
            if (!empty($profile['email'])) {
                $cust_sent = LISUN_Online_Chat_Email::send_customer_recap($sid, $profile, $messages);
                if ($cust_sent) {
                    $profile['customerEmailSent']   = true;
                    $profile['customerEmailSentAt'] = round(microtime(true) * 1000);
                } else {
                    $profile['customerEmailSent']   = false;
                    $profile['customerEmailError']  = 'SMTP send failed';
                }
                LISUN_Online_Chat_Session::save_profile($sid, $profile);
            }
        });

        return new WP_REST_Response([
            'ok'       => true,
            'response' => $close_msg,
        ], 200);
    }

    /** After a deduped close: still deliver an unsent customer recap (shutdown, after response flush). */
    public static function defer_customer_recap($sid, $profile, $messages) {
        add_action('shutdown', function() use ($sid, $profile, $messages) {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            if (!function_exists('fastcgi_finish_request') && function_exists('flush')) {
                flush();
            }
            $cust_sent = LISUN_Online_Chat_Email::send_customer_recap($sid, $profile, $messages);
            if ($cust_sent) {
                $profile['customerEmailSent']   = true;
                $profile['customerEmailSentAt'] = round(microtime(true) * 1000);
            } else {
                $profile['customerEmailSent']  = false;
                $profile['customerEmailError'] = 'SMTP send failed';
            }
            LISUN_Online_Chat_Session::save_profile($sid, $profile);
        });
    }

    /* ── GET /health ── */

    public static function handle_health($request) {
        return new WP_REST_Response([
            'status'   => 'ok',
            'products' => LISUN_Online_Chat_Engine::get_product_count(),
            'wp'       => get_bloginfo('version'),
        ], 200);
    }

    /* ── GET /geo ── */

    public static function handle_geo($request) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwarded = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($forwarded[0]);
        }

        // Primary: ipapi.co (different DB than Cloudflare)
        $cc = self::ipapi_co_lookup($ip);

        // Fallback: ipgeolocation.io
        if (!$cc) {
            $cc = self::ipgeolocation_lookup($ip);
        }

        $resp = new WP_REST_Response(['country_code' => $cc], 200);
        $resp->header('Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0');
        $resp->header('Pragma', 'no-cache');
        $resp->header('Expires', '0');
        return $resp;
    }

    private static function ipapi_co_lookup($ip) {
        if ($ip === '127.0.0.1' || $ip === '::1') return null;

        $url = 'https://ipapi.co/' . urlencode($ip) . '/json/';
        $resp = wp_remote_get($url, ['timeout' => 5]);

        if (is_wp_error($resp)) return null;

        $code = wp_remote_retrieve_response_code($resp);
        if ($code !== 200) return null;

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body) || !empty($body['error'])) return null;

        $cc = strtoupper(trim($body['country_code'] ?? ''));
        return strlen($cc) === 2 ? $cc : null;
    }

    private static function ipgeolocation_lookup($ip) {
        if ($ip === '127.0.0.1' || $ip === '::1') return null;

        $api_key = get_option('lisun_online_geo_api_key', '');
        if (empty($api_key)) return null;

        $url = add_query_arg([
            'apiKey' => $api_key,
            'ip'     => $ip,
        ], 'https://api.ipgeolocation.io/ipgeo');

        $resp = wp_remote_get($url, ['timeout' => 6]);

        if (is_wp_error($resp)) return null;

        $code = wp_remote_retrieve_response_code($resp);
        if ($code !== 200) return null;

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body) || !empty($body['message'])) return null;

        $cc = strtoupper(trim($body['country_code2'] ?? ''));
        return strlen($cc) === 2 ? $cc : null;
    }

    /* ── GET /country ── */

    public static function handle_country($request) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwarded = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($forwarded[0]);
        }

        $cache_key = 'lisun_country_' . md5($ip);
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return new WP_REST_Response(['country_code' => $cached], 200);
        }

        $geo = LISUN_Online_Chat_Session::lookup_geo($ip);
        $country_code = $geo['countryCode'] ?? null;

        // Cache for 1 hour per IP
        set_transient($cache_key, $country_code, HOUR_IN_SECONDS);

        return new WP_REST_Response(['country_code' => $country_code], 200);
    }

    /* ── Rate Limiting ── */

    /**
     * Check if a session has exceeded the rate limit.
     *
     * @param string $session_id
     * @return bool True if rate limited
     */
    private static function is_rate_limited($session_id) {
        $key = 'lisun_rate_' . $session_id;
        $count = (int) get_transient($key);

        if ($count >= 10) {
            return true;
        }

        if ($count === 0) {
            set_transient($key, 1, 60);
        } else {
            set_transient($key, $count + 1, 60);
        }

        return false;
    }

    /* ── GET /session/restore ── */

    public static function handle_session_restore($request) {
        $sid = LISUN_Online_Chat_Session::get_or_create_session_id();
        $state = LISUN_Online_Chat_Session::get_session_state($sid);

        return new WP_REST_Response($state, 200);
    }

    /* ── POST /messages/read ── */

    public static function handle_messages_read($request) {
        $sid = LISUN_Online_Chat_Session::get_or_create_session_id();
        LISUN_Online_Chat_Session::mark_as_read($sid);

        return new WP_REST_Response(['ok' => true], 200);
    }

    /* ── Email Open Tracking ── */

    /**
     * GET /wp-json/lisun/v1/email/open?sid=xxx
     *
     * Tracking pixel endpoint. Returns a 1×1 transparent GIF and logs
     * the open event so the admin can see whether the customer opened
     * the conversation recap email.
     */
    public static function handle_email_open($request) {
        $sid = sanitize_text_field($request->get_param('sid') ?? '');
        if (empty($sid)) {
            return self::pixel_response();
        }

        $profile = LISUN_Online_Chat_Session::get_profile($sid);
        if ($profile) {
            // Only log first open
            if (empty($profile['customerEmailOpened'])) {
                $profile['customerEmailOpened']   = true;
                $profile['customerEmailOpenedAt'] = round(microtime(true) * 1000);
                LISUN_Online_Chat_Session::save_profile($sid, $profile);
                error_log("[lisun online chat] Customer email opened for session {$sid}");
            }
            // Track total opens for debugging
            $profile['customerEmailOpenCount'] = ($profile['customerEmailOpenCount'] ?? 0) + 1;
            LISUN_Online_Chat_Session::save_profile($sid, $profile);
        }

        return self::pixel_response();
    }

    /**
     * Return a 1×1 transparent GIF with cache-prevention headers.
     */
    private static function pixel_response() {
        // 1×1 transparent GIF (base64)
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');

        $response = new WP_REST_Response($gif, 200);
        $response->header('Content-Type', 'image/gif');
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $response->header('Pragma', 'no-cache');
        $response->header('Expires', 'Thu, 01 Jan 1970 00:00:00 GMT');
        return $response;
    }

    /* ── Spam Filter ── */

    /**
     * Language-agnostic scoring spam detector.
     *
     * Real customers describe needs, ask product questions, or share contact info.
     * Spammers promote external URLs, gambling, adult sites, or SEO services.
     *
     * IMPORTANT: contact info alone (email/phone/messenger) is NOT spam —
     * this plugin is designed to collect leads. We only flag it when paired
     * with external URLs or promotional/gambling/adult keywords.
     *
     * @param string $text
     * @return bool True if message looks like spam
     */
    private static function is_spam($text) {
        // Allow our own uploaded image URLs (don't flag as spam)
        $text = preg_replace('/\(https?:\/\/[^)]*lisun-chat[^)]*\)/', '[IMAGE]', $text);
        $text = preg_replace('/https?:\/\/[^\s]*lisun-chat[^\s]*/', '[IMAGE]', $text);
        $score = 0;

        // ── 1. External URL detection ──
        $has_url        = false;
        $has_own_domain = false;

        if (preg_match_all('/https?:\/\/[^\s]+/i', $text, $urls)) {
            $has_url = true;
            foreach ($urls[0] as $u) {
                if (preg_match('/lisungroup\.com|lisun\.cn/i', $u)) {
                    $has_own_domain = true;
                }
            }
        }

        // Strip emails first so "user@qq.com" is not mistaken for a promotional URL.
        $text_no_email = preg_replace(
            '/\b[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}\b/i',
            '[EMAIL]',
            $text
        );
        if (preg_match_all('/\b([a-z0-9][a-z0-9-]*\.(?:com|cn|net|org|xyz|top|vip|shop|site|online|tk|ml|ga|cf|info|biz|cc|ru|su|рф|ua|by|kz))\b/iu', $text_no_email, $m)) {
            $has_url = true;
            foreach ($m[1] as $d) {
                if (preg_match('/lisungroup\.com|lisun\.cn/i', $d)) {
                    $has_own_domain = true;
                }
            }
        }

        if ($has_url && !$has_own_domain) {
            $score += 4;
            if (preg_match('/\.(xyz|top|vip|shop|site|online|tk|ml|ga|cf|ru|su)\b/iu', $text)) {
                $score += 2;
            }
        }

        // ── 2. Thin content + URL = classic spam ──
        $stripped   = preg_replace('/https?:\/\/[^\s]+/i', '', $text);
        $stripped   = preg_replace('/\b[a-z0-9][a-z0-9-]*\.[a-z]{2,}\b/iu', '', $stripped);
        $meaningful = mb_strlen(trim($stripped, " \t\n\r\0\x0B,;:!！?？。.、· \n\r"));

        if ($has_url && !$has_own_domain && $meaningful < 20) {
            $score += 3;
        }

        // ── 3. Gambling / adult / crypto / SEO / scam keywords ──
        // These are never legitimate for a test-instrument inquiry.
        $spam_patterns = [
            // English: gambling / adult / crypto
            '/\b(free\s*(bonus|money|spin|offer|casino|bet|porn|sex))\b/iu',
            '/\b(crypto|bitcoin|btc|ethereum|usdt|forex|trading\s*signal)\b/iu',
            '/\b(cheap\s*cialis|cheap\s*viagra|buy\s*cialis)\b/iu',
            // English: SEO / backlink / "visit my site"
            '/\b(seo\s*(service|expert|agency|backlink)|backlink|guest\s*post)\b/iu',
            '/\b(click\s*here\s*(for|to|and)\s*(visit|check|see|get))\b/iu',
            // English: fake income / scams
            '/\b(earn\s*(money|cash|extra|from\s*home)|work\s*from\s*home|make\s*money\s*(online|fast))\b/iu',
            '/\b(buy\s*(now|cheap|discount)|limited\s*offer|best\s*price)\b/iu',
            // Russian
            '/\b(казино|ставки|лотерея|порно|секс|бонус)\b/iu',
            '/\b(заработок|заработать\s*онлайн|работа\s*на\s*дому)\b/iu',
            '/\b(посмотрите\s*сайт|заходите\s*на|рекомендую\s*сайт)\b/iu',
            // Chinese
            '/\b(彩票|赌博|赌场|博彩|六合彩|时时彩|成人|色情|裸聊|约炮)\b/iu',
            '/\b(兼职|日赚|日结|代理|代开|刷单)\b/iu',
            // Arabic
            '/\b(كازينو|مراهنة|يانصيب|قمار)\b/iu',
        ];
        foreach ($spam_patterns as $pattern) {
            if (preg_match($pattern, $text)) {
                $score += 3;
                break;
            }
        }

        // ── 4. External URL + contact-info bait ──
        // Email / phone / messenger alone = normal lead (do NOT score).
        // But external URL + contact info in the same message = spam funnel.
        if ($has_url && !$has_own_domain) {
            $has_contact = preg_match('/@[a-z0-9.-]+\.[a-z]{2,}\b/i', $text)
                        || preg_match('/\+?\d{7,15}/', $text)
                        || preg_match('/\b(whatsapp|telegram|wechat|viber|skype|line)\b/iu', $text);
            if ($has_contact) {
                $score += 2;
            }
        }

        return $score >= 5;
    }

    /**
     * Extract 2-letter ISO country code from a phone number's dialing code prefix.
     * Maps common dialing codes to ISO codes. Used as fallback when country data
     * isn't explicitly provided alongside the phone number.
     *
     * @param string $phone Phone number potentially prefixed with +XX.
     * @return string ISO 3166-1 alpha-2 code, or empty string if not found.
     */
    private static function dialing_code_to_iso($phone) {
        $phone = trim((string) $phone);
        // Extract dialing code: match +XX, +XXX, or +X (e.g. +86, +1, +880, +7)
        if (!preg_match('/^\+(\d{1,4})\b/', $phone, $m)) {
            return '';
        }
        $code = $m[1];

        // Most common dialing codes → ISO mapping
        static $map = null;
        if ($map === null) {
            $map = [
                '1'   => 'US',   // US/Canada (default to US)
                '7'   => 'RU',   // Russia/Kazakhstan
                '20'  => 'EG',   // Egypt
                '27'  => 'ZA',   // South Africa
                '30'  => 'GR',   // Greece
                '31'  => 'NL',   // Netherlands
                '32'  => 'BE',   // Belgium
                '33'  => 'FR',   // France
                '34'  => 'ES',   // Spain
                '36'  => 'HU',   // Hungary
                '39'  => 'IT',   // Italy
                '40'  => 'RO',   // Romania
                '41'  => 'CH',   // Switzerland
                '43'  => 'AT',   // Austria
                '44'  => 'GB',   // United Kingdom
                '45'  => 'DK',   // Denmark
                '46'  => 'SE',   // Sweden
                '47'  => 'NO',   // Norway
                '48'  => 'PL',   // Poland
                '49'  => 'DE',   // Germany
                '51'  => 'PE',   // Peru
                '52'  => 'MX',   // Mexico
                '53'  => 'CU',   // Cuba
                '54'  => 'AR',   // Argentina
                '55'  => 'BR',   // Brazil
                '56'  => 'CL',   // Chile
                '57'  => 'CO',   // Colombia
                '58'  => 'VE',   // Venezuela
                '60'  => 'MY',   // Malaysia
                '61'  => 'AU',   // Australia
                '62'  => 'ID',   // Indonesia
                '63'  => 'PH',   // Philippines
                '64'  => 'NZ',   // New Zealand
                '65'  => 'SG',   // Singapore
                '66'  => 'TH',   // Thailand
                '81'  => 'JP',   // Japan
                '82'  => 'KR',   // South Korea
                '84'  => 'VN',   // Vietnam
                '86'  => 'CN',   // China
                '90'  => 'TR',   // Turkey
                '91'  => 'IN',   // India
                '92'  => 'PK',   // Pakistan
                '93'  => 'AF',   // Afghanistan
                '94'  => 'LK',   // Sri Lanka
                '95'  => 'MM',   // Myanmar
                '98'  => 'IR',   // Iran
                '212' => 'MA',   // Morocco
                '213' => 'DZ',   // Algeria
                '216' => 'TN',   // Tunisia
                '218' => 'LY',   // Libya
                '220' => 'GM',   // Gambia
                '221' => 'SN',   // Senegal
                '222' => 'MR',   // Mauritania
                '223' => 'ML',   // Mali
                '224' => 'GN',   // Guinea
                '225' => 'CI',   // Côte d'Ivoire
                '226' => 'BF',   // Burkina Faso
                '227' => 'NE',   // Niger
                '228' => 'TG',   // Togo
                '229' => 'BJ',   // Benin
                '230' => 'MU',   // Mauritius
                '231' => 'LR',   // Liberia
                '232' => 'SL',   // Sierra Leone
                '233' => 'GH',   // Ghana
                '234' => 'NG',   // Nigeria
                '235' => 'TD',   // Chad
                '236' => 'CF',   // Central African Republic
                '237' => 'CM',   // Cameroon
                '238' => 'CV',   // Cape Verde
                '239' => 'ST',   // São Tomé and Príncipe
                '240' => 'GQ',   // Equatorial Guinea
                '241' => 'GA',   // Gabon
                '242' => 'CG',   // Congo
                '243' => 'CD',   // DR Congo
                '244' => 'AO',   // Angola
                '245' => 'GW',   // Guinea-Bissau
                '246' => 'IO',   // British Indian Ocean Territory
                '247' => 'AC',   // Ascension Island
                '248' => 'SC',   // Seychelles
                '249' => 'SD',   // Sudan
                '250' => 'RW',   // Rwanda
                '251' => 'ET',   // Ethiopia
                '252' => 'SO',   // Somalia
                '253' => 'DJ',   // Djibouti
                '254' => 'KE',   // Kenya
                '255' => 'TZ',   // Tanzania
                '256' => 'UG',   // Uganda
                '257' => 'BI',   // Burundi
                '258' => 'MZ',   // Mozambique
                '260' => 'ZM',   // Zambia
                '261' => 'MG',   // Madagascar
                '262' => 'RE',   // Réunion
                '263' => 'ZW',   // Zimbabwe
                '264' => 'NA',   // Namibia
                '265' => 'MW',   // Malawi
                '266' => 'LS',   // Lesotho
                '267' => 'BW',   // Botswana
                '268' => 'SZ',   // Eswatini
                '269' => 'KM',   // Comoros
                '290' => 'SH',   // Saint Helena
                '291' => 'ER',   // Eritrea
                '297' => 'AW',   // Aruba
                '298' => 'FO',   // Faroe Islands
                '299' => 'GL',   // Greenland
                '350' => 'GI',   // Gibraltar
                '351' => 'PT',   // Portugal
                '352' => 'LU',   // Luxembourg
                '353' => 'IE',   // Ireland
                '354' => 'IS',   // Iceland
                '355' => 'AL',   // Albania
                '356' => 'MT',   // Malta
                '357' => 'CY',   // Cyprus
                '358' => 'FI',   // Finland
                '359' => 'BG',   // Bulgaria
                '370' => 'LT',   // Lithuania
                '371' => 'LV',   // Latvia
                '372' => 'EE',   // Estonia
                '373' => 'MD',   // Moldova
                '374' => 'AM',   // Armenia
                '375' => 'BY',   // Belarus
                '376' => 'AD',   // Andorra
                '377' => 'MC',   // Monaco
                '378' => 'SM',   // San Marino
                '379' => 'VA',   // Vatican City
                '380' => 'UA',   // Ukraine
                '381' => 'RS',   // Serbia
                '382' => 'ME',   // Montenegro
                '383' => 'XK',   // Kosovo
                '385' => 'HR',   // Croatia
                '386' => 'SI',   // Slovenia
                '387' => 'BA',   // Bosnia and Herzegovina
                '389' => 'MK',   // North Macedonia
                '420' => 'CZ',   // Czech Republic
                '421' => 'SK',   // Slovakia
                '423' => 'LI',   // Liechtenstein
                '500' => 'FK',   // Falkland Islands
                '501' => 'BZ',   // Belize
                '502' => 'GT',   // Guatemala
                '503' => 'SV',   // El Salvador
                '504' => 'HN',   // Honduras
                '505' => 'NI',   // Nicaragua
                '506' => 'CR',   // Costa Rica
                '507' => 'PA',   // Panama
                '509' => 'HT',   // Haiti
                '590' => 'GP',   // Guadeloupe
                '591' => 'BO',   // Bolivia
                '592' => 'GY',   // Guyana
                '593' => 'EC',   // Ecuador
                '594' => 'GF',   // French Guiana
                '595' => 'PY',   // Paraguay
                '596' => 'MQ',   // Martinique
                '597' => 'SR',   // Suriname
                '598' => 'UY',   // Uruguay
                '599' => 'CW',   // Curaçao
                '670' => 'TL',   // Timor-Leste
                '672' => 'NF',   // Norfolk Island
                '673' => 'BN',   // Brunei
                '674' => 'NR',   // Nauru
                '675' => 'PG',   // Papua New Guinea
                '676' => 'TO',   // Tonga
                '677' => 'SB',   // Solomon Islands
                '678' => 'VU',   // Vanuatu
                '679' => 'FJ',   // Fiji
                '680' => 'PW',   // Palau
                '681' => 'WF',   // Wallis and Futuna
                '682' => 'CK',   // Cook Islands
                '683' => 'NU',   // Niue
                '685' => 'WS',   // Samoa
                '686' => 'KI',   // Kiribati
                '687' => 'NC',   // New Caledonia
                '688' => 'TV',   // Tuvalu
                '689' => 'PF',   // French Polynesia
                '690' => 'TK',   // Tokelau
                '691' => 'FM',   // Micronesia
                '692' => 'MH',   // Marshall Islands
                '850' => 'KP',   // North Korea
                '852' => 'HK',   // Hong Kong
                '853' => 'MO',   // Macau
                '855' => 'KH',   // Cambodia
                '856' => 'LA',   // Laos
                '880' => 'BD',   // Bangladesh
                '886' => 'TW',   // Taiwan
                '960' => 'MV',   // Maldives
                '961' => 'LB',   // Lebanon
                '962' => 'JO',   // Jordan
                '963' => 'SY',   // Syria
                '964' => 'IQ',   // Iraq
                '965' => 'KW',   // Kuwait
                '966' => 'SA',   // Saudi Arabia
                '967' => 'YE',   // Yemen
                '968' => 'OM',   // Oman
                '970' => 'PS',   // Palestine
                '971' => 'AE',   // United Arab Emirates
                '972' => 'IL',   // Israel
                '973' => 'BH',   // Bahrain
                '974' => 'QA',   // Qatar
                '975' => 'BT',   // Bhutan
                '976' => 'MN',   // Mongolia
                '977' => 'NP',   // Nepal
                '992' => 'TJ',   // Tajikistan
                '993' => 'TM',   // Turkmenistan
                '994' => 'AZ',   // Azerbaijan
                '995' => 'GE',   // Georgia
                '996' => 'KG',   // Kyrgyzstan
                '998' => 'UZ',   // Uzbekistan
            ];
        }

        return $map[$code] ?? '';
    }
}
