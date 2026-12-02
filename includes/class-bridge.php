<?php
class LISUN_Online_Chat_Bridge {
    const CONFIG_FILE = "data/config-bridge.json";

    public static function init() {
        // Debounced write: only mark dirty on option change, write on shutdown
        add_action("update_option", [__CLASS__, "mark_dirty"], 10, 2);
        add_action("add_option", [__CLASS__, "mark_dirty"], 10, 2);
        add_action("shutdown", [__CLASS__, "write_if_dirty"]);
    }

    private static $dirty = false;

    public static function mark_dirty($option_name, $value = null) {
        if (strpos($option_name, "lisun_online_") === 0) {
            self::$dirty = true;
        }
    }

    public static function write_if_dirty() {
        if (self::$dirty) {
            self::write_config();
            self::$dirty = false;
        }
    }

    public static function write_config() {
        $config_path = LISUN_ONLINE_CHAT_DIR . self::CONFIG_FILE;
        $data_dir = dirname($config_path);
        if (!is_dir($data_dir)) wp_mkdir_p($data_dir);

        $config = [
            "version" => LISUN_ONLINE_CHAT_VERSION, "updated_at" => current_time("c"),
            "site_url" => get_site_url(), "rest_url" => rest_url("lisun/v1"),
            "deepseek" => [
                "api_key" => get_option("lisun_online_deepseek_api_key", ""),
                "model" => get_option("lisun_online_deepseek_model", "deepseek-chat"),
                "temperature" => (float) get_option("lisun_online_deepseek_temperature", 0.3),
                "max_tokens" => (int) get_option("lisun_online_deepseek_max_tokens", 1536),
            ],
            "providers" => [
                "order" => get_option("lisun_online_provider_order", "deepseek,openai,anthropic,gemini,grok"),
                "deepseek" => [
                    "enabled"     => get_option("lisun_online_deepseek_enabled", "1"),
                    "model"       => get_option("lisun_online_deepseek_model", "deepseek-chat"),
                    "temperature" => (float) get_option("lisun_online_deepseek_temperature", 0.3),
                    "max_tokens"  => (int) get_option("lisun_online_deepseek_max_tokens", 1536),
                ],
                "openai" => [
                    "enabled"     => get_option("lisun_online_openai_enabled", "0"),
                    "model"       => get_option("lisun_online_openai_model", "gpt-4o-mini"),
                    "temperature" => (float) get_option("lisun_online_openai_temperature", 0.3),
                    "max_tokens"  => (int) get_option("lisun_online_openai_max_tokens", 1536),
                ],
                "anthropic" => [
                    "enabled"     => get_option("lisun_online_anthropic_enabled", "0"),
                    "model"       => get_option("lisun_online_anthropic_model", "claude-sonnet-4-20250514"),
                    "temperature" => (float) get_option("lisun_online_anthropic_temperature", 0.3),
                    "max_tokens"  => (int) get_option("lisun_online_anthropic_max_tokens", 1536),
                ],
                "gemini" => [
                    "enabled"     => get_option("lisun_online_gemini_enabled", "0"),
                    "model"       => get_option("lisun_online_gemini_model", "gemini-2.0-flash"),
                    "temperature" => (float) get_option("lisun_online_gemini_temperature", 0.3),
                    "max_tokens"  => (int) get_option("lisun_online_gemini_max_tokens", 1536),
                ],
                "grok" => [
                    "enabled"     => get_option("lisun_online_grok_enabled", "0"),
                    "model"       => get_option("lisun_online_grok_model", "grok-2-latest"),
                    "temperature" => (float) get_option("lisun_online_grok_temperature", 0.3),
                    "max_tokens"  => (int) get_option("lisun_online_grok_max_tokens", 1536),
                ],
            ],
            "email" => [
                "smtp_host" => get_option("lisun_online_smtp_host", "smtp.qq.com"),
                "smtp_port" => (int) get_option("lisun_online_smtp_port", 465),
                "smtp_secure" => get_option("lisun_online_smtp_secure", "ssl"),
                "smtp_user" => get_option("lisun_online_smtp_username", ""),
                "sender_name" => get_option("lisun_online_email_sender_name", "LISUN AI Bot"),
                "sender_email" => get_option("lisun_online_email_sender_email", get_option("admin_email")),
                "recipient_to" => get_option("lisun_online_email_recipient_to", get_option("admin_email")),
                "recipient_cc" => get_option("lisun_online_email_recipient_cc", ""),
            ],
            "chat" => [
                "nudge_min" => (int) get_option("lisun_online_inactivity_nudge_min", 3),
                "close_min" => (int) get_option("lisun_online_inactivity_close_min", 5),
                "max_query_len" => (int) get_option("lisun_online_chat_max_query_len", 2000),
                "history_window" => (int) get_option("lisun_online_chat_history_window", 20),
                "search_top_k" => (int) get_option("lisun_online_search_top_k", 5),
                "system_prompt" => self::replace_prompt_placeholders(get_option("lisun_online_system_prompt", "")),
            ],
            "widget" => [
                "primary_color" => get_option("lisun_online_widget_primary_color", "#0088cc"),
                "header_title" => get_option("lisun_online_widget_header_title", "LISUN Customer Support"),
                "header_subtitle" => get_option("lisun_online_widget_header_subtitle", "We are online and here to help!"),
                "footer_text" => get_option("lisun_online_widget_footer_text", ""),
                "logo_url" => get_option("lisun_online_widget_logo_url", ""),
                "welcome_msg" => get_option("lisun_online_widget_welcome_msg", ""),
                "nudge_msg" => get_option("lisun_online_widget_nudge_msg", ""),
                "close_msg" => get_option("lisun_online_widget_close_msg", ""),
            ],
        ];

        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) return "JSON encoding failed";
        file_put_contents($config_path, $json, LOCK_EX);
        return true;
    }

    public static function get_status() {
        $config_path = LISUN_ONLINE_CHAT_DIR . self::CONFIG_FILE;
        $exists = file_exists($config_path);
        return [
            "path" => $config_path, "exists" => $exists,
            "writable" => $exists ? is_writable($config_path) : is_writable(dirname($config_path)),
            "size" => $exists ? filesize($config_path) : 0,
            "updated_at" => $exists ? gmdate("Y-m-d H:i:s", filemtime($config_path)) : "never",
        ];
    }

    /**
     * Replace agent placeholder tokens in a prompt string.
     *
     * @param string $prompt
     * @return string
     */
    private static function replace_prompt_placeholders($prompt) {
        if (empty($prompt)) return $prompt;
        $replace = [
            '{presale_agent}'    => get_option('lisun_online_presale_agent_name', 'Sam'),
            '{presale_title}'    => get_option('lisun_online_presale_agent_title', 'Sales Supervisor'),
            '{aftersale_agent}'  => get_option('lisun_online_aftersale_agent_name', 'Jacky'),
            '{aftersale_title}'  => get_option('lisun_online_aftersale_agent_title', 'Service Support Engineer'),
        ];
        return str_replace(array_keys($replace), array_values($replace), $prompt);
    }
}