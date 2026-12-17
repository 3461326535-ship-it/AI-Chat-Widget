<?php
/**
 * Uninstall handler
 * Cleanup on plugin removal
 *
 * @package LISUN_Online_Chat
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// Remove tables
$tables = ['lisun_sessions', 'lisun_messages', 'lisun_profiles', 'lisun_knowledge_chunks', 'lisun_corrections', 'lisun_sales_scripts'];
foreach ($tables as $table) {
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$table}");
}

// Remove options
$options = [
    'lisun_online_routing_pre_sale',
    'lisun_online_routing_after_sale',
    'lisun_online_reply_style',
    'lisun_online_public_email',
    'lisun_online_email_sender_name',
    'lisun_online_email_sender_email',
    'lisun_online_email_recipient_to',
    'lisun_online_email_recipient_cc',
    // DeepSeek
    'lisun_online_deepseek_enabled',
    'lisun_online_deepseek_api_key',
    'lisun_online_deepseek_model',
    'lisun_online_deepseek_temperature',
    'lisun_online_deepseek_max_tokens',

    // LLM Provider Priority
    'lisun_online_provider_order',

    // OpenAI
    'lisun_online_openai_enabled',
    'lisun_online_openai_api_key',
    'lisun_online_openai_model',
    'lisun_online_openai_temperature',
    'lisun_online_openai_max_tokens',

    // Anthropic
    'lisun_online_anthropic_enabled',
    'lisun_online_anthropic_api_key',
    'lisun_online_anthropic_model',
    'lisun_online_anthropic_temperature',
    'lisun_online_anthropic_max_tokens',

    // Gemini
    'lisun_online_gemini_enabled',
    'lisun_online_gemini_api_key',
    'lisun_online_gemini_model',
    'lisun_online_gemini_temperature',
    'lisun_online_gemini_max_tokens',

    // Grok
    'lisun_online_grok_enabled',
    'lisun_online_grok_api_key',
    'lisun_online_grok_model',
    'lisun_online_grok_temperature',
    'lisun_online_grok_max_tokens',
    'lisun_online_doubao_enabled',
    'lisun_online_doubao_api_key',
    'lisun_online_doubao_model',
    'lisun_online_doubao_temperature',
    'lisun_online_doubao_max_tokens',
    'lisun_online_inactivity_nudge_min',
    'lisun_online_inactivity_close_min',
    'lisun_online_widget_primary_color',
    'lisun_online_widget_header_title',
    'lisun_online_widget_header_subtitle',
    'lisun_online_widget_footer_text',
    'lisun_online_widget_logo_url',
    'lisun_online_widget_welcome_msg',
    'lisun_online_widget_nudge_msg',
    'lisun_online_widget_close_msg',
    'lisun_online_system_prompt',
    'lisun_online_system_prompt_presale',
    'lisun_online_system_prompt_aftersale',
    'lisun_online_tracking_policy',
    'lisun_online_embed_enabled',
    'lisun_online_embed_exclude_pages',
    'lisun_online_chat_max_query_len',
    'lisun_online_chat_history_window',
    'lisun_online_search_top_k',
    'lisun_online_lead_email_count',
    // Three-stage conversation state machine
    'lisun_online_stage_max_questions',
    'lisun_online_stage_core_threshold',
    'lisun_online_message_buffer_ms',
];

foreach ($options as $opt) {
    delete_option($opt);
}
