<?php
/**
 * Admin Settings Page
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Settings {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_menu']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_filter('plugin_action_links_' . plugin_basename(LISUN_ONLINE_CHAT_DIR . 'lisun-online-chat.php'), [__CLASS__, 'add_settings_link']);
        add_action('wp_ajax_lisun_preview_route', [__CLASS__, 'ajax_preview_route']);
        add_action('wp_ajax_lisun_test_email', [__CLASS__, 'ajax_test_email']);
        add_action('wp_ajax_lisun_test_deepseek', [__CLASS__, 'ajax_test_deepseek']);
        add_action('wp_ajax_lisun_test_openai', [__CLASS__, 'ajax_test_openai']);
        add_action('wp_ajax_lisun_test_anthropic', [__CLASS__, 'ajax_test_anthropic']);
        add_action('wp_ajax_lisun_test_gemini', [__CLASS__, 'ajax_test_gemini']);
        add_action('wp_ajax_lisun_test_grok', [__CLASS__, 'ajax_test_grok']);
        add_action('wp_ajax_lisun_test_doubao', [__CLASS__, 'ajax_test_doubao']);
        add_action('wp_ajax_lisun_check_balance', [__CLASS__, 'ajax_check_balance']);
    }

    public static function add_settings_link($links) {
        $url = admin_url('admin.php?page=lisun-online-chat-settings');
        $links[] = '<a href="' . esc_url($url) . '">设置</a>';
        return $links;
    }

    public static function add_menu() {
        add_menu_page(
            'lisun online chat',
            'LISUN Chat',
            'manage_options',
            'lisun-online-chat-settings',
            [__CLASS__, 'render_settings'],
            'dashicons-format-chat',
            30
        );
        add_submenu_page(
            'lisun-online-chat-settings',
            '工作台',
            '工作台',
            'manage_options',
            'lisun-online-chat-settings',
            [__CLASS__, 'render_settings']
        );
        add_submenu_page(
            'lisun-online-chat-settings',
            '客户线索',
            '客户线索',
            'manage_options',
            'lisun-online-chat-leads',
            ['LISUN_Online_Chat_Leads', 'render']
        );
    }

    public static function register_settings() {
        register_setting('lisun_online_chat_options', LISUN_Lead_Attribution::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [LISUN_Lead_Attribution::class, 'sanitize_policy'],
            'default' => LISUN_Lead_Attribution::DEFAULTS,
        ]);
        // Handle unchecked checkboxes: set all provider _enabled to '0' before POST overwrites
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['option_page']) && $_POST['option_page'] === 'lisun_online_chat_options') {
            $providers = ['deepseek', 'openai', 'anthropic', 'gemini', 'grok', 'doubao'];
            foreach ($providers as $p) {
                $key = 'lisun_online_' . $p . '_enabled';
                if (!isset($_POST[$key])) {
                    $_POST[$key] = '0';
                }
            }
        }

        // 邮件通知
        add_settings_section('lisun_online_email', '邮件通知', null, 'lisun-online-chat');
        self::add_field('lisun_online_email_sender_name', '发件人名称', 'email');
        self::add_field('lisun_online_email_sender_email', '发件人邮箱', 'email');
        self::add_field('lisun_online_email_recipient_to', '收件人 (To)', 'email');
        self::add_field('lisun_online_email_recipient_cc', '抄送 (CC)', 'email');
        self::add_field('lisun_online_email_recipient_presale', '售前收件人 (Pre-sale)', 'email', 'text', ['description' => '售前咨询线索将发送到此邮箱。留空则使用上方"收件人 (To)"。']);
        self::add_field('lisun_online_email_recipient_aftersale', '售后收件人 (After-sale)', 'email', 'text', ['description' => '售后支持线索将发送到此邮箱。留空则使用上方"收件人 (To)"。']);
        self::add_field('lisun_online_email_sender_name_presale', '售前发件人名称', 'email', 'text', ['description' => '售前邮件使用的发件人名称。留空则使用上方"发件人名称"。']);
        self::add_field('lisun_online_email_sender_email_presale', '售前发件人邮箱', 'email', 'text', ['description' => '售前邮件使用的发件人邮箱。留空则使用上方"发件人邮箱"。']);
        self::add_field('lisun_online_email_sender_name_aftersale', '售后发件人名称', 'email', 'text', ['description' => '售后邮件使用的发件人名称。留空则使用上方"发件人名称"。']);
        self::add_field('lisun_online_email_sender_email_aftersale', '售后发件人邮箱', 'email', 'text', ['description' => '售后邮件使用的发件人邮箱。留空则使用上方"发件人邮箱"。']);

        // Keep the original option group: collapsed sections still submit all fields.
        $modes = ['legacy' => '原流程', 'shadow' => '仅比较决策', 'active' => '启用新流程'];
        foreach (['pre_sale' => '售前', 'after_sale' => '售后'] as $channel => $label) {
            self::add_field('lisun_online_routing_' . $channel, $label, 'routing', 'select',
                ['options' => $modes, 'default' => 'legacy']);
        }
        self::add_field('lisun_online_reply_style', '回复详略', 'routing', 'select', [
            'options' => ['balanced' => '按问题需要', 'brief' => '尽量简短'], 'default' => 'balanced',
            'description' => '适用于新流程的模型回答。']);
        self::add_field('lisun_online_presale_tool_loop', '售前工具调用原型（实验）', 'routing', 'select', [
            'options' => ['off' => '关闭（沿用现有流程）', 'active' => '启用（模型自行调用工具）'],
            'default' => 'off',
            'description' => '仅影响售前纯文本对话；模型可自行调用产品检索、详情和知识库工具。图片/文档仍走旧流程，关闭即可回退。']);
        self::add_field('lisun_online_aftersale_tool_loop', '售后工具调用原型（实验）', 'routing', 'select', [
            'options' => ['off' => '关闭（沿用旧状态机）', 'active' => '启用（agent 工具调用）'],
            'default' => 'off',
            'description' => '开启后售后纯文本对话由模型调用工具处理：未核验时仅暴露公开 PI 指引 get_pi_guidance，通过 PI 验证后才可用订单设备、保修、手册和下载工具。图片/文档或失败时回旧流程。']);
        self::add_field('lisun_online_public_email', '公开联系邮箱', 'agent', 'text', [
            'default' => 'Sales@Lisungroup.com', 'description' => '客户可见。与内部线索收件人相互独立。']);
        // 客服身份
        add_settings_section('lisun_online_agent', '客服身份', function() {
            echo '<p class="description">配置售前/售后客服的姓名和职位，用于表单提交后 AI 招呼语和邮件通知。</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_presale_agent_name', '售前客服姓名', 'agent');
        self::add_field('lisun_online_presale_agent_title', '售前客服职位', 'agent');
        self::add_field('lisun_online_aftersale_agent_name', '售后客服姓名', 'agent');
        self::add_field('lisun_online_aftersale_agent_title', '售后客服职位', 'agent');
        self::add_field('lisun_online_presale_greeting', '售前招呼语', 'agent', 'textarea', [
            'rows' => 3,
            'description' => '表单提交后 AI 第一句话。占位符: {name} 客户名、{agent_name} 客服姓名、{agent_title} 客服职位'
        ]);
        self::add_field('lisun_online_aftersale_greeting', '售后招呼语', 'agent', 'textarea', [
            'rows' => 3,
            'description' => '表单提交后 AI 第一句话。占位符: {name} 客户名、{agent_name} 客服姓名、{agent_title} 客服职位'
        ]);

        // ERP 售后验证（内网 HTTP 接口）
        add_settings_section('lisun_online_erp', 'ERP 售后验证', function() {
            echo '<p class="description">售后对话会通过内网 ERP 的只读接口验证客户的 PI 号码，读取该订单的产品，再检索对应型号的说明书。密码仅保存在本站数据库，不会发给大模型。</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_erp_url', 'ERP 地址', 'erp', 'text', ['description' => '内网 ERP 的基础地址，例如 http://ERP服务器IP:端口（含 http://，不要带尾斜杠）']);
        self::add_field('lisun_online_erp_user', 'ERP 账号', 'erp', 'text');
        self::add_field('lisun_online_erp_pass', 'ERP 密码', 'erp', 'password');

        // SMTP 服务器
        add_settings_section('lisun_online_smtp', 'SMTP 服务器 (可选)', function() {
            echo '<p class="description">配置外部 SMTP 服务器来发送线索通知邮件。留空则使用 WordPress 默认邮件服务。</p>';
            echo '<div style="background:#f0f6fc;border:1px solid #c5d9ed;border-radius:6px;padding:10px 14px;margin:10px 0;font-size:13px;line-height:1.6;">';
            echo '<strong>常用 SMTP 配置速查</strong><br>';
            echo '<code>QQ邮箱</code> smtp.qq.com:465 SSL · <code>163邮箱</code> smtp.163.com:465 SSL · <code>Gmail</code> smtp.gmail.com:587 TLS<br>';
            echo '<code>Outlook</code> smtp.office365.com:587 TLS · <code>腾讯企业邮箱</code> smtp.exmail.qq.com:465 SSL<br>';
            echo '<code>阿里企业邮箱</code> smtp.qiye.aliyun.com:465 SSL · <code>Zoho</code> smtp.zoho.com:587 TLS<br>';
            echo '<strong>密码请填写授权码/应用专用密码，不是邮箱登录密码！</strong>';
            echo '</div>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_smtp_host', 'SMTP 主机', 'smtp', 'text', ['description' => '例如 smtp.qq.com, smtp.gmail.com, smtp.office365.com']);
        self::add_field('lisun_online_smtp_port', 'SMTP 端口', 'smtp', 'number', ['min' => '1', 'max' => '65535', 'description' => '通常 465 (SSL) 或 587 (TLS)']);
        self::add_field('lisun_online_smtp_secure', '加密方式', 'smtp', 'select', ['options' => ['ssl' => 'SSL', 'tls' => 'TLS', 'none' => '无'], 'description' => 'SSL 对应端口 465；TLS 对应端口 587']);
        self::add_field('lisun_online_smtp_username', 'SMTP 用户名', 'smtp', 'text', ['description' => '通常就是你的完整邮箱地址']);
        self::add_field('lisun_online_smtp_password', 'SMTP 密码', 'smtp', 'password', ['description' => '请填写授权码/应用专用密码，不是邮箱登录密码']);
        self::add_field('lisun_online_smtp_test_email', '测试收件邮箱', 'smtp', 'text', ['description' => '点击下方"发送测试邮件"时，测试邮件将发送到此地址']);
        self::add_field('lisun_online_smtp_username_presale', '售前 SMTP 用户名', 'smtp', 'text', ['description' => '售前发件人的 SMTP 认证用户名。留空则使用上方默认 SMTP 用户名。']);
        self::add_field('lisun_online_smtp_password_presale', '售前 SMTP 密码', 'smtp', 'password', ['description' => '售前发件人的 SMTP 认证密码。留空则使用上方默认 SMTP 密码。']);
        self::add_field('lisun_online_smtp_username_aftersale', '售后 SMTP 用户名', 'smtp', 'text', ['description' => '售后发件人的 SMTP 认证用户名。留空则使用上方默认 SMTP 用户名。']);
        self::add_field('lisun_online_smtp_password_aftersale', '售后 SMTP 密码', 'smtp', 'password', ['description' => '售后发件人的 SMTP 认证密码。留空则使用上方默认 SMTP 密码。']);
        self::add_test_button('smtp', 'email', '发送测试邮件');

        // LLM 供应商优先级
        add_settings_section('lisun_online_llm_priority', 'LLM 供应商优先级', function() {
            echo '<p class="description">当某个供应商出现故障（API 错误、超时等），系统自动切换到下一个。供应商 ID：<code>deepseek</code>、<code>openai</code>、<code>anthropic</code>、<code>gemini</code>、<code>grok</code>。</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_provider_order', '优先级顺序 (逗号分隔)', 'llm_priority', 'text', ['description' => '按故障切换顺序列出供应商 ID，排前面的优先使用。例如 deepseek,openai,anthropic,gemini,grok']);

        // DeepSeek
        add_settings_section('lisun_online_deepseek', 'DeepSeek API', function() {
            echo '<p class="description"><a href="https://platform.deepseek.com/api_keys" target="_blank">获取 API Key → platform.deepseek.com</a></p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_deepseek_enabled', '启用', 'deepseek', 'checkbox', ['description' => '取消勾选可在故障切换时跳过此供应商']);
        self::add_field('lisun_online_deepseek_api_key', 'API Key', 'deepseek', 'password', ['description' => '从 platform.deepseek.com → API Keys 获取']);
        self::add_field('lisun_online_deepseek_model', '模型', 'deepseek', 'text', ['description' => '例如 deepseek-flash（默认，不思考）、deepseek-v4-pro。旧名 deepseek-chat 现在也会指向 flash。']);
        self::add_field('lisun_online_deepseek_temperature', 'Temperature (0-2)', 'deepseek', 'number', ['step' => '0.1', 'min' => '0', 'max' => '2', 'description' => '越低越稳定，越高越有创意。默认 0.3']);
        self::add_field('lisun_online_deepseek_max_tokens', '最大 Token 数', 'deepseek', 'number', ['min' => '1', 'max' => '131072', 'description' => '回复最大长度。默认 1536']);
        self::add_field('lisun_online_deepseek_timeout', '超时 (秒)', 'deepseek', 'number', ['min' => '5', 'max' => '120', 'description' => '超过此时长未响应则判定失败，触发 failover。默认 30']);
        self::add_field('lisun_online_deepseek_fail_threshold', '连续失败阈值', 'deepseek', 'number', ['min' => '1', 'max' => '10', 'description' => '连续失败达到此次数后切换到下一优先级引擎。默认 2']);
        self::add_test_button('deepseek', 'deepseek', '测试 DeepSeek 连接');

        // OpenAI
        add_settings_section('lisun_online_openai', 'OpenAI (ChatGPT)', function() {
            echo '<p class="description"><a href="https://platform.openai.com/api-keys" target="_blank">获取 API Key → platform.openai.com</a></p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_openai_enabled', '启用', 'openai', 'checkbox', ['description' => '取消勾选可在故障切换时跳过此供应商']);
        self::add_field('lisun_online_openai_api_key', 'API Key', 'openai', 'password', ['description' => '从 platform.openai.com → API Keys 获取。以 sk- 开头']);
        self::add_field('lisun_online_openai_model', '模型', 'openai', 'text', ['description' => '例如 gpt-4o-mini, gpt-4o, gpt-4.1-nano']);
        self::add_field('lisun_online_openai_temperature', 'Temperature (0-2)', 'openai', 'number', ['step' => '0.1', 'min' => '0', 'max' => '2', 'description' => '越低越稳定。默认 0.3']);
        self::add_field('lisun_online_openai_max_tokens', '最大 Token 数', 'openai', 'number', ['min' => '1', 'max' => '131072', 'description' => '回复最大长度。默认 1536']);
        self::add_field('lisun_online_openai_timeout', '超时 (秒)', 'openai', 'number', ['min' => '5', 'max' => '120', 'description' => '超过此时长未响应则判定失败，触发 failover。默认 30']);
        self::add_field('lisun_online_openai_fail_threshold', '连续失败阈值', 'openai', 'number', ['min' => '1', 'max' => '10', 'description' => '连续失败达到此次数后切换到下一优先级引擎。默认 2']);
        self::add_test_button('openai', 'openai', '测试 OpenAI 连接');

        // Anthropic
        add_settings_section('lisun_online_anthropic', 'Anthropic (Claude)', function() {
            echo '<p class="description"><a href="https://console.anthropic.com/settings/keys" target="_blank">获取 API Key → console.anthropic.com</a></p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_anthropic_enabled', '启用', 'anthropic', 'checkbox', ['description' => '取消勾选可在故障切换时跳过此供应商']);
        self::add_field('lisun_online_anthropic_api_key', 'API Key', 'anthropic', 'password', ['description' => '从 console.anthropic.com → API Keys 获取。以 sk-ant- 开头']);
        self::add_field('lisun_online_anthropic_model', '模型', 'anthropic', 'text', ['description' => '例如 claude-sonnet-4-20250514, claude-haiku-4-5-20251001']);
        self::add_field('lisun_online_anthropic_temperature', 'Temperature (0-2)', 'anthropic', 'number', ['step' => '0.1', 'min' => '0', 'max' => '2', 'description' => '越低越稳定。默认 0.3']);
        self::add_field('lisun_online_anthropic_max_tokens', '最大 Token 数', 'anthropic', 'number', ['min' => '1', 'max' => '131072', 'description' => '回复最大长度。默认 1536']);
        self::add_field('lisun_online_anthropic_timeout', '超时 (秒)', 'anthropic', 'number', ['min' => '5', 'max' => '120', 'description' => '超过此时长未响应则判定失败，触发 failover。默认 30']);
        self::add_field('lisun_online_anthropic_fail_threshold', '连续失败阈值', 'anthropic', 'number', ['min' => '1', 'max' => '10', 'description' => '连续失败达到此次数后切换到下一优先级引擎。默认 2']);
        self::add_test_button('anthropic', 'anthropic', '测试 Anthropic 连接');

        // Gemini
        add_settings_section('lisun_online_gemini', 'Google Gemini', function() {
            echo '<p class="description"><a href="https://aistudio.google.com/apikey" target="_blank">获取 API Key → aistudio.google.com</a>（有免费额度）</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_gemini_enabled', '启用', 'gemini', 'checkbox', ['description' => '取消勾选可在故障切换时跳过此供应商']);
        self::add_field('lisun_online_gemini_api_key', 'API Key', 'gemini', 'password', ['description' => '从 aistudio.google.com → Get API Key 获取。免费额度：1500 次/天']);
        self::add_field('lisun_online_gemini_model', '模型', 'gemini', 'text', ['description' => '例如 gemini-2.0-flash, gemini-2.5-pro, gemini-1.5-pro']);
        self::add_field('lisun_online_gemini_temperature', 'Temperature (0-2)', 'gemini', 'number', ['step' => '0.1', 'min' => '0', 'max' => '2', 'description' => '越低越稳定。默认 0.3']);
        self::add_field('lisun_online_gemini_max_tokens', '最大 Token 数', 'gemini', 'number', ['min' => '1', 'max' => '131072', 'description' => '回复最大长度。默认 1536']);
        self::add_field('lisun_online_gemini_timeout', '超时 (秒)', 'gemini', 'number', ['min' => '5', 'max' => '120', 'description' => '超过此时长未响应则判定失败，触发 failover。默认 30']);
        self::add_field('lisun_online_gemini_fail_threshold', '连续失败阈值', 'gemini', 'number', ['min' => '1', 'max' => '10', 'description' => '连续失败达到此次数后切换到下一优先级引擎。默认 2']);
        self::add_test_button('gemini', 'gemini', '测试 Gemini 连接');

        // Grok
        add_settings_section('lisun_online_grok', 'xAI (Grok)', function() {
            echo '<p class="description"><a href="https://console.x.ai" target="_blank">获取 API Key → console.x.ai</a></p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_grok_enabled', '启用', 'grok', 'checkbox', ['description' => '取消勾选可在故障切换时跳过此供应商']);
        self::add_field('lisun_online_grok_api_key', 'API Key', 'grok', 'password', ['description' => '从 console.x.ai → API Keys 获取。以 xai- 开头']);
        self::add_field('lisun_online_grok_model', '模型', 'grok', 'text', ['description' => '例如 grok-2-latest, grok-3-latest']);
        self::add_field('lisun_online_grok_temperature', 'Temperature (0-2)', 'grok', 'number', ['step' => '0.1', 'min' => '0', 'max' => '2', 'description' => '越低越稳定。默认 0.3']);
        self::add_field('lisun_online_grok_max_tokens', '最大 Token 数', 'grok', 'number', ['min' => '1', 'max' => '131072', 'description' => '回复最大长度。默认 1536']);
        self::add_field('lisun_online_grok_timeout', '超时 (秒)', 'grok', 'number', ['min' => '5', 'max' => '120', 'description' => '超过此时长未响应则判定失败，触发 failover。默认 30']);
        self::add_field('lisun_online_grok_fail_threshold', '连续失败阈值', 'grok', 'number', ['min' => '1', 'max' => '10', 'description' => '连续失败达到此次数后切换到下一优先级引擎。默认 2']);
        self::add_test_button('grok', 'grok', '测试 Grok 连接');

        // 豆包 (Doubao)
        add_settings_section('lisun_online_doubao', '豆包 (Doubao)', function() {
            echo '<p class="description">字节跳动火山引擎豆包大模型。Endpoint: ark.cn-beijing.volces.com</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_doubao_enabled', '启用', 'doubao', 'checkbox', ['description' => '取消勾选可在故障切换时跳过此供应商']);
        self::add_field('lisun_online_doubao_api_key', 'API Key', 'doubao', 'password', ['description' => '从火山引擎控制台获取']);
        self::add_field('lisun_online_doubao_model', '聊天接入点', 'doubao', 'text', ['description' => '聊天用的接入点 ID（如 ep-xxxxxxxx）。旧版账号也可填模型名如 doubao-lite-32k。']);
        self::add_field('lisun_online_text_embedding_model', '文本 Embedding 接入点', 'doubao', 'text', ['description' => '语义召回用的文字 embedding 接入点 ID（如 ep-xxxxxxxx），与上方聊天"模型"是不同接入点。留空则回退到默认模型名 doubao-embedding。']);
        self::add_field('lisun_online_image_embedding_model', '图片 Embedding 接入点', 'doubao', 'text', ['description' => '图片视觉检索用的多模态 embedding 接入点 ID（如 ep-xxxxxxxx），与聊天/文本 embedding 均不同。留空则回退到默认模型名 doubao-embedding-vision-251215。']);
        self::add_field('lisun_online_doubao_temperature', 'Temperature (0-1)', 'doubao', 'number', ['step' => '0.1', 'min' => '0', 'max' => '1', 'description' => '越低越稳定。默认 0.3']);
        self::add_field('lisun_online_doubao_max_tokens', '最大 Token 数', 'doubao', 'number', ['min' => '1', 'max' => '131072', 'description' => '回复最大长度。默认 1536']);
        self::add_field('lisun_online_doubao_timeout', '超时 (秒)', 'doubao', 'number', ['min' => '5', 'max' => '120', 'description' => '超过此时长未响应则判定失败，触发 failover。默认 30']);
        self::add_field('lisun_online_doubao_fail_threshold', '连续失败阈值', 'doubao', 'number', ['min' => '1', 'max' => '10', 'description' => '连续失败达到此次数后切换到下一优先级引擎。默认 2']);
        self::add_test_button('doubao', 'doubao', '测试豆包连接');

        // 聊天行为
        add_settings_section('lisun_online_behavior', '聊天行为', null, 'lisun-online-chat');
        self::add_field('lisun_online_inactivity_nudge_min', '不活跃提醒 (分钟)', 'behavior', 'number', ['min' => '0', 'max' => '30', 'description' => '设为 0 关闭不活跃提醒和自动关闭功能']);
        self::add_field('lisun_online_inactivity_close_min', '自动关闭 (累计分钟)', 'behavior', 'number', ['min' => '0', 'max' => '60', 'description' => '设为 0 关闭自动关闭功能']);
        self::add_field('lisun_online_chat_max_query_len', '最大提问长度 (字符)', 'behavior', 'number', ['min' => '100', 'max' => '10000']);
        self::add_field('lisun_online_chat_history_window', '聊天历史窗口 (条)', 'behavior', 'number', ['min' => '5', 'max' => '100']);
        self::add_field('lisun_online_search_top_k', '产品搜索结果数', 'behavior', 'number', ['min' => '1', 'max' => '20']);
        self::add_field('lisun_online_chunk_delay_base', '打字效果 — 思考停顿 (ms)', 'behavior', 'number', ['min' => '200', 'max' => '5000', 'description' => '每条回复落笔前的"思考"时间。建议 400–800']);
        self::add_field('lisun_online_chunk_delay_per_char', '打字效果 — 打字速度 (ms/字符)', 'behavior', 'number', ['min' => '10', 'max' => '300', 'description' => '每多一个字符增加的等待。50ms ≈ 熟练 240 WPM，80ms ≈ 普通 150 WPM。建议 40–80']);
        self::add_field('lisun_online_abandoned_delay', '弃单提醒延迟 (分钟)', 'behavior', 'number', ['min' => '0', 'max' => '1440', 'description' => '用户填表中途离开超过此时间后发送邮件提醒。设为 0 关闭弃单提醒。']);
        self::add_field('lisun_online_chunk_delay_max', '打字效果 — 最长等待 (ms)', 'behavior', 'number', ['min' => '2000', 'max' => '30000', 'description' => '防止长消息等太久。建议 6000–10000']);
        self::add_field('lisun_online_stage_max_questions', '追问配额 — 每阶段最多追问次数', 'behavior', 'number', ['min' => '0', 'max' => '5', 'description' => '每个对话阶段（技术→商务→细节）最多主动追问几次，超过后直接推荐产品。默认 1。设为 0 则从不追问。']);
        self::add_field('lisun_online_stage_core_threshold', '追问配额 — 核心信息凑齐阈值', 'behavior', 'number', ['min' => '1', 'max' => '3', 'description' => '被测物(EUT)、参数、标准等核心信息凑齐 ≥N 个时，立即停止追问直接推荐产品。默认 2。']);
        self::add_field('lisun_online_message_buffer_ms', '消息合并窗口 (毫秒)', 'behavior', 'number', ['min' => '0', 'max' => '30000', 'description' => '客户连续消息在此时间窗口内自动合并处理，解决分次回答被忽略的问题。默认 8000 (8秒)。设为 0 关闭合并。']);

        // 系统提示词
        add_settings_section('lisun_online_prompts', '系统提示词', function() {
            $presale   = esc_html(get_option('lisun_online_presale_agent_name', 'Sam'));
            $aftersale = esc_html(get_option('lisun_online_aftersale_agent_name', 'Jacky'));
            echo '<p class="description">';
            echo '售前/售后使用独立的系统提示词，意图由表单提交时确定。AI 以真人身份对话。<br>';
            echo '<strong>占位符：</strong> <code>{agent_name}</code> <code>{agent_title}</code> — 运行时自动替换为<a href="#lisun_online_presale_agent_name">客服身份</a>中配置的姓名和职位。<br>';
            echo '当前：售前 <strong>' . $presale . '</strong> / 售后 <strong>' . $aftersale . '</strong>。';
            echo ' <button type="button" class="button button-small" onclick="if(confirm(\'重置售前/售后提示词为默认值？已有修改将丢失。\')){document.getElementById(\'lisun_online_system_prompt_presale\').value=document.getElementById(\'lisun_reset_presale\').value;document.getElementById(\'lisun_online_system_prompt_aftersale\').value=document.getElementById(\'lisun_reset_aftersale\').value;}" style="margin-left:8px">重置为默认</button>';
            echo '</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_system_prompt_presale', '售前', 'prompts', 'textarea', ['rows' => '10', 'description' => '产品咨询、选型推荐、报价。支持 {agent_name}、{agent_title} 占位符。']);
        self::add_field('lisun_online_system_prompt_aftersale', '售后', 'prompts', 'textarea', ['rows' => '10', 'description' => '技术支持、故障排查、维修。支持 {agent_name}、{agent_title} 占位符。']);

        // Hidden default values for reset button (skip during AJAX to avoid polluting JSON responses)
        if (!wp_doing_ajax()) {
            echo '<input type="hidden" id="lisun_reset_presale" value="' . esc_attr(lisun_online_chat_default_prompt_presale()) . '">';
            echo '<input type="hidden" id="lisun_reset_aftersale" value="' . esc_attr(lisun_online_chat_default_prompt_aftersale()) . '">';
        }

        // 主动消息
        add_settings_section('lisun_online_proactive', '主动消息', function() {
            echo '<p class="description">在 FAB 按钮上方显示气泡提示，延迟一段时间后邀请访客聊天。</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_proactive_delay', '延迟 (秒，0=禁用)', 'proactive', 'number', ['min' => '0', 'max' => '600']);
        self::add_field('lisun_online_proactive_message', '消息内容', 'proactive', 'textarea', ['rows' => '3']);

        // 挂件内容
        add_settings_section('lisun_online_widget_content', '挂件内容', null, 'lisun-online-chat');
        self::add_field('lisun_online_widget_header_title', '头部标题', 'widget_content');
        self::add_field('lisun_online_widget_header_subtitle', '头部副标题', 'widget_content');
        self::add_field('lisun_online_widget_footer_text', '底部文字', 'widget_content');
        self::add_field('lisun_online_widget_welcome_msg', '欢迎消息', 'widget_content', 'textarea', ['rows' => '4']);
        self::add_field('lisun_online_widget_nudge_msg', '提醒消息', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_widget_close_msg', '关闭消息', 'widget_content', 'textarea', ['rows' => '3']);
        self::add_field('lisun_online_widget_nudge_msg_aftersale', '提醒消息（售后）', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_widget_close_msg_aftersale', '关闭消息（售后）', 'widget_content', 'textarea', ['rows' => '3']);
        self::add_field('lisun_online_fallback_msg', '暂时无法回复时的留言', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_handoff_text', '售后转人工成功文案', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_handoff_pending_text', '售后转人工等待文案', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_ask_pi_text', '售后 — 询问 PI', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_not_found_text', '售后 — 找不到订单（{pi} 占位）', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_unavailable_text', '售后 — 暂时无法核实订单', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_no_products_text', '售后 — 订单无产品', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_invalid_number_text', '售后 — 无效设备编号', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_which_device_text', '售后 — 询问哪台设备', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_clarify_text', '售后 — 请求补充说明', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_confirm_unclear_text', '售后 — 确认失败兜底', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_guide_unclear_text', '售后 — 故障分类不明兜底', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_solved_text', '售后 — 已解决文案', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_manual_unavailable_text', '售后 — 暂时无法核实技术信息', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_download_text', '售后 — 下载链接回复（{code}/{links} 占位）', 'widget_content', 'textarea', ['rows' => '2']);
        self::add_field('lisun_online_aftersale_download_clarify_text', '售后 — 下载/安装意图澄清', 'widget_content', 'textarea', ['rows' => '2']);

        // 挂件外观
        add_settings_section('lisun_online_widget_appearance', '挂件外观', null, 'lisun-online-chat');
        self::add_field('lisun_online_widget_primary_color', '主题色', 'widget_appearance', 'color');
        self::add_field('lisun_online_widget_logo_url', 'Logo 地址', 'widget_appearance', 'url');

        // 嵌入设置
        add_settings_section('lisun_online_embed', '嵌入设置', null, 'lisun-online-chat');
        self::add_field('lisun_online_embed_enabled', '自动嵌入所有页面', 'embed', 'checkbox');
        self::add_field('lisun_online_embed_exclude_pages', '排除页面 ID (逗号分隔)', 'embed');

        // WPForms 替代表单设置
        add_settings_section('lisun_online_lead_form', 'WPForms 替代表单', function() {
            echo '<p class="description">配置插件如何接管 WPForms 表单。插件会读取 WPForms 表单配置动态生成匹配的 HTML，替换原短代码输出。</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_lead_form_id', 'WPForms 表单 ID', 'lead_form', 'text', [
            'default'     => '9600',
            'description' => '要替换的 WPForms 表单 ID，默认 9600。设为 0 或留空则使用默认值。WPForms 停用时自动使用内置兜底表单。',
        ]);

        // 知识库爬取设置
        add_settings_section('lisun_online_crawler', 'AI 知识库爬取', function() {
            echo '<p class="description">自动爬取网站公开页面内容构建 AI 知识库。所有内容会标记来源 URL。</p>';
            echo '<div style="background:#fff3cd;border:1px solid #ffc107;border-radius:4px;padding:8px 12px;margin:8px 0;font-size:13px;">';
            $stats = LISUN_Online_Chat_Crawler::get_stats();
            echo '状态：' . esc_html($stats['total_chunks']) . ' 个知识片段 | 最后更新：' . esc_html($stats['last_crawl']);
            echo ' <button type="button" id="lisun-trigger-crawl-btn" class="button button-small" style="margin-left:8px;">立即爬取</button>';
            echo ' <span id="lisun-crawl-result" style="margin-left:8px;"></span>';
            echo '</div>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_crawler_exclude_urls', '排除 URL 模式 (每行一个)', 'crawler', 'textarea', [
            'rows' => '4',
            'description' => "默认排除: /wp-admin/*, /search/*。每行写一个 URL 关键词，匹配到的页面不会被爬取。",
        ]);
        self::add_field('lisun_online_crawler_extra_urls', '额外 URL (每行一个)', 'crawler', 'textarea', [
            'rows' => '3',
            'description' => "非 WordPress 页面的完整 URL（如 /thank-you.html），每行一个。这些页面不会被 get_posts() 覆盖到。",
        ]);
        // Index management
        register_setting('lisun_online_chat_options', 'lisun_online_crawler_index_mode');
        register_setting('lisun_online_chat_options', 'lisun_online_crawler_chunk_size');

        // 访客追踪设置
        add_settings_section('lisun_online_tracking', '访客追踪 (Visitor Tracking)', function() {
            echo '<p class="description">配置访客旅程追踪和 GEO 定位。追踪数据会随邮件通知一起发送，帮助销售团队了解客户来源和浏览历史。</p>';
        }, 'lisun-online-chat');
        self::add_field('lisun_online_geo_api_key', 'IPGeolocation API Key', 'tracking', 'password', [
            'description' => '从 <a href="https://ipgeolocation.io" target="_blank">ipgeolocation.io</a> 获取 API Key 以启用访客 GEO 定位（城市、省份、国家）。API 调用结果缓存 30 天。留空不启用定位。',
        ]);
    }

    /**
     * Add a test button field at the end of a settings section (no option saved).
     */
    private static function add_test_button($section, $button_id, $label) {
        add_settings_field(
            "lisun_online_{$section}_test_button",
            '',
            [__CLASS__, 'render_field'],
            'lisun-online-chat',
            "lisun_online_{$section}",
            [
                'name'    => "lisun_online_{$section}_test_button",
                'label'   => '',
                'type'    => 'test_button',
                'section' => $section,
                'extra'   => ['button_id' => $button_id, 'label' => $label],
            ]
        );
    }

    private static function add_field($name, $label, $section, $type = 'text', $extra = []) {
        if ($section === 'widget_content' && str_starts_with($name, 'lisun_online_aftersale_')) $section = 'support_copy';
        if ($section === 'widget_content' && !preg_match('/_(header_title|header_subtitle|footer_text|welcome_msg)$/', $name)) $section = 'session_copy';
        if ($section === 'behavior' && !str_contains($name, 'inactivity_') && !str_contains($name, 'abandoned_')) $section = 'tuning';
        $args = [
            'name'    => $name,
            'label'   => $label,
            'type'    => $type,
            'section' => $section,
            'extra'   => $extra,
        ];

        add_settings_field(
            $name,
            __($label, 'lisun-online-chat'),
            [__CLASS__, 'render_field'],
            'lisun-online-chat',
            "lisun_online_{$section}",
            $args
        );

        register_setting('lisun_online_chat_options', $name);
    }

    public static function render_field($args) {
        $name  = $args['name'];
        $type  = $args['type'];
        $extra = $args['extra'] ?? [];
        $default_val = $extra['default'] ?? '';
        $value = get_option($name, $default_val);
        $value = LISUN_Chat_Reply::template(substr($name, strlen('lisun_online_')), $value);

        // Pull out non-attribute extras
        $description = $extra['description'] ?? '';
        $options     = $extra['options'] ?? [];
        unset($extra['description'], $extra['options'], $extra['default']);

        $attrs = 'name="' . esc_attr($name) . '" id="' . esc_attr($name) . '"';
        foreach ($extra as $k => $v) {
            $attrs .= ' ' . $k . '="' . esc_attr($v) . '"';
        }

        switch ($type) {
            case 'textarea':
                echo '<textarea ' . $attrs . ' class="large-text">' . esc_textarea($value) . '</textarea>';
                break;
            case 'checkbox':
                echo '<input type="checkbox" ' . $attrs . ' value="1" ' . checked($value, '1', false) . ' />';
                break;
            case 'color':
                echo '<input type="color" ' . $attrs . ' value="' . esc_attr($value) . '" />';
                break;
            case 'password':
                echo '<input type="password" ' . $attrs . ' value="' . esc_attr($value) . '" class="regular-text" />';
                break;
            case 'number':
                echo '<input type="number" ' . $attrs . ' value="' . esc_attr($value) . '" class="small-text" />';
                break;
            case 'url':
                echo '<input type="url" ' . $attrs . ' value="' . esc_attr($value) . '" class="regular-text" />';
                break;
            case 'select':
                echo '<select ' . $attrs . '>';
                foreach ($options as $opt_val => $opt_label) {
                    echo '<option value="' . esc_attr($opt_val) . '" ' . selected($value, $opt_val, false) . '>' . esc_html($opt_label) . '</option>';
                }
                echo '</select>';
                break;
            case 'test_button':
                $btn_id = $extra['button_id'] ?? $name;
                $label  = $extra['label'] ?? '测试连接';
                echo '<button type="button" id="lisun-test-' . esc_attr($btn_id) . '-btn" class="button button-secondary">' . esc_html($label) . '</button>';
                echo ' <span id="lisun-test-' . esc_attr($btn_id) . '-result" style="margin-left:10px;font-weight:600;"></span>';
                break;
            default:
                echo '<input type="text" ' . $attrs . ' value="' . esc_attr($value) . '" class="regular-text" />';
                break;
        }

        if ($description) {
            echo '<p class="description" style="margin-top:4px;">' . esc_html($description) . '</p>';
        }
    }

    // ═══════════════════════════════════════════════
    // Tab definitions
    // ═══════════════════════════════════════════════

    private static function get_tabs() {
        return ['overview','knowledge','engine','conversation','widget','notification','forms'];
    }

    private static function get_provider_sections() {
        return [
            'lisun_online_deepseek'  => 'DeepSeek',
            'lisun_online_doubao'    => '豆包 (Doubao)',
            'lisun_online_openai'    => 'OpenAI (ChatGPT)',
            'lisun_online_anthropic' => 'Anthropic (Claude)',
            'lisun_online_gemini'    => 'Google Gemini',
            'lisun_online_grok'      => 'xAI (Grok)',
        ];
    }

    /**
     * Render all fields for a given section (no section title wrapper).
     */
    private static function render_section_fields($section_id) {
        global $wp_settings_fields;
        $page = 'lisun-online-chat';
        if (empty($wp_settings_fields[$page][$section_id])) return;
        echo '<table class="form-table" role="presentation">';
        do_settings_fields($page, $section_id);
        echo '</table>';
    }

    /**
     * Render a single settings field by its option name.
     */
    private static function render_field_by_option($option_name) {
        global $wp_settings_fields;
        $page = 'lisun-online-chat';
        foreach ($wp_settings_fields[$page] ?? [] as $section_id => $fields) {
            if (isset($fields[$option_name])) {
                call_user_func($fields[$option_name]['callback'], $fields[$option_name]['args']);
                return;
            }
        }
    }

    // ═══════════════════════════════════════════════
    // Render helpers for each tab
    // ═══════════════════════════════════════════════

    private static function render_tab_overview() {
        global $wpdb;
        $session_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_sessions");
        $lead_count    = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_profiles WHERE email IS NOT NULL AND email != ''");
        $email_count   = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}lisun_profiles WHERE email_sent = 1");
        $product_count = LISUN_Online_Chat_Engine::get_product_count();
        $crawl_stats = class_exists('LISUN_Online_Chat_Crawler') ? LISUN_Online_Chat_Crawler::get_stats() : null;

        // Determine current active engine & failover status
        $order_str = get_option('lisun_online_provider_order', 'deepseek,openai,anthropic,gemini,grok');
        $order = array_map('trim', explode(',', $order_str));
        $providers_map = self::get_provider_sections();
        $active_engine = '';
        $has_failover = false;
        foreach ($order as $slug) {
            $section_id = 'lisun_online_' . $slug;
            if (!isset($providers_map[$section_id])) continue;
            if (get_option("lisun_online_{$slug}_enabled", '1') === '1') {
                if (empty($active_engine)) {
                    $active_engine = $providers_map[$section_id];
                } else {
                    $has_failover = true;
                    break;
                }
            }
        }
        ?>
        <?php if ($has_failover): ?>
        <div class="notice notice-warning">
            <strong>⚠ Failover 已激活：</strong> 主引擎异常时自动切换至备用引擎。当前对话使用 <strong><?php echo esc_html($active_engine); ?></strong> 应答。
            <div class="meta">失败次数达到阈值会自动切换到下一优先级引擎，详见「AI 引擎」标签页。</div>
        </div>
        <?php endif; ?>

        <div class="stats-grid">
            <div class="stat-box"><div class="stat-number stat-blue"><?php echo (int)$product_count; ?></div><div class="stat-label">知识库产品</div></div>
            <div class="stat-box"><div class="stat-number stat-blue"><?php echo (int)$session_count; ?></div><div class="stat-label">总会话数</div></div>
            <div class="stat-box"><div class="stat-number stat-red"><?php echo (int)$lead_count; ?></div><div class="stat-label">客户线索</div></div>
            <div class="stat-box"><div class="stat-number stat-blue"><?php echo (int)$email_count; ?></div><div class="stat-label">邮件已发送</div></div>
        </div>
        <?php if (defined('WP_DEBUG') && WP_DEBUG): ?>
        <p class="stats-footnote">* 测试环境数据，暂不反映生产流量</p>
        <?php endif; ?>

        <div class="card">
            <h3 class="card-title">首次接入</h3>
            <p>先设置接待信息，再连接模型和收件邮箱。启用售后前，请在高级设置中核对订单验证连接。</p>
            <?php foreach (['conversation' => '1 · 客服与联系邮箱', 'engine' => '2 · AI 与订单连接', 'notification' => '3 · 邮件通知', 'widget' => '4 · 聊天窗口'] as $key => $label): ?>
                <button type="button" class="button" data-open-tab="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></button>
            <?php endforeach; ?>
        </div>
        <div class="two-col">
            <div class="card">
                <div class="card-header"><h3 class="card-title">系统状态</h3><span class="badge badge-green">运行中</span></div>
                <div class="info-row">
                    <?php if (!empty($active_engine)): ?>
                    <div class="row-item">当前引擎：<strong><?php echo esc_html($active_engine); ?></strong><?php echo $has_failover ? ' <span class="badge badge-orange">failover 生效中</span>' : ''; ?></div>
                    <?php endif; ?>
                    <div class="row-item">API 余额：<strong id="lisun-balance-display" style="color:#d63638">查询中...</strong><span id="lisun-balance-badge"></span></div>
                    <div class="row-item">最后爬取：<strong><?php echo esc_html($crawl_stats['last_crawl'] ?? '从未'); ?></strong></div>
                    <div class="row-item">知识片段：<strong><?php echo (int)($crawl_stats['total_chunks'] ?? 0); ?> 个</strong></div>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><h3 class="card-title">快捷操作</h3></div>
                <div style="display:flex;gap:8px;flex-wrap:wrap">
                    <button type="button" id="lisun-trigger-crawl-btn" class="button">立即爬取</button>
                    <button type="button" id="lisun-test-email-btn-top" class="button button-secondary">测试邮件</button>
                    <button type="button" id="lisun-test-chat-btn" class="button button-secondary">测试模型连接</button>
                    <span id="lisun-crawl-result" style="font-weight:600;align-self:center"></span>
                </div>
            </div>
        </div>
        <div class="card">
            <h3 class="card-title">对话决策预览</h3>
            <p>用一条模拟消息查看新流程建议。使用已保存的模型配置，可能产生调用费。不会查询真实订单、创建线索或发送邮件。请勿输入客户隐私。</p>
            <label for="lisun-preview-channel">场景</label>
            <select id="lisun-preview-channel">
                <option value="pre_sale">售前咨询</option>
                <option value="after_sale">售后 · 已验证模拟设备</option>
            </select>
            <p><label for="lisun-preview-message">客户消息</label></p>
            <textarea id="lisun-preview-message" rows="2" maxlength="800" class="large-text" placeholder="例如：软件已经安装，但打不开。"></textarea>
            <p><button type="button" class="button" id="lisun-preview">预览下一步</button>
            <output id="lisun-preview-result" aria-live="polite"></output></p>
        </div>
        <details class="card"><summary>接口与版本</summary>
            <div style="font-family:Consolas,Monaco,monospace;background:#f6f7f7;padding:10px 12px;border-radius:3px;font-size:12px;color:#2271b1;word-break:break-all"><?php echo esc_html(rest_url('lisun/v1')); ?></div>
            <div style="margin-top:8px;font-size:12px;color:#646970">插件版本: <?php echo esc_html(LISUN_ONLINE_CHAT_VERSION); ?></div>
        </details>
        <?php
    }

    private static function render_tab_knowledge() {
        $crawl_stats = class_exists('LISUN_Online_Chat_Crawler') ? LISUN_Online_Chat_Crawler::get_stats() : null;
        ?>
        <div class="card">
            <div class="card-header">
                <div><h3 class="card-title">AI 知识库爬取</h3><p class="card-subtitle">自动爬取网站公开页面内容构建 AI 知识库。所有内容会标记来源 URL。</p></div>
                <button type="button" id="lisun-trigger-crawl-btn-2" class="button">立即爬取</button>
            </div>
            <div class="notice notice-success" style="margin:0 0 12px">
                <strong>状态：</strong> <?php echo (int)($crawl_stats['total_chunks'] ?? 0); ?> 个知识片段 &nbsp;|&nbsp; 最后更新：<?php echo esc_html($crawl_stats['last_crawl'] ?? '从未'); ?>
            </div>
            <?php if (!empty($crawl_stats['failed_pages'])): ?>
            <div class="notice notice-warning" style="margin:0">
                <strong>⚠ <?php echo (int)$crawl_stats['failed_pages']; ?> 个页面爬取失败</strong>，最近一次因超时跳过。<a href="#" style="color:#996800" onclick="alert('失败列表：\n<?php echo esc_js($crawl_stats['failed_details'] ?? ''); ?>');return false;">查看失败列表</a>
                <div class="meta">图片内容识别依赖独立索引，当前尚未启用 — 产品图无法被检索到，仅文字说明生效。</div>
            </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <h3 class="card-title" style="margin-bottom:12px">爬取范围</h3>
            <?php self::render_section_fields('lisun_online_crawler'); ?>
        </div>

        <div class="card">
            <h3 class="card-title" style="margin-bottom:12px">索引管理</h3>
            <table class="form-table">
                <tr>
                    <th>索引方式</th>
                    <td>
                        <select name="lisun_online_crawler_index_mode">
                            <option value="auto" <?php selected(get_option('lisun_online_crawler_index_mode', 'auto'), 'auto'); ?>>自动索引（页面更新时重建）</option>
                            <option value="manual" <?php selected(get_option('lisun_online_crawler_index_mode', 'auto'), 'manual'); ?>>手动索引（仅点击"立即爬取"时重建）</option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th>向量分块大小</th>
                    <td>
                        <input type="number" name="lisun_online_crawler_chunk_size" class="small" value="<?php echo esc_attr(get_option('lisun_online_crawler_chunk_size', '512')); ?>" min="128" max="2048" step="64">
                        <p class="description">子模型分块粒度，影响长文档检索精度。修改后需要重新爬取。</p>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    private static function render_tab_engine() {
        $providers = self::get_provider_sections();
        $order_str = get_option('lisun_online_provider_order', 'deepseek,openai,anthropic,gemini,grok');
        $order = array_map('trim', explode(',', $order_str));
        // Ensure all known providers are in the list
        foreach (array_keys($providers) as $section_id) {
            $slug = str_replace('lisun_online_', '', $section_id);
            if (!in_array($slug, $order)) $order[] = $slug;
        }
        ?>
        <div class="card">
            <div class="card-header">
                <div><h3 class="card-title">引擎与 Failover 顺序</h3><p class="card-subtitle">拖动排序决定优先级：排在最前的引擎优先响应，失败或超时后按顺序自动切换到下一个。</p></div>
            </div>
            <div class="provider-list" id="providerList">
                <?php foreach ($order as $idx => $slug):
                    $section_id = 'lisun_online_' . $slug;
                    if (!isset($providers[$section_id])) continue;
                    $name = $providers[$section_id];
                    $enabled = get_option("lisun_online_{$slug}_enabled", '1');
                    $is_first = ($idx === 0 && $enabled === '1');
                    ?>
                <div class="provider-item<?php echo ($enabled !== '1') ? ' disabled-provider' : ''; ?>" data-enabled="<?php echo ($enabled === '1') ? 'true' : 'false'; ?>" data-slug="<?php echo $slug; ?>" draggable="true">
                    <div class="provider-header" onclick="lisunToggleProvider(this)">
                        <div class="provider-header-left">
                            <span class="drag-handle" onclick="event.stopPropagation()" title="拖动调整顺序">
                                <svg width="14" height="14" viewBox="0 0 16 16" fill="currentColor"><circle cx="5" cy="3" r="1.3"/><circle cx="11" cy="3" r="1.3"/><circle cx="5" cy="8" r="1.3"/><circle cx="11" cy="8" r="1.3"/><circle cx="5" cy="13" r="1.3"/><circle cx="11" cy="13" r="1.3"/></svg>
                            </span>
                            <span class="order-badge"><?php echo $idx + 1; ?></span>
                            <div class="provider-name-wrap">
                                <div class="provider-name"><?php echo esc_html($name); ?></div>
                                <div class="provider-role"><?php echo ($enabled !== '1') ? '未启用，不参与 failover' : ($idx === 0 ? '主用引擎' : '备用引擎 #' . $idx); ?></div>
                            </div>
                        </div>
                        <div class="provider-header-right">
                            <span class="badge <?php echo ($enabled === '1') ? 'badge-green' : 'badge-gray'; ?>"><?php echo ($enabled === '1') ? '已启用' : '已禁用'; ?></span>
                            <label class="switch" onclick="event.stopPropagation()">
                                <input type="checkbox" <?php checked($enabled, '1'); ?> onchange="lisunToggleProviderSwitch(this)" data-option="lisun_online_<?php echo $slug; ?>_enabled">
                                <span class="switch-slider"></span>
                            </label>
                            <svg class="toggle-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                        </div>
                    </div>
                    <div class="provider-body">
                        <?php self::render_section_fields($section_id); ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <input type="hidden" name="lisun_online_provider_order" id="lisun_provider_order" value="<?php echo esc_attr($order_str); ?>">
            <p class="provider-list-hint">
                <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>
                禁用的引擎会自动排到列表末尾，不参与 failover，但保留配置方便随时重新启用。
            </p>
        </div>
        <?php
    }

    private static function render_tab_conversation() {
        ?>
        <div class="card">
            <h3 class="card-title" style="margin-bottom:12px">客服身份</h3>
            <p class="card-subtitle">配置售前/售后客服的姓名和职位，用于表单提交后 AI 招呼语和邮件通知。</p>
            <?php self::render_section_fields('lisun_online_agent'); ?>
        </div>
        <div class="card">
            <h3 class="card-title">接待方式</h3>
            <p>默认沿用原流程。仅比较决策会额外调用模型并记录建议动作，客户仍收到原回复。两种新模式都可能增加耗时与费用。</p>
            <?php self::render_section_fields('lisun_online_routing'); ?>
        </div>
        <div class="card">
            <h3 class="card-title">会话提醒与结束</h3>
            <?php self::render_section_fields('lisun_online_behavior'); ?>
            <details><summary>提醒、结束与留言文案</summary>
                <?php self::render_section_fields('lisun_online_session_copy'); ?>
            </details>
            <details><summary>售后通知与备用文案</summary>
                <p>保留已保存的自定义内容。{support_email} 用于联系邮箱，{pi} 用于订单号，{code} 和 {links} 用于下载消息。</p>
                <?php self::render_section_fields('lisun_online_support_copy'); ?>
            </details>
        </div>
        <?php
    }

    private static function render_tab_advanced() {
        ?>
        <details class="card"><summary>订单验证 · ERP 连接</summary>
            <?php self::render_section_fields('lisun_online_erp'); ?>
        </details>
        <details class="card"><summary>检索、消息节奏与原流程追问参数</summary>
            <?php self::render_section_fields('lisun_online_tuning'); ?>
        </details>
        <details class="card"><summary>自定义系统提示词</summary>
        <div class="card">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px">
                <div><h3 class="card-title">系统提示词</h3><p class="card-subtitle">售前/售后使用独立的系统提示词，意图由表单提交时确定。<br>占位符: <code>{agent_name}</code> <code>{agent_title}</code> — 运行时自动替换。</p></div>
                <button type="button" class="button button-small button-secondary" onclick="if(confirm('重置售前/售后提示词为默认值？已有修改将丢失。')){document.getElementById('lisun_online_system_prompt_presale').value=document.getElementById('lisun_reset_presale').value;document.getElementById('lisun_online_system_prompt_aftersale').value=document.getElementById('lisun_reset_aftersale').value;}">恢复为默认</button>
            </div>
            <?php self::render_section_fields('lisun_online_prompts'); ?>
        </div>
        </details>
        <details class="card"><summary>模型与备用顺序</summary>
            <?php self::render_tab_engine(); ?>
        </details>
        <?php
    }

    /**
     * Render a single field as <th> + <td> for use in manual tables.
     */
    private static function render_field_td($option_name, $label) {
        global $wp_settings_fields;
        $page = 'lisun-online-chat';
        foreach ($wp_settings_fields[$page] ?? [] as $fields) {
            if (isset($fields[$option_name])) {
                $args = $fields[$option_name]['args'];
                echo '<th>' . esc_html($label) . '</th><td>';
                call_user_func([__CLASS__, 'render_field'], $args);
                if (!empty($args['extra']['description'])) {
                    echo '<p class="description">' . esc_html($args['extra']['description']) . '</p>';
                }
                echo '</td>';
                return;
            }
        }
    }

    private static function render_tab_widget() {
        ?>
        <div class="card">
            <h3 class="card-title" style="margin-bottom:12px">主动消息</h3>
            <p class="card-subtitle">在 FAB 按钮上方显示气泡提示，延迟一段时间后邀请访客聊天。</p>
            <?php self::render_section_fields('lisun_online_proactive'); ?>
        </div>
        <div class="card">
            <h3 class="card-title" style="margin-bottom:12px">挂件内容</h3>
            <?php self::render_section_fields('lisun_online_widget_content'); ?>
        </div>
        <div class="card">
            <h3 class="card-title" style="margin-bottom:12px">挂件外观</h3>
            <?php self::render_section_fields('lisun_online_widget_appearance'); ?>
        </div>
        <?php
    }

    private static function render_tab_notification() {
        ?>
        <div class="card">
            <h3 class="card-title" style="margin-bottom:4px">默认发件人</h3>
            <p class="card-subtitle">未单独配置售前/售后发件信息时，使用以下默认值。</p>
            <table class="form-table">
                <tr><?php self::render_field_td('lisun_online_email_sender_name', '发件人名称'); ?></tr>
                <tr><?php self::render_field_td('lisun_online_email_sender_email', '发件人邮箱'); ?></tr>
                <tr><?php self::render_field_td('lisun_online_email_recipient_to', '收件人 (To)'); ?></tr>
                <tr><?php self::render_field_td('lisun_online_email_recipient_cc', '抄送 (CC)'); ?></tr>
            </table>

            <?php foreach (['presale' => '售前通知', 'aftersale' => '售后通知'] as $type => $title):
                $has_custom = get_option("lisun_online_email_recipient_{$type}", '') || get_option("lisun_online_email_sender_name_{$type}", '') || get_option("lisun_online_email_sender_email_{$type}", '');
                ?>
            <div class="subsection" id="<?php echo $type; ?>Section">
                <div class="subsection-header" onclick="lisunToggleSubsection(this)">
                    <div class="subsection-header-left">
                        <span class="subsection-title"><?php echo $title; ?></span>
                        <span class="badge <?php echo $has_custom ? 'badge-blue' : 'badge-gray'; ?>"><?php echo $has_custom ? '已自定义' : '使用默认'; ?></span>
                    </div>
                    <svg class="icon toggle-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9l6 6 6-6"/></svg>
                </div>
                <div class="subsection-body">
                    <p class="card-subtitle" style="margin:6px 0 10px">留空的字段将自动使用上方默认发件人配置。</p>
                    <table class="form-table">
                        <tr><?php self::render_field_td("lisun_online_email_recipient_{$type}", '收件人'); ?></tr>
                        <tr><?php self::render_field_td("lisun_online_email_sender_name_{$type}", '发件人名称'); ?></tr>
                        <tr><?php self::render_field_td("lisun_online_email_sender_email_{$type}", '发件人邮箱'); ?></tr>
                        <tr><?php self::render_field_td("lisun_online_smtp_username_{$type}", 'SMTP 用户名'); ?></tr>
                        <tr><?php self::render_field_td("lisun_online_smtp_password_{$type}", 'SMTP 密码'); ?></tr>
                    </table>
                </div>
            </div>
            <?php endforeach; ?>
        </div>

        <details class="card"><summary>自定义 SMTP 服务器（可选）</summary>
            <p class="card-subtitle">配置外部 SMTP 服务器来发送线索通知邮件。留空则使用 WordPress 默认邮件服务。</p>
            <div class="smtp-presets">
                <strong>常用 SMTP 配置速查</strong><br>
                QQ邮箱 smtp.qq.com:465 SSL &nbsp;·&nbsp; 163邮箱 smtp.163.com:465 SSL &nbsp;·&nbsp; Gmail smtp.gmail.com:587 TLS<br>
                Outlook smtp.office365.com:587 TLS &nbsp;·&nbsp; 腾讯企业邮箱 smtp.exmail.qq.com:465 SSL<br>
                阿里企业邮箱 smtp.qiye.aliyun.com:465 SSL &nbsp;·&nbsp; Zoho smtp.zoho.com:587 TLS<br>
                <strong>密码请填写授权码/应用专用密码，不是邮箱登录密码！</strong>
            </div>
            <?php self::render_section_fields('lisun_online_smtp'); ?>
        </details>
        <?php
    }

    private static function render_tracking_policy() {
        $config = LISUN_Lead_Attribution::policy();
        $field = LISUN_Lead_Attribution::OPTION;
        ?>
        <div class="card" id="lisun-policy">
            <h3 class="card-title">归因与授权管理</h3>
            <p class="card-subtitle">只影响本插件新增的营销归因和访问轨迹，不影响聊天、提交表单或已有线索。</p>
            <label for="lisun-policy-mode">授权模式　</label>
            <select id="lisun-policy-mode" name="<?php echo esc_attr($field); ?>[mode]">
                <?php foreach (['zaraz' => 'Cloudflare Zaraz（默认）', 'wp' => 'WordPress Consent API', 'manual' => '独立模式', 'off' => '完全关闭'] as $value => $label): ?>
                    <option value="<?php echo esc_attr($value); ?>" <?php selected($config['mode'], $value); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <div data-policy="zaraz">
                <p>使用 Zaraz 的地区和访客选择。未取得授权时不采集对应数据。若同时启用 WordPress Consent API，也会检查其授权。</p>
                <details><summary style="cursor:pointer">高级设置 · Zaraz 用途 ID 和 Cookie 名称</summary>
                    <?php foreach (['ads_id' => '广告用途 ID', 'analytics_id' => '分析用途 ID', 'cookie' => '授权 Cookie 名'] as $key => $label): ?>
                        <p><label><?php echo esc_html($label); ?>　
                            <input type="text" required pattern="[A-Za-z0-9_\x2D]{1,80}" maxlength="80"
                                name="<?php echo esc_attr($field . '[' . $key . ']'); ?>" value="<?php echo esc_attr($config[$key]); ?>">
                        </label></p>
                    <?php endforeach; ?>
                    <p>两个用途 ID 必须不同。请保持与 Cloudflare 配置一致。</p>
                </details>
            </div>
            <div data-policy="wp">
                <p>分别读取 marketing 和 statistics。缺少 WordPress Consent API 时不采集。</p>
            </div>
            <div data-policy="manual">
                <p><strong>此模式不读取访客授权。</strong>请仅在已确认允许采集的环境使用。勾选后对该站所有访客生效。</p>
                <?php foreach (['ads' => '广告归因（点击 ID、UTM、留联记录）', 'analytics' => '访问分析（页面轨迹、IP、地理位置）'] as $key => $label): ?>
                    <p><label><input type="checkbox" name="<?php echo esc_attr($field . '[' . $key . ']'); ?>" value="1" <?php checked($config[$key]); ?>> <?php echo esc_html($label); ?></label></p>
                <?php endforeach; ?>
            </div>
            <div data-policy="off"><p>停止新增归因和访问轨迹。访客再次打开加载本插件脚本的页面时，清除两个追踪 Cookie。保留已有记录。</p></div>
            <p class="description">保存后请清理站点页面缓存。此设置不控制 WPForms 和其他插件自身的采集。</p>
        </div>
        <script>
        (function () {
            const root = document.getElementById('lisun-policy');
            const mode = root.querySelector('select');
            const ids = root.querySelectorAll('input[type=text]');
            function update() {
                root.querySelectorAll('[data-policy]').forEach(panel => {
                    panel.hidden = panel.dataset.policy !== mode.value;
                });
                ids.forEach(input => {
                    input.required = mode.value === 'zaraz';
                    if (!input.dataset.rule) input.dataset.rule = input.pattern;
                    if (input.required) input.pattern = input.dataset.rule;
                    else input.removeAttribute('pattern');
                });
                ids[1].setCustomValidity(mode.value === 'zaraz' && ids[0].value === ids[1].value ? '两个用途 ID 必须不同' : '');
            }
            ids.forEach(input => {
                input.addEventListener('input', update);
                input.addEventListener('invalid', () => root.querySelector('details').open = true);
            });
            mode.addEventListener('change', update);
            update();
        })();
        </script>
        <?php
    }

    private static function render_tab_forms() {
        $form_id = LISUN_Lead_Form::get_configured_form_id();
        self::render_tracking_policy();
        ?>
        <div class="card">
            <h3 class="card-title" style="margin-bottom:8px">WPForms 替代表单</h3>
            <p class="card-subtitle">插件会读取 WPForms 表单配置动态生成匹配的 HTML，替换原短代码输出。</p>
            <?php self::render_section_fields('lisun_online_lead_form'); ?>

            <?php if ($form_id > 0 && function_exists('wpforms')): ?>
            <div class="mapped-fields">
                <div class="mapped-fields-title">
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M20 6L9 17l-5-5"/></svg>
                    已从 WPForms #<?php echo (int)$form_id; ?> 读取到字段
                    <span class="badge badge-green" style="margin-left:auto">映射成功</span>
                </div>
                <div class="mapped-field-chips">
                    <?php
                    $wpforms_form = null;
                    try { if (function_exists('wpforms')) $wpforms_form = wpforms()->form->get($form_id); } catch(\Throwable $e) {}
                    if ($wpforms_form) {
                        $data = wpforms_decode($wpforms_form->post_content);
                        $flat = [];
                        foreach ($data['fields'] ?? [] as $f) {
                            $type = $f['type'] ?? 'text';
                            if ($type === 'layout' && !empty($f['columns'])) {
                                foreach ($f['columns'] as $col) {
                                    foreach ($col['fields'] ?? [] as $nid) {
                                        foreach ($data['fields'] as $nf) { if (($nf['id']??0) == $nid) { $flat[] = $nf; break; } }
                                    }
                                }
                            } elseif (!in_array($type, ['captcha','html','divider','pagebreak'])) {
                                $flat[] = $f;
                            }
                        }
                        foreach ($flat as $f) {
                            $name = LISUN_Lead_Form::label_to_input_name($f['label'] ?? '', $f['type'] ?? 'text', $f['id'] ?? 0);
                            $req = !empty($f['required']) ? ' <span class="req">必填</span>' : '';
                            echo '<span class="field-chip"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M20 6L9 17l-5-5"/></svg>' . esc_html($name) . $req . '</span>';
                        }
                    }
                    ?>
                </div>
                <p class="description" style="margin-top:8px">字段随 WPForms 表单结构自动同步，无需在此手动配置。如需增删字段，请前往 WPForms 编辑该表单。</p>
            </div>
            <?php endif; ?>
        </div>
        <div class="card">
            <h3 class="card-title" style="margin-bottom:12px">嵌入设置</h3>
            <?php self::render_section_fields('lisun_online_embed'); ?>
        </div>
        <?php
    }

    // ═══════════════════════════════════════════════
    // Main render
    // ═══════════════════════════════════════════════

    public static function render_settings() {
        if (!current_user_can('manage_options')) return;
        ?>
        <div class="wrap lisun-settings-v2">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
            <p class="subtitle">配置 LISUN AI 聊天机器人。短代码 <code>[lisun_chat]</code> 嵌入页面，<code>[lisun_lead_form]</code> 手动放置表单。</p>

            <form method="post" action="options.php" id="lisun-settings-form">
                <?php settings_fields('lisun_online_chat_options'); ?>

                <div class="nav-tab-wrapper">
                    <a class="nav-tab nav-tab-active" data-tab="overview" href="#overview">工作台</a>
                    <a class="nav-tab" data-tab="conversation" href="#conversation">客服管理</a>
                    <a class="nav-tab" data-tab="widget" href="#widget">外观与展示</a>
                    <a class="nav-tab" data-tab="knowledge" href="#knowledge">知识同步</a>
                    <a class="nav-tab" data-tab="notification" href="#notification">邮件通知</a>
                    <a class="nav-tab" data-tab="forms" href="#forms">表单与嵌入</a>
                    <a class="nav-tab" data-tab="engine" href="#engine">高级设置</a>
                    <div class="clear"></div>
                </div>

                <?php foreach (self::get_tabs() as $tab): ?>
                <div class="tab-panel<?php echo ($tab === 'overview') ? ' active' : ''; ?>" id="tab-<?php echo $tab; ?>">
                    <?php
                    switch ($tab) {
                        case 'overview':     self::render_tab_overview(); break;
                        case 'knowledge':    self::render_tab_knowledge(); break;
                        case 'engine':       self::render_tab_advanced(); break;
                        case 'conversation': self::render_tab_conversation(); break;
                        case 'widget':       self::render_tab_widget(); break;
                        case 'notification': self::render_tab_notification(); break;
                        case 'forms':        self::render_tab_forms(); break;
                    }
                    ?>
                    <?php if ($tab !== 'overview'): ?>
                    <div class="save-bar">
                        <?php submit_button('保存更改', 'primary', 'submit', false); ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </form>

            <?php if (function_exists('lisun_online_chat_default_prompt_presale')): ?>
            <input type="hidden" id="lisun_reset_presale" value="<?php echo esc_attr(lisun_online_chat_default_prompt_presale()); ?>">
            <input type="hidden" id="lisun_reset_aftersale" value="<?php echo esc_attr(lisun_online_chat_default_prompt_aftersale()); ?>">
            <?php endif; ?>
        </div>

        <style>
        /* ═══ LISUN Settings v2 — scoped to .lisun-settings-v2 ═══ */
        .lisun-settings-v2 { max-width:100% !important }
        .lisun-settings-v2 summary {cursor:pointer; font-size:14px; font-weight:600; color:#1d2327}
        .lisun-settings-v2 details:not(.card) {padding:15px 0; border-top:1px solid #e2e4e7}
        .lisun-settings-v2 details[open] > summary {margin-bottom:14px; color:#2271b1}
        .lisun-settings-v2 [data-open-tab] {margin:4px 8px 0 0}
        .lisun-settings-v2 .subtitle { color:#646970; margin:0 0 16px; font-size:12px }
        .lisun-settings-v2 .clear { clear:both }
        .lisun-settings-v2 .tab-panel { display:none }
        .lisun-settings-v2 .tab-panel.active { display:block; padding-top:12px }
        .lisun-settings-v2 .card { background:#fff; border:1px solid #c3c4c7; border-radius:4px; padding:20px; margin-bottom:16px; max-width:none }
        .lisun-settings-v2 .card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:16px; gap:12px }
        .lisun-settings-v2 .card-title { font-size:14px; font-weight:600; color:#1d2327; margin:0 }
        .lisun-settings-v2 .card-subtitle { font-size:12px; color:#646970; margin:4px 0 0 }
        .lisun-settings-v2 .stats-grid { display:grid; grid-template-columns:repeat(4,1fr); gap:12px; margin-bottom:16px }
        .lisun-settings-v2 .stat-box { background:#fff; border:1px solid #c3c4c7; border-radius:4px; padding:16px 20px; text-align:center }
        .lisun-settings-v2 .stat-number { font-size:26px; font-weight:600; line-height:1 }
        .lisun-settings-v2 .stat-label { font-size:12px; color:#646970; margin-top:6px }
        .lisun-settings-v2 .stat-blue { color:#2271b1 }
        .lisun-settings-v2 .stat-red { color:#d63638 }
        .lisun-settings-v2 .stat-green { color:#00a32a }
        .lisun-settings-v2 .stat-orange { color:#d54e21 }
        .lisun-settings-v2 .stats-footnote { font-size:11px; color:#8c8f94; margin:6px 2px 16px }
        .lisun-settings-v2 .two-col { display:grid; grid-template-columns:1fr 1fr; gap:16px }
        .lisun-settings-v2 .info-row { display:flex; flex-direction:column; gap:8px; font-size:12px; color:#646970 }
        .lisun-settings-v2 .info-row .row-item { display:flex; align-items:center; gap:6px; flex-wrap:wrap }
        .lisun-settings-v2 .badge { display:inline-block; padding:2px 8px; border-radius:12px; font-size:11px; font-weight:500; line-height:1.4; white-space:nowrap }
        .lisun-settings-v2 .badge-green { background:#edfaef; color:#00a32a }
        .lisun-settings-v2 .badge-gray { background:#f0f0f1; color:#646970 }
        .lisun-settings-v2 .badge-red { background:#fcf0f1; color:#d63638 }
        .lisun-settings-v2 .badge-blue { background:#f0f6fc; color:#2271b1 }
        .lisun-settings-v2 .badge-orange { background:#fdf2e9; color:#d54e21 }
        .lisun-settings-v2 .notice { padding:12px 16px; border-radius:4px; margin-bottom:16px; font-size:13px }
        .lisun-settings-v2 .notice-success { background:#edfaef; border-left:4px solid #00a32a }
        .lisun-settings-v2 .notice-warning { background:#fcf9e8; border-left:4px solid #dba617 }
        .lisun-settings-v2 .notice .meta { color:#646970; font-size:12px; margin-top:2px }
        .lisun-settings-v2 .smtp-presets { background:#f6f7f7; border:1px solid #c3c4c7; border-radius:4px; padding:12px; font-size:12px; color:#3c434a; line-height:1.8; margin-bottom:12px }
        .lisun-settings-v2 .smtp-presets strong { color:#d63638 }
        .lisun-settings-v2 .save-bar { margin-top:24px; padding-top:16px; border-top:1px solid #c3c4c7; display:flex; align-items:center; gap:12px }
        .lisun-settings-v2 .icon { width:14px; height:14px; vertical-align:-2px }
        .lisun-settings-v2 .description { font-size:12px; color:#646970; margin-top:4px }

        /* Provider list */
        .lisun-settings-v2 .provider-list { margin-top:12px }
        .lisun-settings-v2 .provider-item { border:1px solid #c3c4c7; border-radius:4px; margin-bottom:8px; background:#fff; transition:box-shadow .15s,border-color .15s,opacity .15s }
        .lisun-settings-v2 .provider-item.dragging { opacity:0.4 }
        .lisun-settings-v2 .provider-item.drag-over { border-color:#2271b1; box-shadow:0 0 0 1px #2271b1 }
        .lisun-settings-v2 .provider-item.disabled-provider { opacity:0.65 }
        .lisun-settings-v2 .provider-header { display:flex; justify-content:space-between; align-items:center; padding:10px 16px 10px 8px; cursor:pointer; user-select:none; gap:10px }
        .lisun-settings-v2 .provider-header:hover { background:#f6f7f7 }
        .lisun-settings-v2 .provider-header-left { display:flex; align-items:center; gap:10px; min-width:0 }
        .lisun-settings-v2 .drag-handle { cursor:grab; color:#a7aaad; padding:6px 4px; line-height:0; flex-shrink:0; touch-action:none }
        .lisun-settings-v2 .drag-handle:hover { color:#646970 }
        .lisun-settings-v2 .drag-handle:active { cursor:grabbing }
        .lisun-settings-v2 .order-badge { flex-shrink:0; width:24px; height:24px; border-radius:50%; background:#f0f0f1; color:#646970; font-size:11px; font-weight:600; display:flex; align-items:center; justify-content:center }
        .lisun-settings-v2 .provider-item[data-enabled="true"]:first-child .order-badge { background:#2271b1; color:#fff }
        .lisun-settings-v2 .provider-name-wrap { min-width:0 }
        .lisun-settings-v2 .provider-name { font-weight:500; color:#1d2327 }
        .lisun-settings-v2 .provider-role { font-size:11px; color:#8c8f94; margin-top:1px }
        .lisun-settings-v2 .provider-header-right { display:flex; align-items:center; gap:8px; flex-shrink:0 }
        .lisun-settings-v2 .provider-body { display:none; padding:4px 16px 16px 46px; border-top:1px solid #f0f0f1 }
        .lisun-settings-v2 .provider-item.open .provider-body { display:block }
        .lisun-settings-v2 .provider-item.open .provider-header { background:#f6f7f7 }
        .lisun-settings-v2 .toggle-icon { width:16px; height:16px; transition:transform .2s; color:#646970; flex-shrink:0 }
        .lisun-settings-v2 .provider-item.open .toggle-icon { transform:rotate(180deg) }
        .lisun-settings-v2 .provider-list-hint { font-size:12px; color:#646970; margin:10px 0 0; display:flex; align-items:center; gap:6px }
        .lisun-settings-v2 .provider-body .form-table { margin-top:0 }
        .lisun-settings-v2 .provider-body .form-table th { width:160px; padding:8px 10px 8px 0; font-size:12px }

        /* Switch */
        .lisun-settings-v2 .switch { position:relative; display:inline-block; width:32px; height:18px; flex-shrink:0 }
        .lisun-settings-v2 .switch input { opacity:0; width:0; height:0 }
        .lisun-settings-v2 .switch-slider { position:absolute; cursor:pointer; top:0; left:0; right:0; bottom:0; background-color:#c3c4c7; transition:.15s; border-radius:18px }
        .lisun-settings-v2 .switch-slider:before { position:absolute; content:""; height:14px; width:14px; left:2px; bottom:2px; background-color:#fff; transition:.15s; border-radius:50% }
        .lisun-settings-v2 .switch input:checked+.switch-slider { background-color:#00a32a }
        .lisun-settings-v2 .switch input:checked+.switch-slider:before { transform:translateX(14px) }

        /* Subsection */
        .lisun-settings-v2 .subsection { border:1px solid #dcdcde; border-radius:4px; margin-top:14px; background:#fcfcfc }
        .lisun-settings-v2 .subsection-header { display:flex; align-items:center; justify-content:space-between; padding:10px 14px; cursor:pointer; user-select:none; gap:10px }
        .lisun-settings-v2 .subsection-header:hover { background:#f6f7f7 }
        .lisun-settings-v2 .subsection-header-left { display:flex; align-items:center; gap:8px }
        .lisun-settings-v2 .subsection-title { font-weight:600; font-size:12.5px; color:#1d2327 }
        .lisun-settings-v2 .subsection-body { display:none; padding:4px 14px 14px; border-top:1px solid #eee }
        .lisun-settings-v2 .subsection.open .subsection-body { display:block }
        .lisun-settings-v2 .subsection.open .toggle-icon { transform:rotate(180deg) }

        /* Advanced toggle */
        .lisun-settings-v2 .advanced-toggle { display:flex; align-items:center; gap:6px; background:none; border:none; color:#2271b1; font-size:13px; cursor:pointer; padding:8px 0; font-family:inherit }
        .lisun-settings-v2 .advanced-toggle:hover { text-decoration:underline }
        .lisun-settings-v2 .advanced-panel { display:none; margin-top:8px }
        .lisun-settings-v2 .advanced-panel.open { display:block }

        /* Mapped fields */
        .lisun-settings-v2 .mapped-fields { border:1px solid #dcdcde; border-radius:4px; background:#fafafa; padding:12px 14px; margin-top:10px }
        .lisun-settings-v2 .mapped-fields-title { font-size:12px; font-weight:600; color:#1d2327; margin-bottom:8px; display:flex; align-items:center; gap:6px }
        .lisun-settings-v2 .mapped-field-chips { display:flex; flex-wrap:wrap; gap:6px }
        .lisun-settings-v2 .field-chip { display:inline-flex; align-items:center; gap:4px; background:#fff; border:1px solid #dcdcde; border-radius:3px; padding:3px 8px; font-size:12px; color:#3c434a }
        .lisun-settings-v2 .field-chip .req { color:#d63638; font-size:10px }
        .lisun-settings-v2 .field-chip svg { width:12px; height:12px; color:#00a32a; flex-shrink:0 }

        @media(max-width:782px){ .lisun-settings-v2 .stats-grid{grid-template-columns:repeat(2,1fr)} .lisun-settings-v2 .two-col{grid-template-columns:1fr} }
        </style>

        <script>
        var lisunNonce = '<?php echo wp_create_nonce('lisun_test_email'); ?>';
        var lisunCrawlNonce = '<?php echo wp_create_nonce('lisun_chunk_ajax'); ?>';

        // Tab switching
        (function(){
            var tabs = document.querySelectorAll('.lisun-settings-v2 .nav-tab');
            var panels = document.querySelectorAll('.lisun-settings-v2 .tab-panel');
            var active = localStorage.getItem('lisun_settings_tab') || 'overview';
            function switchTab(id) {
                tabs.forEach(function(t){ t.classList.toggle('nav-tab-active', t.dataset.tab === id); });
                panels.forEach(function(p){ p.classList.toggle('active', p.id === 'tab-' + id); });
                localStorage.setItem('lisun_settings_tab', id);
            }
            document.querySelectorAll('[data-open-tab]').forEach(function(b) {
                b.addEventListener('click', function() { switchTab(b.dataset.openTab); });
            });
            tabs.forEach(function(t){ t.addEventListener('click', function(e){ e.preventDefault(); switchTab(this.dataset.tab); }); });
            if (document.querySelector('.lisun-settings-v2 .nav-tab[data-tab="'+active+'"]')) switchTab(active); else switchTab('overview');
        })();

        // Provider toggle
        function lisunToggleProvider(header) { header.closest('.provider-item').classList.toggle('open'); }
        function lisunToggleProviderSwitch(sw) {
            var item = sw.closest('.provider-item');
            item.dataset.enabled = sw.checked ? 'true' : 'false';
            item.classList.toggle('disabled-provider', !sw.checked);
            var badge = item.querySelector('.provider-header-right .badge');
            if (sw.checked) { badge.textContent = '已启用'; badge.className = 'badge badge-green'; }
            else { badge.textContent = '已禁用'; badge.className = 'badge badge-gray'; }
            lisunRenumberProviders();
        }

        // Subsection toggle
        function lisunToggleSubsection(header) { header.closest('.subsection').classList.toggle('open'); }

        // Advanced toggle
        function lisunToggleAdvanced(btn) { btn.nextElementSibling.classList.toggle('open'); btn.classList.toggle('open'); }

        // Drag & drop
        (function(){
            var list = document.getElementById('providerList');
            if (!list) return;
            var dragEl = null;
            list.querySelectorAll('.provider-item').forEach(function(item){
                item.addEventListener('dragstart', function(e){
                    dragEl = item;
                    item.classList.add('dragging');
                    e.dataTransfer.effectAllowed = 'move';
                });
                item.addEventListener('dragend', function(){
                    item.classList.remove('dragging');
                    list.querySelectorAll('.provider-item').forEach(function(i){ i.classList.remove('drag-over'); });
                    lisunRenumberProviders();
                });
                item.addEventListener('dragover', function(e){ e.preventDefault(); if(item!==dragEl) item.classList.add('drag-over'); });
                item.addEventListener('dragleave', function(){ item.classList.remove('drag-over'); });
                item.addEventListener('drop', function(e){
                    e.preventDefault();
                    item.classList.remove('drag-over');
                    if(item===dragEl) return;
                    var items = Array.from(list.children);
                    var di = items.indexOf(dragEl), ii = items.indexOf(item);
                    if (di < ii) item.after(dragEl); else item.before(dragEl);
                    lisunRenumberProviders();
                });
            });

            // Switch changes
            list.querySelectorAll('.switch input').forEach(function(sw){
                sw.addEventListener('change', function(){ lisunToggleProviderSwitch(this); });
            });
        })();

        function lisunRenumberProviders(){
            var list = document.getElementById('providerList');
            if (!list) return;
            var items = Array.from(list.querySelectorAll('.provider-item'));
            var enabled = items.filter(function(i){ return i.dataset.enabled === 'true'; });
            var disabled = items.filter(function(i){ return i.dataset.enabled === 'false'; });
            enabled.concat(disabled).forEach(function(i){ list.appendChild(i); });
            var order = [];
            list.querySelectorAll('.provider-item').forEach(function(item, idx){
                item.querySelector('.order-badge').textContent = idx + 1;
                var slug = item.dataset.slug;
                order.push(slug);
                var role = item.querySelector('.provider-role');
                if (item.dataset.enabled !== 'true') role.textContent = '未启用，不参与 failover';
                else if (idx === 0) role.textContent = '主用引擎';
                else role.textContent = '备用引擎 #' + idx;
            });
            document.getElementById('lisun_provider_order').value = order.join(',');
        }

        // Crawl trigger button (bind both instances)
        ['lisun-trigger-crawl-btn','lisun-trigger-crawl-btn-2'].forEach(function(id){
            var btn = document.getElementById(id);
            var result = document.getElementById('lisun-crawl-result');
            if (!btn) return;
            btn.addEventListener('click', function(){
                btn.disabled = true; btn.textContent = '爬取中...';
                if (result) { result.textContent = ''; result.style.color = ''; }
                fetch(ajaxurl, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'action=lisun_trigger_crawl&_ajax_nonce='+lisunCrawlNonce })
                .then(function(r){ return r.json(); })
                .then(function(d){
                    if (result) { result.textContent = d.success ? d.data : ('Error: '+(d.data||'Unknown')); result.style.color = d.success ? 'green' : 'red'; }
                })
                .catch(function(e){ if(result){ result.textContent='Request failed: '+e.message; result.style.color='red'; } })
                .finally(function(){ btn.disabled=false; btn.textContent='立即爬取'; setTimeout(function(){location.reload()},2000); });
            });
        });

        // Overview test email button (top)
        (function(){
            var btn = document.getElementById('lisun-test-email-btn-top');
            if (!btn) return;
            btn.addEventListener('click', function(){
                btn.disabled = true; btn.textContent = '发送中...';
                var testEmail = document.getElementById('lisun_online_smtp_test_email');
                var body = 'action=lisun_test_email&_ajax_nonce=' + lisunNonce;
                if (testEmail && testEmail.value) body += '&test_recipient=' + encodeURIComponent(testEmail.value);
                fetch(ajaxurl, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:body })
                .then(function(r){ return r.json(); })
                .then(function(d){
                    alert(d.success ? (d.data || '发送成功！') : ('错误：' + (d.data || '未知错误')));
                })
                .catch(function(e){ alert('请求失败：' + e.message); })
                .finally(function(){ btn.disabled = false; btn.textContent = '测试邮件'; });
            });
        })();

        document.getElementById('lisun-preview').addEventListener('click', async function() {
            const output = document.getElementById('lisun-preview-result');
            const query = document.getElementById('lisun-preview-message').value.trim();
            if (!query) { output.textContent = '请输入一条模拟消息。'; return; }
            this.disabled = true;
            output.textContent = '正在判断…';
            try {
                const body = new URLSearchParams({
                    action: 'lisun_preview_route', _ajax_nonce: '<?php echo wp_create_nonce('lisun_preview_route'); ?>',
                    channel: document.getElementById('lisun-preview-channel').value, query
                });
                const response = await fetch(ajaxurl, {method:'POST', body});
                const result = await response.json();
                output.textContent = result.data || '无法预览，请检查模型连接。';
            } catch (_) { output.textContent = '请求失败，请稍后重试。'; }
            finally { this.disabled = false; }
        });

        // Overview test chat button
        (function(){
            var btn = document.getElementById('lisun-test-chat-btn');
            if (!btn) return;
            btn.addEventListener('click', function(){
                btn.disabled = true; btn.textContent = '测试中...';
                // Find first enabled provider and test it
                var firstEnabled = document.querySelector('#providerList .provider-item[data-enabled="true"]');
                var slug = firstEnabled ? firstEnabled.dataset.slug : 'deepseek';
                var body = 'action=lisun_test_' + slug + '&_ajax_nonce=' + lisunNonce;
                if (slug === 'deepseek') {
                    var overviewModel = document.getElementById('lisun_online_deepseek_model');
                    if (overviewModel) body += '&model=' + encodeURIComponent(overviewModel.value.trim());
                }
                fetch(ajaxurl, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:body })
                .then(function(r){ return r.json(); })
                .then(function(d){
                    alert(d.success ? (d.data || '连接成功！') : ('错误：' + (d.data || '未知错误')));
                })
                .catch(function(e){ alert('请求失败：' + e.message); })
                .finally(function(){ btn.disabled = false; btn.textContent = '测试模型连接'; });
            });
        })();

        // Test buttons
        function lisunSetupTestBtn(id,label){
            var btn=document.getElementById('lisun-test-'+id+'-btn'), result=document.getElementById('lisun-test-'+id+'-result');
            if(!btn||!result) return;
            btn.addEventListener('click',function(){
                btn.disabled=true; btn.textContent='测试中...'; result.textContent=''; result.style.color='';
                var body='action=lisun_test_'+id+'&_ajax_nonce='+lisunNonce;
                if(id==='email') body+='&test_recipient='+encodeURIComponent(document.getElementById('lisun_online_smtp_test_email').value);
                if(id==='deepseek'){
                    var modelField=document.getElementById('lisun_online_deepseek_model');
                    if(modelField) body+='&model='+encodeURIComponent(modelField.value.trim());
                }
                fetch(ajaxurl,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body})
                .then(function(r){return r.json()})
                .then(function(d){result.textContent=d.success?(d.data||'连接成功！'):('错误：'+(d.data||'未知错误'));result.style.color=d.success?'green':'red'})
                .catch(function(e){result.textContent='请求失败：'+e.message;result.style.color='red'})
                .finally(function(){btn.disabled=false;btn.textContent=(id==='email'?'发送测试邮件':'测试 '+label+' 连接')});
            });
        }
        ['deepseek','openai','anthropic','gemini','grok','doubao','email'].forEach(function(id){
            var label = id==='email'?'邮件':(id==='doubao'?'豆包':(id.charAt(0).toUpperCase()+id.slice(1)));
            lisunSetupTestBtn(id,label);
        });

        // Fetch API balance (on page load + every 5 minutes)
        (function(){
            var display = document.getElementById('lisun-balance-display');
            var badge = document.getElementById('lisun-balance-badge');
            if (!display) return;

            function fetchBalance() {
                fetch(ajaxurl, { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'action=lisun_check_balance&_ajax_nonce='+lisunNonce })
                .then(function(r){
                    if (!r.ok) { display.textContent = 'HTTP ' + r.status; display.style.color = '#8c8f94'; throw new Error('HTTP '+r.status); }
                    return r.json();
                })
                .then(function(d){
                    if (d.success && d.data) {
                        display.textContent = d.data.balance_text || '—';
                        display.style.color = d.data.low ? '#d63638' : '#00a32a';
                        if (d.data.low) {
                            badge.innerHTML = ' <span class="badge badge-red">低于 ¥500 预警线</span>';
                        } else {
                            badge.innerHTML = '';
                        }
                    } else {
                        display.textContent = '无法获取';
                        display.style.color = '#8c8f94';
                    }
                })
                .catch(function(e){ display.textContent = '请求失败: ' + e.message; display.style.color = '#8c8f94'; });
            }

            fetchBalance();
            setInterval(fetchBalance, 300000); // refresh every 5 minutes
        })();

        // Renumber on load
        if (document.getElementById('providerList')) { lisunRenumberProviders(); }
        // Open first enabled provider
        (function(){ var p=document.querySelector('#providerList .provider-item[data-enabled="true"]'); if(p) p.classList.add('open'); })();
        </script>
        <?php
    }

    /* ── AJAX Handlers ── */

    public static function ajax_preview_route() {
        check_ajax_referer('lisun_preview_route');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。', 403);
        $channel = sanitize_key($_POST['channel'] ?? '');
        $query = mb_substr(sanitize_text_field(wp_unslash($_POST['query'] ?? '')), 0, 800);
        if ($query === '') wp_send_json_error('请输入消息。', 400);
        $labels = [
            'search_knowledge' => '检索知识库', 'search_products' => '查找产品资料',
            'conversation' => '直接交流', 'search_manual' => '查阅已验证设备的说明书',
            'get_download_links' => '获取软件下载链接', 'warranty' => '读取保修状态',
            'clarify' => '补充询问', 'resolved' => '结束当前问题', 'request_support' => '建议转人工',
        ];
        $plan = LISUN_Chat_Orchestrator::preview($channel, $query);
        if (!$plan) wp_send_json_error('没有获得有效决策，实际接待将沿用原流程。');
        wp_send_json_success($labels[$plan['action']] . ' ' . ($plan['question'] ?? ''));
    }

    public static function ajax_test_email() {
        check_ajax_referer('lisun_test_email');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $test_recipient = sanitize_email($_POST['test_recipient'] ?? '');
        if (empty($test_recipient)) {
            wp_send_json_error('请在上方 SMTP 区域填写测试收件邮箱。');
        }

        $host     = get_option('lisun_online_smtp_host', '');
        $port     = (int) get_option('lisun_online_smtp_port', 465);
        $secure   = get_option('lisun_online_smtp_secure', 'ssl');
        $username = get_option('lisun_online_smtp_username', '');
        $password = get_option('lisun_online_smtp_password', '');

        if (empty($host)) {
            wp_send_json_error('SMTP 主机未配置。请先填写 SMTP 服务器信息。');
        }
        if (empty($username) || empty($password)) {
            wp_send_json_error('SMTP 用户名或密码未配置。');
        }

        $from_name  = get_option('lisun_online_email_sender_name', 'lisun online bot');
        $from_email = get_option('lisun_online_email_sender_email', get_option('admin_email'));

        if (empty($from_email)) {
            wp_send_json_error('发件人邮箱未配置。');
        }

        $subject = '[lisun online chat] 测试邮件';
        $body = '<h2>lisun online chat — SMTP 测试</h2><p>这是一封来自 lisun online chat 插件的测试邮件。</p><p>如果你收到此邮件，说明 SMTP 配置正确。</p><p><small>发送时间：' . current_time('mysql') . '</small></p>';

        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);

            // Enable debug output
            $mail->SMTPDebug  = 2;
            $mail->Debugoutput = function($str, $level) {
                error_log("[lisun online chat SMTP] [{$level}] {$str}");
            };

            $mail->isSMTP();
            $mail->Host       = $host;
            $mail->Port       = $port;
            $mail->SMTPAuth   = true;
            $mail->Username   = $username;
            $mail->Password   = $password;
            $mail->SMTPSecure = $secure;
            $mail->CharSet    = 'UTF-8';
            $mail->Timeout    = 15;

            // CRITICAL: From must match SMTP user for most providers (QQ, Gmail, etc.)
            $mail->setFrom($from_email, $from_name);
            $mail->addAddress($test_recipient);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $body;

            if (!$mail->send()) {
                wp_send_json_error('发送失败：' . ($mail->ErrorInfo ?: '未知错误'));
            }

            $debug_info = "服务器: {$host}:{$port}/{$secure}\n发件人: {$from_email}\n收件人: {$test_recipient}";
            error_log("[lisun online chat] Test email sent OK — {$host}:{$port} from={$from_email} to={$test_recipient}");
            wp_send_json_success("SMTP 连接成功，邮件已提交！\n\n{$debug_info}\n\n如果仍未收到，请检查：\n1. 垃圾邮件箱\n2. 发件人邮箱是否与 SMTP 用户一致\n3. QQ邮箱需使用授权码而非密码\n4. 阿里云/腾讯云需在控制台开放 465 端口");
        } catch (\Throwable $e) {
            error_log('[lisun online chat] Test email error: ' . $e->getMessage());
            wp_send_json_error('发送失败：' . $e->getMessage());
        }
    }

    public static function ajax_test_deepseek() {
        check_ajax_referer('lisun_test_email');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $api_key = get_option('lisun_online_deepseek_api_key', '');
        if (empty($api_key)) wp_send_json_error('DeepSeek API Key 未配置。');

        $posted_model = isset($_POST['model']) ? sanitize_text_field(wp_unslash($_POST['model'])) : '';
        $model = ($posted_model !== '' && preg_match('/^[A-Za-z0-9._-]{1,80}$/', $posted_model))
            ? $posted_model : get_option('lisun_online_deepseek_model', 'deepseek-flash');
        $response = wp_remote_post('https://api.deepseek.com/chat/completions', [
            'timeout' => 15,
            'headers' => ['Content-Type' => 'application/json', 'Authorization' => "Bearer {$api_key}"],
            'body' => json_encode([
                'model' => $model, 'max_tokens' => 10, 'temperature' => 0,
                'messages' => [['role' => 'user', 'content' => 'Hi, this is a connection test. Reply with just "OK".']],
            ]),
        ]);

        if (is_wp_error($response)) wp_send_json_error('连接失败：' . $response->get_error_message());
        $status = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if ($status !== 200) wp_send_json_error("DeepSeek API 错误：{$status}");
        if (empty($body['choices'][0]['message']['content'])) wp_send_json_error('DeepSeek 返回格式异常。');

        $reply = trim($body['choices'][0]['message']['content']);
        $returned = trim((string) ($body['model'] ?? ''));
        $model_label = $returned !== '' ? "请求模型: {$model}；API 返回: {$returned}" : "模型: {$model}";
        if ($returned !== '' && $returned !== $model) $model_label .= '（该名称为别名）';
        wp_send_json_success("连接成功！{$model_label}。回复: \"{$reply}\"");
    }

    private static function _test_provider($provider) {
        if (!$provider->has_credentials()) {
            return ['success' => false, 'message' => $provider->get_name() . ' API Key 未配置。'];
        }
        $system_prompt = "You are a helpful assistant. Reply with just \"OK\".";
        $messages = [['role' => 'user', 'content' => 'Hi, this is a connection test. Reply with just "OK".']];

        // For Doubao, try direct REST call to capture detailed error
        $response = $provider->call_api($system_prompt, $messages);
        if ($response === null) {
            // Try manual call for more details
            $endpoint = 'https://ark.cn-beijing.volces.com/api/v3/chat/completions';
            $all_msgs = array_merge(
                [['role' => 'system', 'content' => $system_prompt]],
                $messages
            );
            $body = [
                'model'       => $provider->get_model(),
                'messages'    => $all_msgs,
                'temperature' => $provider->get_temperature(),
                'max_tokens'  => $provider->get_max_tokens(),
            ];
            $resp = wp_remote_post($endpoint, [
                'timeout' => 15,
                'headers' => [
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $provider->get_api_key(),
                ],
                'body' => json_encode($body),
            ]);
            if (is_wp_error($resp)) {
                return ['success' => false, 'message' => '网络错误: ' . $resp->get_error_message()];
            }
            $code = wp_remote_retrieve_response_code($resp);
            $raw = wp_remote_retrieve_body($resp);
            return ['success' => false, 'message' => "HTTP {$code}: " . mb_substr($raw, 0, 200)];
        }
        return ['success' => true, 'message' => '连接成功！模型: ' . $provider->get_model() . '。回复: "' . $response . '"'];
    }

    public static function ajax_test_openai() {
        check_ajax_referer('lisun_test_email');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');
        $result = self::_test_provider(new LISUN_Online_Chat_OpenAI_Provider());
        $result['success'] ? wp_send_json_success($result['message']) : wp_send_json_error($result['message']);
    }

    public static function ajax_test_anthropic() {
        check_ajax_referer('lisun_test_email');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');
        $result = self::_test_provider(new LISUN_Online_Chat_Anthropic_Provider());
        $result['success'] ? wp_send_json_success($result['message']) : wp_send_json_error($result['message']);
    }

    public static function ajax_test_gemini() {
        check_ajax_referer('lisun_test_email');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');
        $result = self::_test_provider(new LISUN_Online_Chat_Gemini_Provider());
        $result['success'] ? wp_send_json_success($result['message']) : wp_send_json_error($result['message']);
    }

    public static function ajax_test_grok() {
        check_ajax_referer('lisun_test_email');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');
        $result = self::_test_provider(new LISUN_Online_Chat_Grok_Provider());
        $result['success'] ? wp_send_json_success($result['message']) : wp_send_json_error($result['message']);
    }

    public static function ajax_test_doubao() {
        check_ajax_referer('lisun_test_email');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');
        $result = self::_test_provider(new LISUN_Online_Chat_Doubao_Provider());
        $result['success'] ? wp_send_json_success($result['message']) : wp_send_json_error($result['message']);
    }

    /**
     * AJAX: Query API balance from enabled providers.
     * Currently supports DeepSeek. Falls back to "无法获取" for others.
     */
    public static function ajax_check_balance() {
        check_ajax_referer('lisun_test_email');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $order_str = get_option('lisun_online_provider_order', 'deepseek,openai,anthropic,gemini,grok,doubao');
        $order = array_map('trim', explode(',', $order_str));

        foreach ($order as $slug) {
            $enabled = get_option("lisun_online_{$slug}_enabled", '1');
            if ($enabled !== '1') continue;
            $api_key = get_option("lisun_online_{$slug}_api_key", '');
            if (empty($api_key)) continue;

            // Try DeepSeek balance API
            if ($slug === 'deepseek') {
                $resp = wp_remote_get('https://api.deepseek.com/user/balance', [
                    'timeout'  => 10,
                    'headers'  => [
                        'Accept'        => 'application/json',
                        'Authorization' => 'Bearer ' . $api_key,
                    ],
                ]);
                if (is_wp_error($resp)) {
                    error_log('[lisun] DeepSeek balance check network error: ' . $resp->get_error_message());
                    break;
                }
                $code = wp_remote_retrieve_response_code($resp);
                $body = json_decode(wp_remote_retrieve_body($resp), true);
                error_log('[lisun] DeepSeek balance API response — HTTP ' . $code . ': ' . wp_remote_retrieve_body($resp));

                if ($code === 200 && isset($body['balance_infos'])) {
                    $total = 0;
                    foreach ($body['balance_infos'] as $info) {
                        $total += floatval($info['total_balance'] ?? 0);
                    }
                    $balance_text = '¥' . number_format($total, 2);
                    $low = $total < 500;
                    wp_send_json_success([
                        'balance_text' => $balance_text,
                        'balance_raw'  => $total,
                        'low'          => $low,
                        'provider'     => 'DeepSeek',
                    ]);
                }
                // Non-200 or unexpected format — fall through
                error_log('[lisun] DeepSeek balance: unexpected response format or code=' . $code);
                break;
            }

            // Other providers: skip (no simple public balance API)
        }

        // No enabled provider with balance API support
        wp_send_json_success(['balance_text' => '—', 'low' => false]);
    }
}
