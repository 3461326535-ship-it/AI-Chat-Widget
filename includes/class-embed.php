<?php
class LISUN_Online_Chat_Embed {
    private static $inline_mode = false;
    private static $inline_container_id = '';

    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
        add_action('wp_footer', [__CLASS__, 'footer_hook']);
    }

    public static function enqueue_assets() {
        // Check if current page is excluded
        if (self::is_excluded()) return;

        // Also cover pages with standalone WPForms when the chat widget is disabled.
        if ((get_option('lisun_online_embed_enabled', '1') === '1' || self::has_shortcode() || function_exists('wpforms')) && apply_filters('lisun_lead_attribution_enabled', true)) {
            wp_register_script('lisun-journey', false, [], null, true);
            wp_enqueue_script('lisun-journey');
            $policy = LISUN_Lead_Attribution::policy();
            unset($policy['cookie']);
            wp_add_inline_script('lisun-journey', str_replace('__LISUN_POLICY__', wp_json_encode($policy), self::tracking_js()));
        }
        $enabled = get_option('lisun_online_embed_enabled', '1');
        if ($enabled !== '1' && !self::has_shortcode()) return;

        // Use relative paths so assets work on GTranslate subdomains
        $plugin_slug = 'lisun-online-chat';
        $js_ver = LISUN_ONLINE_CHAT_VERSION;
        $asset_base = '/wp-content/plugins/' . $plugin_slug . '/assets/js/';
        wp_enqueue_style('lisun-online-chat', self::scoped_css_url(), [], $js_ver);
        // .20: chat replies consume messages[] from the API (several bubbles, typed);
        // bump also busts the Cloudflare cache for the script.
        wp_enqueue_script('lisun-online-chat', $asset_base . 'lisun-chat.js', [], $js_ver . '.26', true);
        wp_enqueue_script('lisun-online-upload', $asset_base . 'lisun-upload.js', [], LISUN_ONLINE_CHAT_VERSION . '.13', true);
        wp_enqueue_style('lisun-online-upload', $asset_base . 'lisun-upload.css', [], LISUN_ONLINE_CHAT_VERSION . '.13');

        $default_logo = '/wp-content/plugins/' . $plugin_slug . '/assets/logo.png';

        $config = [
            'apiUrl' => '/wp-json/lisun/v1',
            'primaryColor' => get_option('lisun_online_widget_primary_color', '#0088cc'),
            'headerTitle' => get_option('lisun_online_widget_header_title', 'LISUN Customer Support'),
            'headerSubtitle' => get_option('lisun_online_widget_header_subtitle', "We're online and here to help!"),
            'footerText' => get_option('lisun_online_widget_footer_text', ''),
            'logoUrl' => get_option('lisun_online_widget_logo_url', '') ?: $default_logo,
            'welcomeMsg' => get_option('lisun_online_widget_welcome_msg', ''),
            'nudgeMsg' => get_option('lisun_online_widget_nudge_msg', ''),
            'closeMsg' => get_option('lisun_online_widget_close_msg', ''),
            'aftersaleNudgeMsg' => get_option('lisun_online_widget_nudge_msg_aftersale',
                "Do you have any other questions? If not, I'll wrap up and send your inquiry to our service team."),
            'aftersaleCloseMsg' => get_option('lisun_online_widget_close_msg_aftersale',
                "Your inquiry has been submitted! Our service team will reach out within 24 hours. Please keep an eye on your inbox. If you have urgent questions, email Sales@Lisungroup.com directly. Have a great day!"),
            'fallbackMsg' => get_option('lisun_online_fallback_msg',
                "Sorry, I'm having a temporary connection issue — please try again in a moment."),
            'nudgeMin' => (int) get_option('lisun_online_inactivity_nudge_min', 3),
            'closeMin' => (int) get_option('lisun_online_inactivity_close_min', 5),
            'proactiveDelay' => (int) get_option('lisun_online_proactive_delay', 120),
            'proactiveMessage' => get_option('lisun_online_proactive_message', ''),
            'chunkDelayBase' => (int) get_option('lisun_online_chunk_delay_base', 600),
            'chunkDelayPerChar' => (int) get_option('lisun_online_chunk_delay_per_char', 60),
            'chunkDelayMax' => (int) get_option('lisun_online_chunk_delay_max', 8000),
            'nonce' => wp_create_nonce('wp_rest'),
            'messageBufferMs' => 6000,
            'countryCode' => self::detect_country_code(),
            'presaleAgentName' => get_option('lisun_online_presale_agent_name', 'Sam'),
            'presaleAgentTitle' => get_option('lisun_online_presale_agent_title', 'Sales Supervisor'),
            'aftersaleAgentName' => get_option('lisun_online_aftersale_agent_name', 'Jacky'),
            'aftersaleAgentTitle' => get_option('lisun_online_aftersale_agent_title', 'Service Support Engineer'),
            'presaleGreeting' => get_option('lisun_online_presale_greeting', "Good day {name}, this is {agent_name}, the {agent_title} here. What kind of test instruments are you looking for? Also, what specific products do you need to test?"),
            'aftersaleGreeting' => get_option('lisun_online_aftersale_greeting', "Hi {name}, this is {agent_name}, the {agent_title} here. To get started, could you please provide your PI number? You can find it on the Warranty Card. Thanks!"),
        ];
        if (self::$inline_mode) {
            $config['inline'] = true;
            $config['containerId'] = self::$inline_container_id;
        }
        wp_add_inline_script('lisun-online-chat', 'window.LISUN_CHAT_CONFIG=' . json_encode($config) . ';', 'before');

        // Inquiry Type select — custom arrow nudged left
        wp_add_inline_style('lisun-online-chat',
            '#lisun-chat-root select.prechat-input{'
            . '-webkit-appearance:none!important;appearance:none!important;'
            . 'background-image:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%2710%27 height=%276%27 fill=%27none%27%3E%3Cpath d=%27M1 1l4 4 4-4%27 stroke=%27%238e8e93%27 stroke-width=%271.5%27 stroke-linecap=%27round%27 stroke-linejoin=%27round%27/%3E%3C/svg%3E")!important;'
            . 'background-repeat:no-repeat!important;'
            . 'background-position:right 14px center!important;'
            . 'padding-right:34px!important;'
            . '}'
        );

        // Panel z-index — override compiled CSS 9998 → match FAB level
        // so the panel isn't covered by host site sticky nav (common z-index 10000+)
        wp_add_inline_style('lisun-online-chat',
            '.chat-panel,.fab-tooltip{z-index:2147483645!important;}'
        );

        // Mobile (≤480px): panel goes fullscreen
        wp_add_inline_style('lisun-online-chat',
            '@media(max-width:480px){'
            . '.chat-panel{'
            . 'width:100vw!important;height:100dvh!important;max-height:100dvh!important;'
            . 'bottom:0!important;right:0!important;border-radius:0!important;'
            . 'padding-bottom:env(safe-area-inset-bottom,0px)!important;'
            . '}'
            . '.chat-fab{bottom:16px!important;right:16px!important;}'
            . '.fab-tooltip{right:8px!important;bottom:88px!important;max-width:calc(100vw-24px)!important;}'
            . '}'
        );

    }

    /**
     * Generate vanilla JS tracking snippet for visitor journey.
     *
     * Sets cookies readable by PHP on subsequent REST API calls:
     *   lisun_landing — first, last and most recent paid touch
     *   lisun_visits  — [{url, ts}, ...] (capped at 20)
     */
    private static function tracking_js() {
        return <<<'JS'
(function () {
    const ttl = 30 * 86400000;
    const secure = location.protocol === 'https:' ? ';Secure' : '';
    function read(name, fallback) {
        try {
            const value = document.cookie.split('; ').find(v => v.startsWith(name + '='));
            return value ? JSON.parse(decodeURIComponent(value.slice(name.length + 1))) : fallback;
        } catch (_) { return fallback; }
    }
    function write(name, value, days) {
        const encoded = encodeURIComponent(JSON.stringify(value));
        if (encoded.length > 3100) return false;
        document.cookie = name + '=' + encoded + ';path=/;SameSite=Lax;max-age=' + days * 86400 + secure;
        return true;
    }
    function captureAds(now, url, fresh) {
        const params = new URLSearchParams(location.search);
        let ref = '';
        try {
            const from = new URL(document.referrer);
            if (from.origin !== location.origin) ref = (from.origin + from.pathname).slice(0, 200);
        } catch (_) {}
        const ids = {}, utm = {};
        for (const k of ['gclid','gbraid','wbraid','yclid','msclkid']) {
            const v = params.get(k);
            if (v && /^[a-zA-Z0-9_.~-]{1,512}$/.test(v)) ids[k] = v;
        }
        for (const k of ['utm_source','utm_medium','utm_campaign','utm_term','utm_content']) {
            if (params.get(k)) utm[k] = params.get(k).slice(0, 150);
        }
        const hit = {url, referrer:ref, ts:now, utm, ids};
        const old = read('lisun_landing', {}) || {};
        if (typeof old.url === 'string' && old.ts && !old.last) old.last = {url:old.url.split(/[?#]/)[0], ts:old.ts, utm:old.utm || {}, referrer:old.referrer || ""};
        if (old.last === 'first') old.last = old.first;
        if (old.paid === 'first') old.paid = old.first;
        if (old.paid === 'last') old.paid = old.last;
        const first = fresh(old.first) ? old.first : hit;
        const entry = !document.referrer || ref || Object.keys(ids).length || Object.keys(utm).length;
        const last = entry || !fresh(old.last) ? hit : old.last;
        const paid = Object.keys(ids).length || /^(cpc|ppc|paid|paid_search|paid_social|display)$/i.test(utm.utm_medium || '')
            ? hit : (fresh(old.paid) ? old.paid : null);
        // Equal touches share one copy, keeping the request headers bounded.
        const state = {page:{url, ts:now}, first, last:last.ts === first.ts ? 'first' : last,
            paid:paid && (paid.ts === first.ts ? 'first' : paid.ts === last.ts ? 'last' : paid)};
        if (!write('lisun_landing', state, 30)) {
            for (const v of [first,last,paid].filter(Boolean)) {
                v.url = v.url.slice(0,140);
                v.referrer = '';
                for (const key of Object.keys(v.utm || {})) v.utm[key] = String(v.utm[key]).slice(0,30);
            }
            if (!write('lisun_landing', state, 30)) {
                // Avoid stale attribution when even shortened URLs do not fit.
                write('lisun_landing', {}, 0);
            }
        }
    }
    function captureVisits(now, url, fresh) {
        const raw = read('lisun_visits', []);
        const visits = Array.isArray(raw) ? raw.filter(fresh).slice(-19) : [];
        const prev = visits[visits.length-1];
        if (!prev || prev.url !== url || now - prev.ts > 3000) {
            visits.push({url, ts:now, title:document.title.slice(0,100)});
        }
        while (visits.length && !write('lisun_visits', visits, 30)) visits.shift();
    }

    const policy = __LISUN_POLICY__;
    let ads = false, analytics = false;
    function syncConsent() {
        let nextAds = false, nextAnalytics = false;
        const hasWP = typeof window.wp_has_consent === 'function';
        if (policy.mode === 'zaraz') {
            const api = window.zaraz && window.zaraz.consent;
            if (!api || !api.APIReady || typeof api.getAll !== 'function') return;
            const choices = api.getAll() || {};
            nextAds = choices[policy.ads_id] === true && (!hasWP || window.wp_has_consent('marketing'));
            nextAnalytics = choices[policy.analytics_id] === true && (!hasWP || window.wp_has_consent('statistics'));
        } else if (policy.mode === 'wp') {
            if (!hasWP) return;
            nextAds = !!window.wp_has_consent('marketing');
            nextAnalytics = !!window.wp_has_consent('statistics');
        } else if (policy.mode === 'manual') {
            nextAds = policy.ads;
            nextAnalytics = policy.analytics;
        }
        if (!nextAds) write('lisun_landing', {}, 0);
        if (!nextAnalytics) write('lisun_visits', [], 0);
        if ((nextAds && !ads) || (nextAnalytics && !analytics)) {
            const now = Date.now();
            const url = (location.origin + location.pathname).slice(0, 500);
            const fresh = v => v && typeof v.url === 'string' && v.ts > now - ttl && v.ts <= now;
            if (nextAds && !ads) captureAds(now, url, fresh);
            if (nextAnalytics && !analytics) captureVisits(now, url, fresh);
        }
        ads = nextAds;
        analytics = nextAnalytics;
    }
    if (policy.mode === 'zaraz') {
        document.addEventListener('zarazConsentAPIReady', syncConsent);
        document.addEventListener('zarazConsentChoicesUpdated', syncConsent);
    }
    if (policy.mode === 'wp' || policy.mode === 'zaraz') {
        document.addEventListener('wp_listen_for_consent_change', syncConsent);
        document.addEventListener('wp_consent_type_defined', syncConsent);
        document.addEventListener('DOMContentLoaded', syncConsent);
    }
    syncConsent();
})();
JS;
    }

    private static function has_shortcode() {
        global $post;
        return is_a($post, 'WP_Post') && has_shortcode($post->post_content, 'lisun_chat');
    }

    /**
     * Check if current page/post is in the exclude list.
     *
     * @return bool True if excluded
     */
    private static function is_excluded() {
        $exclude = get_option('lisun_online_embed_exclude_pages', '');
        if (empty($exclude)) return false;

        $exclude_ids = array_map('trim', explode(',', $exclude));
        $exclude_ids = array_filter($exclude_ids, 'is_numeric');

        if (empty($exclude_ids)) return false;

        $current_id = get_queried_object_id();
        return in_array((string) $current_id, $exclude_ids, true);
    }

    public static function shortcode($atts) {
        $atts = shortcode_atts(['inline' => '0'], $atts, 'lisun_chat');
        $is_inline = ($atts['inline'] === '1');

        if ($is_inline) {
            self::$inline_mode = true;
            self::$inline_container_id = 'lisun-chat-inline-' . uniqid();
            return '<div id="' . self::$inline_container_id . '" class="lisun-chat-inline-container" style="min-height:520px;max-width:520px;margin:0 auto;"></div>';
        }

        return '<div id="lisun-chat-shortcode-mount" data-lisun-chat></div>';
    }

    public static function footer_hook() {
        echo '<div id="lisun-chat-root"></div>';
        echo '<script>!function(){var r=document.getElementById("lisun-chat-root");if(!r)return;var p=r;while(p){var s=getComputedStyle(p);if((s.position!=="static"&&s.zIndex!=="auto")||p===document.body){p.style.setProperty("z-index","2147483640","important");p.style.setProperty("isolation","isolate","important");if(p===document.body)break}p=p.parentElement}document.body.appendChild(r)}();</script>';
    }

    /**
     * Generate a scope-contained copy of the chat CSS.
     *
     * Only the Tailwind preflight / reset rules (the bare element selectors
     * like img, svg, *, body, etc. at the top of the file) are wrapped in a
     * CSS @scope block so they apply only inside #lisun-chat-root.
     *
     * Utility classes (already prefixed with #lisun-chat-root) and component
     * styles (.chat-fab, .chat-panel, .msg-bubble-*, etc.) are left as-is
     * because the FAB button and tooltip are rendered as direct children of
     * <body> — outside #lisun-chat-root — and must not be scoped away.
     *
     * The scoped file is cached alongside the original and regenerated
     * automatically when the original CSS changes.
     *
     * @return string  URL to the scoped CSS file (or original on failure)
     */
    private static function scoped_css_url() {
        $plugin_slug = 'lisun-online-chat';
        $src  = WP_PLUGIN_DIR . '/' . $plugin_slug . '/assets/js/lisun-chat.css';
        $dest = WP_PLUGIN_DIR . '/' . $plugin_slug . '/assets/js/lisun-chat-scoped.css';
        $url  = '/wp-content/plugins/' . $plugin_slug . '/assets/js/lisun-chat-scoped.css';
        $fallback_url = '/wp-content/plugins/' . $plugin_slug . '/assets/js/lisun-chat.css';

        if (!file_exists($src)) return $fallback_url;

        $src_mtime = filemtime($src);

        // Regenerate only when the source is newer than the cached copy
        if (!file_exists($dest) || filemtime($dest) < $src_mtime) {
            $css = @file_get_contents($src);
            if ($css === false) return $fallback_url;

            // Split the stylesheet at the first scoped utility class.
            // Everything before this marker is the Tailwind preflight
            // (bare element selectors that destroy host page layout).
            // Everything from this marker onward is either already-scoped
            // utilities (.sr-only, .fixed, .flex, …) or custom component
            // styles (.chat-fab, .chat-panel, .msg-bubble-*, …) that
            // target elements both inside and outside #lisun-chat-root.
            $marker = '#lisun-chat-root .sr-only';
            $pos = strpos($css, $marker);

            if ($pos === false) {
                // Marker not found — CSS structure changed?
                // Fall back to the unscoped file.
                error_log('LISUN Online Chat: CSS scoping marker not found in ' . $src);
                return $fallback_url;
            }

            $preflight = substr($css, 0, $pos);
            $rest      = substr($css, $pos);

            // Wrap only the preflight in @scope so its bare selectors
            // (img, svg, *, body, h1…h6, etc.) are contained inside
            // #lisun-chat-root and do not affect the host page.
            $scoped = '@scope (#lisun-chat-root) {' . "\n" . $preflight . "\n" . '}' . "\n" . $rest;

            if (@file_put_contents($dest, $scoped) === false) {
                // Directory not writable — fall back to the unscoped file
                // and let the admin know via error_log.
                error_log('LISUN Online Chat: Cannot write scoped CSS to ' . $dest);
                return $fallback_url;
            }
        }

        return $url;
    }

    /**
     * Detect visitor country code server-side.
     * Uses Cloudflare CF-IPCountry header when available (instant, free),
     * falls back to ipgeolocation.io API (cached 30 days per IP).
     *
     * @return string|null  ISO 3166-1 alpha-2 code (e.g. "CN", "US") or null
     */
    private static function detect_country_code() {
        // 1. Cloudflare header — instant, no API call
        if (!empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
            $cc = strtoupper(trim($_SERVER['HTTP_CF_IPCOUNTRY']));
            if (strlen($cc) === 2) return $cc;
        }

        $ip = self::get_client_ip();

        // 2. Fall back to ipgeolocation.io via lookup_geo()
        $geo = LISUN_Online_Chat_Session::lookup_geo($ip);
        $cc = $geo['countryCode'] ?? null;
        if ($cc && strlen($cc) === 2) return strtoupper($cc);

        // 3. ipapi.co fallback (server-side, no Cloudflare blocking)
        return self::ipapi_lookup($ip);
    }

    /**
     * Resolve the real client IP from server vars.
     *
     * @return string
     */
    private static function get_client_ip() {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $forwarded = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($forwarded[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
        if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
            $ip = trim($_SERVER['HTTP_CLIENT_IP']);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }

    /**
     * Lookup country code via ipapi.co (server-side, no Cloudflare blocking).
     *
     * @param string $ip
     * @return string|null ISO 3166-1 alpha-2 or null
     */
    private static function ipapi_lookup($ip) {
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
}

function lisun_chat_embed() {
    echo do_shortcode('[lisun_chat]');
}
