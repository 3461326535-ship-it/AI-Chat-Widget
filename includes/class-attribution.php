<?php
/** Visitor-supplied attribution is evidence, never a verified ad conversion. */
class LISUN_Lead_Attribution {
    const IDS = ['gclid','gbraid','wbraid','yclid','msclkid'];
    const UTM = ['utm_source','utm_medium','utm_campaign','utm_term','utm_content'];

    const OPTION = 'lisun_online_tracking_policy';
    const DEFAULTS = [
        'mode' => 'zaraz', 'ads' => false, 'analytics' => false,
        'ads_id' => 'Encx', 'analytics_id' => 'uzbE', 'cookie' => 'cf_consent',
    ];

    public static function sanitize_policy($input) {
        $policy = self::DEFAULTS;
        $mode = $input['mode'] ?? '';
        $policy['mode'] = in_array($mode, ['zaraz','wp','manual','off'], true) ? $mode : 'off';
        foreach (['ads','analytics'] as $key) {
            $policy[$key] = $policy['mode'] === 'manual' && in_array($input[$key] ?? false, [true, '1', 1], true);
        }
        foreach (['ads_id','analytics_id','cookie'] as $key) {
            $value = $input[$key] ?? $policy[$key];
            if (is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $value)) $policy[$key] = $value;
            elseif ($policy['mode'] === 'zaraz') $policy['mode'] = 'off';
        }
        if ($policy['mode'] === 'zaraz' && $policy['ads_id'] === $policy['analytics_id']) $policy['mode'] = 'off';
        return $policy;
    }

    public static function policy() {
        return self::sanitize_policy(get_option(self::OPTION, self::DEFAULTS));
    }

    // Recheck on submission, including WPForms fields populated by other plugins.
    public static function enabled($purpose = 'ads') {
        if (!in_array($purpose, ['ads','analytics'], true) || !apply_filters('lisun_lead_attribution_enabled', true)) return false;
        $config = self::policy();
        $category = $purpose === 'ads' ? 'marketing' : 'statistics';
        switch ($config['mode']) {
            case 'manual':
                return $config[$purpose];
            case 'wp':
                return function_exists('wp_has_consent') && wp_has_consent($category);
            case 'zaraz':
                $choices = self::cookie(apply_filters('lisun_zaraz_consent_cookie', $config['cookie']));
                if (($choices[$config[$purpose . '_id']] ?? null) !== true) return false;
                return !function_exists('wp_has_consent') || wp_has_consent($category);
            default:
                return false;
        }
    }

    private static function cookie($name) {
        // PHP already URL-decodes cookies. A second decode corrupts literal plus signs.
        $raw = $_COOKIE[$name] ?? '';
        if (!is_string($raw) || strlen($raw) > 4096) return [];
        $data = json_decode(wp_unslash($raw), true, 8);
        return is_array($data) ? $data : [];
    }

    private static function page($url) {
        if (!is_string($url)) return '';
        $clean = preg_split('/[?#]/', $url, 2)[0];
        return preg_match('~^https?://~i', $clean) ? esc_url_raw(mb_substr($clean, 0, 512), ['http','https']) : '';
    }

    private static function ids($input) {
        $ids = [];
        foreach (self::IDS as $key) {
            $v = $input[$key] ?? '';
            if (is_string($v) && preg_match('/^[A-Za-z0-9_.~-]{1,512}$/D', $v)) $ids[$key] = $v;
        }
        return $ids;
    }

    private static function visit($v) {
        if (!is_array($v) || !is_numeric($v['ts'] ?? null)) return [];
        $ts = (float) $v['ts'];
        $url = self::page($v['url'] ?? '');
        if (!$url || $ts < (time() - 30 * DAY_IN_SECONDS) * 1000 || $ts > (time() + 300) * 1000) return [];
        $title = is_string($v['title'] ?? null) ? mb_substr(sanitize_text_field($v['title']), 0, 100) : '';
        return compact('url','ts','title');
    }

    public static function visits() {
        if (!self::enabled('analytics')) return [];
        return array_values(array_filter(array_map([self::class, 'visit'], array_slice(self::cookie('lisun_visits'), -20))));
    }

    public static function touches() {
        if (!self::enabled()) return [];
        $raw = self::cookie('lisun_landing');
        if (isset($raw['url'])) $raw = ['last' => $raw]; // Previous widget version.
        $out = [];
        foreach (['first','last','paid'] as $key) {
            $v = $raw[$key] ?? null;
            if (is_string($v) && isset($out[$v])) {
                $out[$key] = $out[$v];
                continue;
            }
            $hit = self::visit($v);
            if (!$hit) continue;
            $hit['referrer'] = self::page($v['referrer'] ?? '');
            $hit['ids'] = self::ids($v['ids'] ?? []);
            $hit['utm'] = [];
            foreach (self::UTM as $field) {
                $value = $v['utm'][$field] ?? '';
                if (is_string($value) && $value !== '') $hit['utm'][$field] = mb_substr(sanitize_text_field($value), 0, 150);
            }
            $out[$key] = $hit;
        }
        return $out;
    }

    private static function form_ids($fields, $form) {
        $ids = [];
        foreach ($fields as $index => $field) {
            $config = $form['fields'][$index] ?? [];
            foreach ([$field['name'] ?? '', $config['label'] ?? '', $config['admin_label'] ?? ''] as $name) {
                $key = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $name));
                if (in_array($key, self::IDS, true)) $ids[$key] = $field['value'] ?? '';
            }
        }
        return self::ids($ids);
    }

    public static function load($sid) {
        global $wpdb;
        $raw = $wpdb->get_var($wpdb->prepare("SELECT lead_attribution FROM {$wpdb->prefix}lisun_profiles WHERE session_id=%s", $sid));
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : [];
    }

    // Write separately so profile updates and the public chat API never carry raw IDs.
    public static function record($sid, $via, $fields = [], $entry_id = 0, $form = []) {
        global $wpdb;
        if (!self::enabled()) return;
        $touches = self::touches();
        $visits = self::visits();
        $page = self::visit(self::cookie('lisun_landing')['page'] ?? null);
        $last = end($visits);
        if (!$page || ($last && $last['url'] === $page['url'])) $page = $last ?: [];
        // 线索 ID 是 profiles.lead_id 一列（见 class-session.php save_profile）。
        // 归因快照不再自己生成第二个 lead UUID；旧快照里的 lead 由迁移抄到 lead_id。
        $snapshot = [
            'via' => $via, 'time' => time(),
            'page' => $page, 'touches' => $touches,
        ];
        $entry_id = absint($entry_id);
        $entry = ['form' => absint($form['id'] ?? 0), 'time' => time(), 'ids' => self::form_ids($fields, $form)];
        if ($via === 'wpforms' && $entry_id) $snapshot['entries'][$entry_id] = $entry;
        if ($via === 'wpforms') $snapshot['form_ids'] = $entry['ids'];

        // First accepted contact wins. Subsequent WPForms entries remain independently traceable.
        $table = $wpdb->prefix . 'lisun_profiles';
        $created = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET lead_attribution=%s WHERE session_id=%s AND lead_attribution IS NULL",
            wp_json_encode($snapshot), $sid
        ));
        if ($created !== 0 || !$entry_id || $via !== 'wpforms') return;
        for ($try = 0; $try < 3; $try++) {
            $old = self::load($sid);
            if (!$old || isset($old['entries'][$entry_id])) return;
            $new = $old;
            $new['entries'][$entry_id] = $entry;
            if (count($new['entries']) > 20) {
                $new['entries'] = array_slice($new['entries'], 0, 1, true) + array_slice($new['entries'], -19, null, true);
            }
            if ($wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET lead_attribution=%s WHERE session_id=%s AND lead_attribution=%s",
                wp_json_encode($new), $sid, wp_json_encode($old)
            )) !== 0) break;
        }
    }

    public static function channel($hit) {
        $ids = $hit['ids'] ?? [];
        $channels = [];
        if (array_intersect(['gclid','gbraid','wbraid'], array_keys($ids))) $channels[] = 'Google Ads';
        if (isset($ids['yclid'])) $channels[] = 'Yandex Direct';
        if (isset($ids['msclkid'])) $channels[] = 'Microsoft Ads';
        if ($channels) return implode(' / ', $channels);
        $utm = $hit['utm'] ?? [];
        $label = implode(' / ', array_filter([$utm['utm_source'] ?? '', $utm['utm_medium'] ?? '']));
        return $label ?: (parse_url($hit['referrer'] ?? '', PHP_URL_HOST) ?: '直接访问或来源未知');
    }
}
