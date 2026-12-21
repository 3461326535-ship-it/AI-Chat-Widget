<?php
/**
 * LISUN ERP read-only client (internal HTTP interface) for after-sales.
 *
 * Chain:
 *   PI number (Warranty Card)
 *     → saleOrder_getOrderIdByOrderCode  (exact PI → order id, "0" = not found)
 *     → saleOrder_selectById              (status, contract date, shipment)
 *     → saleOrderItems_selectByOrderId    (product codes + quantity)
 *     → LISUN Manual (class-manual-index.php)
 *
 * PRIVACY: ERP responses contain prices, costs and staff names. This class
 * lifts out ONLY the fields needed for support (code / English name / quantity
 * / shipped quantity / unit). Everything else is discarded and never stored or
 * sent to the LLM.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_ERP {

    const COOKIE_TRANSIENT  = 'lisun_online_erp_cookie';
    const PI_CACHE_PREFIX   = 'lisun_online_erp_pi_v2_';
    const COOKIE_TTL        = 1200;   // ERP session cookie, seconds
    const PI_CACHE_TTL      = 600;    // lookup result cache, seconds
    const WARRANTY_MONTHS   = 24;

    /**
     * Whitelist of product columns we are allowed to lift from the item rows.
     * Anything else (price, cost, profit, buyer, supplier…) stays behind.
     */
    const ITEM_COLUMNS = ['code', 'name_en', 'quantity', 'shipment_quantity', 'unit'];

    /** ERP base URL — configured in the admin settings page, never hard-coded. */
    public static function base_url() {
        return rtrim(trim((string) get_option('lisun_online_erp_url', '')), '/');
    }

    public static function is_configured() {
        return self::base_url() !== ''
            && trim((string) get_option('lisun_online_erp_user', '')) !== ''
            && trim((string) get_option('lisun_online_erp_pass', '')) !== '';
    }

    /** Normalise a PI number typed by a customer: trim, upper-case, drop inner spaces. */
    public static function normalize_pi($pi) {
        $pi = strtoupper(trim((string) $pi));
        $pi = preg_replace('/\s+/', '', $pi);
        return $pi;
    }

    /**
     * Verify a PI number and fetch the order's products.
     *
     * @param string $raw_pi
     * @return array
     *   ['ok'=>true,'found'=>false]
     *   ['ok'=>true,'found'=>true,'order'=>[…],'warranty'=>[…]]
     *   ['ok'=>false,'error'=>'invalid_format'|'not_configured'|'unavailable'|'unexpected_response'|'mismatch']
     */
    public static function lookup_pi($raw_pi) {
        $pi = self::normalize_pi($raw_pi);
        if ($pi === '' || !preg_match('/^[A-Z0-9][A-Z0-9-]{4,39}$/', $pi)) {
            return ['ok' => false, 'error' => 'invalid_format'];
        }

        if (!self::is_configured()) {
            return ['ok' => false, 'error' => 'not_configured'];
        }

        $cache_key = self::PI_CACHE_PREFIX . md5($pi);
        $cached = get_transient($cache_key);
        if (is_array($cached)) return $cached;

        $id = self::request_text('saleOrder_getOrderIdByOrderCode', ['orderCode' => $pi]);
        if (is_wp_error($id)) return self::error('unavailable', $id->get_error_message());
        $order_id = trim((string) $id);
        // Real ERP behaviour (2026-12-15): unknown PI → HTTP 200 with an empty
        // body; some UI calls return "0". Both mean "no such order".
        if ($order_id === '0' || $order_id === '') {
            $res = ['ok' => true, 'found' => false];
            set_transient($cache_key, $res, self::PI_CACHE_TTL);
            return $res;
        }
        if (!preg_match('/^\d+$/', $order_id)) {
            return self::error('unexpected_response', mb_substr($order_id, 0, 80));
        }

        $detail_raw = self::request_text('saleOrder_selectById', ['orderId' => $order_id]);
        if (is_wp_error($detail_raw)) return self::error('unavailable', $detail_raw->get_error_message());
        $detail = self::decode_envelope($detail_raw);
        $root = $detail['root'] ?? null;
        if (!is_array($root)) return self::error('unexpected_response', 'order detail is not readable');
        if (strcasecmp(trim((string) ($root['orderCode'] ?? '')), $pi) !== 0) {
            return self::error('mismatch', 'order code does not match the PI');
        }

        $items_raw = self::request_text('saleOrderItems_selectByOrderId', [
            'orderId'     => $order_id,
            'status'      => $root['status'] ?? '',
            'isHiddBeans' => 'false',
            'p'           => 1,
        ]);
        if (is_wp_error($items_raw)) return self::error('unavailable', $items_raw->get_error_message());
        $items = self::decode_items($items_raw);
        if ($items === null) return self::error('unexpected_response', 'invalid ERP order items');

        $ship_date = self::date_str($root['shipDateStr'] ?? ($root['shipDate'] ?? ''));
        $shipment_qty = isset($root['shipmentQuantity']) ? (float) $root['shipmentQuantity'] : 0.0;
        $shipped = ($ship_date !== '') || $shipment_qty > 0;

        $order = [
            'code'           => $pi,
            'id'             => $order_id,
            'status'         => self::clean_text($root['statusName'] ?? '', 40),
            'contract_date'  => self::date_str($root['contractDateStr'] ?? ($root['contractDate'] ?? '')),
            'ship_deadline'  => self::date_str($root['shipDeadlineFormat'] ?? ($root['shipDeadline'] ?? '')),
            'ship_date'      => $ship_date,
            'shipped'        => $shipped,
            'items'          => $items,
        ];
        $warranty = self::warranty_for($order);

        $res = [
            'ok'         => true,
            'found'      => true,
            'order'      => $order,
            'warranty'   => $warranty,
            'checked_at' => gmdate('Y-m-d H:i:s'),
        ];
        set_transient($cache_key, $res, self::PI_CACHE_TTL);
        return $res;
    }

    /** Free-mail domains are never a company identity. */
    private static function is_public_mail_domain($domain) {
        return in_array(strtolower($domain), [
            'gmail.com','googlemail.com','yahoo.com','yahoo.co.uk','ymail.com','rocketmail.com',
            'hotmail.com','outlook.com','live.com','msn.com','icloud.com','me.com','mac.com',
            'aol.com','yandex.ru','yandex.com','mail.ru','qq.com','163.com','126.com','sina.com',
            'foxmail.com','protonmail.com','proton.me','gmx.com','gmx.net','web.de','mail.com',
        ], true);
    }

    private static function usable_company_name($company) {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $company));
        if (mb_strlen($name) < 3) return false;
        return !in_array(strtolower($name), ['test','testing','none','n/a','na','unknown','company','demo','sample','your company','home','personal','individual','abc','xxx','qq','gmail'], true);
    }

    /**
     * Fallback identity search after several after-sales turns with no PI.
     * Uses only the session profile's company and business email domain. Returns
     * candidate order codes only; a candidate is NOT a verified order.
     *
     * @return array{ok:bool,candidates:array<int,array>,queried:array,error?:string,too_many?:bool}
     */
    public static function find_customer_order_candidates($company, $email) {
        $company = trim(preg_replace('/\s+/u', ' ', (string) $company));
        $email = trim((string) $email);
        if (function_exists('apply_filters')) {
            $override = apply_filters('lisun_online_customer_candidates', null, $company, $email);
            if (is_array($override)) return $override;
        }
        $domain = '';
        $at = strrpos($email, '@');
        if ($at !== false) $domain = strtolower(trim(substr($email, $at + 1)));

        $queries = [];
        if ($domain !== '' && strpos($domain, '.') !== false && !self::is_public_mail_domain($domain)) {
            $queries[] = ['type' => 'email_domain', 'value' => $domain];
        }
        if (self::usable_company_name($company)) {
            $queries[] = ['type' => 'company', 'value' => $company];
        }
        if (!$queries) return ['ok' => true, 'candidates' => [], 'queried' => [], 'error' => 'no_usable_identity'];

        $candidates = []; $queried = []; $seen = []; $errors = []; $too_many = false;
        foreach ($queries as $q) {
            $queried[] = $q['type'];
            $body = self::request_text('bccompany_listOfAjax', [
                'searchValue' => $q['value'], 'p' => 1, 'company_tag' => 'allExceptDel',
                'use_status_tag' => 'all', 'orderByField' => 'lastContact_Date desc',
                'tabTag' => 'all', 'isBuyer' => '0', 'userDefaultTableName' => 'b_cust_company',
            ]);
            if (is_wp_error($body)) { $errors[] = 'company_transport'; continue; }
            $j = json_decode((string) $body, true);
            if (!is_array($j) || !isset($j['root']) || !is_array($j['root'])) { $errors[] = 'company_response'; continue; }
            $rows = $j['root'];
            if (count($rows) > 8) { $too_many = true; continue; } // too broad — do not guess
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $com_id = (string) ($row['com_Id'] ?? '');
                $customer_id = (string) ($row['customer_Id'] ?? '');
                $name = trim((string) ($row['com_Name'] ?? ''));
                if ($com_id === '' || $customer_id === '') continue;
                $body2 = self::request_text('saleOrder_getAllOrderCodesByCustomerId', ['customerId' => $customer_id]);
                if (is_wp_error($body2)) { $errors[] = 'orders_transport'; continue; }
                $codes = json_decode((string) $body2, true);
                if (!is_array($codes)) { $errors[] = 'orders_response'; continue; }
                foreach ($codes as $code) {
                    $code = strtoupper(trim((string) $code));
                    if (!preg_match('/^PILS[A-Z0-9-]+$/', $code) || isset($seen[$code])) continue;
                    $seen[$code] = true;
                    $candidates[] = ['order_code' => $code, 'company' => $name, 'com_id' => $com_id,
                        'customer_id' => $customer_id, 'matched_by' => $q['type']];
                    if (count($candidates) >= 6) break 3;
                }
            }
        }
        return ['ok' => !empty($candidates) || empty($errors), 'candidates' => $candidates,
            'queried' => $queried, 'too_many' => $too_many, 'error' => $errors ? implode(',', array_unique($errors)) : ''];
    }

    /**
     * 24-month warranty calculation.
     *
     * Policy: 24 months counted from the shipment date recorded in the order.
     * If the order has not shipped yet, the warranty period has not started.
     * If it is marked shipped but the shipment date is missing, the contract
     * date is used as a provisional basis (basis = contract_date_estimate).
     *
     * @param array $order  ['ship_date'=>'YYYY-MM-DD', 'shipped'=>bool, 'contract_date'=>…]
     * @param int|null $now_ts
     * @return array{months:int,state:string,until:string,base_date:string,basis:string}
     */
    public static function warranty_for(array $order, $now_ts = null) {
        $now_ts = $now_ts === null ? time() : (int) $now_ts;
        $months = self::WARRANTY_MONTHS;
        $base_state = ['months' => $months, 'state' => 'unknown', 'until' => '', 'base_date' => '', 'basis' => 'unknown'];

        $ship = trim((string) ($order['ship_date'] ?? ''));
        $shipped = !empty($order['shipped']);

        if ($ship === '' && !$shipped) {
            return ['months' => $months, 'state' => 'not_started', 'until' => '', 'base_date' => '', 'basis' => 'not_shipped'];
        }
        if ($ship !== '') {
            $base = $ship;
            $basis = 'ship_date';
        } else {
            $base = trim((string) ($order['contract_date'] ?? ''));
            $basis = 'contract_date_estimate';
        }
        if ($base === '') return $base_state;

        $ts = strtotime($base . ' 00:00:00 UTC');
        if ($ts === false) return $base_state;
        $until_ts = strtotime('+' . $months . ' months', $ts);
        if ($until_ts === false) return $base_state;

        $until = gmdate('Y-m-d', $until_ts);
        $today = gmdate('Y-m-d', $now_ts);
        // The last day of the warranty period is included.
        $state = ($today <= $until) ? 'active' : 'expired';

        return [
            'months'    => $months,
            'state'     => $state,
            'until'     => $until,
            'base_date' => gmdate('Y-m-d', $ts),
            'basis'     => $basis,
        ];
    }

    /**
     * Decode the ERP "loose JS object literal" envelope, e.g. {root:{…}} or {root:[[…]]}.
     * Returns ['root' => …] or null.
     */
    public static function decode_envelope($text) {
        if (!is_string($text)) return null;
        $t = trim($text);
        if ($t === '' || $t[0] !== '{') return null;
        $json = preg_replace('/^\{\s*root\s*:/', '{"root":', $t, 1);
        $j = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($j)) return null;
        if (!array_key_exists('root', $j)) return null;
        return $j;
    }

    /** A valid empty list and an unreadable order are different outcomes. */
    public static function decode_items($text) {
        if (!is_string($text)) return null;
        $json = preg_replace('/^\{\s*root\s*:/', '{"root":', trim($text), 1);
        $envelope = json_decode($json);
        if (!is_array($envelope->root ?? null)) return null;
        $rows = json_decode($json, true)['root'];
        foreach ($rows as $row) {
            if (!is_array($row)) return null;
            $has_code = false;
            foreach ($row as $col) {
                if (!is_string($col['columnName'] ?? null)) return null;
                $key = $col['columnName'];
                if (!in_array($key, self::ITEM_COLUMNS, true)) continue;
                $values = $col['columnValues'] ?? null;
                if (!is_array($values)) return null;
                foreach ($values as $value) {
                    if ($value !== null && !is_scalar($value)) return null;
                }
                if ($key === 'code') $has_code = trim((string) ($values[0] ?? '')) !== '';
            }
            if (!$has_code) return null;
        }
        return self::extract_items($rows);
    }

    /**
     * Map item rows (each row = list of column descriptors) to lightweight items,
     * keeping ONLY whitelisted columns. Duplicate codes are aggregated.
     */
    public static function extract_items($root) {
        if (!is_array($root)) return [];
        $by_code = [];
        foreach ($root as $row) {
            if (!is_array($row)) continue;
            $cols = [];
            foreach ($row as $col) {
                if (!is_array($col) || empty($col['columnName'])) continue;
                $name = (string) $col['columnName'];
                if (!in_array($name, self::ITEM_COLUMNS, true)) continue;
                $vals = isset($col['columnValues']) && is_array($col['columnValues']) ? $col['columnValues'] : [];
                if ($name === 'unit') {
                    // unit is a [code, label] pair; the human label is the last value
                    $cols['unit'] = (string) end($vals);
                } else {
                    $cols[$name] = isset($vals[0]) ? (string) $vals[0] : '';
                }
            }
            $code = trim($cols['code'] ?? '');
            if ($code === '') continue;
            $qty = isset($cols['quantity']) ? (float) $cols['quantity'] : 0.0;
            $shipped_qty = isset($cols['shipment_quantity']) ? (float) $cols['shipment_quantity'] : 0.0;
            $name = self::clean_text($cols['name_en'] ?? '', 200);
            if (isset($by_code[$code])) {
                $by_code[$code]['quantity'] += $qty;
                $by_code[$code]['shipped_quantity'] += $shipped_qty;
                continue;
            }
            $by_code[$code] = [
                'code'             => $code,
                'name'             => $name !== '' ? $name : $code,
                'quantity'         => $qty,
                'shipped_quantity' => $shipped_qty,
                'unit'             => self::clean_text($cols['unit'] ?? '', 20),
            ];
        }
        return array_values($by_code);
    }

    /* ── HTTP plumbing ─────────────────────────────────────────── */

    private static function error($code, $detail = '') {
        if ($detail !== '') {
            error_log('[lisun after-sales] ERP ' . $code . ': ' . mb_substr((string) $detail, 0, 300));
        }
        return ['ok' => false, 'error' => $code];
    }

    /**
     * POST to an ERP endpoint and return the raw body (WP_Error on transport problem).
     * Transparently re-logs in once if the session expired.
     */
    private static function request_text($path, $params) {
        if (!get_transient(self::COOKIE_TRANSIENT)) {
            $login = self::login();
            if (is_wp_error($login)) return $login;
        }
        $body = self::http($path, $params);
        if (is_wp_error($body)) return $body;
        if (self::looks_like_login($body) || self::looks_like_script_redirect($body)) {
            $login = self::login();
            if (is_wp_error($login)) return $login;
            $body = self::http($path, $params);
        }
        return $body;
    }

    /** Unauthenticated ERP calls may answer with a tiny <script>top.location.href='/'</script>. */
    private static function looks_like_script_redirect($body) {
        if (!is_string($body) || $body === '') return false;
        $head = ltrim(substr($body, 0, 500));
        return stripos($head, '<script') === 0 && stripos($head, 'top.location.href') !== false;
    }

    public static function login() {
        delete_transient(self::COOKIE_TRANSIENT);
        $warm = self::http('/', null);
        if (is_wp_error($warm)) return $warm;
        $body = self::http('/', [
            'userId'         => (string) get_option('lisun_online_erp_user', ''),
            'password'       => (string) get_option('lisun_online_erp_pass', ''),
            'languageOption' => 'chinese',
            'redirectUrl'    => '',
            'target'         => '',
        ]);
        if (is_wp_error($body)) return $body;
        if (self::looks_like_login($body)) {
            return new WP_Error('erp_login', 'ERP login failed');
        }
        return true;
    }

    private static function looks_like_login($body) {
        return is_string($body)
            && strpos($body, 'id="frmLogin"') !== false
            && strpos($body, 'menu-container') === false;
    }

    private static function http($path, $params = null) {
        $url = preg_match('#^https?://#i', $path)
            ? $path
            : self::base_url() . '/' . ltrim($path, '/');

        $args = [
            'timeout'     => 20,
            'redirection' => 0,
            'headers'     => [
                'Referer'    => self::base_url() . '/',
                'User-Agent' => 'LISUN-Chat-AfterSales/1.0',
            ],
        ];
        $cookie = get_transient(self::COOKIE_TRANSIENT);
        if ($cookie) $args['headers']['Cookie'] = $cookie;

        if ($params !== null) {
            $args['method'] = 'POST';
            $args['body']   = $params;
            $args['headers']['Content-Type'] = 'application/x-www-form-urlencoded; charset=UTF-8';
        } else {
            $args['method'] = 'GET';
        }

        $resp = wp_remote_request($url, $args);
        if (is_wp_error($resp)) return $resp;

        $code = (int) wp_remote_retrieve_response_code($resp);
        $body = (string) wp_remote_retrieve_body($resp);
        self::capture_cookie($resp);

        if ($code >= 400) {
            return new WP_Error('erp_http', 'ERP returned HTTP ' . $code);
        }
        return $body;
    }

    private static function capture_cookie($resp) {
        $headers = wp_remote_retrieve_headers($resp);
        $set = [];
        if (is_object($headers) && method_exists($headers, 'getAll')) {
            $all = $headers->getAll();
            $set = $all['set-cookie'] ?? [];
        } elseif (is_array($headers)) {
            $set = $headers['set-cookie'] ?? [];
        }
        if (is_string($set)) $set = [$set];
        foreach ((array) $set as $line) {
            if (preg_match('/(?:^|;\s*)JSESSIONID=([^;\s]+)/i', (string) $line, $m)) {
                set_transient(self::COOKIE_TRANSIENT, 'JSESSIONID=' . $m[1], self::COOKIE_TTL);
            }
        }
    }

    /* ── small text helpers ────────────────────────────────────── */

    private static function clean_text($s, $max = 200) {
        $s = trim(preg_replace('/\s+/u', ' ', (string) $s));
        if (function_exists('mb_substr')) return mb_substr($s, 0, $max);
        return substr($s, 0, $max);
    }

    /** Convert ERP dates such as "Dec 11, 2026 12:00:00 AM" or "2026-12-11" to Y-m-d ('' if unusable). */
    private static function date_str($v) {
        $v = trim((string) $v);
        if ($v === '') return '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $v)) return substr($v, 0, 10);
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : '';
    }
}
