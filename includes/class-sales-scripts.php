<?php
/**
 * Sales Scripts Management Page
 * WP_List_Table for viewing & managing pre-sale / after-sale talk scripts
 *
 * @package LISUN_Online_Chat
 */

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class LISUN_Online_Chat_Sales_Scripts {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_submenu'], 20);
        add_action('wp_ajax_lisun_toggle_script', [__CLASS__, 'ajax_toggle_script']);
        add_action('wp_ajax_lisun_save_script', [__CLASS__, 'ajax_save_script']);
        add_action('wp_ajax_lisun_delete_script', [__CLASS__, 'ajax_delete_script']);
    }

    public static function add_submenu() {
        add_submenu_page(
            'lisun-online-chat-settings',
            '话术管理',
            '话术管理',
            'manage_options',
            'lisun-online-chat-sales-scripts',
            [__CLASS__, 'render']
        );
    }

    public static function render() {
        $action = sanitize_text_field($_GET['action'] ?? 'list');
        if ($action === 'edit' && !empty($_GET['id'])) {
            self::render_edit((int) $_GET['id']);
            return;
        }
        if ($action === 'add') {
            self::render_edit(0);
            return;
        }
        self::render_list();
    }

    /* ── List Table ── */

    public static function render_list() {
        $table = new LISUN_Online_Sales_Scripts_Table();
        $table->prepare_items();

        $stats = self::get_stats();
        $by_cat = $stats['by_category'] ?? [];
        ?>
        <div class="wrap">
            <h1>话术管理
                <a href="<?php echo admin_url('admin.php?page=lisun-online-chat-sales-scripts&action=add'); ?>" class="page-title-action">添加话术</a>
            </h1>

            <!-- Stats Bar -->
            <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:14px 18px; margin:16px 0; display:flex; align-items:center; gap:24px; flex-wrap:wrap;">
                <div>
                    <strong style="font-size:22px;"><?php echo (int) $stats['total']; ?></strong>
                    <span style="color:#666; margin-left:4px;">条话术</span>
                </div>
                <?php if (!empty($by_cat)): ?>
                    <div style="display:flex; gap:12px; flex-wrap:wrap;">
                        <?php
                        $cat_labels = [
                            'presale'   => '售前',
                            'aftersale' => '售后',
                        ];
                        foreach ($by_cat as $row):
                            $cat_key = $row['category'] ?? 'other';
                            $label = $cat_labels[$cat_key] ?? $cat_key;
                        ?>
                            <span style="background:#f0f6fc; border:1px solid #c5d9ed; border-radius:12px; padding:2px 10px; font-size:12px;">
                                <?php echo esc_html($label); ?>: <strong><?php echo (int) $row['cnt']; ?></strong>
                            </span>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Table -->
            <form method="get">
                <input type="hidden" name="page" value="lisun-online-chat-sales-scripts" />
                <?php $table->display(); ?>
            </form>
        </div>

        <script>
        var lisunScriptNonce = '<?php echo wp_create_nonce('lisun_script_ajax'); ?>';

        // AJAX toggle active/inactive
        (function() {
            document.addEventListener('click', function(e) {
                var el = e.target.closest('.lisun-toggle-script');
                if (!el) return;
                e.preventDefault();
                var id = el.getAttribute('data-id');
                var current = el.getAttribute('data-active') === '1';
                el.textContent = current ? '停用中...' : '启用中...';
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=lisun_toggle_script&_ajax_nonce=' + lisunScriptNonce + '&id=' + id
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (data.success) {
                        el.setAttribute('data-active', data.data.is_active ? '1' : '0');
                        el.textContent = data.data.is_active ? '✓ 已启用' : '✗ 已停用';
                        el.style.color = data.data.is_active ? 'green' : '#999';
                    } else {
                        alert('操作失败：' + (data.data || '未知错误'));
                        el.textContent = current ? '✓ 已启用' : '✗ 已停用';
                    }
                })
                .catch(function(err) {
                    alert('请求失败：' + err.message);
                    el.textContent = current ? '✓ 已启用' : '✗ 已停用';
                });
            });
        })();

        // AJAX delete single script
        (function() {
            document.addEventListener('click', function(e) {
                var el = e.target.closest('.lisun-delete-script');
                if (!el) return;
                e.preventDefault();
                var id = el.getAttribute('data-id');
                if (!confirm('确定要永久删除这条话术吗？此操作不可撤销。')) return;
                el.textContent = '删除中...';
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=lisun_delete_script&_ajax_nonce=' + lisunScriptNonce + '&id=' + id
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (data.success) {
                        var tr = el.closest('tr');
                        if (tr) tr.style.display = 'none';
                    } else {
                        alert('删除失败：' + (data.data || '未知错误'));
                        el.textContent = '删除';
                    }
                })
                .catch(function(err) {
                    alert('请求失败：' + err.message);
                    el.textContent = '删除';
                });
            });
        })();
        </script>
        <?php
    }

    /* ── Edit / Add Form ── */

    public static function render_edit($id = 0) {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';

        $script = null;
        if ($id > 0) {
            $script = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$table} WHERE id = %d",
                $id
            ), ARRAY_A);
            if (!$script) {
                echo '<div class="wrap"><h1>话术不存在</h1><p><a href="' . admin_url('admin.php?page=lisun-online-chat-sales-scripts') . '">← 返回列表</a></p></div>';
                return;
            }
        }

        $is_edit = ($id > 0);
        ?>
        <div class="wrap">
            <h1><?php echo $is_edit ? '编辑话术' : '添加话术'; ?>
                <a href="<?php echo admin_url('admin.php?page=lisun-online-chat-sales-scripts'); ?>" class="page-title-action">← 返回列表</a>
            </h1>

            <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:24px; margin-top:16px; max-width:800px;">
                <form id="lisun-script-form" method="post">
                    <?php if ($is_edit): ?>
                        <input type="hidden" name="id" value="<?php echo (int) $script['id']; ?>" />
                    <?php endif; ?>

                    <table class="form-table">
                        <tr>
                            <th scope="row"><label for="lisun_category">分类 <span style="color:red;">*</span></label></th>
                            <td>
                                <select name="category" id="lisun_category" required style="min-width:200px;">
                                    <option value="presale" <?php selected($script['category'] ?? 'presale', 'presale'); ?>>售前 (Pre-sale)</option>
                                    <option value="aftersale" <?php selected($script['category'] ?? '', 'aftersale'); ?>>售后 (After-sale)</option>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="lisun_question">客户问题 <span style="color:red;">*</span></label></th>
                            <td>
                                <input type="text" name="question" id="lisun_question" class="large-text" required
                                    value="<?php echo esc_attr($script['question'] ?? ''); ?>"
                                    placeholder="例如：How much does LSG-1800 cost?" maxlength="500" />
                                <p class="description">客户可能会问的问题，用于搜索匹配。</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="lisun_answer">应答话术 <span style="color:red;">*</span></label></th>
                            <td>
                                <textarea name="answer" id="lisun_answer" class="large-text" rows="10" required
                                    placeholder="输入完整的应答话术..."><?php echo esc_textarea($script['answer'] ?? ''); ?></textarea>
                                <p class="description">AI 将参考此内容回复客户。建议 2-5 句话，简洁专业。</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="lisun_trigger_keywords">触发关键词</label></th>
                            <td>
                                <input type="text" name="trigger_keywords" id="lisun_trigger_keywords" class="large-text"
                                    value="<?php echo esc_attr($script['trigger_keywords'] ?? ''); ?>"
                                    placeholder="例如：price,cost,quotation,LSG-1800" />
                                <p class="description">逗号分隔。当客户问题包含这些关键词时，该话术将获得更高匹配优先级。</p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="lisun_priority">优先级</label></th>
                            <td>
                                <input type="number" name="priority" id="lisun_priority" class="small-text"
                                    value="<?php echo (int) ($script['priority'] ?? 0); ?>"
                                    min="0" max="100" step="1" />
                                <p class="description">数字越大优先级越高（0-100）。同分类下优先级高的话术排在前面。</p>
                            </td>
                        </tr>
                    </table>

                    <p class="submit">
                        <button type="submit" class="button button-primary" id="lisun-save-script-btn">
                            <?php echo $is_edit ? '更新话术' : '添加话术'; ?>
                        </button>
                        <span id="lisun-save-result" style="margin-left:10px;font-weight:600;"></span>
                    </p>
                </form>
            </div>
        </div>

        <script>
        var lisunScriptNonce = '<?php echo wp_create_nonce('lisun_script_ajax'); ?>';

        (function() {
            var form = document.getElementById('lisun-script-form');
            var btn = document.getElementById('lisun-save-script-btn');
            var result = document.getElementById('lisun-save-result');
            if (!form || !btn) return;

            form.addEventListener('submit', function(e) {
                e.preventDefault();
                btn.disabled = true;
                btn.textContent = '保存中...';
                result.textContent = '';
                result.style.color = '';

                var formData = new FormData(form);
                var params = new URLSearchParams();
                params.append('action', 'lisun_save_script');
                params.append('_ajax_nonce', lisunScriptNonce);
                for (var pair of formData.entries()) {
                    params.append(pair[0], pair[1]);
                }

                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: params.toString()
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (data.success) {
                        result.textContent = data.data.message || '保存成功！';
                        result.style.color = 'green';
                        <?php if ($is_edit): ?>
                        // Stay on page for edits
                        setTimeout(function() {
                            result.textContent = '';
                        }, 2000);
                        <?php else: ?>
                        // Redirect to list for new additions
                        setTimeout(function() {
                            window.location.href = '<?php echo admin_url('admin.php?page=lisun-online-chat-sales-scripts'); ?>';
                        }, 800);
                        <?php endif; ?>
                    } else {
                        result.textContent = '错误：' + (data.data || '未知错误');
                        result.style.color = 'red';
                    }
                })
                .catch(function(err) {
                    result.textContent = '请求失败：' + err.message;
                    result.style.color = 'red';
                })
                .finally(function() {
                    btn.disabled = false;
                    btn.textContent = '<?php echo $is_edit ? '更新话术' : '添加话术'; ?>';
                });
            });
        })();
        </script>
        <?php
    }

    /* ── Stats ── */

    public static function get_stats() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';

        $suppress = $wpdb->suppress_errors(true);
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        $wpdb->suppress_errors($suppress);

        if (!$exists) {
            return ['total' => 0, 'by_category' => []];
        }

        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        $by_category = $wpdb->get_results(
            "SELECT category, COUNT(*) as cnt FROM {$table} WHERE is_active = 1 GROUP BY category",
            ARRAY_A
        ) ?: [];

        return [
            'total'       => $total,
            'by_category' => $by_category,
        ];
    }

    /* ── AJAX Handlers ── */

    public static function ajax_toggle_script() {
        check_ajax_referer('lisun_script_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) wp_send_json_error('缺少话术 ID。');

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';

        $current = $wpdb->get_var($wpdb->prepare(
            "SELECT is_active FROM {$table} WHERE id = %d",
            $id
        ));

        if ($current === null) wp_send_json_error('话术不存在。');

        $new_status = $current ? 0 : 1;
        $wpdb->update($table,
            ['is_active' => $new_status, 'updated_at' => current_time('mysql')],
            ['id' => $id],
            ['%d', '%s'],
            ['%d']
        );

        wp_send_json_success(['is_active' => (bool) $new_status]);
    }

    public static function ajax_save_script() {
        check_ajax_referer('lisun_script_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $id       = (int) ($_POST['id'] ?? 0);
        $category = sanitize_text_field($_POST['category'] ?? 'presale');
        $question = sanitize_text_field($_POST['question'] ?? '');
        $answer   = wp_kses_post($_POST['answer'] ?? '');
        $trigger_keywords = sanitize_text_field($_POST['trigger_keywords'] ?? '');
        $priority = (int) ($_POST['priority'] ?? 0);

        // Validation
        if (!in_array($category, ['presale', 'aftersale'], true)) {
            wp_send_json_error('分类无效。');
        }
        if (empty(trim($question))) {
            wp_send_json_error('客户问题不能为空。');
        }
        if (empty(trim($answer))) {
            wp_send_json_error('应答话术不能为空。');
        }
        if (mb_strlen($question) > 500) {
            wp_send_json_error('客户问题不能超过 500 个字符。');
        }
        if ($priority < 0 || $priority > 100) {
            wp_send_json_error('优先级必须在 0-100 之间。');
        }

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';

        $data = [
            'category'         => $category,
            'question'         => trim($question),
            'answer'           => trim($answer),
            'trigger_keywords' => trim($trigger_keywords),
            'priority'         => $priority,
        ];

        if ($id > 0) {
            // Update existing
            $data['updated_at'] = current_time('mysql');
            $updated = $wpdb->update($table, $data, ['id' => $id],
                ['%s', '%s', '%s', '%s', '%d', '%s'],
                ['%d']
            );
            if ($updated === false) {
                wp_send_json_error('更新失败，请重试。');
            }
            wp_send_json_success(['message' => '话术已更新。', 'id' => $id]);
        } else {
            // Insert new
            $data['created_at'] = current_time('mysql');
            $data['updated_at'] = current_time('mysql');
            $inserted = $wpdb->insert($table, $data,
                ['%s', '%s', '%s', '%s', '%d', '%s', '%s']
            );
            if (!$inserted) {
                wp_send_json_error('添加失败，请重试。');
            }
            wp_send_json_success(['message' => '话术已添加。', 'id' => $wpdb->insert_id]);
        }
    }

    public static function ajax_delete_script() {
        check_ajax_referer('lisun_script_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) wp_send_json_error('缺少话术 ID。');

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';

        $deleted = $wpdb->delete($table, ['id' => $id], ['%d']);
        if ($deleted === false) wp_send_json_error('删除失败。');

        wp_send_json_success('话术已删除。');
    }
}

/* ── WP_List_Table subclass ── */

class LISUN_Online_Sales_Scripts_Table extends WP_List_Table {

    public function __construct() {
        parent::__construct([
            'singular' => 'script',
            'plural'   => 'scripts',
            'ajax'     => false,
        ]);
    }

    public function get_columns() {
        return [
            'cb'               => '<input type="checkbox" />',
            'question'         => '客户问题',
            'category'         => '分类',
            'answer'           => '应答话术',
            'trigger_keywords' => '触发关键词',
            'priority'         => '优先级',
            'is_active'        => '状态',
            'updated_at'       => '更新时间',
        ];
    }

    public function get_sortable_columns() {
        return [
            'question'   => ['question', false],
            'category'   => ['category', false],
            'priority'   => ['priority', true],
            'updated_at' => ['updated_at', true],
        ];
    }

    public function column_default($item, $column_name) {
        switch ($column_name) {
            case 'question':
                $edit_url = admin_url('admin.php?page=lisun-online-chat-sales-scripts&action=edit&id=' . (int) $item['id']);
                return '<strong><a href="' . esc_url($edit_url) . '">' . esc_html($item['question']) . '</a></strong>';
            case 'category':
                $labels = [
                    'presale'   => '售前',
                    'aftersale' => '售后',
                ];
                $cat = $item['category'] ?? 'presale';
                $color = ($cat === 'presale') ? '#f0f6fc' : '#fef7f0';
                $border = ($cat === 'presale') ? '#c5d9ed' : '#f0d5c5';
                return '<span style="background:' . $color . ';border:1px solid ' . $border . ';border-radius:3px;padding:2px 8px;font-size:12px;">' . esc_html($labels[$cat] ?? $cat) . '</span>';
            case 'answer':
                $text = wp_strip_all_tags($item['answer'] ?? '');
                return esc_html(mb_substr(trim($text), 0, 80) . (mb_strlen($text) > 80 ? '...' : ''));
            case 'trigger_keywords':
                $kw = $item['trigger_keywords'] ?? '';
                if (empty($kw)) return '<span style="color:#999;">—</span>';
                return esc_html(mb_strlen($kw) > 60 ? mb_substr($kw, 0, 57) . '...' : $kw);
            case 'priority':
                return (int) ($item['priority'] ?? 0);
            case 'is_active':
                $active = (int) ($item['is_active'] ?? 1);
                return '<a href="#" class="lisun-toggle-script" data-id="' . (int) $item['id'] . '" data-active="' . $active . '" style="color:' . ($active ? 'green' : '#999') . ';">' .
                    ($active ? '✓ 已启用' : '✗ 已停用') . '</a>';
            case 'updated_at':
                return esc_html($item['updated_at'] ?? '—');
            default:
                return '';
        }
    }

    public function column_cb($item) {
        return '<input type="checkbox" name="id[]" value="' . (int) $item['id'] . '" />';
    }

    /**
     * Add action links (Edit | Delete) below the question.
     */
    public function column_question($item) {
        $edit_url = admin_url('admin.php?page=lisun-online-chat-sales-scripts&action=edit&id=' . (int) $item['id']);
        $actions = [
            'edit'   => '<a href="' . esc_url($edit_url) . '">编辑</a>',
            'delete' => '<a href="#" class="lisun-delete-script" data-id="' . (int) $item['id'] . '" style="color:#b32d2e;">删除</a>',
        ];
        $title = '<strong><a href="' . esc_url($edit_url) . '">' . esc_html($item['question']) . '</a></strong>';
        return sprintf('%s %s', $title, $this->row_actions($actions));
    }

    public function get_bulk_actions() {
        return [
            'activate'   => '启用',
            'deactivate' => '停用',
            'delete'     => '删除',
        ];
    }

    protected function get_views() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';
        $active = $_GET['script_status'] ?? '';

        $all_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        $active_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE is_active = 1");
        $inactive_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE is_active = 0");

        $base = admin_url('admin.php?page=lisun-online-chat-sales-scripts');

        return [
            'all'      => '<a href="' . $base . '" class="' . ($active === '' ? 'current' : '') . '">全部 <span class="count">(' . $all_count . ')</span></a>',
            'active'   => '<a href="' . $base . '&script_status=active" class="' . ($active === 'active' ? 'current' : '') . '">已启用 <span class="count">(' . $active_count . ')</span></a>',
            'inactive' => '<a href="' . $base . '&script_status=inactive" class="' . ($active === 'inactive' ? 'current' : '') . '">已停用 <span class="count">(' . $inactive_count . ')</span></a>',
        ];
    }

    public function process_bulk_action() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';
        $ids = array_map('intval', $_GET['id'] ?? []);

        if (empty($ids)) return;

        if ($this->current_action() === 'activate') {
            foreach ($ids as $id) {
                $wpdb->update($table, ['is_active' => 1, 'updated_at' => current_time('mysql')], ['id' => $id], ['%d', '%s'], ['%d']);
            }
            echo '<div class="notice notice-success"><p>已启用 ' . count($ids) . ' 条话术。</p></div>';
        } elseif ($this->current_action() === 'deactivate') {
            foreach ($ids as $id) {
                $wpdb->update($table, ['is_active' => 0, 'updated_at' => current_time('mysql')], ['id' => $id], ['%d', '%s'], ['%d']);
            }
            echo '<div class="notice notice-success"><p>已停用 ' . count($ids) . ' 条话术。</p></div>';
        } elseif ($this->current_action() === 'delete') {
            foreach ($ids as $id) {
                $wpdb->delete($table, ['id' => $id], ['%d']);
            }
            echo '<div class="notice notice-success"><p>已删除 ' . count($ids) . ' 条话术。</p></div>';
        }
    }

    public function prepare_items() {
        $this->process_bulk_action();

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_sales_scripts';

        // Check table existence
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if (!$exists) {
            $this->items = [];
            $this->set_pagination_args(['total_items' => 0, 'per_page' => 30, 'total_pages' => 0]);
            return;
        }

        $per_page = 30;
        $page     = $this->get_pagenum();
        $search   = sanitize_text_field($_GET['s'] ?? '');
        $status   = sanitize_text_field($_GET['script_status'] ?? '');
        $cat_filter = sanitize_text_field($_GET['category'] ?? '');

        // ── Build WHERE clauses ──
        $where = [];
        $params = [];

        if (!empty($search)) {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(question LIKE %s OR answer LIKE %s OR trigger_keywords LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        if ($status === 'active') {
            $where[] = 'is_active = 1';
        } elseif ($status === 'inactive') {
            $where[] = 'is_active = 0';
        }

        if (!empty($cat_filter) && in_array($cat_filter, ['presale', 'aftersale'], true)) {
            $where[] = 'category = %s';
            $params[] = $cat_filter;
        }

        $where_sql = '';
        if (!empty($where)) {
            $where_sql = 'WHERE ' . implode(' AND ', $where);
        }

        // ── Total count ──
        if (!empty($params)) {
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} {$where_sql}", $params));
        } else {
            $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} {$where_sql}");
        }

        // ── Ordering ──
        $orderby = sanitize_text_field($_GET['orderby'] ?? 'updated_at');
        $order   = sanitize_text_field($_GET['order'] ?? 'DESC');

        $allowed_orderby = ['question', 'category', 'priority', 'updated_at'];
        if (!in_array($orderby, $allowed_orderby, true)) $orderby = 'updated_at';
        if (!in_array($order, ['ASC', 'DESC'], true)) $order = 'DESC';

        // ── Pagination ──
        $offset = ($page - 1) * $per_page;
        $params[] = $offset;
        $params[] = $per_page;

        $data_sql = "SELECT * FROM {$table} {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d, %d";
        $this->items = $wpdb->get_results($wpdb->prepare($data_sql, $params), ARRAY_A) ?: [];

        // ── Column headers ──
        $columns  = $this->get_columns();
        $hidden   = [];
        $sortable = $this->get_sortable_columns();
        $this->_column_headers = [$columns, $hidden, $sortable, 'question'];

        $this->set_pagination_args([
            'total_items' => $total,
            'per_page'    => $per_page,
            'total_pages' => ceil($total / $per_page),
        ]);
    }

    /**
     * Add extra filters (category dropdown) above the table.
     */
    protected function extra_tablenav($which) {
        if ($which !== 'top') return;

        $current_cat = sanitize_text_field($_GET['category'] ?? '');
        $cats = [
            ''          => '全部分类',
            'presale'   => '售前 (Pre-sale)',
            'aftersale' => '售后 (After-sale)',
        ];
        ?>
        <select name="category" style="float:left; margin-left:8px;">
            <?php foreach ($cats as $val => $label): ?>
                <option value="<?php echo esc_attr($val); ?>" <?php selected($current_cat, $val); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <input type="submit" class="button" value="筛选" style="float:left; margin-left:6px;" />
        <?php
    }
}
