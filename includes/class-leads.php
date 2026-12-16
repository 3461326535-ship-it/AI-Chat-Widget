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
            'correction_count' => sanitize_text_field($_GET['correction_count'] ?? ''),
            'site'         => sanitize_text_field($_GET['site'] ?? ''),
        ];

        foreach (['orderby', 'order'] as $key) {
            $params[$key] = sanitize_text_field($_GET[$key] ?? '');
        }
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
            'correction_count' => sanitize_text_field($_GET['correction_count'] ?? ''),
            'site'         => sanitize_text_field($_GET['site'] ?? ''),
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
        $site_filter     = sanitize_text_field($_GET['site'] ?? '');

        $base_url = admin_url('admin.php?page=lisun-online-chat-leads');
        $export_url = wp_nonce_url(admin_url('admin.php?page=lisun-online-chat-leads&action=export'), 'lisun_online_export_leads');

        // Fetch distinct countries for the dropdown
        global $wpdb;
        $countries = $wpdb->get_col("SELECT DISTINCT COALESCE(NULLIF(country,''), geo_country) AS display_country FROM {$wpdb->prefix}lisun_profiles WHERE (country IS NOT NULL AND country != '') OR (geo_country IS NOT NULL AND geo_country != '') ORDER BY display_country ASC");
        if (!is_array($countries)) $countries = [];

        // 来源站下拉：从已有数据聚合，不写死语言列表（gtranslate 可能加任意语种）
        $site_rows = $wpdb->get_results(
            "SELECT site_host, COUNT(*) AS n FROM {$wpdb->prefix}lisun_profiles
              WHERE site_host IS NOT NULL AND site_host <> ''
              GROUP BY site_host ORDER BY n DESC LIMIT 20",
            ARRAY_A
        );
        $sites = [];
        foreach ((array) $site_rows as $sr) {
            $sites[] = [
                'host'  => $sr['site_host'],
                'label' => LISUN_Online_Chat_Session::site_label($sr['site_host'])
                           . ' (' . (int) $sr['n'] . ')',
            ];
        }

        // Build active filter tags
        $active_tags = [];
        $correction = sanitize_text_field($_GET['correction_count'] ?? '');
        if (in_array($correction, ['0', '1', '2'], true)) {
            $active_tags[] = ['label' => '修正次数 ' . ($correction === '0' ? '= 0' : '≥ ' . $correction), 'key' => 'correction_count'];
        }
        if ($search_query !== '') {
            $active_tags[] = ['label' => '搜索 ' . $search_query, 'key' => 's'];
        }
        if ($consult_filter) {
            $active_tags[] = ['label' => '对话类型: ' . ($consult_filter === 'pre_sale' ? '售前' : '售后'), 'key' => 'consult_type'];
        }
        if ($source_filter) {
            $active_tags[] = ['label' => '来源: ' . ($source_filter === 'chat' ? '在线聊天' : '表单'), 'key' => 'source'];
        }
        if ($country_filter) {
            $active_tags[] = ['label' => '国家/地区: ' . $country_filter, 'key' => 'country'];
        }
        if ($send_status) {
            $ss_labels = ['sent' => '已发送', 'retry' => '待重发', 'unsent' => '未发送'];
            $active_tags[] = ['label' => '内部通知: ' . ($ss_labels[$send_status] ?? $send_status), 'key' => 'send_status'];
        }
        if ($date_from || $date_to) {
            $dt = '日期: ' . ($date_from ?: '⋯') . ' ~ ' . ($date_to ?: '⋯');
            $active_tags[] = ['label' => $dt, 'key' => 'date'];
        }
        ?>
        <div class="wrap lisun-leads-wrap">
            <style>
                .lisun-leads-wrap { --muted:#526378; color:#192b40; padding-bottom:90px; }
                .lisun-leads-wrap .page-header, .lisun-leads-wrap .tablenav,
                .lisun-leads-wrap .search-row, .lisun-leads-wrap .active-filters,
                .lisun-leads-wrap .advanced-filters.open, .lisun-leads-wrap .lead-actions {
                    display:flex; align-items:center; flex-wrap:wrap; gap:10px;
                }
                .lisun-leads-wrap .page-header { justify-content:space-between; margin:14px 0; }
                .lisun-leads-wrap .page-header h1 { padding:0; font-weight:600; }
                .lisun-leads-wrap .search-bar, .lisun-leads-wrap table.leads {
                    background:white; border:1px solid #dce2e9; border-radius:9px; box-shadow:0 1px 3px #172e4808;
                }
                .lisun-leads-wrap .search-bar { padding:16px; }
                .lisun-leads-wrap .search-input-wrap { flex:2 1 260px; position:relative; }
                .lisun-leads-wrap .search-icon { position:absolute; top:11px; left:11px; color:var(--muted); }
                .lisun-leads-wrap .search-bar input[type=search] { width:100%; padding-left:34px; }
                .lisun-leads-wrap .search-bar input, .lisun-leads-wrap select, .lisun-leads-wrap .button {
                    min-height:38px; margin:0; border-radius:6px; font-size:14px;
                }
                .lisun-leads-wrap .search-bar input, .lisun-leads-wrap select { border-color:#bcc8d6; }
                .lisun-leads-wrap .search-row select { flex:1 1 125px; min-width:0; max-width:220px; }
                .lisun-leads-wrap .search-row select[name=country] { flex-basis:155px; }
                .lisun-leads-wrap .advanced-filters { display:none; margin-top:14px; padding-top:14px; border-top:1px solid #e5eaf0; }
                .lisun-leads-wrap .advanced-filters label { display:flex; align-items:center; gap:8px; }
                .lisun-leads-wrap .active-filters { margin-top:12px; }
                .lisun-leads-wrap .filter-tag { background:#dfedff; border-radius:5px; padding:4px 9px; }
                .lisun-leads-wrap a { text-decoration:none; }
                .lisun-leads-wrap a:hover { text-decoration:underline; }
                .lisun-leads-wrap .tablenav { height:auto; margin:12px 0; padding:0; }
                .lisun-leads-wrap .tablenav .tablenav-pages { margin:0 0 0 auto; width:auto; }
                .lisun-leads-wrap .tablenav .clear, .lisun-leads-wrap .tablenav .bulkactions:empty,
                .lisun-leads-wrap table.leads tfoot { display:none; }
                .lisun-leads-wrap .tablenav-pages .button { min-height:30px; }
                .lisun-leads-wrap table.leads { table-layout:auto; border-spacing:0; }
                .lisun-leads-wrap table.leads thead th, .lisun-leads-wrap table.leads thead td {
                    background:#f7f9fc; color:var(--muted); font-weight:600; white-space:nowrap; border-color:#dee5ed;
                }
                .lisun-leads-wrap table.leads tbody tr { background:white; }
                .lisun-leads-wrap table.leads tbody tr:hover { background:#f6faff; }
                .lisun-leads-wrap table.leads tbody :is(td,th) {
                    vertical-align:middle; font-size:14px; color:#23374d; padding-block:13px; border-bottom:1px solid #edf0f4;
                }
                .lisun-leads-wrap table.leads .column-name { width:30%; overflow-wrap:anywhere; }
                .lisun-leads-wrap table.leads .column-country { overflow-wrap:anywhere; max-width:145px; }
                .lisun-leads-wrap .lead-company, .lisun-leads-wrap .col-date, .lisun-leads-wrap .corr-zero {
                    display:block; font-size:13px; color:var(--muted); font-variant-numeric:tabular-nums;
                }
                .lisun-leads-wrap .col-date { max-width:10ch; }
                .lisun-leads-wrap .send-status, .lisun-leads-wrap .badge { white-space:nowrap; }
                .lisun-leads-wrap .send-status { background:#f0f3f7; color:#485a70; border-radius:20px; padding:4px 9px; font-size:13px; }
                .lisun-leads-wrap .send-status.sent { background:#e4f6ee; color:#116644; }
                .lisun-leads-wrap .send-status.retry { background:#fff2d6; color:#895006; }
                /* 来源站标签：主站灰、子域（小语种站）蓝，一眼能分开 */
                .lisun-leads-wrap .site-tag {
                    display:inline-block; border-radius:20px; padding:3px 9px;
                    font-size:12px; font-weight:600; white-space:nowrap;
                }
                .lisun-leads-wrap .site-tag.site-www { background:#eef2f7; color:#42556b; }
                .lisun-leads-wrap .site-tag.site-sub { background:#e3eefc; color:#1a5ba8; }
                .lisun-leads-wrap .journey-mini { white-space:nowrap; color:#40536a; font-size:13px; }
                .lisun-leads-wrap .empty { color:#94a3b8; }
                .lisun-leads-wrap .lead-actions { flex-wrap:nowrap; white-space:nowrap; }
                .lisun-leads-wrap details { position:relative; }
                .lisun-leads-wrap summary { cursor:pointer; color:#2269a4; }
                .lisun-leads-wrap .lead-menu {
                    position:absolute; right:0; top:100%; z-index:5; padding:5px; background:white;
                    border:1px solid #dae2ed; border-radius:8px; box-shadow:0 6px 20px #192b4020;
                }
                .lisun-leads-wrap .lead-menu :is(a,button) {
                    display:block; text-align:left; background:white; border:none; width:100%; box-sizing:border-box;
                    padding:9px 12px; color:#23374d; font-size:14px; cursor:pointer;
                }
                .lisun-leads-wrap .lead-menu :is(a,button):hover { background:#eff5fc; }
                .lisun-leads-wrap .lead-menu a.delete { color:#b32d2e; border-top:1px solid #edf0f4; }
                @media (min-width:783px) and (max-width:1200px) {
                    .lisun-leads-wrap table.leads .column-name { width:20%; }
                    .lisun-leads-wrap table.leads :is(td,th):not(.check-column) { padding-inline:5px; }
                }
                @media (max-width:782px) {
                    .lisun-leads-wrap table.leads .column-name, .lisun-leads-wrap table.leads .column-country { width:auto; max-width:none; }
                    .lisun-leads-wrap .col-date { max-width:none; }
                    .lisun-leads-wrap .lead-actions { justify-content:flex-end; }
                    .lisun-leads-wrap .search-row select { max-width:none; }
                }
            </style>

            <!-- ── Page Header ── -->
            <div class="page-header">
                <h1>客户线索</h1>
                <a href="<?php echo esc_url($export_url); ?>" class="button button-secondary">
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
                            <input type="search" name="s" value="<?php echo esc_attr($search_query); ?>" aria-label="搜索客户" placeholder="搜索姓名、公司、邮箱、电话、线索 ID...">
                        </div>

                        <select name="consult_type" aria-label="对话类型">
                            <option value="">全部类型</option>
                            <option value="pre_sale" <?php selected($consult_filter, 'pre_sale'); ?>>售前</option>
                            <option value="after_sale" <?php selected($consult_filter, 'after_sale'); ?>>售后</option>
                        </select>
                        <select name="source" aria-label="对话来源">
                            <option value="">全部来源</option>
                            <option value="chat" <?php selected($source_filter, 'chat'); ?>>在线聊天</option>
                            <option value="form" <?php selected($source_filter, 'form'); ?>>表单</option>
                        </select>
                        <select name="site" aria-label="来源站">
                            <option value="">全部站点</option>
                            <?php foreach ($sites as $site_opt): ?>
                                <option value="<?php echo esc_attr($site_opt['host']); ?>"
                                    <?php selected($site_filter, $site_opt['host']); ?>>
                                    <?php echo esc_html($site_opt['label']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <select name="country" aria-label="国家或地区">
                            <option value="">所有国家/地区</option>
                            <?php foreach ($countries as $c): ?>
                                <option value="<?php echo esc_attr($c); ?>" <?php selected($country_filter, $c); ?>><?php echo esc_html($c); ?></option>
                            <?php endforeach; ?>
                        </select>

                        <select name="send_status" aria-label="内部通知状态">
                            <option value="">全部通知状态</option>
                            <option value="sent" <?php selected($send_status, 'sent'); ?>>已发送</option>
                            <option value="retry" <?php selected($send_status, 'retry'); ?>>待重发</option>
                            <option value="unsent" <?php selected($send_status, 'unsent'); ?>>未发送</option>
                        </select>

                        <button type="button" class="button-link" aria-controls="lisunAdvancedFilters" aria-expanded="false"
                            onclick="this.setAttribute('aria-expanded', document.getElementById('lisunAdvancedFilters').classList.toggle('open'))">高级筛选</button>
                        <button type="submit" class="button button-primary">筛选</button>
                    </div>
                    <div class="advanced-filters" id="lisunAdvancedFilters">
                        <label>开始日期 <input type="date" name="date_from" value="<?php echo esc_attr($date_from); ?>"></label>
                        <label>结束日期 <input type="date" name="date_to" value="<?php echo esc_attr($date_to); ?>"></label>
                        <label>修正次数
                            <select name="correction_count">
                                <option value="">全部</option>
                                <option value="0" <?php selected($correction, '0'); ?>>0 次</option>
                                <option value="1" <?php selected($correction, '1'); ?>>≥ 1 次</option>
                                <option value="2" <?php selected($correction, '2'); ?>>≥ 2 次</option>
                            </select>
                        </label>
                        <?php foreach (['orderby', 'order'] as $key): ?>
                            <input type="hidden" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr(sanitize_text_field($_GET[$key] ?? '')); ?>">
                        <?php endforeach; ?>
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
                <?php echo self::filter_hidden_inputs(); ?>
                <?php $leads_table->display(); ?>
            </form>
        </div>
        <?php
    }

    /* ── Detail View ── */

    /**
     * 从 page_visits 算"看了几页、待了多久"。
     *
     * page_visits 是前端写的 JSON：[{url, ts}, ...]（最多 20 条）。
     *
     * @param mixed $page_visits JSON 字符串或数组
     * @return array{pages:int,duration:string,span:int,first:int,last:int,summary:string}
     */
    public static function journey_stats($page_visits) {
        $empty = ['pages' => 0, 'duration' => '', 'span' => 0, 'first' => 0, 'last' => 0,
                  'summary' => '没有访问轨迹'];
        $visits = is_array($page_visits) ? $page_visits : json_decode((string) $page_visits, true);
        if (!is_array($visits) || empty($visits)) return $empty;

        $ts = [];
        foreach ($visits as $v) {
            if (is_array($v) && isset($v['ts'])) {
                $ts[] = PHP_INT_SIZE >= 8 ? (int) $v['ts'] : (float) $v['ts'];
            }
        }
        $pages = count($visits);
        if (empty($ts)) {
            return ['pages' => $pages, 'duration' => '', 'span' => 0, 'first' => 0, 'last' => 0,
                    'summary' => "{$pages} 个页面（无时间戳）"];
        }

        $first = min($ts);
        $last  = max($ts);
        $span  = (int) max(0, ($last - $first) / 1000);   // 秒

        if ($span < 60) {
            $duration = $span > 0 ? $span . ' 秒' : '不到 1 分钟';
        } elseif ($span < 3600) {
            $duration = (int) round($span / 60) . ' 分钟';
        } else {
            $h = (int) floor($span / 3600);
            $m = (int) round(($span % 3600) / 60);
            $duration = $h . ' 小时' . ($m > 0 ? " {$m} 分" : '');
        }

        return [
            'pages'    => $pages,
            'duration' => $duration,
            'span'     => $span,
            'first'    => $first,
            'last'     => $last,
            'summary'  => "{$pages} 个页面，跨度 {$duration}",
        ];
    }

    /**
     * 详情页的访问轨迹时间线。
     *
     * @param mixed $page_visits
     * @param int   $limit 最多显示几条，0 = 全部
     * @return string HTML
     */
    public static function render_journey($page_visits, $limit = 12) {
        $visits = is_array($page_visits) ? $page_visits : json_decode((string) $page_visits, true);
        if (!is_array($visits) || empty($visits)) {
            return '<p class="empty">没有访问轨迹（客户可能直接打开了聊天窗口，或浏览器拦截了 cookie）。</p>';
        }

        // 按时间排序，最早在前
        usort($visits, function ($a, $b) {
            return ((float) ($a['ts'] ?? 0)) <=> ((float) ($b['ts'] ?? 0));
        });

        $total = count($visits);
        $shown = ($limit > 0 && $total > $limit) ? array_slice($visits, -$limit) : $visits;

        $out = '<ol class="lisun-journey">';
        $prevTs = null;
        foreach ($shown as $i => $v) {
            $url = (string) ($v['url'] ?? '');
            $ts  = (float) ($v['ts'] ?? 0);
            $path = $url;
            if ($url !== '') {
                $p = parse_url($url);
                $path = ($p['path'] ?? '/') . (!empty($p['query']) ? '?' . $p['query'] : '');
            }

            $time = $ts > 0 ? wp_date('m-d H:i:s', (int) ($ts / 1000)) : '—';
            $gap = '';
            if ($prevTs !== null && $ts > 0) {
                $d = (int) (($ts - $prevTs) / 1000);
                if ($d > 0) $gap = $d < 60 ? "{$d} 秒后" : ($d < 3600 ? (int) floor($d / 60) . ' 分钟后' : floor($d / 3600) . ' 小时 ' . floor(($d % 3600) / 60) . ' 分钟后');
            }
            $prevTs = $ts ?: null;

            $title = is_string($v['title'] ?? null) ? trim($v['title']) : '';
            $out .= '<li>';
            $out .= '<span class="j-time">' . esc_html($time) . '</span>';
            $out .= '<span class="j-gap">' . esc_html($gap) . '</span>';
            $out .= '<a class="j-url" href="' . esc_url($url) . '" target="_blank" rel="noopener" title="'
                 . esc_attr($url) . '">' . esc_html($title ?: ($path === '/' ? '首页 /' : $path)) . '</a>';
            $out .= '</li>';
        }
        $out .= '</ol>';

        if ($total > count($shown)) {
            $out .= '<p class="j-more">仅显示最近 ' . count($shown) . ' 条，共 ' . $total . ' 条。</p>';
        }

        return $out;
    }

    public static function render_detail($sid) {
        global $wpdb;

        $profile = LISUN_Online_Chat_Session::get_profile($sid);

        // Viewing a lead must never sample the administrator's IP or campaign cookies.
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
                    $last_uid = 0;
                    foreach ($messages_data as $mm) if (($mm['role'] ?? '') === 'user') $last_uid = max($last_uid, (int) ($mm['id'] ?? 0));
                    $profile['emailLastUserMsgId'] = $last_uid;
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
        <div class="wrap ld-view">
            <style>
                .ld-view { --ink:#192e48; --soft:#586c83; --line:#e2e8f0; --blue:#2159b5; color:var(--ink); font-size:14px; }
                .ld-view a { color:var(--blue); text-decoration:none; }
                .ld-view a:hover { text-decoration:underline; }
                .ld-view .ld-top { display:flex; align-items:center; gap:10px; margin:18px 0; flex-wrap:wrap; }
                .ld-view .ld-top h1 { margin:0 auto 0 0; padding:0; font-size:22px; font-weight:600; color:var(--ink); }
                .ld-view .button { border-radius:6px; }
                .ld-view .ld-grid { display:grid; grid-template-columns:clamp(330px,25%,410px) minmax(0,1fr); gap:18px; align-items:start; }
                .ld-view .ld-card { min-width:0; background:white; border:1px solid #dae2ed; border-radius:12px; padding:20px; box-shadow:0 2px 5px #16366905; overflow-wrap:anywhere; }
                .ld-view aside { min-width:0; display:grid; gap:16px; }
                .ld-view .ld-card h2 { font-size:16px; margin:0 0 14px; color:var(--ink); line-height:1.5; }
                .ld-view .ld-person { display:flex; gap:12px; align-items:center; padding-bottom:16px; margin-bottom:10px; border-bottom:1px solid var(--line); }
                .ld-view .ld-person strong { font-size:18px; line-height:1.5; display:block; }
                .ld-view .ld-person small { color:var(--soft); font-size:13px; }
                .ld-view .ld-avatar { flex:0 0 44px; line-height:44px; text-align:center; border-radius:50%; background:#e8efff; color:var(--blue); font-size:18px; font-weight:600; }
                .ld-view table { width:100%; table-layout:fixed; border-collapse:collapse; }
                .ld-view th, .ld-view td { padding:6px 0; font-size:14px; line-height:1.55; text-align:left; vertical-align:top; }
                .ld-view th { width:82px; color:var(--soft); font-weight:400; }
                .ld-view .ld-mail { margin-top:12px; padding-top:14px; border-top:1px solid var(--line); }
                .ld-view .ld-mail .ld-row { display:grid; grid-template-columns:72px 1fr auto; gap:8px; align-items:baseline; padding:6px 0; font-size:13px; }
                .ld-view .ld-mail a { white-space:nowrap; }
                .ld-view .ld-pill { display:inline-block; border-radius:6px; padding:2px 8px; background:#eff3f8; color:#50647b; font-size:12px; }
                .ld-view .ld-ok { background:#e0f6ed; color:#09664a; }
                .ld-view .ld-fail { background:#fff0ed; color:#a73322; }
                .ld-view .site-tag { background:#e8f0ff; color:var(--blue); font-weight:600; padding:3px 7px; border-radius:5px; }
                .ld-view .ld-attribution summary { color:var(--blue); cursor:pointer; margin-top:12px; padding-top:12px; border-top:1px solid var(--line); }
                .ld-view .ld-attribution h2 span { font-weight:400; margin-left:6px; }
                .ld-view .ld-raw { display:flex; gap:6px; align-items:end; margin-bottom:8px; }
                .ld-view .ld-raw label { flex:1; min-width:0; font-size:12px; color:var(--soft); }
                .ld-view .ld-raw input { display:block; width:100%; margin:0; font-size:13px; }
                .ld-view .lisun-journey { list-style:none; margin:18px 0 0 5px; padding:0; }
                .ld-view .lisun-journey li { position:relative; padding:0 0 16px 16px; margin:0; border-left:2px solid var(--line); }
                .ld-view .lisun-journey li:last-child { border-color:transparent; padding-bottom:0; }
                .ld-view .lisun-journey li::before { content:""; position:absolute; width:8px; height:8px; border-radius:50%; background:#5388da; left:-5px; top:5px; box-shadow:0 0 0 3px white; }
                .ld-view .j-time { font-variant-numeric:tabular-nums; font-size:13px; }
                .ld-view .j-gap { color:var(--soft); font-size:12px; margin-left:12px; }
                .ld-view .j-url { display:block; margin-top:4px; white-space:nowrap; text-overflow:ellipsis; overflow:hidden; font-size:13px; direction:ltr; }
                .ld-view .ld-thread h2 { border-bottom:1px solid var(--line); padding-bottom:16px; display:flex; align-items:center; gap:10px; }
                .ld-view .ld-thread h2 a { font-size:13px; font-weight:400; margin-left:auto; }
                .ld-view .ld-stream { max-width:1080px; margin:auto; }
                .ld-view .ld-message { display:flex; flex-direction:column; align-items:flex-start; gap:6px; margin:20px 0; }
                .ld-view .ld-user { align-items:flex-end; }
                .ld-view .ld-meta { display:flex; flex-wrap:wrap; gap:10px; align-items:center; color:var(--soft); font-size:12px; }
                .ld-view .ld-meta strong { font-size:13px; color:var(--ink); }
                .ld-view .ld-user strong { color:var(--blue); }
                .ld-view .ld-bubble { background:#f3f6fa; line-height:1.7; font-size:15px; border-radius:3px 13px 13px; padding:12px 16px; box-sizing:border-box; max-width:min(88%,82ch); }
                .ld-view .ld-user .ld-bubble { background:#e7f0ff; color:#153d78; border-radius:13px 3px 13px 13px; }
                .ld-view .ld-sources { border-top:1px solid #d6e1ef; margin-top:12px; padding-top:8px; font-size:13px; color:var(--soft); }
                .ld-view .ld-bubble img { max-width:100%; cursor:zoom-in; }
                #ld-img-lightbox { position:fixed; inset:0; z-index:100000; display:none; align-items:center; justify-content:center; background:rgba(17,24,39,.82); padding:24px; cursor:zoom-out; }
                #ld-img-lightbox img { max-width:94vw; max-height:92vh; border-radius:8px; background:#fff; box-shadow:0 12px 40px rgba(0,0,0,.45); }
                .ld-view #lisun-correction-panel { grid-column:1/-1; scroll-margin-top:60px; }
                @media(max-width:1050px) {
                    .ld-view .ld-grid { grid-template-columns:minmax(0,1fr); }
                    .ld-view aside { grid-template-columns:repeat(2,minmax(0,1fr)); }
                }
                @media(max-width:700px) {
                    .ld-view aside { grid-template-columns:minmax(0,1fr); }
                    .ld-view .ld-card { padding:14px; }
                    .ld-view .ld-bubble { max-width:98%; padding:10px 12px; }
                }
            </style>
            <div class="ld-top">
                <a href="<?php echo esc_url(admin_url('admin.php?page=lisun-online-chat-leads')); ?>">← 客户线索</a>
                <span aria-hidden="true">/</span><h1>线索详情</h1>
            </div>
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
            <div class="ld-grid">
                <aside>
                <section class="ld-card" aria-label="客户资料">
                    <?php $name = trim((string) ($profile['name'] ?? '')) ?: '未留姓名'; ?>
                    <div class="ld-person">
                        <span class="ld-avatar" aria-hidden="true"><?php echo esc_html(mb_substr($name, 0, 1)); ?></span>
                        <div><strong><?php echo esc_html($name); ?></strong><small><?php echo esc_html($profile['company'] ?? ''); ?></small></div>
                    </div>
                    <table>
                        <tbody>
                            <?php
                            $fields = [
                                '邮箱'     => $profile['email'] ?? '',
                                '电话'     => $profile['phone'] ?? '',
                                '国家/地区' => $profile['country'] ?? '',
                                '咨询类型' => ($profile['consultationType'] ?? '') === 'pre_sale' ? '售前 Pre-sale' : (($profile['consultationType'] ?? '') === 'after_sale' ? '售后 After-sale' : ''),
                                '需求'     => $profile['application'] ?? '',
                                '产品兴趣' => !empty($profile['productInterest']) ? implode(', ', (array)$profile['productInterest']) : '',
                                '数量'     => $profile['quantity'] ?? '',
                                '首次访问' => isset($profile['firstSeen']) ? wp_date('Y-m-d H:i', (int)($profile['firstSeen'] / 1000)) : '',
                                '最近访问' => isset($profile['lastSeen']) ? wp_date('Y-m-d H:i', (int)($profile['lastSeen'] / 1000)) : '',
                            ];
                            foreach ($fields as $label => $value):
                                if (empty($value)) continue;
                            ?>
                                <tr>
                                    <th><?php echo esc_html($label); ?></th>
                                    <td><?php echo esc_html($value); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            <tr>
                                <th>状态</th>
                                <td>
                                    <form method="post" style="display:inline;">
                                        <?php wp_nonce_field('lisun_update_lead'); ?>
                                        <input type="hidden" name="update_status" value="1" />
                                        <select name="lead_status" aria-label="线索状态" onchange="this.form.submit()" style="width:120px;">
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
                        </tbody>
                    </table>
                    <div class="ld-mail">
                        <div class="ld-row">
                            <span>内部通知</span>
                            <span><?php echo !empty($profile['emailSent']) ? '<span class="ld-pill ld-ok">已发送</span>' : (!empty($profile['emailMsgCount']) ? '<span class="ld-pill">待重发</span>' : '<span class="ld-pill">未发送</span>'); ?></span>
                            <a href="<?php echo esc_url($resend_internal_url); ?>" onclick="return confirm('确定重新发送通知邮件给内部团队吗？');">重发通知</a>
                        </div>
                        <div class="ld-row">
                            <span>客户摘要</span>
                            <div>
                                <?php if (empty($profile['email'])): ?>
                                    未提供邮箱
                                <?php elseif (!empty($profile['customerEmailSent'])): ?>
                                    <span class="ld-pill ld-ok">已发送</span>
                                    <?php if (!empty($profile['customerEmailSentAt'])): ?>
                                        <br><small><?php echo esc_html(wp_date('Y-m-d H:i:s', (int)($profile['customerEmailSentAt'] / 1000))); ?></small>
                                    <?php endif; ?>
                                <?php elseif (!empty($profile['customerEmailError'])): ?>
                                    <span class="ld-pill ld-fail">发送失败</span>
                                    <br><small><?php echo esc_html($profile['customerEmailError']); ?></small>
                                <?php else: ?>
                                    <span class="ld-pill">未发送</span>
                                <?php endif; ?>
                                <?php if (!empty($profile['customerEmailOpenCount'])): ?>
                                    <br>已打开 <?php echo (int)$profile['customerEmailOpenCount']; ?> 次
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($profile['email'])): ?>
                                <a href="<?php echo esc_url($resend_customer_url); ?>" onclick="return confirm('确定重新发送对话摘要给客户吗？');">重发摘要</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
                <?php include __DIR__ . '/lead-attribution-card.php'; ?>
                <section class="ld-card">
                    <?php
                    $site_host = (string) ($profile['siteHost'] ?? '');
                    $site_label = $site_host !== '' ? LISUN_Online_Chat_Session::site_label($site_host) : '';
                    $jstats = self::journey_stats($profile['pageVisits'] ?? '');
                    ?>
                    <h2>来源与访问轨迹</h2>
                    <p style="margin:0 0 8px;">
                        <strong>来源站：</strong>
                        <?php if ($site_host === ''): ?>
                            <span style="color:#94a3b8;">未记录</span>
                        <?php else: ?>
                            <span class="site-tag <?php echo $site_label === 'WWW' ? 'site-www' : 'site-sub'; ?>"><?php echo esc_html($site_label); ?></span>
                            <code style="font-size:11px;margin-left:6px;"><?php echo esc_html($site_host); ?></code>
                        <?php endif; ?>
                    </p>
                    <?php if ($jstats['pages'] > 0): ?>
                        <p style="margin:0 0 8px;"><strong>轨迹：</strong><?php echo esc_html($jstats['summary']); ?></p>
                    <?php endif; ?>
                    <?php echo self::render_journey($profile['pageVisits'] ?? ''); ?>


                </section>
                </aside>
                <div class="ld-card ld-thread">
                    <h2>对话记录 <span class="ld-pill"><?php echo count($messages); ?> 条</span>
                        <?php if ($messages): ?><a href="#ld-last">跳到末条 ↓</a><?php endif; ?>
                    </h2>
                    <?php if (empty($messages)): ?>
                        <p style="color:#999;">暂无消息记录。</p>
                    <?php else: ?>
                        <div class="ld-stream">
                            <?php foreach ($messages as $msg):
                                $is_user = $msg['role'] === 'user';
                                $msg_id = $msg['id'] ?? 0;
                                // created_at already uses WordPress local time.
                                $time = !empty($msg['created_at']) ? substr($msg['created_at'], 5, 11) : '';
                                // Split back into the same bubbles the chat showed (was one merged blob).
                                $bubbles = [];
                                if (!empty($msg['bubbles'])) {
                                    $decoded_bubbles = json_decode($msg['bubbles'], true);
                                    if (is_array($decoded_bubbles)) $bubbles = array_values(array_filter($decoded_bubbles, 'is_array'));
                                }
                                if (!$bubbles) $bubbles = [['type' => 'text', 'content' => (string) ($msg['content'] ?? '')]];
                            ?>
                                <div class="ld-message<?php echo $is_user ? ' ld-user' : ''; ?>">
                                    <div class="ld-meta">
                                        <strong><?php echo $is_user ? '客户' : 'LISUN AI'; ?></strong>
                                        <?php echo esc_html($time); ?>
                                        <?php if (!$is_user && $msg_id): ?>
                                            <a href="#" class="lisun-correct-btn" data-msg-id="<?php echo (int)$msg_id; ?>" data-content="<?php echo esc_attr($msg['content']); ?>">修正回复</a>
                                        <?php endif; ?>
                                    </div>
                                    <?php foreach ($bubbles as $bubble):
                                        $display_content = esc_html((string) ($bubble['content'] ?? ''));
                                        if (!$is_user && !preg_match('/\[(Image|Document)\]\(/', $display_content)) {
                                            $display_content = preg_replace('/\*\*([^*\r\n]+)\*\*/u', '<strong>$1</strong>', $display_content);
                                        }
                                        $display_content = nl2br($display_content);
                                        $display_content = LISUN_Online_Chat_Email::render_attachments_in_text($display_content);
                                        if (!$is_user) {
                                            // Make plain-text URLs clickable, text nodes only (after [Image] was rendered).
                                            $parts = preg_split('/(<[^>]+>)/', $display_content, -1, PREG_SPLIT_DELIM_CAPTURE);
                                            foreach ($parts as $pi => $part) {
                                                if ($part === '' || $part[0] === '<') continue;
                                                $parts[$pi] = preg_replace_callback('#https?://[^\s<]+#iu', function ($mm) {
                                                    $url = rtrim($mm[0], '.,;:!?)]}"\'');
                                                    $tail = substr($mm[0], strlen($url));
                                                    return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . $url . '</a>' . $tail;
                                                }, $part);
                                            }
                                            $display_content = implode('', $parts);
                                        }
                                        echo '<div class="ld-bubble">' . $display_content . '</div>';
                                    endforeach; ?>
                                    <?php
                                    // Show only sources actually referenced in the AI response (once per message)
                                    if (!$is_user && !empty($msg['sources'])):
                                        $sources_data = json_decode($msg['sources'], true);
                                        if (is_array($sources_data) && !empty($sources_data)):
                                            $ai_content = $msg['content'] ?? '';
                                            $referenced = LISUN_Online_Chat_Email::filter_referenced_sources($sources_data, $ai_content);
                                            if (!empty($referenced)):
                                    ?>
                                    <div class="ld-sources" style="max-width:88%;box-sizing:border-box;">参考资料
                                        <?php foreach ($referenced as $src):
                                            $s_url = $src['url'] ?? '';
                                            $s_title = $src['nameEn'] ?? ($src['source_title'] ?? '');
                                            // Old messages saved the Order item source without a URL — resolve its product page now.
                                            if ($s_url === '' && !empty($src['code']) && (($src['categoryName'] ?? '') === 'Order item')) {
                                                $s_url = LISUN_Online_Chat_After_Sale::product_url_for_code((string) $src['code']);
                                            }
                                        ?>
                                            <div style="margin-top:3px;">
                                                ↗ <?php if ($s_url): ?><a href="<?php echo esc_url($s_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($s_title); ?></a><?php else: echo esc_html($s_title); endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <?php endif; endif; endif; ?>
                                </div>
                            <?php endforeach; ?>
                            <div id="ld-last"></div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 纠错编辑面板（默认隐藏） -->
                <div id="lisun-correction-panel" class="ld-card" style="display:none">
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

                // Image lightbox for transcript screenshots.
                (function() {
                    var lb = document.createElement('div');
                    lb.id = 'ld-img-lightbox';
                    lb.innerHTML = '<img alt="">';
                    document.body.appendChild(lb);
                    lb.addEventListener('click', function() { lb.style.display = 'none'; });
                    document.addEventListener('keydown', function(e) { if (e.key === 'Escape') lb.style.display = 'none'; });
                    document.addEventListener('click', function(e) {
                        var t = e.target;
                        if (t && t.tagName === 'IMG' && t.closest && t.closest('.ld-bubble')) {
                            lb.querySelector('img').src = t.currentSrc || t.src;
                            lb.style.display = 'flex';
                            e.preventDefault();
                        }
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
                $last_uid = 0;
                foreach ($messages as $mm) if (($mm['role'] ?? '') === 'user') $last_uid = max($last_uid, (int) ($mm['id'] ?? 0));
                $profile['emailLastUserMsgId'] = $last_uid;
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
                $wpdb->delete($wpdb->prefix . 'lisun_pi_checks', ['session_id' => $sid], ['%s']);
                $wpdb->delete($wpdb->prefix . 'lisun_profiles', ['session_id' => $sid], ['%s']);
                $wpdb->delete($wpdb->prefix . 'lisun_sessions', ['id' => $sid], ['%s']);
                delete_option('lisun_uploads_' . md5((string) $sid));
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
        $wpdb->delete($wpdb->prefix . 'lisun_pi_checks', ['session_id' => $sid], ['%s']);
        $wpdb->delete($wpdb->prefix . 'lisun_profiles', ['session_id' => $sid], ['%s']);
        $wpdb->delete($wpdb->prefix . 'lisun_sessions', ['id' => $sid], ['%s']);
        delete_option('lisun_uploads_' . md5((string) $sid));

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
            'name'             => '客户信息',
            'country'          => '国家/地区',
            'type'             => '类型',
            'source'           => '来源',
            'site'             => '来源站',
            'journey'          => '访问轨迹',
            'messages'         => '消息数',
            'send_status'      => '内部通知',
            'correction_count' => '修正次数',
            'date'             => '创建时间',
            'lead_actions'     => '操作',
        ];
    }

    public function get_sortable_columns() {
        return [
            'date'  => ['session_created', false],
            'name'  => ['name', false],
            'correction_count' => ['correction_count', true],
        ];
    }

    public function column_default($item, $column_name) {
        switch ($column_name) {
            case 'date':
                return '<span class="col-date">' . esc_html($item['session_created']) . '</span>';

            case 'type':
                $type = $item['consultation_type'] ?? '';
                return ['pre_sale' => '售前', 'after_sale' => '售后'][$type] ?? '—';

            case 'source':
                return !empty($item['is_chat']) ? '在线聊天' : '表单';

            case 'site':
                // gtranslate 虚拟子域：只有 Host 能区分 ru./de.，
                // home_url() 永远返回 www，所以这里读的是采集时存的 site_host。
                $host = (string) ($item['site_host'] ?? '');
                if ($host === '') {
                    return '<span class="empty">&mdash;</span>';
                }
                $label = LISUN_Online_Chat_Session::site_label($host);
                $class = $label === 'WWW' ? 'site-www' : 'site-sub';
                return '<span class="site-tag ' . esc_attr($class) . '" title="' . esc_attr($host) . '">'
                    . esc_html($label) . '</span>';

            case 'journey':
                $stats = LISUN_Online_Chat_Leads::journey_stats($item['page_visits'] ?? '');
                if ($stats['pages'] <= 0) {
                    return '<span class="empty">&mdash;</span>';
                }
                return '<span class="journey-mini" title="' . esc_attr($stats['summary']) . '">'
                    . (int) $stats['pages'] . ' 页'
                    . ($stats['duration'] !== '' ? ' / ' . esc_html($stats['duration']) : '')
                    . '</span>';

            case 'messages':
                return (string) (int) ($item['msg_count'] ?? 0);

            case 'country':
                $country = $item['country'] ?? '';
                return $country ? esc_html($country) : '<span class="empty">&mdash;</span>';

            case 'send_status':
                if (($item['chat_preference'] ?? '') === 'no_followup') return '<strong>客户拒绝跟进</strong>';
                if (($item['chat_preference'] ?? '') === 'no_quote') return '<strong>客户无需报价</strong>';
                $sent  = $item['email_sent'] ?? false;
                $count = (int) ($item['email_msg_count'] ?? 0);
                if ($sent) {
                    $hint = $count > 0 ? ' title="上次通知记录了 ' . $count . ' 条消息"' : '';
                    return '<span class="send-status sent"' . $hint . '>已发送</span>';
                }
                return $count > 0
                    ? '<span class="send-status retry">待重发</span>'
                    : '<span class="send-status">未发送</span>';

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

    public function column_name($item) {
        $view = admin_url('admin.php?page=lisun-online-chat-leads&action=view&sid=' . urlencode($item['session_id']));
        $name = $item['name'] ?: ($item['email'] ?: ($item['phone'] ?: '未留姓名'));
        $company = empty($item['company']) ? '' : '<span class="lead-company">' . esc_html($item['company']) . '</span>';
        return '<strong><a href="' . esc_url($view) . '">' . esc_html($name) . '</a></strong>' . $company;
    }

    public function column_lead_actions($item) {
        $sid = $item['session_id'];
        $view = admin_url('admin.php?page=lisun-online-chat-leads&action=view&sid=' . urlencode($sid));
        $delete = wp_nonce_url(
            admin_url('admin.php?page=lisun-online-chat-leads&action=delete&sid=' . urlencode($sid)),
            'lisun_delete_lead_' . $sid
        );
        $label = empty($item['email_sent']) && empty($item['email_msg_count']) ? '发送内部通知' : '重发内部通知';
        $out = '<div class="lead-actions"><a href="' . esc_url($view) . '">查看</a>';
        $out .= '<details><summary>更多</summary><div class="lead-menu">';
        $out .= '<button type="button" class="lisun-resend-email" data-sid="' . esc_attr($sid) . '" data-type="internal">' . $label . '</button>';
        if (!empty($item['email'])) {
            $out .= '<button type="button" class="lisun-resend-email" data-sid="' . esc_attr($sid) . '" data-type="customer">重发客户摘要</button>';
        }
        $out .= '<a href="' . esc_url($delete) . '" class="delete" onclick="return confirm(\'确定删除此线索？此操作不可撤销。\');">删除线索</a>';
        return $out . '</div></details></div>';
    }

    protected function extra_tablenav($which) {
        if ($which !== 'top') return;
        ?>
        <select name="bulk_action" aria-label="批量操作">
            <option value="">批量操作</option>
            <option value="delete">删除</option>
        </select>
        <button type="button" class="button" onclick="lisunBulkAction()">应用</button>
        <?php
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
            'correction_count' => sanitize_text_field($_GET['correction_count'] ?? ''),
            'site'         => sanitize_text_field($_GET['site'] ?? ''),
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
            const form = document.getElementById('lisun-leads-form');
            document.addEventListener('click', event => {
                form.querySelectorAll('details[open]').forEach(menu => {
                    if (!menu.contains(event.target)) menu.open = false;
                });
            });
            form.addEventListener('keydown', event => {
                const menu = event.target.closest('details[open]');
                if (event.key === 'Escape' && menu) {
                    menu.open = false;
                    menu.querySelector('summary').focus();
                }
            });
            form.querySelectorAll('.lisun-resend-email').forEach(button => {
                button.addEventListener('click', async () => {
                    const label = button.textContent;
                    const row = button.closest('tr');
                    const customer = row.querySelector('.column-name a').textContent;
                    if (!confirm('确定为「' + customer + '」' + label + '吗？')) return;
                    button.disabled = true;
                    button.textContent = '发送中…';
                    const body = new FormData();
                    body.append('action', 'lisun_resend_email');
                    body.append('_ajax_nonce', '<?php echo $nonce; ?>');
                    body.append('sid', button.dataset.sid);
                    body.append('type', button.dataset.type);
                    try {
                        const response = await fetch(ajaxurl, { method: 'POST', body });
                        const result = await response.json();
                        if (!result.success) {
                            alert(result.data || '发送失败');
                            return;
                        }
                        alert(result.data || '发送成功');
                        location.reload();
                    } catch {
                        alert('无法确认发送结果，请刷新核实后再操作。');
                    } finally {
                        button.textContent = label;
                        button.disabled = false;
                    }
                });
            });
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
