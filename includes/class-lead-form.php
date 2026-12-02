<?php
/**
 * Standalone Lead Form — Replacement for configurable WPForms form
 *
 * Reads WPForms form configuration dynamically and generates matching HTML.
 * Falls back to hardcoded form when WPForms is unavailable.
 *
 * Auto-detects [wpforms id="<configured_id>"] shortcodes and replaces them in-place.
 * Form and FAB button coexist on the same page.
 */

class LISUN_Lead_Form {

    public static function init() {
        add_shortcode('lisun_lead_form', [__CLASS__, 'shortcode']);
        add_filter('pre_do_shortcode_tag', [__CLASS__, 'intercept_wpforms_shortcode'], 10, 4);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_assets']);
        // Ensure WPForms frontend CSS loads even though shortcode interception
        // prevents WPForms from detecting the form
        add_filter('wpforms_frontend_assets_header_force_load', [__CLASS__, 'maybe_force_wpforms_css']);

        // Register a dummy [wpforms] shortcode when WPForms plugin is not active,
        // so that get_shortcode_regex() still matches [wpforms id="..."] and our
        // pre_do_shortcode_tag filter can intercept it to render the fallback form.
        // Without this, [wpforms] shows as raw text when WPForms is disabled.
        if (!function_exists('wpforms')) {
            add_shortcode('wpforms', '__return_empty_string');
        }
    }

    /**
     * Force WPForms CSS to load on product pages where our replacement form appears.
     *
     * @param bool $force Current force-load value.
     * @return bool
     */
    public static function maybe_force_wpforms_css($force) {
        if ($force) return $force;
        // Force WPForms CSS on product pages (the primary location of the lead form)
        if (is_singular('products')) return true;
        // Also force if the page contains our shortcode
        global $post;
        if (is_a($post, 'WP_Post') && has_shortcode($post->post_content, 'lisun_lead_form')) return true;
        return $force;
    }

    /**
     * Get the configured form ID from options.
     *
     * @return int
     */
    public static function get_configured_form_id() {
        $id = get_option('lisun_online_lead_form_id', 9600);
        $id = (int) $id;
        // Treat 0 or negative as "use default"
        return ($id > 0) ? $id : 9600;
    }

    /**
     * Intercept [wpforms id="<configured>"] before WPForms processes it.
     *
     * @param string|false $output Shortcode output (false = process normally)
     * @param string       $tag    Shortcode tag name
     * @param array        $attr   Shortcode attributes
     * @param array        $m      Regex matches
     * @return string|false
     */
    public static function intercept_wpforms_shortcode($output, $tag, $attr, $m) {
        if ($tag !== 'wpforms') return $output;

        $configured_id = self::get_configured_form_id();
        if ($configured_id <= 0) return $output; // Disabled

        $id = isset($attr['id']) ? trim($attr['id'], '"\'') : '';
        if ((string) $id !== (string) $configured_id) return $output;

        // Try dynamic rendering first, fall back to hardcoded
        if (function_exists('wpforms')) {
            $dynamic = self::render_dynamic_form($configured_id);
            if ($dynamic !== null) return $dynamic;
        }

        // Fallback: hardcoded form (works without WPForms)
        return self::render_fallback_form();
    }

    /**
     * [lisun_lead_form] shortcode — manual placement.
     */
    public static function shortcode($atts) {
        $form_id = self::get_configured_form_id();
        if ($form_id > 0 && function_exists('wpforms')) {
            $dynamic = self::render_dynamic_form($form_id);
            if ($dynamic !== null) return $dynamic;
        }
        return self::render_fallback_form();
    }

    /* ───────────────────────────────────────
     * Dynamic form rendering (reads WPForms config)
     * ─────────────────────────────────────── */

    /**
     * Fetch WPForms form data with static cache.
     *
     * @param int $form_id
     * @return object|null WP_Post object or null
     */
    private static function get_wpforms_form_data($form_id) {
        static $cache = [];
        if (array_key_exists($form_id, $cache)) return $cache[$form_id];

        if (!function_exists('wpforms')) {
            $cache[$form_id] = null;
            return null;
        }

        try {
            $form = wpforms()->form->get($form_id);
            $cache[$form_id] = $form ?: null;
        } catch (\Throwable $e) {
            error_log('[lisun online chat] Failed to fetch WPForms form ' . $form_id . ': ' . $e->getMessage());
            $cache[$form_id] = null;
        }

        return $cache[$form_id];
    }

    /**
     * Render the form dynamically from WPForms configuration.
     *
     * @param int $form_id
     * @return string|null HTML or null on failure
     */
    public static function render_dynamic_form($form_id) {
        // Prevent double-render on the same page
        static $rendered = false;
        if ($rendered) return '<!-- lisun lead form already rendered -->';
        $rendered = true;

        $form = self::get_wpforms_form_data($form_id);
        if (!$form) return null;

        $data = wpforms_decode($form->post_content);
        if (empty($data['fields'])) return null;

        $fields    = $data['fields'];
        $settings  = $data['settings'] ?? [];
        $countries = self::get_countries_data();
        $captcha   = self::generate_captcha();

        // Build field index (ID → field) and collect layout-nested IDs to skip
        $field_index     = [];
        $layout_field_ids = [];
        foreach ($fields as $field) {
            $fid = $field['id'] ?? 0;
            if ($fid) $field_index[$fid] = $field;

            // Collect field IDs nested inside layout columns
            if (($field['type'] ?? '') === 'layout' && !empty($field['columns'])) {
                foreach ($field['columns'] as $col) {
                    if (!empty($col['fields'])) {
                        foreach ($col['fields'] as $nested_id) {
                            $layout_field_ids[(int) $nested_id] = true;
                        }
                    }
                }
            }
        }

        // Collect field config for JS
        $field_config = [];
        $has_captcha  = false;
        $has_phone    = false;

        // Build a flat list of fields (expand layout columns)
        $flat_fields = self::flatten_fields($fields);

        ob_start();
        ?>
        <div class="wpforms-container wpforms-container-full lisun-lead-form-root" id="wpforms-<?php echo (int) $form_id; ?>">
            <form class="wpforms-form wpforms-validate" id="lisun-lead-form" novalidate>
                <div class="wpforms-field-container">
                    <?php
                    foreach ($fields as $field) {
                        // Skip fields that are nested inside a layout column
                        $fid = $field['id'] ?? 0;
                        if ($fid && isset($layout_field_ids[$fid])) continue;

                        self::render_dynamic_field($field, $form_id, $field_config, $countries, $has_captcha, $has_phone, $field_index);
                    }
                    ?>

                    <?php if (!$has_captcha): ?>
                    <!-- Math captcha (plugin-provided, since WPForms form has no captcha field) -->
                    <div class="wpforms-field wpforms-field-captcha">
                        <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_captcha">Captcha <span class="wpforms-required-label">*</span></label>
                        <div class="wpforms-captcha-math">
                            <span class="wpforms-captcha-equation">
                                <span><?php echo (int) $captcha['a']; ?></span> + <span><?php echo (int) $captcha['b']; ?></span> = ?
                            </span>
                            <input type="text" name="captcha" id="lisun-9600-field_captcha" class="wpforms-field-medium prechat-input" maxlength="2" autocomplete="off" required>
                        </div>
                        <div class="wpforms-submit-container">
                            <button type="submit" class="wpforms-submit" id="wpforms-submit-<?php echo (int) $form_id; ?>">
                                <?php echo esc_html($settings['submit_text'] ?? 'Submit'); ?>
                            </button>
                        </div>
                        <input type="hidden" name="captcha_key" value="<?php echo esc_attr($captcha['key']); ?>">
                    </div>
                    <?php endif; ?>

                </div>

                <div class="lisun-form-status" style="display:none"></div>
            </form>
        </div>

        <?php self::output_dynamic_styles($form_id); ?>

        <script>
        // Field config for dynamic JS handler
        (function() {
            var existing = window.LISUN_LEAD_FORM_CONFIG || {};
            window.LISUN_LEAD_FORM_CONFIG = Object.assign(existing, <?php echo json_encode([
                'apiUrl'      => '/wp-json/lisun/v1',
                'nonce'       => wp_create_nonce('wp_rest'),
                'countryCode' => null, // client-side detection only
                'fields'      => $field_config,
                'hasPhone'    => $has_phone,
                'phoneField'  => $has_phone ? 'phone' : null,
            ]); ?>);
        })();
        </script>
        <?php

        return ob_get_clean();
    }

    /**
     * Flatten layout fields into a flat array (for field config building).
     * Layout columns are traversed recursively.
     *
     * @param array $fields
     * @return array
     */
    private static function flatten_fields($fields) {
        $flat = [];
        foreach ($fields as $field) {
            $type = $field['type'] ?? 'text';
            if ($type === 'layout' && !empty($field['columns'])) {
                foreach ($field['columns'] as $col) {
                    if (!empty($col['fields'])) {
                        $flat = array_merge($flat, self::flatten_fields($col['fields']));
                    }
                }
            } else {
                $flat[] = $field;
            }
        }
        return $flat;
    }

    /**
     * Render a single WPForms field dynamically.
     *
     * @param array $field        WPForms field definition
     * @param int   $form_id      Form ID
     * @param array &$field_config Collected field config for JS (modified in-place)
     * @param array $countries    Countries data for phone dropdown
     * @param bool  &$has_captcha Whether a captcha field was rendered
     * @param bool  &$has_phone   Whether a phone field was rendered
     * @param array $field_index  ID → field lookup for layout resolution
     */
    private static function render_dynamic_field($field, $form_id, &$field_config, $countries, &$has_captcha, &$has_phone, $field_index = []) {
        $type  = $field['type'] ?? 'text';
        $id    = $field['id'] ?? 0;
        $label = $field['label'] ?? '';
        $req   = !empty($field['required']);
        $size  = $field['size'] ?? 'large';
        $hide  = !empty($field['label_hide']);
        $placeholder = $field['placeholder'] ?? '';

        $name = self::label_to_input_name($label, $type, $id);

        // Build field config entry for JS
        $entry = [
            'name'     => $name,
            'type'     => $type,
            'required' => $req,
            'label'    => $label,
        ];

        switch ($type) {
            case 'text':
            case 'number':
            case 'url':
                $input_type = ($type === 'number') ? 'number' : (($type === 'url') ? 'url' : 'text');
                self::render_text_input($field, $form_id, $name, $input_type, $size, $label, $placeholder, $req, $hide);
                break;

            case 'email':
                self::render_text_input($field, $form_id, $name, 'email', $size, $label, $placeholder, $req, $hide);
                break;

            case 'phone':
                self::render_phone_input($field, $form_id, $name, $size, $label, $placeholder, $req, $hide, $countries);
                $has_phone = true;
                break;

            case 'textarea':
                self::render_textarea_input($field, $form_id, $name, $size, $label, $placeholder, $req, $hide);
                break;

            case 'hidden':
                self::render_hidden_input($field, $name);
                $entry['hidden'] = true;
                break;

            case 'select':
            case 'radio':
            case 'checkbox':
                self::render_choice_input($field, $form_id, $name, $type, $size, $label, $req, $hide);
                break;

            case 'captcha':
                // Use our own math captcha instead of WPForms captcha
                $has_captcha = true;
                $captcha = self::generate_captcha();
                ?>
                <div class="wpforms-field wpforms-field-captcha">
                    <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_captcha">Captcha <span class="wpforms-required-label">*</span></label>
                    <div class="wpforms-captcha-math">
                        <span class="wpforms-captcha-equation">
                            <span><?php echo (int) $captcha['a']; ?></span> + <span><?php echo (int) $captcha['b']; ?></span> = ?
                        </span>
                        <input type="text" name="captcha" id="lisun-9600-field_captcha" class="wpforms-field-medium prechat-input" maxlength="2" autocomplete="off" required>
                    </div>
                    <div class="wpforms-submit-container">
                        <button type="submit" class="wpforms-submit" id="wpforms-submit-<?php echo (int) $form_id; ?>">Submit</button>
                    </div>
                    <input type="hidden" name="captcha_key" value="<?php echo esc_attr($captcha['key']); ?>">
                </div>
                <?php
                // Don't add captcha to field_config (JS handles it separately)
                return;

            case 'layout':
                self::render_layout($field, $form_id, $field_config, $countries, $has_captcha, $has_phone, $field_index);
                return; // layout handles its own field_config

            case 'html':
                // Render raw HTML content
                if (!empty($field['code'])) {
                    echo wp_kses_post($field['code']);
                }
                return; // No field config entry

            case 'divider':
                echo '<hr class="wpforms-field-divider">';
                return;

            case 'pagebreak':
                // Multi-page forms not supported; skip
                return;

            case 'file-upload':
                // File upload not supported in standalone; skip
                return;

            default:
                // Unknown type — render as text input
                self::render_text_input($field, $form_id, $name, 'text', $size, $label, $placeholder, $req, $hide);
                break;
        }

        $field_config[] = $entry;
    }

    /**
     * Render a layout field with columns.
     */
    private static function render_layout($field, $form_id, &$field_config, $countries, &$has_captcha, &$has_phone, $field_index = []) {
        $columns = $field['columns'] ?? [];
        if (empty($columns)) return;
        ?>
        <div class="wpforms-field wpforms-field-layout wpforms-field-layout-columns">
            <?php foreach ($columns as $col):
                $width = $col['width_preset'] ?? '50';
                ?>
                <div class="wpforms-layout-column wpforms-layout-column-<?php echo (int) $width; ?>">
                    <?php
                    if (!empty($col['fields'])) {
                        foreach ($col['fields'] as $nested_id) {
                            // Resolve field ID to actual field data
                            $resolved = $field_index[(int) $nested_id] ?? null;
                            if ($resolved) {
                                self::render_dynamic_field($resolved, $form_id, $field_config, $countries, $has_captcha, $has_phone, $field_index);
                            }
                        }
                    }
                    ?>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
    }

    /**
     * Render a text/email/number/url input.
     */
    private static function render_text_input($field, $form_id, $name, $input_type, $size, $label, $placeholder, $req, $hide) {
        $id    = $field['id'] ?? 0;
        $fid   = 'lisun-field-' . (int) $form_id . '-' . (int) $id;
        // WPForms placeholders often already include "*" for required fields
        // Don't double it — strip trailing * then re-add if needed
        $ph    = rtrim($placeholder ?: $label, '* ');
        $ph_suffix = $req ? '*' : '';
        $req_attr  = $req ? ' required' : '';
        $label_cls = $hide ? ' wpforms-label-hide' : '';
        $star = $req ? ' <span class="wpforms-required-label">*</span>' : '';
        ?>
        <div class="wpforms-field wpforms-field-<?php echo esc_attr($input_type); ?>" id="<?php echo esc_attr($fid); ?>-container">
            <label class="wpforms-field-label<?php echo $label_cls; ?>" for="<?php echo esc_attr($fid); ?>">
                <?php echo esc_html($label) . $star; ?>
            </label>
            <input type="<?php echo esc_attr($input_type); ?>"
                   name="<?php echo esc_attr($name); ?>"
                   id="<?php echo esc_attr($fid); ?>"
                   class="wpforms-field-<?php echo esc_attr($size); ?>"
                   placeholder="<?php echo esc_attr($ph . $ph_suffix); ?>"
                   <?php echo $req_attr; ?>>
        </div>
        <?php
    }

    /**
     * Render a phone input with country code dropdown.
     */
    private static function render_phone_input($field, $form_id, $name, $size, $label, $placeholder, $req, $hide, $countries) {
        $id    = $field['id'] ?? 0;
        $fid   = 'lisun-field-' . (int) $form_id . '-' . (int) $id;
        $ph    = rtrim($placeholder ?: $label, '* ');
        $ph_suffix = $req ? '*' : '';
        $req_attr  = $req ? ' required' : '';
        $label_cls = $hide ? ' wpforms-label-hide' : '';
        $star = $req ? ' <span class="wpforms-required-label">*</span>' : '';
        ?>
        <div class="wpforms-field wpforms-field-phone" id="<?php echo esc_attr($fid); ?>-container">
            <label class="wpforms-field-label<?php echo $label_cls; ?>" for="<?php echo esc_attr($fid); ?>">
                <?php echo esc_html($label) . $star; ?>
            </label>
            <div class="iti lisun-iti">
                <div class="iti__flag-container">
                    <button type="button" class="iti__selected-flag" aria-label="Select country" onclick="var x=this.nextElementSibling;if(x&&x.className.indexOf('iti__country-list')>-1)x.style.display=x.style.display==='block'?'none':'block'">
                        <img src="https://flagcdn.com/w20/cn.png" alt="CN" class="iti__flag-img">
                        <span class="iti__arrow"></span>
                    </button>
                    <ul class="iti__country-list" style="display:none;background:#fff">
                        <?php foreach ($countries as $c): ?>
                        <li class="iti__country" data-iso="<?php echo esc_attr($c['iso']); ?>" data-code="<?php echo esc_attr($c['code']); ?>" data-placeholder="<?php echo esc_attr($c['placeholder']); ?>" style="display:flex!important;flex-direction:row!important;flex-wrap:nowrap!important;align-items:center!important;gap:8px!important;padding:6px 10px!important;cursor:pointer!important;font-size:13px!important;color:#333!important;background:#fff!important" onclick="__lisunLeadFormSelect(this.getAttribute('data-iso'),this.getAttribute('data-code'),this.getAttribute('data-placeholder'));this.parentElement.style.display='none'">
                            <img src="https://flagcdn.com/w20/<?php echo strtolower($c['iso']); ?>.png" alt="" style="width:20px!important;height:14px!important;flex-shrink:0!important;display:inline!important">
                            <span style="flex:1!important;white-space:nowrap!important"><?php echo esc_html($c['name']); ?></span>
                            <span style="flex-shrink:0!important;white-space:nowrap!important;color:#999!important"><?php echo esc_html($c['code']); ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <input type="tel" name="<?php echo esc_attr($name); ?>" id="<?php echo esc_attr($fid); ?>" class="wpforms-field-<?php echo esc_attr($size); ?>" placeholder="<?php echo esc_attr($ph . $ph_suffix); ?>" autocomplete="tel"<?php echo $req_attr; ?>>
            </div>
        </div>
        <?php
    }

    /**
     * Render a textarea input.
     */
    private static function render_textarea_input($field, $form_id, $name, $size, $label, $placeholder, $req, $hide) {
        $id    = $field['id'] ?? 0;
        $fid   = 'lisun-field-' . (int) $form_id . '-' . (int) $id;
        $ph    = rtrim($placeholder ?: $label, '* ');
        $ph_suffix = $req ? '*' : '';
        $req_attr  = $req ? ' required' : '';
        $label_cls = $hide ? ' wpforms-label-hide' : '';
        $star = $req ? ' <span class="wpforms-required-label">*</span>' : '';
        ?>
        <div class="wpforms-field wpforms-field-textarea" id="<?php echo esc_attr($fid); ?>-container">
            <label class="wpforms-field-label<?php echo $label_cls; ?>" for="<?php echo esc_attr($fid); ?>">
                <?php echo esc_html($label) . $star; ?>
            </label>
            <textarea name="<?php echo esc_attr($name); ?>"
                      id="<?php echo esc_attr($fid); ?>"
                      class="wpforms-field-<?php echo esc_attr($size); ?>"
                      rows="3"
                      placeholder="<?php echo esc_attr($ph . $ph_suffix); ?>"
                      <?php echo $req_attr; ?>></textarea>
        </div>
        <?php
    }

    /**
     * Render a hidden input.
     */
    private static function render_hidden_input($field, $name) {
        $value = $field['default'] ?? '';
        $auto  = self::get_hidden_auto_fill($field);
        ?>
        <input type="hidden" name="<?php echo esc_attr($name); ?>"
               value="<?php echo esc_attr($value); ?>"
               <?php if ($auto): ?>data-auto="<?php echo esc_attr($auto); ?>"<?php endif; ?>>
        <?php
    }

    /**
     * Determine auto-fill source for hidden fields based on label.
     *
     * @param array $field
     * @return string|null  JS expression to evaluate or null
     */
    private static function get_hidden_auto_fill($field) {
        $label = strtolower($field['label'] ?? '');
        $map = [
            'source url'   => 'window.location.href',
            'source title' => 'document.title',
            'ip address'   => 'null',  // filled server-side
            'message date' => 'new Date().toISOString()',
            'geo location' => 'null',
            'user journey' => 'null',
            'unique id'    => 'crypto.randomUUID ? crypto.randomUUID() : Date.now().toString(36)+Math.random().toString(36).slice(2)',
            'gclid'        => '(new URLSearchParams(window.location.search)).get("gclid") || ""',
            'gbraid'       => '(new URLSearchParams(window.location.search)).get("gbraid") || ""',
            'wbraid'       => '(new URLSearchParams(window.location.search)).get("wbraid") || ""',
        ];
        foreach ($map as $key => $expr) {
            if (strpos($label, $key) !== false) return $expr;
        }
        return null;
    }

    /**
     * Render a select/radio/checkbox choice field.
     */
    private static function render_choice_input($field, $form_id, $name, $type, $size, $label, $req, $hide) {
        $id      = $field['id'] ?? 0;
        $fid     = 'lisun-field-' . (int) $form_id . '-' . (int) $id;
        $choices = $field['choices'] ?? [];
        $label_cls = $hide ? ' wpforms-label-hide' : '';
        $star = $req ? ' <span class="wpforms-required-label">*</span>' : '';
        ?>
        <div class="wpforms-field wpforms-field-<?php echo esc_attr($type); ?>" id="<?php echo esc_attr($fid); ?>-container">
            <label class="wpforms-field-label<?php echo $label_cls; ?>">
                <?php echo esc_html($label) . $star; ?>
            </label>
            <?php if ($type === 'select'): ?>
                <select name="<?php echo esc_attr($name); ?>" id="<?php echo esc_attr($fid); ?>" class="wpforms-field-<?php echo esc_attr($size); ?>"<?php echo $req ? ' required' : ''; ?>>
                    <?php if ($placeholder = $field['placeholder'] ?? ''): ?>
                        <option value=""><?php echo esc_html($placeholder); ?></option>
                    <?php endif; ?>
                    <?php foreach ($choices as $choice): ?>
                        <option value="<?php echo esc_attr($choice['value'] ?? $choice['label'] ?? ''); ?>">
                            <?php echo esc_html($choice['label'] ?? $choice['value'] ?? ''); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php else: ?>
                <ul class="wpforms-field-<?php echo esc_attr($size); ?>" style="list-style:none;padding:0;margin:0">
                    <?php foreach ($choices as $i => $choice): ?>
                        <li style="margin-bottom:4px">
                            <input type="<?php echo esc_attr($type); ?>"
                                   name="<?php echo esc_attr($name . ($type === 'checkbox' ? '[]' : '')); ?>"
                                   id="<?php echo esc_attr($fid . '_' . $i); ?>"
                                   value="<?php echo esc_attr($choice['value'] ?? $choice['label'] ?? ''); ?>"
                                   <?php echo $req ? ' required' : ''; ?>>
                            <label for="<?php echo esc_attr($fid . '_' . $i); ?>">
                                <?php echo esc_html($choice['label'] ?? $choice['value'] ?? ''); ?>
                            </label>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Convert a WPForms field label to a safe HTML input name.
     *
     * @param string $label
     * @param string $type   Field type
     * @param int    $id     Field ID
     * @return string
     */
    public static function label_to_input_name($label, $type = 'text', $id = 0) {
        // For hidden fields, try to use a meaningful name from the label
        if ($type === 'hidden') {
            $special = self::map_label_to_profile_key($label, $type);
            if ($special) return $special;
        }

        $slug = trim($label);
        if (empty($slug)) return 'field_' . (int) $id;

        // Lowercase and replace non-alphanumeric with underscores
        $slug = strtolower($slug);
        $slug = preg_replace('/[^a-z0-9]+/', '_', $slug);
        $slug = trim($slug, '_');

        return $slug ?: 'field_' . (int) $id;
    }

    /**
     * Map a WPForms field label to a profile key.
     *
     * Used for hidden fields and for building field config metadata.
     *
     * @param string $label
     * @param string $type
     * @return string Profile key or empty string
     */
    private static function map_label_to_profile_key($label, $type) {
        $normalized = strtolower(trim($label));

        // Type-based defaults
        if ($type === 'email')  return 'email';
        if ($type === 'phone')  return 'phone';
        if ($type === 'textarea') return 'message';

        // Label-based mapping
        $map = [
            'first name'      => 'first_name',
            'first'           => 'first_name',
            'given name'      => 'first_name',
            '名'              => 'first_name',
            'last name'       => 'last_name',
            'family name'     => 'last_name',
            'surname'         => 'last_name',
            '姓'              => 'last_name',
            'company'         => 'company',
            'organization'    => 'company',
            'company name'    => 'company',
            '公司'            => 'company',
            '公司名称'        => 'company',
            'phone'           => 'phone',
            'telephone'       => 'phone',
            'mobile'          => 'phone',
            'cell'            => 'phone',
            'whatsapp'        => 'phone',
            'tel'             => 'phone',
            '电话'            => 'phone',
            '手机'            => 'phone',
            'email'           => 'email',
            'e-mail'          => 'email',
            'email address'   => 'email',
            '邮箱'            => 'email',
            '邮件'            => 'email',
            'message'         => 'message',
            'inquiry'         => 'message',
            'application'     => 'message',
            'requirements'    => 'message',
            '留言'            => 'message',
            '需求'            => 'message',
            '备注'            => 'message',
            'country'         => 'country',
            'nation'          => 'country',
            'region'          => 'country',
            '国家'            => 'country',
            '地区'            => 'country',
            'product'         => 'product_interest',
            'product interest'=> 'product_interest',
            'products'        => 'product_interest',
            '产品'            => 'product_interest',
            '感兴趣的产品'    => 'product_interest',
            'consultation type'=> 'consult_type',
            'consult type'    => 'consult_type',
            'support type'    => 'consult_type',
            'ip address'      => 'ip_address',
            'source url'      => 'source_url',
            'source title'    => 'source_title',
            'message date'    => 'message_date',
            'geo location'    => 'geo_location',
            'user journey'    => 'user_journey',
            'unique id'       => 'unique_id',
            'gclid'           => 'gclid',
            'gbraid'          => 'gbraid',
            'wbraid'          => 'wbraid',
        ];

        if (isset($map[$normalized])) {
            return $map[$normalized];
        }

        // Fuzzy match
        foreach ($map as $key => $val) {
            if (strpos($normalized, $key) !== false) {
                return $val;
            }
        }

        return '';
    }

    /**
     * Output dynamic CSS scoped to the form ID.
     */
    private static function output_dynamic_styles($form_id) {
        $fid = (int) $form_id;
        ?>
        <style>
            /* ── WPForms label-hide (screen-reader only) ── */
            .lisun-lead-form-root .wpforms-label-hide {
                position:absolute!important;clip:rect(1px,1px,1px,1px)!important;
                overflow:hidden!important;width:1px!important;height:1px!important;
                margin:-1px!important;padding:0!important;border:0!important;
                word-wrap:normal!important
            }
            .lisun-lead-form-root .wpforms-required-label{color:#f00;font-weight:400}

            /* ── Phone field: flag inside the input ── */
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti{
                position:relative!important;display:block!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti .iti__flag-container{
                position:absolute!important;top:0;bottom:0;left:0!important;
                display:flex!important;align-items:center!important;
                padding:0 8px!important;z-index:10!important;cursor:pointer!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti .iti__selected-flag{
                display:flex!important;align-items:center!important;gap:4px!important;
                background:none!important;border:none!important;
                cursor:pointer!important;outline:none!important;padding:0!important;margin:0!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__flag-img{
                width:20px!important;height:14px!important;border-radius:1px!important;
                box-shadow:0 0 1px rgba(0,0,0,.2)!important;flex-shrink:0!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__arrow{
                margin-left:4px!important;width:0!important;height:0!important;
                border-left:3px solid transparent!important;border-right:3px solid transparent!important;
                border-top:4px solid #555!important;flex-shrink:0!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti input.prechat-input{
                width:100%!important;padding-left:48px!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti input[type="tel"]{
                width:100%!important;padding-left:44px!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list{
                position:absolute!important;top:100%!important;left:0!important;z-index:99999!important;
                max-height:200px!important;overflow-y:auto!important;overflow-x:hidden!important;
                background:#ffffff!important;background-color:#ffffff!important;
                border:1px solid #ccc!important;border-radius:4px!important;
                box-shadow:0 2px 8px rgba(0,0,0,.15)!important;
                margin:2px 0 0!important;padding:0!important;list-style:none!important;
                min-width:240px!important;white-space:nowrap!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__country{
                display:flex!important;flex-direction:row!important;flex-wrap:nowrap!important;
                align-items:center!important;gap:8px!important;
                padding:6px 10px!important;cursor:pointer!important;font-size:13px!important;color:#333!important;
                background:#ffffff!important;white-space:nowrap!important
            }
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__country:hover{background:#f3f4f6!important}
            #wpforms-<?php echo $fid; ?> .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__country.lisun-active{background:#e8f4fd!important}

            /* ── Layout column mobile ── */
            @media(max-width:480px){
                .lisun-lead-form-root .wpforms-layout-column{width:100%!important}
                .lisun-lead-form-root .wpforms-field-layout-columns{flex-direction:column;gap:0}
            }

            /* ── Status messages ── */
            .lisun-form-status{text-align:center;margin-top:8px;font-size:13px;font-weight:500}
            .lisun-form-status.lisun-form-error{color:#ef4444}
            .lisun-form-status.lisun-form-success{color:#22c55e}

            /* ── Captcha field spacing ── */
            #wpforms-<?php echo $fid; ?> .wpforms-field-captcha{margin-top:12px!important}
            .lisun-lead-form-root input.prechat-input,
            .lisun-lead-form-root textarea.prechat-input,
            .lisun-lead-form-root select.prechat-input{border-radius:4px!important}
                    </style>
        <?php
    }

    /* ───────────────────────────────────────
     * Fallback: hardcoded form (WPForms unavailable)
     * ─────────────────────────────────────── */

    /**
     * Render the hardcoded fallback form (original behavior).
     *
     * @return string HTML
     */
    public static function render_fallback_form() {
        // Prevent double-render on the same page
        static $rendered = false;
        if ($rendered) return '<!-- lisun lead form already rendered -->';
        $rendered = true;

        $countries = self::get_countries_data();

        ob_start();
        ?>
        <div class="wpforms-container wpforms-container-full lisun-lead-form-root" id="wpforms-9600">
            <form class="wpforms-form wpforms-validate" id="lisun-lead-form" novalidate>
                <div class="wpforms-field-container">

                    <!-- Row: First Name + Family Name -->
                    <div class="wpforms-field wpforms-field-layout wpforms-field-layout-columns">
                        <div class="wpforms-layout-column wpforms-layout-column-50">
                            <div class="wpforms-field wpforms-field-text" id="lisun-9600-field_firstname-container">
                                <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_firstname">First Name <span class="wpforms-required-label">*</span></label>
                                <input type="text" name="first_name" id="lisun-9600-field_firstname" class="wpforms-field-medium prechat-input" placeholder="First Name*" required>
                            </div>
                        </div>
                        <div class="wpforms-layout-column wpforms-layout-column-50">
                            <div class="wpforms-field wpforms-field-text" id="lisun-9600-field_lastname-container">
                                <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_lastname">Family Name <span class="wpforms-required-label">*</span></label>
                                <input type="text" name="last_name" id="lisun-9600-field_lastname" class="wpforms-field-medium prechat-input" placeholder="Family Name*" required>
                            </div>
                        </div>
                    </div>

                    <!-- Company -->
                    <div class="wpforms-field wpforms-field-text" id="lisun-9600-field_company-container">
                        <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_company">Company <span class="wpforms-required-label">*</span></label>
                        <input type="text" name="company" id="lisun-9600-field_company" class="wpforms-field-large prechat-input" placeholder="Company*" required>
                    </div>

                    <!-- Cell/WhatsApp -->
                    <div class="wpforms-field wpforms-field-phone" id="lisun-9600-field_phone-container">
                        <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_phone">Cell/WhatsApp <span class="wpforms-required-label">*</span></label>
                        <div class="iti lisun-iti">
                            <div class="iti__flag-container">
                                <button type="button" class="iti__selected-flag" aria-label="Select country" onclick="var x=this.nextElementSibling;if(x&&x.className.indexOf('iti__country-list')>-1)x.style.display=x.style.display==='block'?'none':'block'">
                                    <img src="https://flagcdn.com/w20/cn.png" alt="CN" class="iti__flag-img">
                                    <span class="iti__arrow"></span>
                                </button>
                                <ul class="iti__country-list" style="display:none;background:#fff">
                                    <?php foreach ($countries as $c): ?>
                                    <li class="iti__country" data-iso="<?php echo esc_attr($c['iso']); ?>" data-code="<?php echo esc_attr($c['code']); ?>" data-placeholder="<?php echo esc_attr($c['placeholder']); ?>" style="display:flex!important;flex-direction:row!important;flex-wrap:nowrap!important;align-items:center!important;gap:8px!important;padding:6px 10px!important;cursor:pointer!important;font-size:13px!important;color:#333!important;background:#fff!important" onclick="__lisunLeadFormSelect(this.getAttribute('data-iso'),this.getAttribute('data-code'),this.getAttribute('data-placeholder'));this.parentElement.style.display='none'">
                                        <img src="https://flagcdn.com/w20/<?php echo strtolower($c['iso']); ?>.png" alt="" style="width:20px!important;height:14px!important;flex-shrink:0!important;display:inline!important">
                                        <span style="flex:1!important;white-space:nowrap!important"><?php echo esc_html($c['name']); ?></span>
                                        <span style="flex-shrink:0!important;white-space:nowrap!important;color:#999!important"><?php echo esc_html($c['code']); ?></span>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                            <input type="tel" name="phone" id="lisun-9600-field_phone" class="wpforms-field-large prechat-input" placeholder="Cell/WhatsApp*" autocomplete="tel" required>
                        </div>
                    </div>

                    <!-- Email -->
                    <div class="wpforms-field wpforms-field-email" id="lisun-9600-field_email-container">
                        <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_email">Email <span class="wpforms-required-label">*</span></label>
                        <input type="email" name="email" id="lisun-9600-field_email" class="wpforms-field-large prechat-input" placeholder="Email*" required>
                    </div>

                    <!-- Message -->
                    <div class="wpforms-field wpforms-field-textarea" id="lisun-9600-field_message-container">
                        <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_message">Message <span class="wpforms-required-label">*</span></label>
                        <textarea name="message" id="lisun-9600-field_message" class="wpforms-field-medium prechat-input" rows="3" placeholder="Message*" required></textarea>
                    </div>

                    <input type="hidden" name="consult_type" value="pre_sale">

                    <!-- Math Captcha + Submit button -->
                    <div class="wpforms-field wpforms-field-captcha">
                        <label class="wpforms-field-label wpforms-label-hide" for="lisun-9600-field_captcha">Captcha <span class="wpforms-required-label">*</span></label>
                        <?php $captcha = self::generate_captcha(); ?>
                        <div class="wpforms-captcha-math">
                            <span class="wpforms-captcha-equation">
                                <span><?php echo (int)$captcha['a']; ?></span> + <span><?php echo (int)$captcha['b']; ?></span> = ?
                            </span>
                            <input type="text" name="captcha" id="lisun-9600-field_captcha" class="wpforms-field-medium prechat-input" maxlength="2" autocomplete="off" required>
                        </div>
                        <div class="wpforms-submit-container">
                            <button type="submit" class="wpforms-submit" id="wpforms-submit-9600">Submit</button>
                        </div>
                        <input type="hidden" name="captcha_key" value="<?php echo esc_attr($captcha['key']); ?>">
                    </div>

                </div>

                <div class="lisun-form-status" style="display:none"></div>
            </form>
        </div>

        <style>
            /* ── WPForms label-hide (screen-reader only, matches WPForms core) ── */
            .lisun-lead-form-root .wpforms-label-hide {
                position:absolute!important;clip:rect(1px,1px,1px,1px)!important;
                overflow:hidden!important;width:1px!important;height:1px!important;
                margin:-1px!important;padding:0!important;border:0!important;
                word-wrap:normal!important
            }
            .lisun-lead-form-root .wpforms-required-label{color:#f00;font-weight:400}

            /* ── Phone field: flag inside the input ── */
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti{
                position:relative!important;display:block!important;height:auto!important;overflow:visible!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti input[type="tel"]{
                float:none!important;margin-top:0!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container{
                position:absolute!important;top:0;bottom:0;left:0!important;
                display:flex!important;align-items:center!important;
                padding:0 8px!important;z-index:10!important;cursor:pointer!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__selected-flag{
                display:flex!important;align-items:center!important;gap:4px!important;
                background:none!important;border:none!important;
                cursor:pointer!important;outline:none!important;padding:0!important;margin:0!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__flag-img{
                width:20px!important;height:14px!important;border-radius:1px!important;
                box-shadow:0 0 1px rgba(0,0,0,.2)!important;flex-shrink:0!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__arrow{
                margin-left:4px!important;width:0!important;height:0!important;
                border-left:3px solid transparent!important;border-right:3px solid transparent!important;
                border-top:4px solid #555!important;flex-shrink:0!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti input[type="tel"]{
                width:100%!important;padding-left:48px!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list{
                position:absolute!important;top:100%!important;left:0!important;z-index:99999!important;
                max-height:200px!important;overflow-y:auto!important;overflow-x:hidden!important;
                background:#ffffff!important;background-color:#ffffff!important;
                border:1px solid #ccc!important;border-radius:4px!important;
                box-shadow:0 2px 8px rgba(0,0,0,.15)!important;
                margin:2px 0 0!important;padding:0!important;list-style:none!important;
                min-width:240px!important;white-space:nowrap!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__country{
                display:flex!important;flex-direction:row!important;flex-wrap:nowrap!important;
                align-items:center!important;gap:8px!important;
                padding:6px 10px!important;cursor:pointer!important;font-size:13px!important;color:#333!important;
                background:#ffffff!important;white-space:nowrap!important
            }
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__country:hover{background:#f3f4f6!important}
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__country.lisun-active{background:#e8f4fd!important}
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__country .iti__flag-img{width:20px!important;height:14px!important;flex-shrink:0!important}
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__country-name{flex:1!important}
            #wpforms-9600 .wpforms-field-phone .iti.lisun-iti .iti__flag-container .iti__country-list .iti__dial-code{color:#999!important}

            /* ── Captcha field: single-row flex ── */
            #wpforms-9600 .wpforms-field-captcha{
                display:flex!important;flex-direction:row!important;flex-wrap:nowrap!important;
                align-items:center!important;justify-content:space-between!important;
                width:100%!important;max-width:100%!important;min-width:0!important;
                box-sizing:border-box!important;padding:0!important;
                margin-bottom:18px!important;padding-top:10px!important;
                gap:4px!important;float:none!important;height:auto!important;
                min-height:30px!important;position:relative!important;z-index:1!important;
                overflow:visible!important
            }
            #wpforms-9600 .wpforms-field-captcha>.wpforms-field-label,
            #wpforms-9600 .wpforms-field-captcha .wpforms-field-description{display:none!important}
            #wpforms-9600 .wpforms-captcha-math{
                display:flex!important;flex-direction:row!important;flex-wrap:nowrap!important;
                align-items:center!important;flex:1 1 auto!important;min-width:0!important;
                overflow:hidden!important;gap:3px!important;position:static!important;
                top:0!important;transform:none!important
            }
            #wpforms-9600 .wpforms-field-captcha .wpforms-captcha-equation,
            #wpforms-9600 .wpforms-field-captcha .wpforms-captcha-equation span{
                flex:0 0 auto!important;min-width:0!important;margin:0!important;
                padding:0 2px!important;font-size:13px!important;font-weight:500!important;
                line-height:30px!important;white-space:nowrap!important;float:none!important;
                display:inline!important;vertical-align:middle!important
            }
            #wpforms-9600 .wpforms-field-captcha input[type="text"],
            #wpforms-9600 .wpforms-field-captcha input[type="number"]{
                flex:0 0 80px!important;width:80px!important;min-width:0!important;
                max-width:90px!important;margin:0 0 0 4px!important;padding:0 6px!important;
                font-size:13px!important;height:30px!important;min-height:30px!important;
                box-sizing:border-box!important;line-height:30px!important;transform:none!important
            }
            #wpforms-9600 .wpforms-submit-container{
                flex:0 0 auto!important;min-width:0!important;width:auto!important;
                margin:0!important;padding:0!important;display:inline-flex!important;
                align-items:center!important;float:none!important;clear:none!important;
                height:auto!important
            }
            #wpforms-9600 button#wpforms-submit-9600{
                flex:0 0 auto!important;width:80px!important;min-width:0!important;
                max-width:80px!important;padding:0!important;margin:0!important;
                position:static!important;height:30px!important;min-height:30px!important;
                box-sizing:border-box!important;font-size:13px!important;line-height:30px!important;
                display:inline-flex!important;align-items:center!important;
                justify-content:center!important;letter-spacing:.3px!important
            }

            /* ── Layout column mobile ── */
            @media(max-width:480px){
                .lisun-lead-form-root .wpforms-layout-column{width:100%!important}
                .lisun-lead-form-root .wpforms-field-layout-columns{flex-direction:column;gap:0}
            }

            /* ── Add breathing room above Phone field ── */
            #wpforms-9600 #lisun-9600-field_phone-container{padding-top:10px!important}

            /* ── Status messages ── */
            .lisun-form-status{text-align:center;margin-top:8px;font-size:13px;font-weight:500}
            .lisun-form-status.lisun-form-error{color:#ef4444}
            .lisun-form-status.lisun-form-success{color:#22c55e}

            /* ── Inline form wrapper gets formwrap styling but not double border ── */
            .lisun-lead-form-root + .wpforms-submit-container{margin-top:0!important}
            .lisun-lead-form-root input.prechat-input,
            .lisun-lead-form-root textarea.prechat-input,
            .lisun-lead-form-root select.prechat-input{border-radius:4px!important}
                    </style>
        <?php
        return ob_get_clean();
    }

    /* ───────────────────────────────────────
     * Shared helpers
     * ─────────────────────────────────────── */

    /**
     * Generate a simple math captcha.
     *
     * @return array{ a: int, b: int, key: string }
     */
    public static function generate_captcha() {
        $a = wp_rand(2, 9);
        $b = wp_rand(1, 9);
        $answer = $a + $b;
        $key    = wp_generate_uuid4();
        set_transient("lisun_captcha_{$key}", $answer, 1800);
        return ['a' => $a, 'b' => $b, 'key' => $key];
    }

    /**
     * Verify a math captcha answer.
     *
     * @param string $key    Captcha key from hidden field.
     * @param string $answer User-submitted answer.
     * @return bool True if correct.
     */
    public static function verify_captcha($key, $answer) {
        if (empty($key) || $answer === '') return false;
        $expected = get_transient("lisun_captcha_{$key}");
        if ($expected === false) return false;
        delete_transient("lisun_captcha_{$key}");
        return (int) $answer === (int) $expected;
    }

    /**
     * Detect visitor country code (same logic as FAB panel).
     *
     * @return string|null ISO 3166-1 alpha-2 code or null
     */
    private static function detect_country_code() {
        // 1. Cloudflare header
        if (!empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
            $cc = strtoupper(trim($_SERVER['HTTP_CF_IPCOUNTRY']));
            if (strlen($cc) === 2) return $cc;
        }
        $ip = self::get_client_ip();

        // 2. ipgeolocation.io (server-side, needs API key)
        if (class_exists('LISUN_Online_Chat_Session')) {
            $geo = LISUN_Online_Chat_Session::lookup_geo($ip);
            $cc = $geo['countryCode'] ?? null;
            if ($cc && strlen($cc) === 2) return strtoupper($cc);
        }

        // 3. ipapi.co fallback (server-side — avoids browser CORS+Cloudflare 403)
        $cc = self::ipapi_lookup($ip);
        if ($cc) return $cc;

        return null;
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

        // Cache for 24h (or 1h on failure so we don't hammer)
        set_transient($cache_key, $cc ?: '', $cc ? DAY_IN_SECONDS : HOUR_IN_SECONDS);
        return $cc;
    }

    /**
     * Enqueue the standalone form JS and config.
     */
    public static function enqueue_assets() {
        // Only enqueue on pages that actually contain our form
        if (!self::page_has_lead_form()) return;

        wp_enqueue_script(
            'lisun-lead-form',
            plugins_url('assets/js/lisun-lead-form.js', dirname(__FILE__)),
            [],
            LISUN_ONLINE_CHAT_VERSION . '.7',
            true
        );

        // Base config (dynamic config is output inline by render_dynamic_form)
        $config = [
            'apiUrl'      => '/wp-json/lisun/v1',
            'nonce'       => wp_create_nonce('wp_rest'),
            'countryCode' => self::detect_country_code(),
        ];
        wp_add_inline_script(
            'lisun-lead-form',
            'window.LISUN_LEAD_FORM_CONFIG=Object.assign(window.LISUN_LEAD_FORM_CONFIG||{},' . json_encode($config) . ');',
            'before'
        );
    }

    /**
     * Check if current page contains the lead form (via shortcode).
     *
     * @return bool
     */
    private static function page_has_lead_form() {
        global $post;
        if (!is_a($post, 'WP_Post')) return false;

        // Check for our shortcode
        if (has_shortcode($post->post_content, 'lisun_lead_form')) return true;

        // Check for WPForms shortcode with configured ID
        $form_id = self::get_configured_form_id();
        if ($form_id > 0 && has_shortcode($post->post_content, 'wpforms')) {
            $id_str = (string) $form_id;
            if (strpos($post->post_content, '"' . $id_str . '"') !== false ||
                strpos($post->post_content, "'" . $id_str . "'") !== false) {
                return true;
            }
        }

        // Products single & archive pages
        if (is_singular('products') || is_post_type_archive('products')) return true;

        return false;
    }

    /**
     * Convert ISO 3166-1 alpha-2 code to emoji flag.
     *
     * @param string $iso Two-letter country code.
     * @return string Emoji flag.
     */
    public static function iso_to_emoji($iso) {
        if (strlen($iso) !== 2) return '';
        $emoji = '';
        for ($i = 0; $i < 2; $i++) {
            $emoji .= mb_chr(0x1F1E6 + (ord($iso[$i]) - ord('A')), 'UTF-8');
        }
        return $emoji;
    }

    /**
     * Countries data — mirrors countries.js for the standalone phone dropdown.
     * Top 30 most common visitor countries.
     */
    private static function get_countries_data() {
        return [
            ['iso'=>'CN','code'=>'+86','name'=>'China','placeholder'=>'138 0000 0000'],
            ['iso'=>'HK','code'=>'+852','name'=>'Hong Kong','placeholder'=>'5000 0000'],
            ['iso'=>'TW','code'=>'+886','name'=>'Taiwan','placeholder'=>'900 000 000'],
            ['iso'=>'US','code'=>'+1','name'=>'United States','placeholder'=>'202 000 0000'],
            ['iso'=>'IN','code'=>'+91','name'=>'India','placeholder'=>'90000 00000'],
            ['iso'=>'GB','code'=>'+44','name'=>'United Kingdom','placeholder'=>'7700 000000'],
            ['iso'=>'DE','code'=>'+49','name'=>'Germany','placeholder'=>'151 0000 0000'],
            ['iso'=>'FR','code'=>'+33','name'=>'France','placeholder'=>'6 00 00 00 00'],
            ['iso'=>'IT','code'=>'+39','name'=>'Italy','placeholder'=>'320 000 0000'],
            ['iso'=>'ES','code'=>'+34','name'=>'Spain','placeholder'=>'600 00 00 00'],
            ['iso'=>'JP','code'=>'+81','name'=>'Japan','placeholder'=>'80 0000 0000'],
            ['iso'=>'KR','code'=>'+82','name'=>'South Korea','placeholder'=>'10 0000 0000'],
            ['iso'=>'BR','code'=>'+55','name'=>'Brazil','placeholder'=>'11 90000 0000'],
            ['iso'=>'RU','code'=>'+7','name'=>'Russia','placeholder'=>'900 000 00 00'],
            ['iso'=>'CA','code'=>'+1','name'=>'Canada','placeholder'=>'200 000 0000'],
            ['iso'=>'AU','code'=>'+61','name'=>'Australia','placeholder'=>'400 000 000'],
            ['iso'=>'MX','code'=>'+52','name'=>'Mexico','placeholder'=>'55 0000 0000'],
            ['iso'=>'TR','code'=>'+90','name'=>'Turkey','placeholder'=>'500 000 0000'],
            ['iso'=>'ID','code'=>'+62','name'=>'Indonesia','placeholder'=>'812 0000 0000'],
            ['iso'=>'TH','code'=>'+66','name'=>'Thailand','placeholder'=>'81 000 0000'],
            ['iso'=>'VN','code'=>'+84','name'=>'Vietnam','placeholder'=>'91 000 00 00'],
            ['iso'=>'MY','code'=>'+60','name'=>'Malaysia','placeholder'=>'12 000 0000'],
            ['iso'=>'PH','code'=>'+63','name'=>'Philippines','placeholder'=>'905 000 0000'],
            ['iso'=>'SG','code'=>'+65','name'=>'Singapore','placeholder'=>'9000 0000'],
            ['iso'=>'AE','code'=>'+971','name'=>'UAE','placeholder'=>'50 000 0000'],
            ['iso'=>'SA','code'=>'+966','name'=>'Saudi Arabia','placeholder'=>'50 000 0000'],
            ['iso'=>'ZA','code'=>'+27','name'=>'South Africa','placeholder'=>'70 000 0000'],
            ['iso'=>'EG','code'=>'+20','name'=>'Egypt','placeholder'=>'100 000 0000'],
            ['iso'=>'NG','code'=>'+234','name'=>'Nigeria','placeholder'=>'800 000 0000'],
            ['iso'=>'NL','code'=>'+31','name'=>'Netherlands','placeholder'=>'61 000 0000'],
            ['iso'=>'PL','code'=>'+48','name'=>'Poland','placeholder'=>'600 000 000'],
            ['iso'=>'SE','code'=>'+46','name'=>'Sweden','placeholder'=>'70 000 0000'],
        ];
    }
}
