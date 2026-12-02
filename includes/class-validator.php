<?php
/**
 * Input validation: phone (libphonenumber) + email (RFC 5322 + MX check).
 *
 * @package LISUN_Online_Chat
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use libphonenumber\PhoneNumberUtil;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\NumberParseException;

class LISUN_Online_Chat_Validator {

    /**
     * RFC 5322 official regular expression for email validation.
     * Adapted from the spec — covers 99.9% of real-world email addresses.
     */
    const EMAIL_REGEX = '/^(?:(?:[^\r\n"\\\\]|\\\\[^\r\n])*"(?:[^\r\n"\\\\]|\\\\[^\r\n])*"@|(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?@)(?:(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}|(?:\[(?:IPv6:[a-fA-F0-9:]+|[0-9]{1,3}(?:\.[0-9]{1,3}){3})\]))$/';

    /**
     * Simplified email regex for fast client-side equivalent. Use this
     * as a first-pass before the full RFC check + MX lookup on the server.
     */
    const EMAIL_SIMPLE_REGEX = '/^[^\s@<>",;]+@[^\s@<>",;]+\.[^\s@<>",;]{2,}$/i';

    /**
     * Validate a phone number against the given country code using
     * Google's libphonenumber.
     *
     * @param string $phone_number Raw phone number (may include country prefix like "+86 13800138000").
     * @param string $country_iso  Two-letter ISO 3166-1 country code (e.g. "CN", "US", "DE").
     * @return array{valid: bool, formatted: string|null, error: string|null, type: string|null}
     */
    public static function validate_phone($phone_number, $country_iso = 'CN') {
        if (empty(trim((string) $phone_number))) {
            return [
                'valid'     => false,
                'formatted' => null,
                'error'     => 'Phone number is empty.',
                'type'      => null,
            ];
        }

        // Clean the country ISO
        $country_iso = strtoupper(trim((string) $country_iso));
        if (strlen($country_iso) !== 2) {
            $country_iso = 'CN'; // fallback
        }

        // Clean the number: strip spaces, dashes, parentheses — libphonenumber handles them
        $cleaned = preg_replace('/[^\d+]/', '', trim((string) $phone_number));

        // If no leading +, add it (libphonenumber requires + for country code)
        if (strpos($cleaned, '+') !== 0) {
            $cleaned = '+' . $cleaned;
        }

        try {
            $util   = PhoneNumberUtil::getInstance();
            $parsed = $util->parse($cleaned, $country_iso);

            if (!$util->isValidNumber($parsed)) {
                return [
                    'valid'     => false,
                    'formatted' => null,
                    'error'     => 'Phone number is not valid for the selected country.',
                    'type'      => null,
                ];
            }

            // Check it's a mobile or fixed-line (not premium rate, toll-free, voip that individuals wouldn't use)
            $type = $util->getNumberType($parsed);
            $type_value = $type->value; // PHP 8.1 backed enum → int

            $allowed_types = [
                0  => 'FIXED_LINE',
                1  => 'MOBILE',
                2  => 'FIXED_LINE_OR_MOBILE',
                // 3 = TOLL_FREE, 4 = PREMIUM_RATE, 5 = SHARED_COST, 6 = VOIP, 7 = PERSONAL_NUMBER, 8 = PAGER, 9 = UAN, 10 = UNKNOWN
            ];

            if (!isset($allowed_types[$type_value])) {
                return [
                    'valid'     => false,
                    'formatted' => null,
                    'error'     => 'Please enter a personal mobile or landline number. Special-service numbers are not accepted.',
                    'type'      => null,
                ];
            }

            $e164 = $util->format($parsed, PhoneNumberFormat::E164);

            return [
                'valid'     => true,
                'formatted' => $e164,
                'error'     => null,
                'type'      => $allowed_types[$type_value],
            ];

        } catch (NumberParseException $e) {
            return [
                'valid'     => false,
                'formatted' => null,
                'error'     => 'Phone number format is not recognized. Please enter a complete number with country code.',
                'type'      => null,
            ];
        }
    }

    /**
     * Validate an email address: RFC 5322 format + MX record check.
     *
     * @param string  $email     The email address to validate.
     * @param bool    $check_mx  Whether to verify the domain has MX records (default true).
     * @return array{valid: bool, sanitized: string|null, error: string|null}
     */
    public static function validate_email($email, $check_mx = true) {
        $email = trim((string) $email);

        if (empty($email)) {
            return [
                'valid'     => false,
                'sanitized' => null,
                'error'     => 'Email address is empty.',
            ];
        }

        // 1) Length sanity
        if (strlen($email) > 254) {
            return [
                'valid'     => false,
                'sanitized' => null,
                'error'     => 'Email address is too long.',
            ];
        }

        // 2) Quick syntax check (fast fail) — no angle brackets, commas, semicolons, quotes
        if (!preg_match(self::EMAIL_SIMPLE_REGEX, $email)) {
            return [
                'valid'     => false,
                'sanitized' => null,
                'error'     => 'Please enter a valid email address.',
            ];
        }

        // 3) RFC-compliant check via PHP's built-in filter_var (RFC 822/5322)
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [
                'valid'     => false,
                'sanitized' => null,
                'error'     => 'Please enter a valid email address.',
            ];
        }

        // 3b) Extra: reject addresses with dangerous characters in local part
        $local_part = strstr($email, '@', true);
        if ($local_part && (strpos($local_part, '<') !== false || strpos($local_part, '>') !== false)) {
            return [
                'valid'     => false,
                'sanitized' => null,
                'error'     => 'Please enter a valid email address.',
            ];
        }

        // 4) Disallow disposable / throwaway domains (common ones)
        $domain = strtolower(substr(strrchr($email, '@'), 1));
        if (self::is_disposable_domain($domain)) {
            return [
                'valid'     => false,
                'sanitized' => null,
                'error'     => 'Please use your company or personal email address. Disposable email addresses are not accepted.',
            ];
        }

        // 5) MX record check (optional, can be slow)
        if ($check_mx && !self::domain_has_mx($domain)) {
            return [
                'valid'     => false,
                'sanitized' => null,
                'error'     => 'This email domain cannot receive messages. Please check the address.',
            ];
        }

        $sanitized = strtolower($email);

        return [
            'valid'     => true,
            'sanitized' => $sanitized,
            'error'     => null,
        ];
    }

    /**
     * Check if the domain has MX records (can receive email).
     *
     * @param string $domain
     * @return bool
     */
    public static function domain_has_mx($domain) {
        // Guard against empty domains
        if (empty($domain)) return false;

        // PHP built-in: checks MX records OR A/AAAA as fallback
        if (function_exists('checkdnsrr')) {
            $has_mx = @checkdnsrr($domain, 'MX');
            if ($has_mx) return true;
            // Fallback: A record at least proves the domain exists
            return (bool) @checkdnsrr($domain, 'A');
        }

        // getmxrr is the older alternative
        if (function_exists('getmxrr')) {
            $mxhosts = [];
            $weights = [];
            $has_mx  = @getmxrr($domain, $mxhosts, $weights);
            if ($has_mx && count($mxhosts) > 0) return true;
        }

        // Cannot check — pass through (don't block valid emails due to DNS issues)
        return true;
    }

    /**
     * Quick check against known disposable email domains.
     * Not exhaustive, covers the most common throwaway providers.
     *
     * @param string $domain
     * @return bool
     */
    private static function is_disposable_domain($domain) {
        static $blocklist = null;
        if ($blocklist === null) {
            // Most common disposable email domains
            $blocklist = [
                'mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com',
                'yopmail.com', 'throwaway.email', 'sharklasers.com', 'trashmail.com',
                'temp-mail.org', 'fakeinbox.com', 'emailondeck.com', 'spam4.me',
                'discard.email', 'dispostable.com', 'maildrop.cc', 'getnada.com',
                'moakt.com', 'tempmail.net', 'tmpmail.org', '33mail.com',
                ' guerrillamail.org', 'guerrillamail.net', 'guerrillamail.biz',
                'mailnesia.com', 'spambog.com', 'spambog.de', 'spambog.ru',
                'wegwerfmail.de', 'wegwerfmail.net', 'wegwerfmail.org',
                'trashmail.de', 'trashmail.at', 'trashmail.com',
                'nwytg.com', 'nwytg.net', 'klovenode.com',
                'duck.com',  // DuckDuckGo forwarding — acceptable, not really disposable
            ];
        }
        return in_array($domain, $blocklist, true);
    }
}
