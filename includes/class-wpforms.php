<?php
/**
 * WPForms Integration
 *
 * Hooks into WPForms submissions to:
 *  - Form 9600:  Save lead data → redirect to /thank-you.html with session continuity
 *  - Form 19670: Pre-chat lead capture → auto-open AI chat widget
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_WPForms {

    const FLOATING_FORM_ID  = 19670;

    /**
     * Get the configurable business form ID (replaces form 9600 by default).
     *
     * @return int
     */
    public static function get_business_form_id() {
        $id = (int) get_option('lisun_online_lead_form_id', 9600);
        return ($id > 0) ? $id : 9600;
    }

    public static function init() {
        // Hook into WPForms process complete
        add_action('wpforms_process_complete', [__CLASS__, 'on_form_submit'], 10, 4);

        // Enqueue JS for form 9600 redirect on pages containing the form
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_form_redirect_js']);
    }

    /**
     * Handle WPForms form submission.
     *
     * @param array $fields    Form fields data
     * @param array $entry     Submitted entry data
     * @param array $form_data Form configuration
     * @param int   $entry_id  Entry ID
     */
    public static function on_form_submit($fields, $entry, $form_data, $entry_id) {
        $form_id = $form_data['id'] ?? 0;

        if ($form_id == self::get_business_form_id()) {
            self::handle_9600_submit($fields, $entry, $form_data, $entry_id);
        } elseif ($form_id == self::FLOATING_FORM_ID) {
            self::handle_19670_submit($fields, $entry, $form_data, $entry_id);
        }
    }

    /**
     * Form 9600: Business inquiry → save profile → redirect to thank-you page.
     */
    private static function handle_9600_submit($fields, $entry, $form_data, $entry_id) {
        $sid     = LISUN_Online_Chat_Session::get_or_create_session_id();
        $profile = self::extract_profile_from_fields($fields);
        $profile['application'] = self::build_message_from_entry($fields, $entry);

        self::merge_and_save_profile($sid, $profile);
        LISUN_Online_Chat_Session::capture_tracking_data($sid);
        LISUN_Lead_Attribution::record($sid, 'wpforms', $fields, $entry_id, $form_data);

        // Store session ID for the redirect JS to pick up
        add_filter('wpforms_ajax_submit_redirect', function($url) use ($sid) {
            // Add session ID as query param or hash so thank-you page can restore context
            $sep = (strpos($url, '?') === false) ? '?' : '&';
            return $url . $sep . 'lisun_sid=' . urlencode($sid) . '&new_tab=1';
        });
    }

    /**
     * Form 19670: Floating lead capture → save profile with consultation type.
     */
    private static function handle_19670_submit($fields, $entry, $form_data, $entry_id) {
        $sid     = LISUN_Online_Chat_Session::get_or_create_session_id();
        $profile = self::extract_profile_from_fields($fields);

        // Detect consultation type from form field (if present)
        $consult_type = self::extract_field_value($fields, ['consult_type', 'consultation_type', 'support_type'], true);
        if ($consult_type) {
            $profile['consultationType'] = $consult_type;
        }

        self::merge_and_save_profile($sid, $profile);
        LISUN_Online_Chat_Session::capture_tracking_data($sid);
        LISUN_Lead_Attribution::record($sid, 'wpforms', $fields, $entry_id, $form_data);

        // Signal the frontend that lead form has been submitted
        // The JS will detect this and auto-open the chat widget
        add_filter('wpforms_ajax_submit_completed', '__return_true');
    }

    /**
     * Extract lead profile fields from WPForms fields array.
     *
     * @param array $fields
     * @return array Profile data (camelCase keys)
     */
    public static function extract_profile_from_fields($fields) {
        $profile = [];

        // Name: try last_name + first_name, then fall back to name
        $last  = self::extract_field_value($fields, ['last_name', 'last name', 'surname', '姓']);
        $first = self::extract_field_value($fields, ['first_name', 'first name', 'given name', '名', 'name']);
        if ($last || $first) {
            $profile['name'] = trim(($first ?? '') . ' ' . ($last ?? ''));
        } else {
            $name = self::extract_field_value($fields, ['name', 'full name', 'your name', '姓名', '名字']);
            if ($name) $profile['name'] = $name;
        }

        // Email
        $email = self::extract_field_value($fields, ['email', 'e-mail', 'email address', '邮箱', '邮件']);
        if ($email) $profile['email'] = strtolower($email);

        // Company
        $company = self::extract_field_value($fields, ['company', 'organization', 'company name', '公司', '公司名称']);
        if ($company) $profile['company'] = $company;

        // Phone
        $phone = self::extract_field_value($fields, ['phone', 'telephone', 'mobile', 'tel', '电话', '手机']);
        if ($phone) $profile['phone'] = $phone;

        // Country
        $country = self::extract_field_value($fields, ['country', 'nation', 'region', '国家', '地区']);
        if ($country) $profile['country'] = $country;

        // Message / application
        $message = self::extract_field_value($fields, ['message', 'inquiry', 'application', 'requirements', '留言', '需求', '备注', 'textarea']);
        if ($message) $profile['application'] = $message;

        // Product interest
        $product = self::extract_field_value($fields, ['product', 'product interest', 'products', '产品', '感兴趣的产品']);
        if ($product) {
            $profile['productInterest'] = array_map('trim', explode(',', $product));
        }

        return $profile;
    }

    /**
     * Extract a value from WPForms fields by matching label/name.
     *
     * @param array  $fields      WPForms fields
     * @param array  $labels      Candidate field labels (case-insensitive)
     * @param bool   $skip_empty  Only return non-empty values
     * @return string|null
     */
    private static function extract_field_value($fields, $labels, $skip_empty = true) {
        foreach ($fields as $field) {
            $field_label = strtolower(trim($field['name'] ?? ''));
            $field_value = trim($field['value'] ?? '');

            if ($skip_empty && empty($field_value)) {
                continue;
            }

            foreach ($labels as $label) {
                if ($field_label === strtolower($label) || strpos($field_label, strtolower($label)) !== false) {
                    return $field_value;
                }
            }
        }
        return null;
    }

    /**
     * Build a structured message string from all entry fields for the chat context.
     */
    private static function build_message_from_entry($fields, $entry) {
        $parts = [];
        foreach ($fields as $field) {
            $label = $field['name'] ?? '';
            $value = trim($field['value'] ?? '');
            if (!empty($value) && !empty($label)) {
                $parts[] = "{$label}: {$value}";
            } elseif (!empty($value)) {
                $parts[] = $value;
            }
        }
        return implode(" | ", $parts);
    }

    /**
     * Merge extracted profile into existing profile and save.
     */
    private static function merge_and_save_profile($sid, $new_profile) {
        $existing = LISUN_Online_Chat_Session::get_profile($sid);
        if (!$existing) {
            $existing = [
                'name' => '', 'company' => '', 'email' => '', 'phone' => '',
                'country' => '', 'productInterest' => [], 'quantity' => '',
                'application' => '', 'consultationType' => '',
                'emailSent' => false, 'emailSentAt' => 0, 'emailMsgCount' => 0,
            ];
        }

        // Merge: only overwrite empty fields
        foreach ($new_profile as $key => $value) {
            if (empty($existing[$key]) || (is_array($existing[$key]) && empty($existing[$key]))) {
                $existing[$key] = $value;
            }
        }

        LISUN_Online_Chat_Session::save_profile($sid, $existing);
    }

    /**
     * Enqueue redirect JS on pages containing the business form.
     */
    public static function enqueue_form_redirect_js() {
        global $post;
        if (!is_a($post, 'WP_Post')) return;

        // Check if current page has the configured WPForms business form shortcode
        $form_id = self::get_business_form_id();
        $id_str = (string) $form_id;
        if ($form_id > 0 && has_shortcode($post->post_content, 'wpforms') &&
            (strpos($post->post_content, '"' . $id_str . '"') !== false || strpos($post->post_content, "'" . $id_str . "'") !== false)) {

            wp_add_inline_script('wpforms', '
                (function() {
                    // After WPForms AJAX submit, redirect to thank-you page with session cookie
                    var origSubmit = window.wpformsSubmit || function(){};
                    document.addEventListener("wpformsAjaxSubmitCompleted", function(e) {
                        var sid = document.cookie.replace(/(?:(?:^|.*;\s*)lisun_sid\s*\=\s*([^;]*).*$)|^.*$/, "$1");
                        if (sid) {
                            var url = "/thank-you.html?lisun_sid=" + encodeURIComponent(sid);
                            window.open(url, "_blank");
                        }
                    });
                })();
            ', 'after');
        }
    }
}
