<?php
/**
 * Multi-LLM Provider System with Automatic Failover
 *
 * Supports: DeepSeek, OpenAI (ChatGPT), Anthropic (Claude),
 *           Google Gemini, xAI (Grok)
 *
 * When one provider fails, the failover manager automatically
 * tries the next enabled provider in the configured priority order.
 *
 * @package LISUN_Online_Chat
 */

/* ══════════════════════════════════════════════════════════════
   Abstract Base Provider
   ══════════════════════════════════════════════════════════════ */

abstract class LISUN_Online_Chat_LLM_Provider {

    private $deadline = null;

    public function limit_planning_time($seconds) {
        $this->deadline = microtime(true) + $seconds;
    }

    protected function request_timeout($normal) {
        if ($this->deadline === null) return $normal;
        $remaining = $this->deadline - microtime(true);
        if ($remaining < 1) throw new RuntimeException('Planner deadline reached');
        return min($normal, (int) $remaining);
    }

    abstract public function get_id();
    abstract public function get_name();
    abstract public function get_option_prefix();
    abstract public function get_default_model();
    abstract public function get_default_max_tokens();

    public function is_enabled() {
        $explicit = get_option($this->get_option_prefix() . '_enabled', '');
        // Only enabled when explicitly saved as '1'
        // Empty or '0' means disabled
        return $explicit === '1';
    }

    public function has_credentials() {
        return !empty($this->get_api_key());
    }

    public function supports_vision() { return false; }

    /**
     * 单张图片允许的最大字节数。客户上传/粘贴的图片已经过前端压缩，
     * 8MB 足够；再大基本是误传或恶意 URL，拉回来只会撑爆内存。
     */
    const MAX_IMAGE_BYTES = 8388608;

    public function fetch_images($image_urls) {
        $images = [];
        foreach ($image_urls as $url) {
            if (strpos($url, 'data:') === 0) {
                if (preg_match('/^data:(image\/\w+);base64,(.+)$/', $url, $m)) {
                    // base64 每 4 个字符对应 3 字节，先按长度判断再解码
                    if (strlen($m[2]) * 3 / 4 > self::MAX_IMAGE_BYTES) {
                        error_log('[lisun online chat] fetch_images: inline image too large, skipped');
                        continue;
                    }
                    $images[] = ['url' => $url, 'data' => $m[2], 'mime' => $m[1]];
                }
                continue;
            }
            // Convert URL to local path: strip domain, keep /wp-content/... path
            $parsed = parse_url($url);
            $url_path = $parsed['path'] ?? '';
            $local_path = ABSPATH . ltrim($url_path, '/');  // e.g. /www/wwwroot/.../wp-content/uploads/...
            $body = false;
            if (file_exists($local_path)) {
                if (filesize($local_path) > self::MAX_IMAGE_BYTES) {
                    error_log('[lisun online chat] fetch_images: local image too large, skipped: ' . $local_path);
                    continue;
                }
                $body = file_get_contents($local_path);
            } else {
                error_log('[lisun online chat] fetch_images: local file not found at ' . $local_path . ' for URL ' . $url);
                // Fallback: HTTP download
                $resp = wp_remote_get($url, [
                    'timeout'   => $this->request_timeout(20),
                    'sslverify' => false,
                    // limit_response_size 让 WP 在超过上限时截断，避免把大文件整个读进内存
                    'limit_response_size' => self::MAX_IMAGE_BYTES,
                ]);
                if (is_wp_error($resp)) { error_log('[lisun online chat] fetch_images HTTP failed: ' . $resp->get_error_message()); continue; }
                $body = wp_remote_retrieve_body($resp);
                if (strlen((string) $body) >= self::MAX_IMAGE_BYTES) {
                    error_log('[lisun online chat] fetch_images: remote image too large, skipped: ' . $url);
                    continue;
                }
            }
            if (empty($body)) { error_log('[lisun online chat] fetch_images: empty body for ' . $url); continue; }
            $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            $mime_map = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp'];
            $mime = $mime_map[$ext] ?? 'image/jpeg';
            $images[] = ['url' => $url, 'data' => base64_encode($body), 'mime' => $mime];
        }
        return $images;
    }

    public function get_api_key() {
        return get_option($this->get_option_prefix() . '_api_key', '');
    }

    public function get_model() {
        return get_option($this->get_option_prefix() . '_model', $this->get_default_model());
    }

    public function get_temperature() {
        return (float) get_option($this->get_option_prefix() . '_temperature', 0.3);
    }

    public function get_max_tokens() {
        $max = (int) get_option($this->get_option_prefix() . '_max_tokens', $this->get_default_max_tokens());
        return $this->deadline === null ? $max : min(320, $max);
    }

    /**
     * Call the LLM API and return the response text.
     *
     * @param string $system_prompt The system instruction
     * @param array  $messages      Array of ['role' => 'user'|'assistant', 'content' => string]
     * @return string|null Response text, or null on failure
     */
    abstract public function call_api($system_prompt, $messages, $images = []);

    /** Providers that can use native function-calling rather than the JSON fallback. */
    public function supports_tool_calls() { return false; }

    /** Return a normalized native-tool turn, or null when unsupported/failed. */
    public function call_with_tools($system_prompt, $messages, $tools, $images = []) { return null; }

    /**
     * Normalize conversation history to standard format.
     *
     * @param array $messages Raw messages from session storage
     * @return array Array of ['role' => 'user'|'assistant', 'content' => string]
     */
    protected function format_history($messages) {
        $out = [];
        foreach ($messages as $msg) {
            $role = ($msg['role'] === 'assistant') ? 'assistant' : 'user';
            $out[] = [
                'role'    => $role,
                'content' => $msg['content'],
            ];
        }
        return $out;
    }

    /**
     * Build the messages array for the API (without system prompt).
     *
     * @param array $history  Already formatted by format_history()
     * @param string $query   The current user message
     * @return array
     */
    protected function build_messages($history, $query) {
        $messages = [];
        foreach ($history as $msg) {
            $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }
        $messages[] = ['role' => 'user', 'content' => $query];
        return $messages;
    }
}


/* ══════════════════════════════════════════════════════════════
   DeepSeek Provider
   ══════════════════════════════════════════════════════════════ */

class LISUN_Online_Chat_DeepSeek_Provider extends LISUN_Online_Chat_LLM_Provider {

    public function get_id()              { return 'deepseek'; }
    public function get_name()            { return 'DeepSeek'; }
    public function get_option_prefix()   { return 'lisun_online_deepseek'; }
    public function get_default_model()   { return 'deepseek-flash'; }
    public function get_default_max_tokens() { return 1536; }

    /**
     * DeepSeek 实测支持图片输入：用一张红底蓝方块图直接打 /chat/completions，
     * 带 image_url 返回 "Red and blue."（2026-12-10 验证）。
     * 所以这里必须把 $images 透传下去；否则用户上传的图片会被静默丢弃，
     * AI 只能回"请分享链接或型号"——线上就是这样表现的。
     */
    public function supports_vision()     { return true; }

    public function call_api($system_prompt, $messages, $images = []) {
        return $this->_call_openai_compatible(
            'https://api.deepseek.com/chat/completions',
            $system_prompt,
            $messages,
            $images
        );
    }

    /**
     * Shared OpenAI-compatible API call used by DeepSeek, OpenAI, and Grok.
     */
    public function _call_openai_compatible($endpoint, $system_prompt, $messages, $images = [], $timeout = null) {
        $all_messages = [['role' => 'system', 'content' => $system_prompt]];
        foreach ($messages as $m) {
            $all_messages[] = $m;
        }

        // Embed images in the last user message for vision models
        if (!empty($images) && !empty($all_messages)) {
            $last_idx = count($all_messages) - 1;
            $last = $all_messages[$last_idx];
            $fetched = $this->fetch_images($images);
            if (!empty($fetched)) {
                $parts = [['type' => 'text', 'text' => $last['content']]];
                foreach ($fetched as $img) {
                    $parts[] = [
                        'type' => 'image_url',
                        'image_url' => ['url' => 'data:' . $img['mime'] . ';base64,' . $img['data']]
                    ];
                }
                $all_messages[$last_idx] = ['role' => $last['role'], 'content' => $parts];
                error_log('[lisun online chat] Vision: embedded ' . count($fetched) . ' images for ' . $this->get_id());
            }
        }

        $body = [
            'model'       => $this->get_model(),
            'messages'    => $all_messages,
            'temperature' => $this->get_temperature(),
            'max_tokens'  => $this->get_max_tokens(),
        ];

        // Vision requests with images are much slower — bump timeout to 120s
        // Respect explicit timeout if provided, otherwise auto-detect
        if ($timeout !== null) {
            $timeout_val = $timeout;
        } else {
            $timeout_val = !empty($images) ? 120 : 45;
        }

        $response = wp_remote_post($endpoint, [
            'timeout' => $this->request_timeout($timeout_val),
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $this->get_api_key(),
            ],
            'body' => json_encode($body),
        ]);

        return $this->_parse_openai_response($response);
    }

    protected function _parse_openai_response($response) {
        if (is_wp_error($response)) {
            error_log('[LISUN AI] Provider ' . $this->get_id() . ' WP_Error: ' . $response->get_error_message());
            return null;
        }

        $status = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        if ($status !== 200) {
            error_log('[LISUN AI] Provider ' . $this->get_id() . ' HTTP ' . $status . ' body: ' . substr($body, 0, 300));
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($body['choices'][0]['message']['content'])) {
            error_log('[LISUN AI] Provider ' . $this->get_id() . ' empty response');
            return null;
        }

        return trim($body['choices'][0]['message']['content']);
    }

    public function supports_tool_calls() { return true; }

    /** Provider-specific OpenAI-compatible chat endpoint. */
    protected function tool_endpoint() {
        return 'https://api.deepseek.com/chat/completions';
    }

    /**
     * OpenAI-compatible request with real tool definitions. Returns a normalized
     * turn; the response's assistant message is kept so the next request can
     * include its tool_calls and the matching role=tool results.
     */
    public function call_with_tools($system_prompt, $messages, $tools, $images = []) {
        if (!$this->supports_tool_calls()) return null;
        $all_messages = [['role' => 'system', 'content' => $system_prompt]];
        foreach ($messages as $m) {
            // Keep only standard OpenAI-compatible message fields. Other
            // providers' private replay metadata (e.g. Gemini parts) must not
            // leak into this request on failover.
            $row = ['role' => $m['role'] ?? 'user', 'content' => $m['content'] ?? ''];
            if (isset($m['tool_calls'])) $row['tool_calls'] = $m['tool_calls'];
            if (isset($m['tool_call_id'])) $row['tool_call_id'] = $m['tool_call_id'];
            $all_messages[] = $row;
        }
        $body = [
            'model' => $this->get_model(),
            'messages' => $all_messages,
            'tools' => $tools,
            'tool_choice' => 'auto',
            'temperature' => $this->get_temperature(),
            'max_tokens' => $this->get_max_tokens(),
        ];
        $response = wp_remote_post($this->tool_endpoint(), [
            'timeout' => $this->request_timeout(45),
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $this->get_api_key(),
            ],
            'body' => json_encode($body),
        ]);
        if (is_wp_error($response)) {
            error_log('[LISUN AI] Tool call WP_Error: ' . $response->get_error_message());
            return null;
        }
        $status = wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        if ($status !== 200) {
            error_log('[LISUN AI] Tool call HTTP ' . $status . ' body: ' . substr($raw, 0, 300));
            return null;
        }
        $data = json_decode($raw, true);
        $message = $data['choices'][0]['message'] ?? null;
        if (!is_array($message)) return null;
        $tool_calls = $message['tool_calls'] ?? [];
        if (empty($tool_calls)) {
            $text = trim((string) ($message['content'] ?? ''));
            if ($text === '') return null;
            return ['type' => 'final', 'content' => $text, 'source' => $this->get_id()];
        }

        $calls = []; $assistant_calls = [];
        foreach (array_values($tool_calls) as $i => $tc) {
            if (!is_array($tc)) continue;
            $id = (string) ($tc['id'] ?? ('call_' . $i));
            $fn = $tc['function'] ?? [];
            $name = (string) ($fn['name'] ?? '');
            $raw_args = $fn['arguments'] ?? '';
            if (is_array($raw_args)) $raw_args = json_encode($raw_args);
            $decoded = json_decode((string) $raw_args, true);
            $args = is_array($decoded) ? $decoded : [];
            $call = ['id' => $id, 'name' => $name, 'arguments' => $args];
            if (!is_array($decoded)) $call['arguments_error'] = 'invalid_json';
            if ($name === '') $call['arguments_error'] = 'missing_name';
            $calls[] = $call;
            $assistant_calls[] = ['id' => $id, 'type' => 'function',
                'function' => ['name' => $name, 'arguments' => (string) $raw_args]];
        }
        if (!$calls) return null;
        $assistant = ['role' => 'assistant', 'content' => $message['content'] ?? '',
            'tool_calls' => $assistant_calls];
        return ['type' => 'tool', 'calls' => $calls, 'assistant_message' => $assistant, 'source' => $this->get_id()];
    }
}


/* ══════════════════════════════════════════════════════════════
   OpenAI Provider
   ══════════════════════════════════════════════════════════════ */

class LISUN_Online_Chat_OpenAI_Provider extends LISUN_Online_Chat_DeepSeek_Provider {
    public function supports_vision() { return true; }

    public function get_id()              { return 'openai'; }
    public function get_name()            { return 'OpenAI (ChatGPT)'; }
    public function get_option_prefix()   { return 'lisun_online_openai'; }
    public function get_default_model()   { return 'gpt-4o-mini'; }
    public function get_default_max_tokens() { return 1536; }

    public function call_api($system_prompt, $messages, $images = []) {
        return $this->_call_openai_compatible(
            'https://api.openai.com/v1/chat/completions',
            $system_prompt,
            $messages
        );
    }

    protected function tool_endpoint() {
        return 'https://api.openai.com/v1/chat/completions';
    }
}


/* ══════════════════════════════════════════════════════════════
   Anthropic (Claude) Provider
   ══════════════════════════════════════════════════════════════ */

class LISUN_Online_Chat_Anthropic_Provider extends LISUN_Online_Chat_LLM_Provider {

    public function get_id()              { return 'anthropic'; }
    public function get_name()            { return 'Anthropic (Claude)'; }
    public function get_option_prefix()   { return 'lisun_online_anthropic'; }
    public function get_default_model()   { return 'claude-sonnet-4-20250514'; }
    public function get_default_max_tokens() { return 1536; }

    public function call_api($system_prompt, $messages, $images = []) {
        // Anthropic: system is top-level, messages only contain user/assistant
        $body = [
            'model'      => $this->get_model(),
            'system'     => $system_prompt,
            'messages'   => $messages,
            'max_tokens' => $this->get_max_tokens(),
            'temperature' => $this->get_temperature(),
        ];

        $response = wp_remote_post('https://api.anthropic.com/v1/messages', [
            'timeout' => $this->request_timeout(45),
            'headers' => [
                'Content-Type'       => 'application/json',
                'x-api-key'          => $this->get_api_key(),
                'anthropic-version'  => '2023-06-01',
            ],
            'body' => json_encode($body),
        ]);

        if (is_wp_error($response)) {
            error_log('[LISUN AI] Provider anthropic WP_Error: ' . $response->get_error_message());
            return null;
        }

        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            error_log('[LISUN AI] Provider anthropic HTTP ' . $status);
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($body['content'][0]['text'])) {
            error_log('[LISUN AI] Provider anthropic empty response');
            return null;
        }

        return trim($body['content'][0]['text']);
    }

    public function supports_tool_calls() { return true; }

    private function anthropic_messages(array $messages) {
        $out = [];
        $in_tool_group = false;
        foreach ($messages as $m) {
            $role = (string) ($m['role'] ?? 'user');
            if ($role === 'tool') {
                $block = ['type' => 'tool_result', 'tool_use_id' => (string) ($m['tool_call_id'] ?? ''),
                    'content' => (string) ($m['content'] ?? '')];
                if ($in_tool_group && $out) {
                    $last = count($out) - 1;
                    $out[$last]['content'][] = $block;
                } else {
                    $out[] = ['role' => 'user', 'content' => [$block]];
                    $in_tool_group = true;
                }
                continue;
            }
            $in_tool_group = false;
            if ($role === 'assistant') {
                $blocks = [];
                $text = trim((string) ($m['content'] ?? ''));
                if ($text !== '') $blocks[] = ['type' => 'text', 'text' => $text];
                foreach ((array) ($m['tool_calls'] ?? []) as $tc) {
                    $id = (string) ($tc['id'] ?? ('call_' . count($blocks)));
                    $fn = $tc['function'] ?? [];
                    $name = (string) ($fn['name'] ?? '');
                    $args = json_decode((string) ($fn['arguments'] ?? '{}'), true);
                    if (!is_array($args)) $args = [];
                    $blocks[] = ['type' => 'tool_use', 'id' => $id, 'name' => $name, 'input' => $args ?: new stdClass()];
                }
                if (!$blocks) $blocks[] = ['type' => 'text', 'text' => ''];
                $out[] = ['role' => 'assistant', 'content' => $blocks];
            } else {
                $out[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => (string) ($m['content'] ?? '')]]];
            }
        }
        return $out;
    }

    public function call_with_tools($system_prompt, $messages, $tools, $images = []) {
        $api_tools = [];
        foreach ($tools as $t) {
            $f = $t['function'] ?? $t;
            $api_tools[] = ['name' => (string) ($f['name'] ?? ''), 'description' => (string) ($f['description'] ?? ''),
                'input_schema' => $f['parameters'] ?? ['type' => 'object']];
        }
        $body = [
            'model' => $this->get_model(),
            'system' => $system_prompt,
            'messages' => $this->anthropic_messages($messages),
            'max_tokens' => $this->get_max_tokens(),
            'temperature' => $this->get_temperature(),
            'tools' => $api_tools,
        ];
        $response = wp_remote_post('https://api.anthropic.com/v1/messages', [
            'timeout' => $this->request_timeout(45),
            'headers' => [
                'Content-Type' => 'application/json',
                'x-api-key' => $this->get_api_key(),
                'anthropic-version' => '2023-06-01',
            ],
            'body' => json_encode($body),
        ]);
        if (is_wp_error($response)) {
            error_log('[LISUN AI] Anthropic tool WP_Error: ' . $response->get_error_message());
            return null;
        }
        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            error_log('[LISUN AI] Anthropic tool HTTP ' . $status . ': ' . substr(wp_remote_retrieve_body($response), 0, 300));
            return null;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $blocks = $data['content'] ?? null;
        if (!is_array($blocks)) return null;
        $calls = []; $assistant_calls = []; $texts = [];
        foreach ($blocks as $i => $block) {
            if (!is_array($block)) continue;
            $type = $block['type'] ?? '';
            if ($type === 'text') {
                $texts[] = (string) ($block['text'] ?? '');
            } elseif ($type === 'tool_use') {
                $id = (string) ($block['id'] ?? ('anthropic_call_' . $i));
                $name = (string) ($block['name'] ?? '');
                $args = $block['input'] ?? [];
                if (is_string($args)) $args = json_decode($args, true);
                if (!is_array($args)) $args = [];
                $calls[] = ['id' => $id, 'name' => $name, 'arguments' => $args];
                $assistant_calls[] = ['id' => $id, 'type' => 'function',
                    'function' => ['name' => $name, 'arguments' => json_encode($args ?: new stdClass())]];
            }
        }
        if (!$calls) {
            $text = trim(implode("\n", $texts));
            if ($text === '') return null;
            return ['type' => 'final', 'content' => $text, 'source' => $this->get_id()];
        }
        return ['type' => 'tool', 'calls' => $calls, 'source' => $this->get_id(),
            'assistant_message' => ['role' => 'assistant', 'content' => implode("\n", $texts), 'tool_calls' => $assistant_calls]];
    }
}


/* ══════════════════════════════════════════════════════════════
   Google Gemini Provider
   ══════════════════════════════════════════════════════════════ */

class LISUN_Online_Chat_Gemini_Provider extends LISUN_Online_Chat_LLM_Provider {

    public function get_id()              { return 'gemini'; }
    public function get_name()            { return 'Google Gemini'; }
    public function get_option_prefix()   { return 'lisun_online_gemini'; }
    public function get_default_model()   { return 'gemini-2.0-flash'; }
    public function get_default_max_tokens() { return 1536; }

    public function call_api($system_prompt, $messages, $images = []) {
        $model = $this->get_model();

        // Build contents array — Gemini uses "model" role for assistant
        $contents = [];
        foreach ($messages as $m) {
            $role = ($m['role'] === 'assistant') ? 'model' : 'user';
            $contents[] = [
                'role'  => $role,
                'parts' => [['text' => $m['content']]],
            ];
        }

        $body = [
            'system_instruction' => [
                'parts' => [['text' => $system_prompt]],
            ],
            'contents'          => $contents,
            'generationConfig'  => [
                'temperature'    => $this->get_temperature(),
                'maxOutputTokens' => $this->get_max_tokens(),
            ],
        ];

        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . urlencode($model) . ':generateContent?key=' . urlencode($this->get_api_key());

        $response = wp_remote_post($url, [
            'timeout' => $this->request_timeout(45),
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body' => json_encode($body),
        ]);

        if (is_wp_error($response)) {
            error_log('[LISUN AI] Provider gemini WP_Error: ' . $response->get_error_message());
            return null;
        }

        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            error_log('[LISUN AI] Provider gemini HTTP ' . $status . ': ' . wp_remote_retrieve_body($response));
            return null;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($body['candidates'][0]['content']['parts'][0]['text'])) {
            error_log('[LISUN AI] Provider gemini empty response');
            return null;
        }

        return trim($body['candidates'][0]['content']['parts'][0]['text']);
    }

    public function supports_tool_calls() { return true; }

    private function gemini_schema($schema) {
        if (!is_array($schema)) return $schema;
        $out = [];
        foreach ($schema as $k => $v) {
            if ($k === 'additionalProperties') continue;
            $out[$k] = is_array($v) ? $this->gemini_schema($v) : $v;
        }
        return $out;
    }

    private function gemini_contents(array $messages) {
        $out = [];
        $in_tool_group = false;
        $names_by_id = [];
        foreach ($messages as $m) {
            $role = (string) ($m['role'] ?? 'user');
            if ($role === 'tool') {
                $id = (string) ($m['tool_call_id'] ?? '');
                $name = $names_by_id[$id] ?? '';
                $decoded = json_decode((string) ($m['content'] ?? ''), true);
                $response = is_array($decoded) ? $decoded : ['result' => (string) ($m['content'] ?? '')];
                if (!$response) $response = new stdClass();
                $part = ['functionResponse' => ['name' => $name, 'response' => $response]];
                if ($in_tool_group && $out) {
                    $last = count($out) - 1;
                    $out[$last]['parts'][] = $part;
                } else {
                    $out[] = ['role' => 'user', 'parts' => [$part]];
                    $in_tool_group = true;
                }
                continue;
            }
            $in_tool_group = false;
            if ($role === 'assistant') {
                $parts = [];
                foreach ((array) ($m['tool_calls'] ?? []) as $tc) {
                    $id = (string) ($tc['id'] ?? '');
                    $fn = $tc['function'] ?? [];
                    $name = (string) ($fn['name'] ?? '');
                    if ($id !== '') $names_by_id[$id] = $name;
                }
                if (isset($m['_gemini_parts']) && is_array($m['_gemini_parts'])) {
                    // Reuse the model's original parts so thoughtSignature (and
                    // any other Gemini-native metadata) survives the tool loop.
                    $out[] = ['role' => 'model', 'parts' => $m['_gemini_parts']];
                    continue;
                }
                $text = trim((string) ($m['content'] ?? ''));
                if ($text !== '') $parts[] = ['text' => $text];
                foreach ((array) ($m['tool_calls'] ?? []) as $tc) {
                    $id = (string) ($tc['id'] ?? '');
                    $fn = $tc['function'] ?? [];
                    $name = (string) ($fn['name'] ?? '');
                    $args = json_decode((string) ($fn['arguments'] ?? '{}'), true);
                    if (!is_array($args)) $args = [];
                    if ($id !== '') $names_by_id[$id] = $name;
                    $parts[] = ['functionCall' => ['name' => $name, 'args' => $args ?: new stdClass()]];
                }
                if (!$parts) $parts[] = ['text' => ''];
                $out[] = ['role' => 'model', 'parts' => $parts];
            } else {
                $out[] = ['role' => 'user', 'parts' => [['text' => (string) ($m['content'] ?? '')]]];
            }
        }
        return $out;
    }

    public function call_with_tools($system_prompt, $messages, $tools, $images = []) {
        $declarations = [];
        foreach ($tools as $t) {
            $f = $t['function'] ?? $t;
            $declarations[] = ['name' => (string) ($f['name'] ?? ''), 'description' => (string) ($f['description'] ?? ''),
                'parameters' => $this->gemini_schema($f['parameters'] ?? ['type' => 'object'])];
        }
        $body = [
            'system_instruction' => ['parts' => [['text' => $system_prompt]]],
            'contents' => $this->gemini_contents($messages),
            'tools' => [['functionDeclarations' => $declarations]],
            'toolConfig' => ['functionCallingConfig' => ['mode' => 'AUTO']],
            'generationConfig' => ['temperature' => $this->get_temperature(), 'maxOutputTokens' => $this->get_max_tokens()],
        ];
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . urlencode($this->get_model())
            . ':generateContent?key=' . urlencode($this->get_api_key());
        $response = wp_remote_post($url, [
            'timeout' => $this->request_timeout(45),
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode($body),
        ]);
        if (is_wp_error($response)) {
            error_log('[LISUN AI] Gemini tool WP_Error: ' . $response->get_error_message());
            return null;
        }
        $status = wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            error_log('[LISUN AI] Gemini tool HTTP ' . $status . ': ' . substr(wp_remote_retrieve_body($response), 0, 300));
            return null;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $parts = $data['candidates'][0]['content']['parts'] ?? null;
        if (!is_array($parts)) return null;
        $calls = []; $assistant_calls = []; $texts = [];
        foreach ($parts as $i => $part) {
            if (!is_array($part) || !empty($part['thought'])) continue;
            if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $name = (string) ($part['functionCall']['name'] ?? '');
                $args = $part['functionCall']['args'] ?? [];
                if (!is_array($args)) $args = [];
                $id = 'gemini_call_' . substr(md5(json_encode($part) . microtime(true) . $i), 0, 14) . '_' . $i;
                $calls[] = ['id' => $id, 'name' => $name, 'arguments' => $args];
                $assistant_calls[] = ['id' => $id, 'type' => 'function',
                    'function' => ['name' => $name, 'arguments' => json_encode($args ?: new stdClass())]];
            } elseif (isset($part['text'])) {
                $texts[] = (string) $part['text'];
            }
        }
        if (!$calls) {
            $text = trim(implode("\n", $texts));
            if ($text === '') return null;
            return ['type' => 'final', 'content' => $text, 'source' => $this->get_id()];
        }
        return ['type' => 'tool', 'calls' => $calls, 'source' => $this->get_id(),
            'assistant_message' => ['role' => 'assistant', 'content' => implode("\n", $texts), 'tool_calls' => $assistant_calls,
                '_gemini_parts' => $parts]];
    }
}


/* ══════════════════════════════════════════════════════════════
   xAI Grok Provider
   ══════════════════════════════════════════════════════════════ */

class LISUN_Online_Chat_Grok_Provider extends LISUN_Online_Chat_DeepSeek_Provider {

    public function get_id()              { return 'grok'; }
    public function get_name()            { return 'xAI (Grok)'; }
    public function get_option_prefix()   { return 'lisun_online_grok'; }
    public function get_default_model()   { return 'grok-2-latest'; }
    public function get_default_max_tokens() { return 1536; }

    public function supports_vision()     { return true; }

    public function call_api($system_prompt, $messages, $images = []) {
        return $this->_call_openai_compatible(
            'https://api.x.ai/v1/chat/completions',
            $system_prompt,
            $messages,
            $images
        );
    }

    protected function tool_endpoint() {
        return 'https://api.x.ai/v1/chat/completions';
    }
}


/* ══════════════════════════════════════════════════════════════
   Doubao (豆包) Provider — ByteDance / Volcano Engine
   OpenAI-compatible endpoint
   ══════════════════════════════════════════════════════════════ */

class LISUN_Online_Chat_Doubao_Provider extends LISUN_Online_Chat_DeepSeek_Provider {
    public function supports_vision() { return true; }

    public function get_id()              { return 'doubao'; }
    public function get_name()            { return '豆包 (Doubao)'; }
    public function get_option_prefix()   { return 'lisun_online_doubao'; }
    public function get_default_model()   { return 'doubao-pro-32k'; }
    public function get_default_max_tokens() { return 1536; }

    public function call_api($system_prompt, $messages, $images = []) {
        return $this->_call_openai_compatible(
            'https://ark.cn-beijing.volces.com/api/v3/chat/completions',
            $system_prompt,
            $messages,
            $images
        );
    }

    protected function tool_endpoint() {
        return 'https://ark.cn-beijing.volces.com/api/v3/chat/completions';
    }
}


/* ══════════════════════════════════════════════════════════════
   Failover Manager
   ══════════════════════════════════════════════════════════════ */

class LISUN_Online_Chat_LLM_Failover {

    /** @var LISUN_Online_Chat_LLM_Provider[] */
    private $providers = [];

    private static $registry = [
        'deepseek'  => 'LISUN_Online_Chat_DeepSeek_Provider',
        'openai'    => 'LISUN_Online_Chat_OpenAI_Provider',
        'anthropic' => 'LISUN_Online_Chat_Anthropic_Provider',
        'gemini'    => 'LISUN_Online_Chat_Gemini_Provider',
        'grok'      => 'LISUN_Online_Chat_Grok_Provider',
        'doubao'    => 'LISUN_Online_Chat_Doubao_Provider',
    ];

    public function __construct() {
        $order = get_option('lisun_online_provider_order', 'deepseek,openai,anthropic,gemini,grok,doubao');
        if (empty(trim($order))) {
            $order = 'deepseek,openai,anthropic,gemini,grok,doubao';
        }
        $ids   = array_map('trim', explode(',', $order));

        error_log('[LISUN AI] Failover init: provider_order="' . $order . '" → ids=' . json_encode($ids));

        foreach ($ids as $id) {
            if (!isset(self::$registry[$id])) {
                error_log('[LISUN AI] Failover: "' . $id . '" not in registry, skipping');
                continue;
            }
            $class = self::$registry[$id];
            /** @var LISUN_Online_Chat_LLM_Provider $provider */
            $provider = new $class();
            $enabled = $provider->is_enabled();
            $has_key = $provider->has_credentials();
            error_log('[LISUN AI] Failover: provider=' . $id . ' enabled=' . ($enabled ? 'yes' : 'no') . ' has_key=' . ($has_key ? 'yes' : 'no'));
            if ($enabled && $has_key) {
                $this->providers[] = $provider;
                error_log('[LISUN AI] Failover: added ' . $id . ' to active providers');
            }
        }

        error_log('[LISUN AI] Failover: total active providers=' . count($this->providers));
    }

    /** One short planning attempt. The answer path retains full failover. */
    public function generate_plan($system, $messages, $images) {
        foreach ($this->providers as $provider) {
            if ($images && !$provider->supports_vision()) continue;
            $planner = clone $provider;
            $planner->limit_planning_time(9);
            return ['response' => $planner->call_api($system, $messages, $images)];
        }
        return null;
    }

    /**
     * Try each enabled provider in priority order.
     *
     * @param string $system_prompt
     * @param array  $messages       Already-formatted messages (role + content)
     * @return array|null            ['response' => string, 'source' => string] or null if all fail
     */
    public function generate($system_prompt, $messages, $images = []) {
        // When images are present, try vision-capable providers first
        $ordered = $this->providers;
        if (!empty($images)) {
            usort($ordered, function($a, $b) {
                return ($b->supports_vision() ? 1 : 0) <=> ($a->supports_vision() ? 1 : 0);
            });
        }
        foreach ($ordered as $provider) {
            $start = microtime(true);
            // Pass images only to vision-capable providers
            $provider_images = $provider->supports_vision() ? $images : [];
            $text  = $provider->call_api($system_prompt, $messages, $provider_images);
            $elapsed = round((microtime(true) - $start) * 1000);

            if ($text !== null) {
                error_log("[LISUN AI] Provider {$provider->get_id()} succeeded in {$elapsed}ms");
                return [
                    'response' => $text,
                    'source'   => $provider->get_id(),
                ];
            }

            error_log("[LISUN AI] Provider {$provider->get_id()} failed after {$elapsed}ms, trying next...");
        }

        return null; // All providers exhausted
    }

    /**
     * Whether any providers are available.
     *
     * @return bool
     */
    public function has_providers() {
        return !empty($this->providers);
    }

    public function has_tool_providers() {
        foreach ($this->providers as $provider) {
            if ($provider->supports_tool_calls()) return true;
        }
        return false;
    }

    /**
     * One native tool-capable model turn. Prefer a provider whose API supports
     * real function calls; the caller falls back to the JSON protocol otherwise.
     */
    public function generate_tool_turn($system_prompt, $messages, $tools, $images = []) {
        foreach ($this->providers as $provider) {
            if (!$provider->supports_tool_calls()) continue;
            $out = $provider->call_with_tools($system_prompt, $messages, $tools, $provider->supports_vision() ? $images : []);
            if (is_array($out)) return $out;
            error_log('[LISUN AI] Native tool provider ' . $provider->get_id() . ' failed, trying next...');
        }
        return null;
    }
}
