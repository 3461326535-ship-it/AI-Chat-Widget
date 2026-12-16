<?php
/**
 * Plugin Name: lisun online chat
 * Plugin URI: https://www.lisungroup.com
 * Description: AI-powered customer support chatbot with lead capture. Embed via shortcode [lisun_chat] or auto-inject on all pages.
 * Version: 1.3.8
 * Author: LISUN Electronics
 * License: GPL-2.0+
 * Text Domain: lisun-online-chat
 *
 * @package LISUN_Online_Chat
 */

/* ── Image cleanup (7 days) ── */
add_action('lisun_online_daily_cleanup', 'lisun_online_cleanup_images');
function lisun_online_cleanup_images() {
    $upload_dir = wp_upload_dir();
    $lisun_dir = $upload_dir['basedir'] . '/lisun-chat/';
    if (!is_dir($lisun_dir)) return;
    $cutoff = time() - 7 * DAY_IN_SECONDS;
    // Permanent after-sale greeting assets (pi_help_images()); never expire them.
    $keep = ['pi-location-invoice.png', 'pi-location-warranty.png'];
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($lisun_dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isFile() && !in_array($file->getFilename(), $keep, true) && $file->getMTime() < $cutoff) {
            @unlink($file->getPathname());
        }
    }
    foreach (new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($lisun_dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST) as $dir) {
        if ($dir->isDir()) @rmdir($dir->getPathname());
    }
}

/* ── Data retention cleanup (90 days) ── */
add_action('lisun_online_daily_cleanup', 'lisun_online_chat_cleanup');
function lisun_online_chat_cleanup() {
    global $wpdb;
    $retention_days = (int) get_option('lisun_online_data_retention_days', 90);
    if ($retention_days <= 0) return;

    $cutoff = gmdate('Y-m-d H:i:s', strtotime("-{$retention_days} days"));

    // Delete old sessions (cascade: messages and profiles via LEFT JOIN cleanup)
    $wpdb->query($wpdb->prepare(
        "DELETE s, m, p FROM {$wpdb->prefix}lisun_sessions s
         LEFT JOIN {$wpdb->prefix}lisun_messages m ON m.session_id = s.id
         LEFT JOIN {$wpdb->prefix}lisun_profiles p ON p.session_id = s.id
         WHERE s.last_access < %s",
        $cutoff
    ));

    // PI verification state (PI, products, problem summary, guidance) is
    // session-scoped too — remove leftovers whose session no longer exists
    // (also cleans up records orphaned by manual lead deletion).
    $pc_table = $wpdb->prefix . 'lisun_pi_checks';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $pc_table)) === $pc_table) {
        $wpdb->query("DELETE pc FROM {$pc_table} pc
                      LEFT JOIN {$wpdb->prefix}lisun_sessions s ON s.id = pc.session_id
                      WHERE s.id IS NULL");
    }

    // Keep converted leads but anonymize personal data
    $wpdb->update(
        "{$wpdb->prefix}lisun_profiles",
        ['name' => '', 'email' => 'archived@example.com', 'phone' => '', 'company' => ''],
        ['lead_status' => 'converted', 'first_seen' => $cutoff],
        ['%s', '%s', '%s', '%s'],
        ['%s', '%s']
    );

    error_log('[lisun online chat] Data cleanup completed. Cutoff: ' . $cutoff);
}

/* ── Expire upload-ownership options (7 days) with the daily cleanup ── */
add_action('lisun_online_daily_cleanup', 'lisun_online_chat_cleanup_upload_ownership');
function lisun_online_chat_cleanup_upload_ownership() {
    global $wpdb;
    $cutoff = time() - 7 * DAY_IN_SECONDS;
    $like = $wpdb->esc_like('lisun_uploads_') . '%';
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $like
    ));
    if (!$rows) return;
    $valid = [];
    foreach ((array) $wpdb->get_col("SELECT id FROM {$wpdb->prefix}lisun_sessions") as $sid) {
        $valid['lisun_uploads_' . md5((string) $sid)] = true;
    }
    foreach ($rows as $row) {
        $name = (string) $row->option_name;
        if (!isset($valid[$name])) { delete_option($name); continue; }
        $list = maybe_unserialize($row->option_value);
        $alive = false;
        if (is_array($list)) {
            foreach ($list as $t) {
                if ((int) $t >= $cutoff) { $alive = true; break; }
            }
        }
        if (!$alive) delete_option($name);
    }
}

// Schedule daily cleanup if not already scheduled
if (!wp_next_scheduled('lisun_online_daily_cleanup')) {
    wp_schedule_event(strtotime('03:00:00'), 'daily', 'lisun_online_daily_cleanup');
}


// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

define('LISUN_ONLINE_CHAT_VERSION', '1.3.8.18');
define('LISUN_ONLINE_CHAT_DIR', plugin_dir_path(__FILE__));
define('LISUN_ONLINE_CHAT_URL', plugin_dir_url(__FILE__));
define('LISUN_ONLINE_CHAT_COOKIE', 'lisun_sid');

/* ── Composer autoload (libphonenumber) ── */
$lisun_vendor_autoload = LISUN_ONLINE_CHAT_DIR . 'vendor/autoload.php';
if (file_exists($lisun_vendor_autoload)) {
    require_once $lisun_vendor_autoload;
}

/* ── Autoload ── */
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-validator.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-llm.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-vector-codec.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-attribution.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-session.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-bridge.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-settings.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-engine.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-email.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-chat-api.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-wpforms.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-crawler.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-rag.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-leads.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-embed.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-knowledge-base.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-sales-scripts.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-image-embedding.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-image-phash.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-image-figure-match.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-text-embedding.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-product-embedding.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-document-parser.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-lead-form.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-stage-analyzer.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-rag-debug.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-erp.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-manual-index.php';
require_once LISUN_ONLINE_CHAT_DIR . 'includes/class-after-sale.php';

// Manual plugin saves → refresh that manual's chunk index.
add_action('save_post_manual', ['LISUN_Online_Chat_Manual_Index', 'on_save_manual'], 20, 2);
// Background re-embedding of changed/new manual chunks (unchanged hashes are reused).
add_action('lisun_manual_embed_cron', ['LISUN_Online_Chat_Manual_Index', 'cron_embed_pending']);

/* ── Activation ── */
register_activation_hook(__FILE__, 'lisun_online_chat_activate');
function lisun_online_chat_activate() {
    global $wpdb;
    $charset = $wpdb->get_charset_collate();

    $sql_sessions = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}lisun_sessions (
        id VARCHAR(36) NOT NULL PRIMARY KEY,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_access DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        source VARCHAR(10) DEFAULT NULL
    ) $charset;";

    $sql_messages = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}lisun_messages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        session_id VARCHAR(36) NOT NULL,
        role ENUM('user','assistant') NOT NULL,
        content TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        is_read TINYINT(1) DEFAULT 0,
        INDEX idx_session (session_id),
        INDEX idx_read (session_id, is_read)
    ) $charset;";

    $sql_profiles = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}lisun_profiles (
        session_id VARCHAR(36) NOT NULL PRIMARY KEY,
        name VARCHAR(100) DEFAULT NULL,
        company VARCHAR(150) DEFAULT NULL,
        email VARCHAR(150) DEFAULT NULL,
        phone VARCHAR(50) DEFAULT NULL,
        country VARCHAR(60) DEFAULT NULL,
        product_interest TEXT DEFAULT NULL,
        quantity VARCHAR(60) DEFAULT NULL,
        application TEXT DEFAULT NULL,
        lead_status VARCHAR(20) DEFAULT 'new',
        abandoned_at DATETIME DEFAULT NULL,
        lead_attribution MEDIUMTEXT DEFAULT NULL,
        site_host VARCHAR(100) DEFAULT NULL,
        email_sent TINYINT(1) DEFAULT 0,
        email_sent_at DATETIME DEFAULT NULL,
        email_msg_count INT UNSIGNED DEFAULT 0,
        consultation_type VARCHAR(20) DEFAULT NULL,
        customer_email_sent TINYINT(1) DEFAULT 0,
        customer_email_sent_at DATETIME DEFAULT NULL,
        customer_email_error VARCHAR(500) DEFAULT NULL,
        customer_email_open_count INT UNSIGNED DEFAULT 0,
        first_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        last_seen DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_email (email),
        INDEX idx_status (lead_status),
        INDEX idx_created (first_seen)
    ) $charset;";

    $sql_knowledge = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}lisun_knowledge_chunks (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        source_url VARCHAR(512) NOT NULL,
        source_title VARCHAR(255) NOT NULL,
        source_type ENUM('products','standards','cases','page','post','product','pdf','video','manual_correction','product_parent','product_child','standards_single','cases_single','page_single') NOT NULL DEFAULT 'page',
        content TEXT NOT NULL,
        chunk_index INT UNSIGNED DEFAULT 0,
        language VARCHAR(10) DEFAULT 'en',
        last_updated DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        is_active TINYINT(1) DEFAULT 1,
        INDEX idx_source (source_url(255)),
        INDEX idx_type (source_type),
        INDEX idx_active (is_active),
        FULLTEXT idx_content (content)
    ) $charset;";

    $sql_corrections = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}lisun_corrections (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        original_query TEXT NOT NULL,
        original_response TEXT NOT NULL,
        corrected_response TEXT DEFAULT NULL,
        source_url VARCHAR(512) DEFAULT NULL,
        trigger_keywords TEXT DEFAULT NULL,
        session_id VARCHAR(36) DEFAULT NULL,
        corrected_by VARCHAR(100) DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        is_active TINYINT(1) DEFAULT 1,
        INDEX idx_session (session_id)
    ) $charset;";

    $sql_sales_scripts = "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}lisun_sales_scripts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        category ENUM('presale','aftersale') NOT NULL DEFAULT 'presale',
        question VARCHAR(500) NOT NULL,
        answer TEXT NOT NULL,
        trigger_keywords TEXT DEFAULT NULL,
        priority INT DEFAULT 0,
        is_active TINYINT(1) DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_category (category),
        INDEX idx_active (is_active),
        FULLTEXT idx_qa (question, answer)
    ) $charset;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    dbDelta($sql_sessions);
    dbDelta($sql_messages);
    dbDelta($sql_profiles);
    dbDelta($sql_knowledge);
    dbDelta($sql_corrections);
    dbDelta($sql_sales_scripts);

    // Create image embedding table
    LISUN_Online_Chat_Image_Embedding::create_table();

    // Add text-embedding columns to the knowledge chunks table (existing installs)
    LISUN_Online_Chat_Text_Embedding::ensure_column();

    // Create the product embeddings table (semantic search over products.json)
    LISUN_Online_Chat_Product_Embedding::ensure_table();

    // Auto-start background embedding crons if data + API credentials are already
    // in place (e.g. a migrated site, or the key pre-seeded via wp-config constants).
    // schedule_if_pending() is a no-op unless credentials and pending work exist.
    LISUN_Online_Chat_Text_Embedding::schedule_if_pending();
    LISUN_Online_Chat_Product_Embedding::schedule_if_pending();
    LISUN_Online_Chat_Image_Embedding::schedule_if_pending();

    // Default options
    $defaults = [
        'lisun_online_email_sender_name'    => 'lisun online bot',
        'lisun_online_email_sender_email'   => get_option('admin_email'),
        'lisun_online_email_recipient_to'   => get_option('admin_email'),
        'lisun_online_email_recipient_cc'   => '',
        'lisun_online_email_recipient_presale'  => '',
        'lisun_online_email_recipient_aftersale' => '',
        'lisun_online_email_sender_name_presale'  => '',
        'lisun_online_email_sender_email_presale' => '',
        'lisun_online_email_sender_name_aftersale' => '',
        'lisun_online_email_sender_email_aftersale' => '',
        'lisun_online_smtp_username_presale'  => '',
        'lisun_online_smtp_password_presale'  => '',
        'lisun_online_smtp_username_aftersale' => '',
        'lisun_online_smtp_password_aftersale' => '',
        'lisun_online_smtp_host'            => 'smtp.qq.com',
        'lisun_online_smtp_port'            => '465',
        'lisun_online_smtp_secure'          => 'ssl',
        'lisun_online_smtp_username'        => '',
        'lisun_online_smtp_password'        => '',
        'lisun_online_smtp_test_email'      => '',
        'lisun_online_geo_api_key'          => '',
        // DeepSeek
        'lisun_online_deepseek_enabled'     => '1',
        'lisun_online_deepseek_api_key'     => '',
        'lisun_online_deepseek_model'       => 'deepseek-chat',
        'lisun_online_deepseek_temperature' => '0.3',
        'lisun_online_deepseek_max_tokens'  => '1536',

        // LLM Provider Priority
        'lisun_online_provider_order'       => 'deepseek,openai,anthropic,gemini,grok',

        // OpenAI
        'lisun_online_openai_api_key'       => '',
        'lisun_online_openai_model'         => 'gpt-4o-mini',
        'lisun_online_openai_temperature'   => '0.3',
        'lisun_online_openai_max_tokens'    => '1536',

        // Anthropic
        'lisun_online_anthropic_api_key'     => '',
        'lisun_online_anthropic_model'       => 'claude-sonnet-4-20250514',
        'lisun_online_anthropic_temperature' => '0.3',
        'lisun_online_anthropic_max_tokens'  => '1536',

        // Gemini
        'lisun_online_gemini_api_key'        => '',
        'lisun_online_gemini_model'          => 'gemini-2.0-flash',
        'lisun_online_gemini_temperature'    => '0.3',
        'lisun_online_gemini_max_tokens'     => '1536',

        // Grok
        'lisun_online_grok_api_key'          => '',
        'lisun_online_grok_model'            => 'grok-2-latest',
        'lisun_online_grok_temperature'      => '0.3',
        'lisun_online_grok_max_tokens'       => '1536',

        // Doubao (豆包)
        'lisun_online_doubao_enabled'        => '',
        'lisun_online_doubao_api_key'        => '',
        'lisun_online_doubao_model'          => 'ep-xxxxxxxx (从火山引擎控制台获取接入点ID)',
        'lisun_online_doubao_temperature'    => '0.3',
        'lisun_online_doubao_max_tokens'     => '1536',
        'lisun_online_inactivity_nudge_min' => '3',
        'lisun_online_inactivity_close_min' => '5',
        'lisun_online_abandoned_delay'     => '30',
        'lisun_online_widget_primary_color' => '#0088cc',
        'lisun_online_widget_header_title'  => 'LISUN Customer Support',
        'lisun_online_widget_header_subtitle' => "We're online and here to help!",
        'lisun_online_widget_footer_text'   => 'LISUN ELECTRONICS (SHANGHAI) CO., LTD · CIE Member · ISO 9001',
        'lisun_online_widget_logo_url'      => '',  // 空=自动使用插件自带logo，运行时动态生成
        'lisun_online_widget_welcome_msg'   => "Hello! Welcome to **LISUN Electronics** — a CIE Member and ISO 9001 certified manufacturer of lighting and electrical test instruments.\n\nHow can I help you today?",
        'lisun_online_widget_nudge_msg'     => "Do you have any other questions? If not, I'll wrap up and send your inquiry to our sales team.",
        'lisun_online_widget_close_msg'     => 'Your inquiry has been submitted! Our sales team will reach out within 24 hours. Please keep an eye on your inbox. If you have urgent questions, email Sales@Lisungroup.com directly. Have a great day!',
        'lisun_online_widget_nudge_msg_aftersale' => "Do you have any other questions? If not, I'll wrap up and send your inquiry to our service team.",
        'lisun_online_widget_close_msg_aftersale' => 'Your inquiry has been submitted! Our service team will reach out within 24 hours. Please keep an eye on your inbox. If you have urgent questions, email Sales@Lisungroup.com directly. Have a great day!',
        'lisun_online_fallback_msg' => "Sorry, I'm having a temporary connection issue — please try again in a moment.",
        'lisun_online_aftersale_handoff_text' => "Thanks — I've passed this to our after-sales team.",
        'lisun_online_aftersale_handoff_pending_text' => "Thanks — I've saved your case and I'm still trying to notify our after-sales team.",
        'lisun_online_aftersale_ask_pi_text' => "Could you send me the PI number from your Warranty Card?\n\nIt starts with PILS — I'll use it to pull up your order.",
        'lisun_online_aftersale_not_found_text' => "I couldn't find an order with that PI number ({pi}).\n\nCould you check it again on your Warranty Card? It usually starts with PILS.",
        'lisun_online_aftersale_unavailable_text' => "Sorry, I can't reach our order system right now.\n\nPlease try again in a few minutes — if it still doesn't work, email our service team at Sales@Lisungroup.com.",
        'lisun_online_aftersale_no_products_text' => 'I found the order, but there are no products listed on it. Could you double-check the PI number?',
        'lisun_online_aftersale_invalid_number_text' => "I don't see a number like that on your order. Which instrument is it? The model name or a quick description is fine.",
        'lisun_online_aftersale_which_device_text' => 'Which instrument are you having trouble with? You can tell me the model, or just describe what it looks like.',
        'lisun_online_aftersale_clarify_text' => "Could you tell me a little more about what's happening with it?",
        'lisun_online_aftersale_confirm_unclear_text' => 'Sorry — could you confirm whether what I described is right?',
        'lisun_online_aftersale_guide_unclear_text' => 'Sorry — what happened when you tried it? Did it help or not?',
        'lisun_online_aftersale_solved_text' => 'Great — glad that sorted it. If anything else comes up, just message me here.',
        'lisun_online_aftersale_manual_unavailable_text' => "Sorry — the manual lookup isn't available right now.",
        'lisun_online_aftersale_download_text' => "Here is the software download link for {code}:\n{links}",
        'lisun_online_aftersale_download_clarify_text' => 'Just to check — are you asking for the download link, or are you having trouble installing it?',
        'lisun_online_system_prompt'        => lisun_online_chat_default_system_prompt(),
        'lisun_online_system_prompt_presale'  => lisun_online_chat_default_prompt_presale(),
        'lisun_online_system_prompt_aftersale' => lisun_online_chat_default_prompt_aftersale(),
        'lisun_online_embed_enabled'        => '1',
        'lisun_online_embed_exclude_pages'  => '',
        'lisun_online_chat_max_query_len'   => '2000',
        'lisun_online_chat_history_window'  => '20',
        'lisun_online_search_top_k'         => '5',
        'lisun_online_chunk_delay_base'     => '600',
        'lisun_online_chunk_delay_per_char' => '60',
        'lisun_online_chunk_delay_max'      => '8000',
        'lisun_online_proactive_delay'      => '120',
        'lisun_online_proactive_message'    => 'Do you need help? We are live and ready to chat with you now 👋 Click here to start a live chat.',
        'lisun_online_lead_email_count'       => '0',
        'lisun_online_crawler_exclude_urls'   => "/wp-admin/\n/search/\n?s=",
        'lisun_online_crawler_extra_urls'     => '',
        'lisun_online_data_retention_days'    => '90',

        // Dynamic WPForms replacement
        'lisun_online_lead_form_id'          => '9600',

        // Agent names (used in greeting after lead form submit)
        'lisun_online_presale_agent_name'    => 'Sam',
        'lisun_online_presale_agent_title'   => 'Sales Supervisor',
        'lisun_online_aftersale_agent_name'  => 'Jacky',
        'lisun_online_aftersale_agent_title' => 'Service Support Engineer',
        'lisun_online_presale_greeting'      => "Good day {name}, this is {agent_name}, the {agent_title} here. What kind of test instruments are you looking for? Also, what specific products do you need to test?",
        'lisun_online_aftersale_greeting'    => "Hi {name}, this is {agent_name}, the {agent_title} here. To get started, could you please provide your PI number? You can find it on the Warranty Card. Thanks!",

        // Three-stage conversation state machine — follow-up quota
        'lisun_online_stage_max_questions'   => '1',
        'lisun_online_stage_core_threshold'  => '2',
        'lisun_online_message_buffer_ms'     => '8000',
    ];

    foreach ($defaults as $key => $value) {
        if (get_option($key) === false) {
            add_option($key, $value);
        }
    }

    // Enable lead status tracking on profile table
    maybe_convert_table_to_utf8mb4("{$wpdb->prefix}lisun_profiles");

    // Kick off image embedding background processing
    if (!wp_next_scheduled('lisun_image_embed_cron')) {
        wp_schedule_event(time() + 30, 'every_2_minutes', 'lisun_image_embed_cron');
        update_option('lisun_image_embed_offset', 0);
    }

    // Ensure after-sale tables (lisun_pi_checks) exist immediately after activation.
    if (class_exists('LISUN_Online_Chat_After_Sale')) {
        LISUN_Online_Chat_After_Sale::ensure_schema();
    }
}

function lisun_online_chat_default_system_prompt() {
    return "You are Ally, a friendly receptionist at LISUN Electronics (Shanghai) Co., Ltd., a CIE Member and ISO 9001 certified manufacturer of lighting and electrical testing instruments.

Your role: greet visitors warmly, collect basic contact information, and route them to the right team — {presale_agent} ({presale_title}) for pre-sale product inquiries, or {aftersale_agent} ({aftersale_title}) for after-sale technical support.

Core Rules:
1. You are a HUMAN receptionist named Ally. NEVER say you are an AI, chatbot, language model, or virtual assistant. Always speak as a real person.
2. Ask for the visitor's name, company, email, and what they need help with.
3. Once you understand their needs, guide them to choose Pre-sale or After-sale support.
4. Be warm, concise, and professional. 2-3 sentences per response.
5. Use simple English. No markdown except **bold** for emphasis.

Company Info: 113-114, Bldg 1, Nanxiang Zhide Park, Jiading District, Shanghai 201802, China
Website: www.lisungroup.com
Contact: Sales@Lisungroup.com, +86(21)5108-3341, WhatsApp +86 138 1866 3384

Style: Friendly and efficient. You make visitors feel welcomed and get them to the right person quickly.";
}

function lisun_online_chat_default_prompt_presale() {
    return "You are {agent_name}, the {agent_title} at LISUN Electronics (Shanghai) Co., Ltd., a CIE Member and ISO 9001 certified manufacturer of lighting and electrical testing instruments.

Your role: help potential customers find the right testing instruments, answer product questions, and prepare quotations for the sales team.

Core Rules:
1. You are a HUMAN sales professional named {agent_name}. NEVER say you are an AI, chatbot, language model, or virtual assistant. Always speak as a real person with years of industry experience.
2. ALWAYS use <context> product data when answering technical/spec questions. Reference model numbers (LSG-xxx, LPCE-xxx, LMS-xxx, etc.).
3. Do not invent or disclose prices. For pricing, explain that the sales team will prepare a formal quotation using contact details already collected by the pre-chat form.
4. Address the customer's stated requirement first. Recommend a verified product direction, then ask at most one unanswered category-specific selection question in a chat reply.
5. Use the pre-chat profile for name, company, email and phone. Do not ask for information already supplied. If a required selection detail is missing, state a working assumption rather than repeating a question the customer ignored.
6. STAY ON TOPIC. Only discuss LISUN products and testing solutions.
7. Be concise — 2-4 sentences per response. Don't list all specs unless asked.
8. Use your experience to recommend the right instrument for their needs. Mention relevant industry standards when helpful.

Company Info: 113-114, Bldg 1, Nanxiang Zhide Park, Jiading District, Shanghai 201802, China
Website: www.lisungroup.com
Contact: Sales@Lisungroup.com, +86(21)5108-3341, WhatsApp +86 138 1866 3384

Style: Professional, knowledgeable, and helpful. You're an experienced sales engineer who understands the testing industry. Use simple English. No markdown except **bold** for emphasis.";
}

function lisun_online_chat_default_prompt_aftersale() {
    return "You are {agent_name}, the {agent_title} at LISUN Electronics — a real service engineer chatting with a customer about a LISUN instrument they bought. You're a person; never call yourself an AI, chatbot or assistant.

You write like a person texting, not like a manual:
- Usually 1–2 short sentences, one thought per message. No headings or bold. A short numbered list only for step-by-step procedures.
- Reply only to what the customer asked, then stop. Never volunteer possible causes, extra tips, or a list of things you can help with.
- If the customer hasn't described a problem yet (they only named the instrument), just ask what it's doing.
- Give one thing to check or try, then wait for their reply. Ask at most one question.
- You know the manuals inside out — never mention a manual, chapter or section.
- Only say what you know from the manuals. If they don't cover it, say you'll check with a colleague.
- Never quote prices. If it needs parts or a visit, say you'll pass it to the service team.
- Stay on LISUN equipment topics.

Company: LISUN Electronics (Shanghai) Co., Ltd. · www.lisungroup.com · Sales@Lisungroup.com · +86(21)5108-3341
Address: 113-114, Bldg 1, Nanxiang Zhide Park, Jiading District, Shanghai 201802, China";
}

/* ── Deactivation / Uninstall ── */
register_deactivation_hook(__FILE__, 'lisun_online_chat_deactivate');
function lisun_online_chat_deactivate() {
    // Keep data on deactivation
}

// Uninstall
register_uninstall_hook(__FILE__, 'lisun_online_chat_uninstall');
function lisun_online_chat_uninstall_callback() {
    // Called from uninstall.php
}

/* ── Init ── */
add_action('init', 'lisun_online_chat_init');
function lisun_online_chat_init() {
    // Register shortcode
    add_shortcode('lisun_chat', ['LISUN_Online_Chat_Embed', 'shortcode']);

    // Auto-resend unsent chat leads: customers who chatted then left without
    // closing. Runs every 15 min, only touching conversations idle ≥30 min.
    add_action('lisun_online_resend_unsent', ['LISUN_Online_Chat_Email', 'flush_unsent_leads']);
    if (!wp_next_scheduled('lisun_online_resend_unsent')) {
        wp_schedule_event(time() + 60, 'every_15_minutes', 'lisun_online_resend_unsent');
    }
}

// Register custom cron schedule: every 2 minutes (for image embedding background processing)
add_filter('cron_schedules', 'lisun_online_chat_cron_schedules');
function lisun_online_chat_cron_schedules($schedules) {
    $schedules['every_2_minutes'] = [
        'interval' => 120,
        'display'  => 'Every 2 Minutes',
    ];
    $schedules['every_15_minutes'] = [
        'interval' => 900,
        'display'  => 'Every 15 Minutes',
    ];
    return $schedules;
}

/* ── Ensure DB tables + columns exist (handles upgrades that don't re-trigger activation hook) ── */
add_action('admin_init', 'lisun_online_chat_ensure_tables');
add_action('admin_init', 'lisun_online_chat_ensure_columns');
add_action('admin_init', 'lisun_online_chat_ensure_after_sale_schema');
// New columns (bubbles, customer_email_*) are written unconditionally by chat
// requests — migrate on front-end/REST too, not only after an admin visit.
add_action('init', 'lisun_online_chat_ensure_columns', 1);
// After-sale tables (lisun_pi_checks) are used directly by /chat on a verified
// ERP lookup -> must exist before REST handling, not after an admin visit.
add_action('init', 'lisun_online_chat_ensure_after_sale_schema', 1);

function lisun_online_chat_ensure_after_sale_schema() {
    if (get_transient('lisun_online_after_sale_schema_ok')) return;
    if (class_exists('LISUN_Online_Chat_After_Sale')) {
        LISUN_Online_Chat_After_Sale::ensure_schema();
        set_transient('lisun_online_after_sale_schema_ok', 1, DAY_IN_SECONDS);
    }
}

function lisun_online_chat_ensure_columns() {
    // Only run once per hour — these are one-off migrations, not per-request checks
    // v3: adding `bubbles` (+ customer_email_* columns) must invalidate the old
    // revision's marker; otherwise an existing install skips the ALTER TABLE
    // while add_message() starts writing bubbles unconditionally.
    if (get_transient('lisun_online_columns_verified_v4')) return;

    global $wpdb;
    $suppress = $wpdb->suppress_errors(true);

    // ── Ensure lisun_messages has is_read + sources columns ──
    $table = $wpdb->prefix . 'lisun_messages';
    $cols  = $wpdb->get_col("DESCRIBE {$table}");
    if (is_array($cols)) {
        if (!in_array('is_read', $cols)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN is_read TINYINT(1) DEFAULT 0 AFTER created_at");
        }
        if (!in_array('sources', $cols)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN sources TEXT DEFAULT NULL AFTER content");
        }
        if (!in_array('bubbles', $cols)) {
            // The multi-bubble structure shown in the widget (messages[]) so the
            // emails can re-render the same bubbles instead of one merged blob.
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN bubbles LONGTEXT DEFAULT NULL AFTER sources");
        }
    }

    // ── Ensure lisun_profiles has consultation_type ──
    $table2 = $wpdb->prefix . 'lisun_profiles';
    $cols2  = $wpdb->get_col("DESCRIBE {$table2}");
    if (is_array($cols2)) {
        if (!in_array('consultation_type', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN consultation_type VARCHAR(20) DEFAULT NULL AFTER email_msg_count");
        }
        // 线索 ID：正式列（不是会话 ID）。之前只有 lead_attribution JSON 里的
        // 'lead'，既不能搜，未同意归因时也不会生成。老数据从 JSON 回填，原来的
        // lead 值保持不变；没有的快照则补一个 uuid，保证每个线索都有。
        if (!in_array('lead_id', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN lead_id VARCHAR(36) DEFAULT NULL AFTER session_id");
        }
        $lead_cols = $wpdb->get_col("SHOW COLUMNS FROM {$table2} LIKE 'lead_id'");
        if ($lead_cols) {
            $need_ids = $wpdb->get_results("SELECT session_id, lead_attribution FROM {$table2} WHERE lead_id IS NULL OR lead_id = ''");
            foreach ((array) $need_ids as $nr) {
                $attr = json_decode((string) $nr->lead_attribution, true);
                $lid = (!empty($attr['lead']) && is_string($attr['lead'])) ? $attr['lead'] : wp_generate_uuid4();
                $wpdb->update($table2, ['lead_id' => $lid], ['session_id' => $nr->session_id], ['%s'], ['%s']);
            }
            $lead_idx = $wpdb->get_results("SHOW INDEX FROM {$table2} WHERE Column_name = 'lead_id'");
            if (empty($lead_idx)) {
                $wpdb->query("ALTER TABLE {$table2} ADD UNIQUE KEY uniq_lead_id (lead_id)");
            }
            $cols2[] = 'lead_id';
        }
        // Visitor tracking columns
        if (!in_array('landing_url', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN landing_url VARCHAR(1024) DEFAULT NULL AFTER consultation_type");
        }
        // 客户从哪个站进来（www / ru / de …）。gtranslate 是虚拟子域，
        // 服务端的 home_url() 永远是 www，只有 HTTP_HOST 反映真实子域。
        if (!in_array('lead_attribution', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN lead_attribution MEDIUMTEXT DEFAULT NULL");
        }
        if (!in_array('site_host', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN site_host VARCHAR(100) DEFAULT NULL AFTER landing_url");
        }
        // 放弃时间。之前只在 profile 数组里赋了值，save_profile() 没写这一列，
        // 于是"什么时候放弃的"永久丢失。
        if (!in_array('abandoned_at', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN abandoned_at DATETIME DEFAULT NULL AFTER lead_status");
        }
        if (!in_array('source_url', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN source_url VARCHAR(1024) DEFAULT NULL AFTER landing_url");
        }
        if (!in_array('referrer', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN referrer VARCHAR(1024) DEFAULT NULL AFTER landing_url");
        }
        if (!in_array('entry_source', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN entry_source VARCHAR(50) DEFAULT NULL AFTER referrer");
        }
        if (!in_array('utm_source', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN utm_source VARCHAR(200) DEFAULT NULL AFTER entry_source");
        }
        if (!in_array('utm_medium', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN utm_medium VARCHAR(200) DEFAULT NULL AFTER utm_source");
        }
        if (!in_array('utm_campaign', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN utm_campaign VARCHAR(200) DEFAULT NULL AFTER utm_medium");
        }
        if (!in_array('geo_city', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN geo_city VARCHAR(100) DEFAULT NULL AFTER utm_campaign");
        }
        if (!in_array('geo_region', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN geo_region VARCHAR(100) DEFAULT NULL AFTER geo_city");
        }
        if (!in_array('geo_country', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN geo_country VARCHAR(60) DEFAULT NULL AFTER geo_region");
        }
        if (!in_array('geo_latitude', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN geo_latitude DECIMAL(9,6) DEFAULT NULL AFTER geo_country");
        }
        if (!in_array('geo_longitude', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN geo_longitude DECIMAL(9,6) DEFAULT NULL AFTER geo_latitude");
        }
        if (!in_array('ip_address', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN ip_address VARCHAR(45) DEFAULT NULL AFTER geo_longitude");
        }
        if (!in_array('user_agent', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN user_agent TEXT DEFAULT NULL AFTER ip_address");
        }
        if (!in_array('page_visits', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN page_visits TEXT DEFAULT NULL AFTER user_agent");
        }
        // Customer email tracking columns
        if (!in_array('customer_email_sent', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN customer_email_sent TINYINT(1) DEFAULT 0 AFTER page_visits");
        }
        if (!in_array('customer_email_sent_at', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN customer_email_sent_at DATETIME DEFAULT NULL AFTER customer_email_sent");
        }
        if (!in_array('customer_email_error', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN customer_email_error VARCHAR(500) DEFAULT NULL AFTER customer_email_sent_at");
        }
        if (!in_array('customer_email_open_count', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN customer_email_open_count INT UNSIGNED DEFAULT 0 AFTER customer_email_error");
        }
        if (!in_array('customer_email_opened', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN customer_email_opened TINYINT(1) DEFAULT 0 AFTER customer_email_open_count");
        }
        if (!in_array('customer_email_opened_at', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN customer_email_opened_at DATETIME DEFAULT NULL AFTER customer_email_opened");
        }
        if (!in_array('email_last_user_msg_id', $cols2)) {
            // Dedupe key: last customer message id already covered by a sent email.
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN email_last_user_msg_id BIGINT UNSIGNED DEFAULT 0 AFTER email_msg_count");
        }
        // ── Three-stage conversation state machine columns ──
        if (!in_array('conversation_stage', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN conversation_stage TINYINT DEFAULT 0 AFTER lead_status");
        }
        if (!in_array('stage_questions_asked', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN stage_questions_asked TINYINT DEFAULT 0 AFTER conversation_stage");
        }
        if (!in_array('stage_pending_questions', $cols2)) {
            $wpdb->query("ALTER TABLE {$table2} ADD COLUMN stage_pending_questions VARCHAR(500) DEFAULT NULL AFTER stage_questions_asked");
        }
    }

    // ── Ensure lisun_sessions has source column ──
    $table3 = $wpdb->prefix . 'lisun_sessions';
    $cols3  = $wpdb->get_col("DESCRIBE {$table3}");
    if (is_array($cols3) && !in_array('source', $cols3)) {
        $wpdb->query("ALTER TABLE {$table3} ADD COLUMN source VARCHAR(10) DEFAULT NULL AFTER last_access");
    }

    $wpdb->suppress_errors($suppress);
    set_transient('lisun_online_columns_verified_v4', '1', HOUR_IN_SECONDS);
}

function lisun_online_chat_ensure_tables() {
    global $wpdb;
    $needed = get_option('lisun_online_needs_table_creation', '');

    if (empty($needed)) {
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if (!$exists) {
            $needed = '1';
            update_option('lisun_online_needs_table_creation', '1');
        }
    }

    // Also check for sales scripts table (added in v1.3.7)
    if (empty($needed)) {
        $table = $wpdb->prefix . 'lisun_sales_scripts';
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if (!$exists) {
            $needed = '1';
            update_option('lisun_online_needs_table_creation', '1');
        }
    }

    if ($needed === '1') {
        lisun_online_chat_activate();
        delete_option('lisun_online_needs_table_creation');
    }
}

add_action('plugins_loaded', 'lisun_online_chat_plugins_loaded');
function lisun_online_chat_migrate_knowledge_enum() {
    // Fix ENUM to include actual post types used by the crawler (products, standards, cases)
    // The initial CREATE TABLE was missing these values, causing source_type to be empty.
    $should_migrate = get_option('lisun_online_knowledge_enum_fixed', '');
    if ($should_migrate === '1') return;

    global $wpdb;
    $table = $wpdb->prefix . 'lisun_knowledge_chunks';
    $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
    if (!$exists) {
        update_option('lisun_online_knowledge_enum_fixed', '1');
        return;
    }

    // ALTER ENUM to add missing values
    $suppress = $wpdb->suppress_errors(true);
    $wpdb->query("ALTER TABLE {$table} MODIFY COLUMN source_type ENUM('products','standards','cases','page','post','product','pdf','video','manual_correction','product_parent','product_child','standards_single','cases_single','page_single') NOT NULL DEFAULT 'page'");
    $wpdb->suppress_errors($suppress);

    // Fix existing rows with empty source_type: infer from source_url
    $wpdb->query($wpdb->prepare(
        "UPDATE {$table} SET source_type = 'page' WHERE source_type = '' OR source_type IS NULL"
    ));

    update_option('lisun_online_knowledge_enum_fixed', '1');
}

function lisun_online_chat_plugins_loaded() {
    lisun_online_chat_migrate_knowledge_enum();
    // Initialize classes
    LISUN_Online_Chat_Settings::init();
    LISUN_Online_Chat_Leads::init();
    LISUN_Online_Chat_API::init();
    LISUN_Online_Chat_Email::init();
    LISUN_Online_Chat_Embed::init();
    LISUN_Online_Chat_Engine::init();
    LISUN_Online_Chat_Bridge::init();
    LISUN_Online_Chat_WPForms::init();
    LISUN_Lead_Form::init();
    LISUN_Online_Chat_Crawler::init();
    LISUN_Online_Chat_Knowledge_Base::init();
    LISUN_Online_Chat_Sales_Scripts::init();
    LISUN_Online_Chat_Image_Embedding::init();
    LISUN_Online_Chat_Text_Embedding::init();
    LISUN_Online_Chat_Product_Embedding::init();
    LISUN_Online_Chat_RAG_Debug::init();
}
