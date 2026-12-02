<?php
/**
 * Leads Management Page
 * WP_List_Table for viewing inquiries
 *
 * @package LISUN_Online_Chat
 */

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class LISUN_Online_Chat_Leads {

    public static function init() {
        add_action('wp_ajax_lisun_resend_email', [__CLASS__, 'ajax_resend_email']);
        add_action('wp_ajax_lisun_save_correction', [__CLASS__, 'ajax_save_correction']);
        add_action('wp_ajax_lisun_bulk_action', [__CLASS__, 'ajax_bulk_action']);
    }

    public static function render() {
        $action = $_GET['action'] ?? 'list';
        if ($action === 'view' && !empty($_GET['sid'])) {
            self::render_detail(sanitize_text_field($_GET['sid']));
            return;
        }
        if ($action === 'export') {
            self::export_csv();
            return;
        }
        if ($action === 'delete' && !empty($_GET['sid'])) {
            self::handle_delete(sanitize_text_field($_GET['sid']));
            return;
        }
        self::render_list();
    }

    /* ── List Table ── */

    /**
     * Build a filter URL that preserves all current filter params,
     * with optional overrides. Pass null to remove a param.
     */
    private static function filter_url($overrides = []) {
        $base = admin_url('admin.php?page=lisun-online-chat-leads');

        // Read current values
        $params = [
            'lead_status'  => sanitize_text_field($_GET['lead_status'] ?? ''),
            'consult_type' => sanitize_text_field($_GET['consult_type'] ?? ''),
            'source'       => sanitize_text_field($_GET['source'] ?? ''),
            's'            => sanitize_text_field($_GET['s'] ?? ''),
            'date_from'    => sanitize_text_field($_GET['date_from'] ?? ''),
            'date_to'      => sanitize_text_field($_GET['date_to'] ?? ''),
            'country'      => sanitize_text_field($_GET['country'] ?? ''),
            'send_status'  => sanitize_text_field($_GET['send_status'] ?? ''),
        ];

        // Apply overrides (null = remove)
        foreach ($overrides as $key => $val) {
            if ($val === null) {
                unset($params[$key]);
            } else {
                $params[$key] = $val;
            }
        }

        // Build query string, skipping empties
        $args = ['page' => 'lisun-online-chat-leads'];
        foreach ($params as $key => $val) {
            if ($val !== '') {
                $args[$key] = $val;
            }
        }

        return add_query_arg($args, $base);
    }

    /**
     * Output hidden inputs for all active filters (for use inside <form> elements).
     */
    private static function filter_hidden_inputs() {
        $fields = [
            'lead_status'  => sanitize_text_field($_GET['lead_status'] ?? ''),
            'consult_type' => sanitize_text_field($_GET['consult_type'] ?? ''),
            'source'       => sanitize_text_field($_GET['source'] ?? ''),
            's'            => sanitize_text_field($_GET['s'] ?? ''),
            'date_from'    => sanitize_text_field($_GET['date_from'] ?? ''),
            'date_to'      => sanitize_text_field($_GET['date_to'] ?? ''),
            'country'      => sanitize_text_field($_GET['country'] ?? ''),
            'send_status'  => sanitize_text_field($_GET['send_status'] ?? ''),
        ];
        $html = '';
        foreach ($fields as $name => $value) {
            if ($value !== '') {
                $html .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">' . "\n";
            }
        }
        return $html;
    }

    public static function render_list() {
        $leads_table = new LISUN_Online_Leads_Table();
        $leads_table->prepare_items();

        $status_filter   = sanitize_text_field($_GET['lead_status'] ?? '');
        $consult_filter  = sanitize_text_field($_GET['consult_type'] ?? '');
        $source_filter   = sanitize_text_field($_GET['source'] ?? '');
        $search_query    = sanitize_text_field($_GET['s'] ?? '');
        $date_from       = sanitize_text_field($_GET['date_from'] ?? '');
        $date_to         = sanitize_text_field($_GET['date_to'] ?? '');
        $country_filter  = sanitize_text_field($_GET['country'] ?? '');
        $send_status     = sanitize_text_field($_GET['send_status'] ?? '');

        $base_url = admin_url('admin.php?page=lisun-online-chat-leads');
        $export_url = wp_nonce_url(admin_url('admin.php?page=lisun-online-chat-leads&action=export'), 'lisun_online_export_leads');

        // Fetch distinct countries for the dropdown
        global $wpdb;
        $countries = $wpdb->get_col("SELECT DISTINCT COALESCE(NULLIF(country,''), geo_country) AS display_country FROM {$wpdb->prefix}lisun_profiles WHERE (country IS NOT NULL AND country != '') OR (geo_country IS NOT NULL AND geo_country != '') ORDER BY display_country ASC");
        if (!is_array($countries)) $countries = [];

        // Build active filter tags
        $active_tags = [];
        if ($consult_filter) {
            $active_tags[] = ['label' => '对话类型: ' . ($consult_filter === 'pre_sale' ? '售前' : '售后'), 'key' => 'consult_type'];
        }
        if ($source_filter) {
            $active_tags[] = ['label' => '来源: ' . ($source_filter === 'chat' ? 'Chat' : 'Form'), 'key' => 'source'];
        }
        if ($country_filter) {
            $active_tags[] = ['label' => '国家/地区: ' . $country_filter, 'key' => 'country'];
        }
        if ($send_status) {
            $ss_labels = ['sent' => '已发', 'retry' => '重发', 'unsent' => '未发'];
            $active_tags[] = ['label' => '发送: ' . ($ss_labels[$send_status] ?? $send_status), 'key' => 'send_status'];
        }
        if ($date_from || $date_to) {
            $dt = '日期: ' . ($date_from ?: '⋯') . ' ~ ' . ($date_to ?: '⋯');
            $active_tags[] = ['label' => $dt, 'key' => 'date'];
        }
        ?>
        <div class="wrap lisun-leads-wrap">
            <style>
                /* ── Scoped styles for leads list (matches lisun_leads_list_redesign.html) ── */

                /* ── Page header ── */
                .lisun-leads-wrap .page-header {
                    display: flex;
                    justify-content: space-between;
                    align-items: center;
                    margin-bottom: 16px;
                    flex-wrap: wrap;
                    gap: 12px;
                }
                .lisun-leads-wrap .page-header h1 { margin: 0; }

                /* ── Filter label ── */
                .lisun-leads-wrap .search-bar {
                    background: #fff;
                    border: 1px solid #c3c4c7;
                    border-radius: 4px;
                    padding: 12px 16px;
                    margin-bottom: 12px;
                }
                .lisun-leads-wrap .search-row {
                    display: flex;
                    flex-wrap: wrap;
                    gap: 10px;
                    align-items: center;
                }
                .lisun-leads-wrap .search-input-wrap {
                    position: relative;
                    flex: 1 1 240px;
                    min-width: 200px;
                }
                .lisun-leads-wrap .search-input-wrap input {
                    width: 100%;
                    padding: 6px 10px 6px 32px;
                    border: 1px solid #8c8f94;
                    border-radius: 3px;
                    font-size: 13px;
                    font-family: inherit;
                    line-height: 1.4;
                }
                .lisun-leads-wrap .search-input-wrap input:focus {
                    border-color: #2271b1;
                    box-shadow: 0 0 0 1px #2271b1;
                    outline: none;
                }
                .lisun-leads-wrap .search-icon {
                    position: absolute;
                    left: 10px;
                    top: 50%;
                    transform: translateY(-50%);
                    color: #8c8f94;
                    pointer-events: none;
                }

                /* ── Checkbox groups ── */
                .lisun-leads-wrap .checkbox-group {
                    display: flex;
                    align-items: center;
                    gap: 12px;
                    flex-wrap: wrap;
                }
                .lisun-leads-wrap .checkbox-group label {
                    display: inline-flex;
                    align-items: center;
                    gap: 4px;
                    font-size: 13px;
                    cursor: pointer;
                    user-select: none;
                }
                .lisun-leads-wrap .checkbox-group input[type="checkbox"] { margin: 0; }
                .lisun-leads-wrap .checkbox-group .group-label {
                    font-size: 12px;
                    color: #646970;
                    font-weight: 500;
                    margin-right: 4px;
                }

                /* ── Filter selects ── */
                .lisun-leads-wrap .filter-select {
                    padding: 6px 24px 6px 8px;
                    border: 1px solid #8c8f94;
                    border-radius: 3px;
                    font-size: 13px;
                    font-family: inherit;
                    background: #fff;
                    min-width: 120px;
                    line-height: 1.4;
                }
                .lisun-leads-wrap .filter-select:focus {
                    border-color: #2271b1;
                    box-shadow: 0 0 0 1px #2271b1;
                    outline: none;
                }

                /* ── Date range ── */
                .lisun-leads-wrap .date-range {
                    display: flex;
                    align-items: center;
                    gap: 6px;
                }
                .lisun-leads-wrap .date-range input {
                    padding: 6px 8px;
                    border: 1px solid #8c8f94;
                    border-radius: 3px;
                    font-size: 13px;
                    font-family: inherit;
                    width: 130px;
                    line-height: 1.4;
                }
                .lisun-leads-wrap .date-range span { color: #646970; font-size: 12px; }

                /* ── Buttons ── */
                .lisun-leads-wrap .button {
                    display: inline-flex; align-items: center; gap: 6px;
                    padding: 6px 14px; border-radius: 3px;
                    border: 1px solid #2271b1; background: #2271b1; color: #fff;
                    font-size: 13px; cursor: pointer; text-decoration: none;
                    white-space: nowrap; font-family: inherit; line-height: 1.4;
                }
                .lisun-leads-wrap .button:hover { background: #135e96; border-color: #135e96; }
                .lisun-leads-wrap .button-secondary { background: #f6f7f7; color: #2271b1; border-color: #2271b1; }
                .lisun-leads-wrap .button-secondary:hover { background: #f0f6fc; }
                .lisun-leads-wrap .button-small { padding: 4px 10px; font-size: 12px; }
                .lisun-leads-wrap .button-danger { background: #d63638; border-color: #d63638; }
                .lisun-leads-wrap .button-danger:hover { background: #b32d2e; border-color: #b32d2e; }
                .lisun-leads-wrap .button-link {
                    background: none; border: none; color: #2271b1;
                    padding: 4px 0; font-size: 12px; cursor: pointer;
                    text-decoration: underline; font-family: inherit;
                }
                .lisun-leads-wrap .button-link:hover { color: #135e96; }

                /* ── Advanced filters ── */
                .lisun-leads-wrap .advanced-filters {
                    display: none;
                    width: 100%;
                    margin-top: 12px;
                    padding-top: 12px;
                    border-top: 1px solid #f0f0f1;
                    flex-wrap: wrap;
                    gap: 16px;
                    align-items: flex-end;
                }
                .lisun-leads-wrap .advanced-filters.open { display: flex; }
                .lisun-leads-wrap .filter-group { display: flex; flex-direction: column; gap: 4px; }
                .lisun-leads-wrap .filter-group label { font-size: 11px; color: #646970; font-weight: 500; }

                /* ── Active filter tags ── */
                .lisun-leads-wrap .active-filters {
                    display: flex;
                    flex-wrap: wrap;
                    gap: 6px;
                    align-items: center;
                    margin-bottom: 12px;
                }
                .lisun-leads-wrap .active-filters.hidden { display: none; }
                .lisun-leads-wrap .filter-tag {
                    display: inline-flex;
                    align-items: center;
                    gap: 4px;
                    padding: 3px 10px;
                    background: #f0f6fc;
                    border: 1px solid #c5d9ed;
                    border-radius: 12px;
                    font-size: 12px;
                    color: #2271b1;
                }
                .lisun-leads-wrap .filter-tag .remove {
                    cursor: pointer;
                    color: #2271b1;
                    font-weight: 700;
                    line-height: 1;
                    text-decoration: none;
                }
                .lisun-leads-wrap .filter-tag .remove:hover { color: #d63638; }
                .lisun-leads-wrap .clear-all { font-size: 12px; color: #d63638; cursor: pointer; }
                .lisun-leads-wrap .clear-all:hover { text-decoration: underline; }

                /* ── Table ── */
                .lisun-leads-wrap .wp-list-table {
                    width: 100%; border-collapse: collapse;
                    background: #fff; border: 1px solid #c3c4c7;
                    box-shadow: 0 1px 1px rgba(0,0,0,.04);
                }
                .lisun-leads-wrap .wp-list-table thead th {
                    text-align: left; padding: 10px 12px; font-weight: 600;
                    color: #1d2327; border-bottom: 1px solid #c3c4c7;
                    background: #fff; font-size: 13px; white-space: nowrap;
                }
                .lisun-leads-wrap .wp-list-table thead th.sortable { cursor: pointer; }
                .lisun-leads-wrap .wp-list-table thead th.sortable:hover { color: #2271b1; }
                .lisun-leads-wrap .wp-list-table thead th .sort-icon {
                    display: inline-block; width: 0; height: 0;
                    margin-left: 4px; vertical-align: middle;
                    border-left: 4px solid transparent; border-right: 4px solid transparent;
                    border-bottom: 5px solid #646970;
                }
                .lisun-leads-wrap .wp-list-table tbody td {
                    padding: 10px 12px; border-bottom: 1px solid #f0f0f1;
                    vertical-align: middle; font-size: 13px; color: #3c434a;
                }
                .lisun-leads-wrap .wp-list-table tbody tr:hover { background: #f6f7f7; }
                .lisun-leads-wrap .wp-list-table tbody tr:last-child td { border-bottom: none; }
                .lisun-leads-wrap .wp-list-table .check-column { width: 32px; padding: 10px 0 10px 12px !important; text-align: center; }
                .lisun-leads-wrap .wp-list-table .check-column input { margin: 0; }
                .lisun-leads-wrap .col-date { white-space: nowrap; }

                /* ── Name link ── */
                .lisun-leads-wrap .name-link { color: #2271b1; text-decoration: none; font-weight: 500; }
                .lisun-leads-wrap .name-link:hover { text-decoration: underline; color: #135e96; }

                /* ── Badges ── */
                .lisun-leads-wrap .badge {
                    display: inline-flex; align-items: center; gap: 4px;
                    padding: 2px 8px; border-radius: 12px;
                    font-size: 11px; font-weight: 500; line-height: 1.5;
                    white-space: nowrap;
                }
                .lisun-leads-wrap .badge-presale { background: #edfaef; color: #00a32a; }
                .lisun-leads-wrap .badge-aftersale { background: #f0f6fc; color: #2271b1; }
                .lisun-leads-wrap .badge-chat { background: #fcf9e8; color: #996b00; }
                .lisun-leads-wrap .badge-form { background: #f0f0f1; color: #646970; }

                /* ── Send status ── */
                .lisun-leads-wrap .send-status {
                    display: inline-flex; align-items: center; gap: 4px;
                    font-size: 12px; white-space: nowrap;
                }
                .lisun-leads-wrap .send-status.sent { color: #00a32a; }
                .lisun-leads-wrap .send-status.retry { color: #d63638; }
                .lisun-leads-wrap .send-status .dot { width: 6px; height: 6px; border-radius: 50%; display: inline-block; }
                .lisun-leads-wrap .send-status.sent .dot { background: #00a32a; }
                .lisun-leads-wrap .send-status.retry .dot { background: #d63638; }

                /* ── Correction count ── */
                .lisun-leads-wrap .corr-count {
                    display: inline-block; min-width: 20px; text-align: center;
                    padding: 1px 6px; border-radius: 10px;
                    font-size: 11px; font-weight: 600;
                }
                .lisun-leads-wrap .corr-zero { color: #646970; background: #f0f0f1; }
                .lisun-leads-wrap .corr-active { color: #d63638; background: #fcf0f1; }

                .lisun-leads-wrap .empty { color: #c3c4c7; font-style: italic; }

                /* ── Row actions (hover) ── */
                .lisun-leads-wrap .row-actions {
                    display: none;
                    font-size: 12px;
                    color: #646970;
                }
                .lisun-leads-wrap tbody tr:hover .row-actions { display: inline; }
                .lisun-leads-wrap .row-actions a { color: #2271b1; text-decoration: none; margin-left: 6px; }
                .lisun-leads-wrap .row-actions a:hover { text-decoration: underline; }
                .lisun-leads-wrap .row-actions .sep { color: #dcdcde; margin: 0 2px; }

                /* ── Tablenav ── */
                .lisun-leads-wrap .tablenav {
                    display: flex; justify-content: space-between; align-items: center;
                    margin-top: 12px; font-size: 12px; color: #646970;
                    flex-wrap: wrap; gap: 8px;
                }
                .lisun-leads-wrap .tablenav .displaying-num { font-style: italic; }
                .lisun-leads-wrap .tablenav .pagination {
                    display: flex; align-items: center; gap: 4px;
                }
                .lisun-leads-wrap .tablenav .pagination a,
                .lisun-leads-wrap .tablenav .pagination span {
                    display: inline-block; padding: 4px 8px;
                    border: 1px solid #c3c4c7; border-radius: 3px;
                    text-decoration: none; color: #2271b1;
                    font-size: 12px; background: #fff;
                }
                .lisun-leads-wrap .tablenav .pagination a:hover { background: #f0f6fc; }
                .lisun-leads-wrap .tablenav .pagination span.current {
                    background: #2271b1; color: #fff; border-color: #2271b1;
                }
                .lisun-leads-wrap .tablenav .pagination .dots {
                    border: none; background: transparent; color: #646970;
                }

                .lisun-leads-wrap .bulk-actions { display: flex; align-items: center; gap: 8px; margin-bottom: 10px; }
                .lisun-leads-wrap .bulk-actions select {
                    padding: 4px 8px; border: 1px solid #8c8f94;
                    border-radius: 3px; font-size: 13px; background: #fff;
                }

                @media (max-width: 782px) {
                    .lisun-leads-wrap .page-header { flex-direction: column; align-items: flex-start; }
                    .lisun-leads-wrap .search-row { flex-direction: column; align-items: stretch; }
                    .lisun-leads-wrap .search-input-wrap { flex: 1 1 auto; }
                    .lisun-leads-wrap .checkbox-group { justify-content: flex-start; }
                    .lisun-leads-wrap .wp-list-table { display: block; overflow-x: auto; }
                }
            </style>

            <!-- ── Page Header ── -->
            <div class="page-header">
                <h1>客户线索</h1>
                <a href="<?php echo esc_url($export_url); ?>" class="button button-secondary button-small">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:middle;margin-right:4px;"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                    导出 CSV
                </a>
            </div>

            <!-- ── Search & Filter Bar ── -->
            <div class="search-bar">
                <form method="get" style="margin:0;">
                    <input type="hidden" name="page" value="lisun-online-chat-leads">
                    <div class="search-row">
                        <div class="search-input-wrap">
                            <svg class="search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                            <input type="search" name="s" value="<?php echo esc_attr($search_query); ?>" placeholder="搜索姓名、公司、邮箱、电话...">
                        </div>

                        <div class="checkbox-group">
                            <span class="group-label">对话类型:</span>
                            <input type="hidden" name="consult_type" id="consult_type_input" value="<?php echo esc_attr($consult_filter); ?>">
                            <label><input type="checkbox" class="type-cb" value="pre_sale" <?php if (empty($consult_filter) || $consult_filter === 'pre_sale') echo 'checked'; ?>> 售前</label>
                            <label><input type="checkbox" class="type-cb" value="after_sale" <?php if (empty($consult_filter) || $consult_filter === 'after_sale') echo 'checked'; ?>> 售后</label>
                        </div>

                        <div class="checkbox-group">
                            <span class="group-label">来源:</span>
                            <input type="hidden" name="source" id="source_input" value="<?php echo esc_attr($source_filter); ?>">
                            <label><input type="checkbox" class="source-cb" value="chat" <?php if (empty($source_filter) || $source_filter === 'chat') echo 'checked'; ?>> Chat</label>
                            <label><input type="checkbox" class="source-cb" value="form" <?php if (empty($source_filter) || $source_filter === 'form') echo 'checked'; ?>> Form</label>
                        </div>

                        <select name="country" class="filter-select">
                            <option value="">所有国家/地区</option>
                            <?php foreach ($countries as $c): ?>
                                <option value="<?php echo esc_attr($c); ?>" <?php selected($country_filter, $c); ?>><?php echo esc_html($c); ?></option>
                            <?php endforeach; ?>
                        </select>

                        <select name="send_status" class="filter-select">
                            <option value="">发送状态</option>
                            <option value="sent" <?php selected($send_status, 'sent'); ?>>已发</option>
                            <option value="retry" <?php selected($send_status, 'retry'); ?>>重发</option>
                            <option value="unsent" <?php selected($send_status, 'unsent'); ?>>未发</option>
                        </select>

                        <div class="date-range">
                            <input type="date" name="date_from" value="<?php echo esc_attr($date_from); ?>">
                            <span>至</span>
                            <input type="date" name="date_to" value="<?php echo esc_attr($date_to); ?>">
                        </div>

                        <button type="submit" class="button button-small">筛选</button>
                        <button type="button" class="button-link" onclick="document.getElementById('lisunAdvancedFilters').classList.toggle('open'); this.textContent = this.textContent.includes('▼') ? '高级筛选 ▲' : '高级筛选 ▼';">高级筛选 ▼</button>
                    </div>

                    <!-- Advanced Filters -->
                    <div class="advanced-filters" id="lisunAdvancedFilters">
                        <div class="filter-group">
                            <label>修正次数</label>
                            <select name="correction_count" class="filter-select">
                                <option value="">全部</option>
                                <option value="0">0 次</option>
                                <option value="1">≥ 1 次</option>
                                <option value="2">≥ 2 次</option>
                            </select>
                        </div>
                        <div class="filter-group">
                            <label>排序方式</label>
                            <select name="orderby" class="filter-select">
                                <option value="">日期 ↓ 最新</option>
                                <option value="date">日期 ↓ 最新</option>
                                <option value="date_asc">日期 ↑ 最早</option>
                                <option value="name">姓名 A-Z</option>
                                <option value="corrections">修正次数 ↓</option>
                            </select>
                        </div>
                    </div>
                </form>
            </div>

            <!-- ── Active Filter Tags ── -->
            <?php if (!empty($active_tags)): ?>
            <div class="active-filters" id="lisunActiveFilters">
                <span style="font-size:12px;color:#646970;">当前筛选:</span>
                <?php foreach ($active_tags as $tag):
                    $remove_url = self::filter_url([$tag['key'] => null]);
                    if ($tag['key'] === 'date') {
                        $remove_url = self::filter_url(['date_from' => null, 'date_to' => null]);
                    }
                ?>
                    <span class="filter-tag">
                        <?php echo esc_html($tag['label']); ?>
                        <a href="<?php echo esc_url($remove_url); ?>" class="remove" title="移除此筛选">×</a>
                    </span>
                <?php endforeach; ?>
                <a href="<?php echo esc_url($base_url); ?>" class="clear-all">清除全部</a>
            </div>
            <?php endif; ?>

            <!-- ── Bulk Actions + Table ── -->
            <form method="get" id="lisun-leads-form">
                <input type="hidden" name="page" value="lisun-online-chat-leads">
                <?php
                // Preserve filters inside the table form
                if ($consult_filter): ?>
                    <input type="hidden" name="consult_type" value="<?php echo esc_attr($consult_filter); ?>">
                <?php endif; ?>
                <?php if ($source_filter): ?>
                    <input type="hidden" name="source" value="<?php echo esc_attr($source_filter); ?>">
                <?php endif; ?>
                <?php if ($date_from): ?>
                    <input type="hidden" name="date_from" value="<?php echo esc_attr($date_from); ?>">
                <?php endif; ?>
                <?php if ($date_to): ?>
                    <input type="hidden" name="date_to" value="<?php echo esc_attr($date_to); ?>">
                <?php endif; ?>
                <?php if ($country_filter): ?>
                    <input type="hidden" name="country" value="<?php echo esc_attr($country_filter); ?>">
                <?php endif; ?>
                <?php if ($send_status): ?>
                    <input type="hidden" name="send_status" value="<?php echo esc_attr($send_status); ?>">
                <?php endif; ?>
                <div class="bulk-actions">
                    <select name="bulk_action" id="bulk-action-top">
                        <option value="">批量操作</option>
                        <option value="delete">删除</option>
                    </select>
                    <button type="button" class="button button-small button-danger" onclick="lisunBulkAction()">应用</button>
                </div>
                <?php $leads_table->display(); ?>
            </form>

            <script>
            (function() {
                // ── Type checkboxes → sync hidden input ──
                var typeInput = document.getElementById('consult_type_input');
                var typeCbs = document.querySelectorAll('.lisun-leads-wrap .type-cb');
                function syncType() {
                    var checked = document.querySelectorAll('.lisun-leads-wrap .type-cb:checked');
                    if (checked.length === 1) {
                        typeInput.value = checked[0].value;
                    } else {
                        typeInput.value = '';
                    }
                }
                typeCbs.forEach(function(cb) {
                    cb.addEventListener('change', function() {
                        // If checking one, uncheck the other
                        if (this.checked) {
                            typeCbs.forEach(function(other) {
                                if (other !== cb) other.checked = false;
                            });
                        }
                        syncType();
                    });
                });

                // ── Source checkboxes → sync hidden input ──
                var sourceInput = document.getElementById('source_input');
                var sourceCbs = document.querySelectorAll('.lisun-leads-wrap .source-cb');
                function syncSource() {
                    var checked = document.querySelectorAll('.lisun-leads-wrap .source-cb:checked');
                    if (checked.length === 1) {
                        sourceInput.value = checked[0].value;
                    } else {
                        sourceInput.value = '';
                    }
                }
                sourceCbs.forEach(function(cb) {
                    cb.addEventListener('change', function() {
                        if (this.checked) {
                            sourceCbs.forEach(function(other) {
                                if (other !== cb) other.checked = false;
                            });
                        }
                        syncSource();
                    });
                });
            })();
            </script>
        </div>
        <?php
    }

    /* ── Detail View ── */

    public static function render_detail($sid) {
        global $wpdb;

        $profile = LISUN_Online_Chat_Session::get_profile($sid);

        // Lazy backfill: if IP address exists but geo_country is missing,
        // re-run capture to try Cloudflare/ipapi.co (no API key needed).
        if ($profile && !empty($profile['ipAddress']) && empty($profile['geoCountry'])) {
            LISUN_Online_Chat_Session::capture_tracking_data($sid);
            $profile = LISUN_Online_Chat_Session::get_profile($sid);
        }

        $messages = LISUN_Online_Chat_Session::get_messages($sid);

        // Handle status update
        if (isset($_POST['update_status']) && check_admin_referer('lisun_update_lead')) {
            $new_status = sanitize_text_field($_POST['lead_status']);
            LISUN_Online_Chat_Session::update_lead_status($sid, $new_status);
            $profile['leadStatus'] = $new_status;
            echo '<div class="notice notice-success"><p>状态已更新。</p></div>';
        }

        // Handle resend
        $resend_type = $_GET['resend'] ?? '';
        if ($resend_type && check_admin_referer('lisun_resend_email_' . $sid)) {
            $messages_data = LISUN_Online_Chat_Session::get_messages($sid);
            $sent_ok = false;
            $msg = '';

            if ($resend_type === 'internal') {
                $sent_ok = LISUN_Online_Chat_Email::send_lead_notification($sid, $profile, $messages_data);
                if ($sent_ok && $profile) {
                    $profile['emailSent']   = true;
                    $profile['emailSentAt'] = round(microtime(true) * 1000);
                    LISUN_Online_Chat_Session::save_profile($sid, $profile);
                }
                $msg = $sent_ok ? '通知邮件已重新发送！' : '通知邮件发送失败，请检查 SMTP 配置。';
            } elseif ($resend_type === 'customer') {
                if (!empty($profile['email'])) {
                    $cust_sent = LISUN_Online_Chat_Email::send_customer_recap($sid, $profile, $messages_data);
                    if ($profile) {
                        $profile['customerEmailSent']   = $cust_sent;
                        $profile['customerEmailSentAt'] = $cust_sent ? round(microtime(true) * 1000) : ($profile['customerEmailSentAt'] ?? 0);
                        if (!$cust_sent) $profile['customerEmailError'] = 'SMTP send failed';
                        LISUN_Online_Chat_Session::save_profile($sid, $profile);
                    }
                    $sent_ok = $cust_sent;
                    $msg = $cust_sent ? '客户邮件已重新发送！' : '客户邮件发送失败，请检查 SMTP 配置或客户邮箱。';
                } else {
                    $msg = '客户未提供邮箱，无法发送。';
                }
            }

            echo '<div class="notice notice-' . ($sent_ok ? 'success' : 'error') . '"><p>' . esc_html($msg) . '</p></div>';
        }
        ?>
        <div class="wrap">
            <h1>线索详情
                <a href="<?php echo admin_url('admin.php?page=lisun-online-chat-leads'); ?>" class="page-title-action">返回列表</a>
                <?php
                $resend_internal_url = wp_nonce_url(
                    admin_url('admin.php?page=lisun-online-chat-leads&action=view&sid=' . urlencode($sid) . '&resend=internal'),
                    'lisun_resend_email_' . $sid
                );
                $resend_customer_url = wp_nonce_url(
                    admin_url('admin.php?page=lisun-online-chat-leads&action=view&sid=' . urlencode($sid) . '&resend=customer'),
                    'lisun_resend_email_' . $sid
                );
                ?>
                <a href="<?php echo esc_url($resend_internal_url); ?>" class="page-title-action" onclick="return confirm('确定要重新发送通知邮件给内部团队吗？');">重发通知邮件</a>
                <a href="<?php echo esc_url($resend_customer_url); ?>" class="page-title-action" onclick="return confirm('确定要重新发送对话摘要给客户吗？');">重发客户邮件</a>
            </h1>

            <div style="display:flex; gap:20px; margin-top:20px;">
                <!-- 客户资料 -->
                <div style="flex:0 0 320px; background:#fff; border:1px solid #ccd0d4; border-radius:4px; padding:20px;">
                    <h2 style="margin-top:0;">客户资料</h2>
                    <table class="widefat striped">
                        <tbody>
                            <?php
                            $fields = [
                                '姓名'     => $profile['name'] ?? '',
                                '邮箱'     => $profile['email'] ?? '',
                                '公司'     => $profile['company'] ?? '',
                                '电话'     => $profile['phone'] ?? '',
                                '国家/地区' => $profile['country'] ?? '',
                                '咨询类型' => ($profile['consultationType'] ?? '') === 'pre_sale' ? '售前 Pre-sale' : (($profile['consultationType'] ?? '') === 'after_sale' ? '售后 After-sale' : ''),
                                '需求'     => $profile['application'] ?? '',
                                '产品兴趣' => !empty($profile['productInterest']) ? implode(', ', (array)$profile['productInterest']) : '',
                                '数量'     => $profile['quantity'] ?? '',
                                '首次访问' => isset($profile['firstSeen']) ? gmdate('Y-m-d H:i', (int)($profile['firstSeen'] / 1000)) : '',
                                '最近访问' => isset($profile['lastSeen']) ? gmdate('Y-m-d H:i', (int)($profile['lastSeen'] / 1000)) : '',
                            ];
                            foreach ($fields as $label => $value):
                                if (empty($value)) continue;
                            ?>
                                <tr>
                                    <th style="text-align:left; width:100px;"><?php echo esc_html($label); ?></th>
                                    <td><?php echo esc_html($value); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr>
                                <th>状态</th>
                                <td>
                                    <form method="post" style="display:inline;">
                                        <?php wp_nonce_field('lisun_update_lead'); ?>
                                        <input type="hidden" name="update_status" value="1" />
                                        <select name="lead_status" onchange="this.form.submit()" style="width:120px;">
                                            <?php
                                            $statuses = ['new' => '新线索', 'abandoned' => '已放弃', 'contacted' => '已联系', 'converted' => '已转化'];
                                            $current = $profile['leadStatus'] ?? 'new';
                                            foreach ($statuses as $k => $v):
                                                echo '<option value="' . $k . '" ' . selected($current, $k, false) . '>' . $v . '</option>';
                                            endforeach;
                                            ?>
                                        </select>
                                    </form>
                                </td>
                            </tr>
                            <tr>
                                <th>通知邮件</th>
                                <td><?php echo !empty($profile['emailSent']) ? '&#x2705; 已发送至内部团队' : '&#x274C; 未发送'; ?></td>
                            </tr>
                            <tr>
                                <th>客户邮件</th>
                                <td>
                                <?php
                                $cust_email = $profile['email'] ?? '';
                                if (empty($cust_email)) {
                                    echo '&#x26A0;&#xFE0F; 客户未提供邮箱';
                                } elseif (!empty($profile['customerEmailSent'])) {
                                    echo '&#x2705; 已发送至 <strong>' . esc_html($cust_email) . '</strong>';
                                    if (!empty($profile['customerEmailSentAt'])) {
                                        echo '<br><small style="color:#94a3b8;">' . esc_html(gmdate('Y-m-d H:i:s', (int)($profile['customerEmailSentAt'] / 1000))) . '</small>';
                                    }
                                } elseif (isset($profile['customerEmailSent']) && $profile['customerEmailSent'] === false) {
                                    echo '&#x274C; 发送失败 — 请检查 SMTP 配置或客户邮箱是否正确';
                                    if (!empty($profile['customerEmailError'])) {
                                        echo '<br><small style="color:#ef4444;">' . esc_html($profile['customerEmailError']) . '</small>';
                                    }
                                } else {
                                    echo '&#x23F3; 未发送';
                                }
                                // Show open count if tracked
                                $open_count = $profile['customerEmailOpenCount'] ?? 0;
                                if ($open_count > 0) {
                                    echo ' &middot; <span style="color:#16a34a;">邮件已被打开 ' . (int)$open_count . ' 次</span>';
                                }
                                ?>
                                </td>
                            </tr>
                        </tbody>
                    </table>

                    <p style="margin-top:12px;">
                        <strong>Session ID:</strong><br />
                        <code style="font-size:11px;"><?php echo esc_html($sid); ?></code>
                    </p>
                </div>

                <!-- 对话记录 -->
                <div style="flex:1; background:#fff; border:1px solid #ccd0d4; border-radius:4px; padding:20px;">
                    <h2 style="margin-top:0;">对话记录</h2>
                    <?php if (empty($messages)): ?>
                        <p style="color:#999;">暂无消息记录。</p>
                    <?php else: ?>
                        <div style="background:#f9f9fb; border-radius:8px; padding:16px;">
                            <?php foreach ($messages as $msg):
                                $is_user = $msg['role'] === 'user';
                                $bubble  = $is_user ? 'background:#007AFF;color:#fff;' : 'background:#e9e9eb;color:#1c1c1e;';
                                $align   = $is_user ? 'flex-end' : 'flex-start';
                                $label   = $is_user ? '客户' : 'LISUN AI';
                                $msg_id  = $msg['id'] ?? 0;
                                $time    = '';
                                if (!empty($msg['timestamp'])) {
                                    $time = gmdate('H:i', (int)($msg['timestamp'] / 1000));
                                }
                            ?>
                                <div style="margin-bottom:14px;display:flex;flex-direction:column;align-items:<?php echo $align; ?>;">
                                    <div style="font-size:10px;color:#8e8e93;margin-bottom:2px;">
                                        <?php echo esc_html($label . ' · ' . $time); ?>
                                        <?php if (!$is_user && $msg_id): ?>
                                            <a href="#" class="lisun-correct-btn" data-msg-id="<?php echo (int)$msg_id; ?>" data-content="<?php echo esc_attr($msg['content']); ?>" style="font-size:10px;margin-left:6px;color:#f5a623;">修正</a>
                                        <?php endif; ?>
                                    </div>
                                    <div style="max-width:80%;<?php echo $bubble; ?>padding:8px 12px;border-radius:14px;font-size:13px;line-height:1.4;word-wrap:break-word;overflow-wrap:break-word;">
                                        <?php
                                        $display_content = esc_html($msg['content']);
                                        $display_content = nl2br($display_content);
                                        echo LISUN_Online_Chat_Email::render_attachments_in_text($display_content);
                                        ?>
                                        <?php
                                        // Show only sources actually referenced in the AI response
                                        if (!$is_user && !empty($msg['sources'])):
                                            $sources_data = json_decode($msg['sources'], true);
                                            if (is_array($sources_data) && !empty($sources_data)):
                                                $ai_content = $msg['content'] ?? '';
                                                $referenced = LISUN_Online_Chat_Email::filter_referenced_sources($sources_data, $ai_content);
                                                if (!empty($referenced)):
                                        ?>
                                        <div style="margin-top:8px;padding-top:6px;border-top:1px solid rgba(0,0,0,0.1);font-size:10px;opacity:0.85;">
                                            <?php foreach ($referenced as $src):
                                                $s_url = $src['url'] ?? '';
                                                $s_title = $src['nameEn'] ?? ($src['source_title'] ?? '');
                                            ?>
                                                <div style="margin-top:3px;">
                                                    &#x1F4CE; <?php if ($s_url): ?><a href="<?php echo esc_url($s_url); ?>" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline;"><?php echo esc_html($s_title); ?></a><?php else: echo esc_html($s_title); endif; ?>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; endif; endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 纠错编辑面板（默认隐藏） -->
                <div id="lisun-correction-panel" style="display:none; background:#fffbe6; border:1px solid #f5a623; border-radius:6px; padding:16px; margin-top:12px;">
                    <h3 style="margin:0 0 12px;">修正 AI 回复</h3>
                    <div id="lisun-correction-original" style="background:#f9f9fb; padding:10px 14px; border-radius:4px; margin-bottom:12px; font-size:13px; color:#555; max-height:150px; overflow-y:auto;"></div>
                    <form id="lisun-correction-form">
                        <input type="hidden" name="session_id" value="<?php echo esc_attr($sid); ?>" />
                        <input type="hidden" name="msg_id" id="lisun-corr-msg-id" value="" />
                        <input type="hidden" name="action" value="lisun_save_correction" />
                        <input type="hidden" name="_ajax_nonce" value="<?php echo wp_create_nonce('lisun_save_correction_ajax'); ?>" />
                        <p>
                            <label style="font-weight:600;display:block;margin-bottom:4px;">修正后的标准答案</label>
                            <textarea name="corrected_response" id="lisun-corr-textarea" rows="5" class="large-text" style="width:100%;font-size:13px;"></textarea>
                        </p>
                        <p>
                            <label style="font-weight:600;display:block;margin-bottom:4px;">触发关键词 (逗号分隔)</label>
                            <input type="text" name="trigger_keywords" class="large-text" placeholder="匹配相似问题的关键词" style="font-size:13px;" />
                        </p>
                        <p>
                            <label style="font-weight:600;display:block;margin-bottom:4px;">来源 URL (可选)</label>
                            <input type="url" name="source_url" class="large-text" placeholder="https://lisungroup.com/..." style="font-size:13px;" />
                        </p>
                        <p>
                            <label style="font-weight:600;">
                                <input type="checkbox" name="send_to_customer" value="1" style="margin-right:6px;" />
                                发送修正邮件给客户
                            </label>
                            <br><small style="color:#8e8e93;">以 Jacky (Engineering Supervisor) 的身份发送道歉及修正内容</small>
                        </p>
                        <p style="margin-bottom:0;">
                            <button type="submit" class="button button-primary">保存修正并同步到知识库</button>
                            <button type="button" class="button" onclick="document.getElementById('lisun-correction-panel').style.display='none';">取消</button>
                            <span id="lisun-corr-result" style="margin-left:10px;font-weight:600;"></span>
                        </p>
                    </form>
                </div>

                <script>
                (function() {
                    // Correction button click → open inline editor
                    var btns = document.querySelectorAll('.lisun-correct-btn');
                    var panel = document.getElementById('lisun-correction-panel');
                    var form = document.getElementById('lisun-correction-form');
                    var original = document.getElementById('lisun-correction-original');
                    var textarea = document.getElementById('lisun-corr-textarea');
                    var msgIdInput = document.getElementById('lisun-corr-msg-id');
                    var result = document.getElementById('lisun-corr-result');

                    btns.forEach(function(btn) {
                        btn.addEventListener('click', function(e) {
                            e.preventDefault();
                            var content = btn.getAttribute('data-content');
                            var msgId = btn.getAttribute('data-msg-id');
                            original.textContent = content;
                            msgIdInput.value = msgId;
                            panel.style.display = 'block';
                            panel.scrollIntoView({behavior: 'smooth'});
                            textarea.focus();
                        });
                    });

                    // Submit correction via AJAX
                    form.addEventListener('submit', function(e) {
                        e.preventDefault();
                        var btn = form.querySelector('button[type=submit]');
                        btn.disabled = true;
                        btn.textContent = '保存中...';
                        result.textContent = '';
                        result.style.color = '';

                        var fd = new FormData(form);
                        fetch(ajaxurl, { method: 'POST', body: fd })
                            .then(function(r) { return r.json(); })
                            .then(function(data) {
                                if (data.success) {
                                    result.textContent = data.data || '已保存';
                                    result.style.color = 'green';
                                    setTimeout(function() { panel.style.display = 'none'; }, 1500);
                                } else {
                                    result.textContent = '错误: ' + (data.data || '未知错误');
                                    result.style.color = 'red';
                                }
                            })
                            .catch(function(err) {
                                result.textContent = '请求失败: ' + err.message;
                                result.style.color = 'red';
                            })
                            .finally(function() {
                                btn.disabled = false;
                                btn.textContent = '保存修正并同步到知识库';
                            });
                    });
                })();
                </script>
            </div>
        </div>
        <?php
    }

    /* ── AJAX Resend Email ── */

    public static function ajax_resend_email() {
        check_ajax_referer('lisun_resend_email_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $sid = sanitize_text_field($_POST['sid'] ?? '');
        if (empty($sid)) wp_send_json_error('缺少 Session ID。');

        $profile = LISUN_Online_Chat_Session::get_profile($sid);
        $messages = LISUN_Online_Chat_Session::get_messages($sid);

        $type = sanitize_text_field($_POST['type'] ?? 'internal');

        if ($type === 'customer') {
            // Resend customer recap only
            if (empty($profile['email'])) {
                wp_send_json_error('客户未提供邮箱，无法发送。');
            }
            $cust_sent = LISUN_Online_Chat_Email::send_customer_recap($sid, $profile, $messages);
            if ($profile) {
                $profile['customerEmailSent']   = $cust_sent;
                $profile['customerEmailSentAt'] = $cust_sent ? round(microtime(true) * 1000) : ($profile['customerEmailSentAt'] ?? 0);
                if (!$cust_sent) $profile['customerEmailError'] = 'SMTP send failed';
                LISUN_Online_Chat_Session::save_profile($sid, $profile);
            }
            if ($cust_sent) {
                wp_send_json_success('客户邮件已重新发送！');
            } else {
                wp_send_json_error('客户邮件发送失败，请检查 SMTP 配置或客户邮箱。');
            }
        } else {
            // Resend internal notification only
            $sent = LISUN_Online_Chat_Email::send_lead_notification($sid, $profile, $messages);
            if ($sent && $profile) {
                $profile['emailSent']   = true;
                $profile['emailSentAt'] = round(microtime(true) * 1000);
                LISUN_Online_Chat_Session::save_profile($sid, $profile);
            }
            if ($sent) {
                wp_send_json_success('通知邮件已重新发送！');
            } else {
                wp_send_json_error('通知邮件发送失败，请检查 SMTP 配置。');
            }
        }
    }

    /* ── AJAX Save Correction ── */

    public static function ajax_save_correction() {
        check_ajax_referer('lisun_save_correction_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        global $wpdb;
        $sid = sanitize_text_field($_POST['session_id'] ?? '');
        $msg_id = (int) ($_POST['msg_id'] ?? 0);
        $corrected = wp_kses_post($_POST['corrected_response'] ?? '');
        $keywords = sanitize_text_field($_POST['trigger_keywords'] ?? '');
        $source_url = esc_url_raw($_POST['source_url'] ?? '');

        if (empty($sid) || empty($corrected)) {
            wp_send_json_error('请填写修正后的答案。');
        }

        // Get original messages
        $ai_msg = $wpdb->get_row($wpdb->prepare(
            "SELECT content FROM {$wpdb->prefix}lisun_messages WHERE id = %d",
            $msg_id
        ), ARRAY_A);

        $user_msg = $wpdb->get_row($wpdb->prepare(
            "SELECT content FROM {$wpdb->prefix}lisun_messages
             WHERE session_id = %s AND role = 'user' AND id < %d
             ORDER BY id DESC LIMIT 1",
            $sid, $msg_id
        ), ARRAY_A);

        $original_query = $user_msg['content'] ?? '';
        $original_response = $ai_msg['content'] ?? '';
        $current_user = wp_get_current_user();
        $corrected_by = $current_user->user_email ?: $current_user->user_login;

        // Upsert correction
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}lisun_corrections WHERE session_id = %s",
            $sid
        ));

        if ($existing) {
            $wpdb->update(
                "{$wpdb->prefix}lisun_corrections",
                [
                    'corrected_response' => $corrected,
                    'original_query'     => $original_query,
                    'original_response'  => $original_response,
                    'source_url'         => $source_url ?: null,
                    'trigger_keywords'   => $keywords ?: null,
                    'corrected_by'       => $corrected_by,
                    'updated_at'         => current_time('mysql'),
                ],
                ['id' => $existing],
                ['%s', '%s', '%s', '%s', '%s', '%s', '%s'],
                ['%d']
            );
        } else {
            $wpdb->insert(
                "{$wpdb->prefix}lisun_corrections",
                [
                    'session_id'         => $sid,
                    'original_query'     => $original_query,
                    'original_response'  => $original_response,
                    'corrected_response' => $corrected,
                    'source_url'         => $source_url ?: null,
                    'trigger_keywords'   => $keywords ?: null,
                    'corrected_by'       => $corrected_by,
                    'created_at'         => current_time('mysql'),
                    'updated_at'         => current_time('mysql'),
                ],
                ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
            );
        }

        // Sync to knowledge base for RAG retrieval
        $knowledge_title = 'Manual Correction: ' . mb_substr($original_query, 0, 80);
        $knowledge_content = "Q: {$original_query}\nA: {$corrected}";
        $wpdb->insert(
            "{$wpdb->prefix}lisun_knowledge_chunks",
            [
                'source_url'   => $source_url ?: '',
                'source_title' => $knowledge_title,
                'source_type'  => 'manual_correction',
                'content'      => $knowledge_content,
                'is_active'    => 1,
                'last_updated' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%d', '%s']
        );

        // Send correction email to customer if requested
        $send_to_customer = !empty($_POST['send_to_customer']);
        $email_msg = '';
        if ($send_to_customer) {
            $profile = LISUN_Online_Chat_Session::get_profile($sid);
            if (!empty($profile['email'])) {
                $cust_sent = LISUN_Online_Chat_Email::send_correction_recap($sid, $profile, $corrected);
                if ($cust_sent) {
                    $profile['customerEmailSent']   = true;
                    $profile['customerEmailSentAt'] = round(microtime(true) * 1000);
                    LISUN_Online_Chat_Session::save_profile($sid, $profile);
                    $email_msg = ' 修正邮件已发送给客户。';
                } else {
                    $email_msg = ' 但修正邮件发送失败，请检查 SMTP 配置。';
                }
            } else {
                $email_msg = ' 但客户未提供邮箱，无法发送修正邮件。';
            }
        }

        wp_send_json_success('修正已保存！已同步到 AI 知识库。' . $email_msg);
    }

    /* ── AJAX Bulk Actions ── */

    public static function ajax_bulk_action() {
        check_ajax_referer('lisun_bulk_action_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $action = sanitize_text_field($_POST['bulk_action'] ?? '');
        $sids_json = stripslashes($_POST['sids'] ?? '[]');
        $sids = json_decode($sids_json, true);

        if (!is_array($sids) || empty($sids)) {
            wp_send_json_error('未选择任何线索。');
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_profiles';
        $count = 0;

        if ($action === 'delete') {
            foreach ($sids as $sid) {
                // Delete messages, profile, session, corrections
                $wpdb->delete($wpdb->prefix . 'lisun_messages', ['session_id' => $sid], ['%s']);
                $wpdb->delete($wpdb->prefix . 'lisun_corrections', ['session_id' => $sid], ['%s']);
                $wpdb->delete($wpdb->prefix . 'lisun_profiles', ['session_id' => $sid], ['%s']);
                $wpdb->delete($wpdb->prefix . 'lisun_sessions', ['id' => $sid], ['%s']);
                $count++;
            }
            wp_send_json_success("已删除 {$count} 条线索。");
        }

        // Status update actions
        $valid_statuses = ['contacted', 'converted', 'abandoned'];
        if (in_array($action, $valid_statuses, true)) {
            foreach ($sids as $sid) {
                $result = $wpdb->update(
                    $table,
                    ['lead_status' => $action],
                    ['session_id' => $sid],
                    ['%s'],
                    ['%s']
                );
                if ($result !== false) $count++;
            }
            $status_labels = ['contacted' => '已联系', 'converted' => '已转化', 'abandoned' => '已放弃'];
            $label = $status_labels[$action] ?? $action;
            wp_send_json_success("已将 {$count} 条线索标记为「{$label}」。");
        }

        wp_send_json_error('无效的操作。');
    }

    /* ── Delete Single Lead ── */

    public static function handle_delete($sid) {
        check_admin_referer('lisun_delete_lead_' . $sid);
        if (!current_user_can('manage_options')) wp_die('权限不足。');

        global $wpdb;
        $wpdb->delete($wpdb->prefix . 'lisun_messages', ['session_id' => $sid], ['%s']);
        $wpdb->delete($wpdb->prefix . 'lisun_corrections', ['session_id' => $sid], ['%s']);
        $wpdb->delete($wpdb->prefix . 'lisun_profiles', ['session_id' => $sid], ['%s']);
        $wpdb->delete($wpdb->prefix . 'lisun_sessions', ['id' => $sid], ['%s']);

        wp_redirect(admin_url('admin.php?page=lisun-online-chat-leads&deleted=1'));
        exit;
    }

    /* ── CSV Export ── */

    public static function export_csv() {
        check_admin_referer('lisun_online_export_leads');

        $result = LISUN_Online_Chat_Session::get_all_leads(1, 10000);
        $items = $result['items'];

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=lisun-leads-' . gmdate('Y-m-d') . '.csv');

        $fp = fopen('php://output', 'w');
        fprintf($fp, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM for Excel
        fputcsv($fp, ['日期', '姓名', '邮箱', '公司', '电话', '国家/地区', '产品', '需求', '状态', '邮件已发']);

        foreach ($items as $item) {
            fputcsv($fp, [
                $item['session_created'],
                $item['name'],
                $item['email'],
                $item['company'],
                $item['phone'],
                $item['country'],
                is_array($item['product_interest']) ? implode(', ', $item['product_interest']) : '',
                $item['application'],
                $item['lead_status'],
                $item['email_sent'] ? '是' : '否',
            ]);
        }

        fclose($fp);
        exit;
    }
}

/* ── WP_List_Table subclass ── */

class LISUN_Online_Leads_Table extends WP_List_Table {

    public function __construct() {
        parent::__construct([
            'singular' => 'lead',
            'plural'   => 'leads',
            'ajax'     => false,
        ]);
    }

    public function get_columns() {
        return [
            'cb'               => '<input type="checkbox" />',
            'date'             => '日期',
            'type'             => '对话类型',
            'source'           => '对话来源',
            'name'             => '姓名',
            'company'          => '公司',
            'country'          => '国家/地区',
            'send_status'      => '发送状态',
            'correction_count' => '修正',
        ];
    }

    public function get_sortable_columns() {
        return [
            'date'  => ['session_created', false],
            'name'  => ['name', false],
        ];
    }

    public function column_default($item, $column_name) {
        switch ($column_name) {
            case 'date':
                return '<span class="col-date">' . esc_html($item['session_created']) . '</span>';

            case 'type':
                $type = $item['consultation_type'] ?? '';
                if ($type === 'pre_sale')  return '<span class="badge badge-presale">&#x1F6D2; 售前</span>';
                if ($type === 'after_sale') return '<span class="badge badge-aftersale">&#x1F527; 售后</span>';
                return '<span class="empty">&mdash;</span>';

            case 'source':
                $is_chat = $item['is_chat'] ?? false;
                if ($is_chat) {
                    return '<span class="badge badge-chat">&#x1F4AC; Chat</span>';
                }
                return '<span class="badge badge-form">&#x1F4DD; Form</span>';

            case 'company':
                $co = $item['company'] ?? '';
                return $co ? esc_html($co) : '<span class="empty">&mdash;</span>';

            case 'country':
                $country = $item['country'] ?? '';
                return $country ? esc_html($country) : '<span class="empty">&mdash;</span>';

            case 'send_status':
                $sent  = $item['email_sent'] ?? false;
                $count = (int) ($item['email_msg_count'] ?? 0);
                if ($sent && $count > 0) {
                    return '<span class="send-status sent"><span class="dot"></span> 已发 (' . $count . ' 条消息)</span>';
                }
                if ($count > 0) {
                    return '<span class="send-status retry"><span class="dot"></span> 重发</span>';
                }
                $live = (int) ($item['msg_count'] ?? 0);
                $unsent_label = '<span class="dot"></span> 未发' . ($live > 0 ? ' · 已有 ' . $live . ' 条消息' : '');
                return '<a href="#" class="lisun-resend-email send-status retry" data-sid="' . esc_attr($item['session_id']) . '" title="发送邮件通知">' . $unsent_label . '</a>';

            case 'correction_count':
                $n = (int) ($item['correction_count'] ?? 0);
                if ($n > 0) {
                    return '<span class="corr-count corr-active">' . $n . '</span>';
                }
                return '<span class="corr-count corr-zero">0</span>';

            default:
                return '';
        }
    }

    /**
     * Name column — link to detail view + row actions.
     */
    public function column_name($item) {
        $view_url   = admin_url('admin.php?page=lisun-online-chat-leads&action=view&sid=' . urlencode($item['session_id']));
        $delete_url = wp_nonce_url(
            admin_url('admin.php?page=lisun-online-chat-leads&action=delete&sid=' . urlencode($item['session_id'])),
            'lisun_delete_lead_' . $item['session_id']
        );
        $name = $item['name'] ?: '未知';

        $out  = '<strong><a href="' . esc_url($view_url) . '" class="name-link">' . esc_html($name) . '</a></strong>';
        $out .= '<span class="row-actions">';
        $out .= '<a href="' . esc_url($view_url) . '">查看</a>';
        $out .= '<span class="sep">|</span>';
        $out .= '<a href="#" class="lisun-resend-email" data-sid="' . esc_attr($item['session_id']) . '" data-type="internal">重发通知</a>';
        $out .= '<span class="sep">|</span>';
        $out .= '<a href="#" class="lisun-resend-email" data-sid="' . esc_attr($item['session_id']) . '" data-type="customer">重发客户</a>';
        $out .= '<span class="sep">|</span>';
        $out .= '<a href="' . esc_url($delete_url) . '" style="color:#d63638;" onclick="return confirm(\'确定删除此线索？\');">删除</a>';
        $out .= '</span>';
        return $out;
    }

    public function column_cb($item) {
        return '<input type="checkbox" name="sid[]" value="' . esc_attr($item['session_id']) . '" />';
    }

    public function prepare_items() {
        $per_page = 20;
        $page     = $this->get_pagenum();

        $filters = [
            'status'       => sanitize_text_field($_GET['lead_status'] ?? ''),
            'consult_type' => sanitize_text_field($_GET['consult_type'] ?? ''),
            'source'       => sanitize_text_field($_GET['source'] ?? ''),
            'search'       => sanitize_text_field($_GET['s'] ?? ''),
            'date_from'    => sanitize_text_field($_GET['date_from'] ?? ''),
            'date_to'      => sanitize_text_field($_GET['date_to'] ?? ''),
            'country'      => sanitize_text_field($_GET['country'] ?? ''),
            'send_status'  => sanitize_text_field($_GET['send_status'] ?? ''),
        ];

        // Handle sorting (including advanced filter mappings)
        $orderby = sanitize_text_field($_GET['orderby'] ?? '');
        $order   = sanitize_text_field($_GET['order'] ?? '');
        if ($orderby) {
            if ($orderby === 'date_asc') {
                $filters['orderby'] = 'date';
                $filters['order']   = 'ASC';
            } elseif ($orderby === 'corrections') {
                $filters['orderby'] = 'correction_count';
                $filters['order']   = 'DESC';
            } else {
                $filters['orderby'] = $orderby;
                $filters['order']   = $order;
            }
        }

        $result = LISUN_Online_Chat_Session::get_all_leads($page, $per_page, $filters);

        $this->items = $result['items'];

        $columns  = $this->get_columns();
        $hidden   = [];
        $sortable = $this->get_sortable_columns();
        $this->_column_headers = [$columns, $hidden, $sortable, 'name'];

        $this->set_pagination_args([
            'total_items' => $result['total'],
            'per_page'    => $per_page,
            'total_pages' => $result['pages'],
        ]);
    }

    /**
     * Inject JS for AJAX resend links + bulk actions.
     */
    public function display() {
        parent::display();
        $nonce = wp_create_nonce('lisun_resend_email_ajax');
        ?>
        <script>
        (function() {
            // ── AJAX Resend ──
            var links = document.querySelectorAll('.lisun-resend-email');
            for (var i = 0; i < links.length; i++) {
                links[i].addEventListener('click', function(e) {
                    e.preventDefault();
                    var sid = this.getAttribute('data-sid');
                    var type = this.getAttribute('data-type') || 'internal';
                    var label = type === 'customer' ? '客户邮件' : '通知邮件';
                    if (!confirm('确定要重新发送' + label + '吗？')) return;
                    var el = this;
                    var originalHTML = el.innerHTML;
                    el.textContent = '发送中...';
                    if (el.style) el.style.pointerEvents = 'none';
                    var formData = new FormData();
                    formData.append('action', 'lisun_resend_email');
                    formData.append('_ajax_nonce', '<?php echo $nonce; ?>');
                    formData.append('sid', sid);
                    formData.append('type', type);
                    fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: formData })
                        .then(function(r) { return r.json(); })
                        .then(function(data) {
                            if (data.success) {
                                el.innerHTML = '<span class="dot" style="width:6px;height:6px;border-radius:50%;display:inline-block;background:#00a32a;"></span> 已发';
                                el.className = 'send-status sent';
                                el.removeAttribute('href');
                                if (el.style) el.style.pointerEvents = 'auto';
                            } else {
                                alert('发送失败：' + (data.data || '未知错误'));
                                el.innerHTML = originalHTML;
                                if (el.style) el.style.pointerEvents = 'auto';
                            }
                        })
                        .catch(function(err) {
                            alert('请求失败：' + err.message);
                            el.innerHTML = originalHTML;
                            if (el.style) el.style.pointerEvents = 'auto';
                        });
                });
            }
        })();

        // ── Bulk Action ──
        function lisunBulkAction() {
            var form = document.getElementById('lisun-leads-form');
            var action = form.querySelector('select[name="bulk_action"]').value;
            if (!action) { alert('请选择一个批量操作。'); return; }
            var checked = form.querySelectorAll('input[name="sid[]"]:checked');
            if (checked.length === 0) { alert('请选择至少一条线索。'); return; }
            if (action === 'delete' && !confirm('确定要删除选中的 ' + checked.length + ' 条线索吗？此操作不可撤销。')) return;

            var sids = [];
            for (var i = 0; i < checked.length; i++) { sids.push(checked[i].value); }

            var fd = new FormData();
            fd.append('action', 'lisun_bulk_action');
            fd.append('_ajax_nonce', '<?php echo wp_create_nonce('lisun_bulk_action_ajax'); ?>');
            fd.append('bulk_action', action);
            fd.append('sids', JSON.stringify(sids));

            fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: fd })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (data.success) {
                        alert(data.data || '操作完成。');
                        location.reload();
                    } else {
                        alert('操作失败：' + (data.data || '未知错误'));
                    }
                })
                .catch(function(err) {
                    alert('请求失败：' + err.message);
                });
        }
        </script>
        <?php
    }
}
