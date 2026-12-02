<?php
/**
 * Knowledge Base Management Page
 * WP_List_Table for viewing & managing RAG chunks
 *
 * @package LISUN_Online_Chat
 */

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class LISUN_Online_Chat_Knowledge_Base {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_submenu'], 20);
        add_action('wp_ajax_lisun_toggle_chunk', [__CLASS__, 'ajax_toggle_chunk']);
        add_action('wp_ajax_lisun_delete_chunk', [__CLASS__, 'ajax_delete_chunk']);
        add_action('wp_ajax_lisun_trigger_crawl', [__CLASS__, 'ajax_trigger_crawl']);
    }

    public static function add_submenu() {
        add_submenu_page(
            'lisun-online-chat-settings',
            '知识库管理',
            '知识库管理',
            'manage_options',
            'lisun-online-chat-knowledge',
            [__CLASS__, 'render']
        );
    }

    public static function render() {
        $action = sanitize_text_field($_GET['action'] ?? 'list');
        if ($action === 'view' && !empty($_GET['chunk_id'])) {
            self::render_detail((int) $_GET['chunk_id']);
            return;
        }
        self::render_list();
    }

    /* ── List Table ── */

    public static function render_list() {
        $table = new LISUN_Online_Knowledge_Table();
        $table->prepare_items();

        $stats = LISUN_Online_Chat_Crawler::get_stats();
        $by_type = $stats['by_type'] ?? [];
        ?>
        <div class="wrap">
            <h1>知识库管理</h1>

            <!-- Stats Bar -->
            <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:14px 18px; margin:16px 0; display:flex; align-items:center; gap:24px; flex-wrap:wrap;">
                <div>
                    <strong style="font-size:22px;"><?php echo (int) ($stats['total_chunks'] ?? 0); ?></strong>
                    <span style="color:#666; margin-left:4px;">条记录</span>
                </div>
                <?php if (!empty($by_type)): ?>
                    <div style="display:flex; gap:12px; flex-wrap:wrap;">
                        <?php
                        $type_labels = [
                            'product_parent'   => '产品',
                            'product_child'    => '产品(子字段)',
                            'standards_single' => '标准',
                            'cases_single'     => '案例',
                            'page_single'      => '页面',
                            'manual_correction' => '人工修正',
                        ];
                        foreach ($by_type as $row):
                            $type_key = $row['source_type'] ?? 'other';
                            $label = $type_labels[$type_key] ?? null;
                            if ($label === null) continue;
                        ?>
                            <span style="background:#f0f6fc; border:1px solid #c5d9ed; border-radius:12px; padding:2px 10px; font-size:12px;">
                                <?php echo esc_html($label); ?>: <strong><?php echo (int) $row['cnt']; ?></strong>
                            </span>
                        <?php endforeach; ?>
                        <?php
                        // Image descriptions — also a knowledge source, same level as products/standards/cases
                        $img_stats = LISUN_Online_Chat_Image_Embedding::get_stats();
                        ?>
                        <span id="lisun-embed-tag" style="background:#f0fcf4; border:1px solid #b7d9c4; border-radius:12px; padding:2px 10px; font-size:12px;">
                            图片描述: <strong><?php echo (int) ($img_stats['processed'] ?? 0); ?></strong>
                        </span>
                    </div>
                <?php endif; ?>
                <div style="margin-left:auto;">
                    <button type="button" id="lisun-re-crawl-btn" class="button">
                        <span class="dashicons dashicons-update" style="vertical-align:middle;margin-top:3px;"></span>
                        重新爬取
                    </button>
                    <span id="lisun-crawl-result" style="margin-left:8px;font-weight:600;"></span>
                </div>
            </div>

            <?php
            // Show compact progress when image descriptions are still being processed
            $img_stats = LISUN_Online_Chat_Image_Embedding::get_stats();
            if ($img_stats['remaining'] > 0 || $img_stats['processed'] > 0):
            ?>
            <div id="lisun-embed-row" style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:10px 18px; margin-bottom:16px; font-size:13px; display:flex; align-items:center; gap:12px;">
                <span style="color:#555;">📷 产品图片正在由 AI 自动识别描述，用于用户上传图片时精准匹配产品</span>
                <span id="lisun-embed-row-status" style="color:#888; font-size:12px; margin-left:auto;">
                    <?php if ($img_stats['remaining'] > 0): ?>
                    剩余 <?php echo (int) $img_stats['remaining']; ?> 张，后台自动处理中...
                    <?php else: ?>
                    ✅ <?php echo (int) $img_stats['processed']; ?> 张已全部识别完成
                    <?php endif; ?>
                </span>
            </div>
            <?php endif; ?>

            <!-- Table -->
            <form method="get">
                <input type="hidden" name="page" value="lisun-online-chat-knowledge" />
                <?php $table->display(); ?>
            </form>
        </div>

        <script>
        var lisunChunkNonce = '<?php echo wp_create_nonce('lisun_chunk_ajax'); ?>';
        var lisunEmbedNonce = '<?php echo wp_create_nonce('lisun_image_embed_nonce'); ?>';

        // Auto-refresh the image description tag in the stats bar
        (function() {
            function refreshEmbedTag() {
                var formData = 'action=lisun_image_embed_stats&nonce=' + lisunEmbedNonce;
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: formData
                }).then(function(r) { return r.json(); })
                  .then(function(d) {
                      if (!d.success) return;
                      var s = d.data;
                      var tag = document.getElementById('lisun-embed-tag');
                      var row = document.getElementById('lisun-embed-row');
                      var rowStatus = document.getElementById('lisun-embed-row-status');
                      if (tag) {
                          tag.innerHTML = '图片描述: <strong>' + s.processed + '</strong>';
                      }
                      if (rowStatus) {
                          if (s.remaining > 0) {
                              rowStatus.textContent = '剩余 ' + s.remaining + ' 张，后台自动处理中...';
                          } else if (s.processed > 0) {
                              rowStatus.textContent = '✅ ' + s.processed + ' 张已全部识别完成';
                              if (row) row.style.opacity = '0.6';
                          }
                      }
                  });
            }
            setInterval(refreshEmbedTag, 10000); // refresh every 10s
        })();

        // Re-crawl button (batch mode)
        (function() {
            var btn = document.getElementById('lisun-re-crawl-btn');
            var result = document.getElementById('lisun-crawl-result');
            if (!btn || !result) return;

            async function crawlBatch() {
                var batch = 0;
                var totalPages = 0, totalChunks = 0, totalSkipped = 0;
                btn.disabled = true;
                result.style.color = '';

                while (true) {
                    batch++;
                    btn.innerHTML = '<span class="dashicons dashicons-update" style="vertical-align:middle;margin-top:3px;animation:spin 1s linear infinite;"></span> 批量爬取中... 第' + batch + '批';
                    result.textContent = '处理中...';

                    try {
                        var resp = await fetch(ajaxurl, {
                            method: 'POST',
                            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                            body: 'action=lisun_trigger_crawl&_ajax_nonce=' + lisunChunkNonce + '&batch=' + batch
                        });
                        var data = await resp.json();
                        if (!data.success) {
                            result.textContent = 'Error: ' + (data.data || 'Unknown');
                            result.style.color = 'red';
                            break;
                        }
                        var s = data.data;
                        totalPages += s.pages;
                        totalChunks += s.chunks;
                        totalSkipped += s.skipped;

                        if (s.done) {
                            result.textContent = '完成！' + totalPages + ' 页面 → ' + totalChunks + ' 片段，' + totalSkipped + ' 跳过';
                            result.style.color = 'green';
                            setTimeout(function() { location.reload(); }, 2500);
                            break;
                        }
                    } catch(err) {
                        result.textContent = '第' + batch + '批失败: ' + err.message + '，1秒后重试...';
                        result.style.color = 'orange';
                        await new Promise(function(r) { setTimeout(r, 1000); });
                    }
                }
                btn.disabled = false;
                btn.innerHTML = '<span class="dashicons dashicons-update" style="vertical-align:middle;margin-top:3px;"></span> 重新爬取';
            }

            btn.addEventListener('click', function() {
                if (!confirm('确定要重新爬取所有页面内容吗？（将分批处理，可能需要几分钟）')) return;
                crawlBatch();
            });
        })();

        // AJAX delete single chunk
        (function() {
            var deletes = document.querySelectorAll('.lisun-delete-chunk');
            for (var i = 0; i < deletes.length; i++) {
                deletes[i].addEventListener('click', function(e) {
                    e.preventDefault();
                    var el = this;
                    var id = el.getAttribute('data-id');
                    if (!confirm('确定要永久删除这个知识片段吗？此操作不可撤销。')) return;
                    el.textContent = '删除中...';
                    fetch(ajaxurl, {
                        method: 'POST',
                        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                        body: 'action=lisun_delete_chunk&_ajax_nonce=' + lisunChunkNonce + '&id=' + id
                    })
                    .then(function(r) { return r.json(); })
                    .then(function(data) {
                        if (data.success) {
                            // Remove the row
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
            }
        })();
        </script>
        <style>
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        </style>
        <?php
    }

    /* ── Detail View ── */

    public static function render_detail($chunk_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $chunk = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id = %d",
            $chunk_id
        ), ARRAY_A);

        if (!$chunk) {
            echo '<div class="wrap"><h1>知识片段不存在</h1><p><a href="' . admin_url('admin.php?page=lisun-online-chat-knowledge') . '">← 返回列表</a></p></div>';
            return;
        }

        $type_labels = [
            'product_parent'   => '产品',
            'product_child'    => '产品(子字段)',
            'standards_single' => '标准',
            'cases_single'     => '案例',
            'page_single'      => '页面',
            'manual_correction' => '人工修正',
        ];
        $type_label = $type_labels[$chunk['source_type']] ?? $chunk['source_type'];
        ?>
        <div class="wrap">
            <h1>知识片段详情
                <a href="<?php echo admin_url('admin.php?page=lisun-online-chat-knowledge'); ?>" class="page-title-action">← 返回列表</a>
            </h1>

            <div style="background:#fff; border:1px solid #ccd0d4; border-radius:6px; padding:24px; margin-top:16px; max-width:900px;">
                <table class="widefat striped">
                    <tbody>
                        <tr>
                            <th style="width:120px; text-align:left;">ID</th>
                            <td><?php echo (int) $chunk['id']; ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;">来源标题</th>
                            <td><?php echo esc_html($chunk['source_title']); ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;">来源 URL</th>
                            <td>
                                <?php if (!empty($chunk['source_url'])): ?>
                                    <a href="<?php echo esc_url($chunk['source_url']); ?>" target="_blank" rel="noopener">
                                        <?php echo esc_html($chunk['source_url']); ?> ↗
                                    </a>
                                <?php else: ?>
                                    <span style="color:#999;">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <th style="text-align:left;">类型</th>
                            <td><span style="background:#f0f6fc; border:1px solid #c5d9ed; border-radius:3px; padding:2px 8px; font-size:12px;"><?php echo esc_html($type_label); ?></span></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;">片段序号</th>
                            <td><?php echo (int) $chunk['chunk_index']; ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;">状态</th>
                            <td><?php echo $chunk['is_active'] ? '<span style="color:green;">✓ 已启用</span>' : '<span style="color:#999;">✗ 已停用</span>'; ?></td>
                        </tr>
                        <tr>
                            <th style="text-align:left;">更新时间</th>
                            <td><?php echo esc_html($chunk['last_updated']); ?></td>
                        </tr>
                    </tbody>
                </table>

                <h2 style="margin-top:24px;">内容</h2>
                <div style="background:#f9f9fb; border:1px solid #e5e7eb; border-radius:6px; padding:16px; white-space:pre-wrap; font-size:13px; line-height:1.7; max-height:500px; overflow-y:auto;">
                    <?php echo esc_html($chunk['content']); ?>
                </div>
            </div>
        </div>
        <?php
    }

    /* ── AJAX Handlers ── */

    public static function ajax_toggle_chunk() {
        check_ajax_referer('lisun_chunk_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) wp_send_json_error('缺少片段 ID。');

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $current = $wpdb->get_var($wpdb->prepare(
            "SELECT is_active FROM {$table} WHERE id = %d",
            $id
        ));

        if ($current === null) wp_send_json_error('片段不存在。');

        $new_status = $current ? 0 : 1;
        $wpdb->update($table,
            ['is_active' => $new_status, 'last_updated' => current_time('mysql')],
            ['id' => $id],
            ['%d', '%s'],
            ['%d']
        );

        wp_send_json_success(['is_active' => (bool) $new_status]);
    }

    public static function ajax_delete_chunk() {
        check_ajax_referer('lisun_chunk_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) wp_send_json_error('缺少片段 ID。');

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $deleted = $wpdb->delete($table, ['id' => $id], ['%d']);
        if ($deleted === false) wp_send_json_error('删除失败。');

        wp_send_json_success('片段已删除。');
    }

    public static function ajax_trigger_crawl() {
        check_ajax_referer('lisun_chunk_ajax');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        @set_time_limit(120);
        $batch = max(1, (int) ($_POST['batch'] ?? 1));
        $per_batch = 5; // products per batch (each takes ~3s LLM call)

        try {
            $stats = LISUN_Online_Chat_Crawler::crawl_batch($batch, $per_batch);
            wp_send_json_success($stats);
        } catch (\Throwable $e) {
            wp_send_json_error('爬取出错: ' . $e->getMessage());
        }
    }
}

/* ── WP_List_Table subclass ── */

class LISUN_Online_Knowledge_Table extends WP_List_Table {

    public function __construct() {
        parent::__construct([
            'singular' => 'product',
            'plural'   => 'products',
            'ajax'     => false,
        ]);
    }

    public function get_columns() {
        return [
            'source_title' => '名称',
            'source_type'  => '类型',
            'model'        => '型号',
            'category'     => '分类',
            'content'      => '内容预览',
            'is_active'    => '状态',
        ];
    }

    public function get_sortable_columns() {
        return [
            'source_title' => ['source_title', false],
            'last_updated' => ['last_updated', true],
        ];
    }

    private static function parse_model($item) {
        $url = $item['source_url'] ?? '';
        $type = $item['source_type'] ?? '';
        if (!empty($url)) {
            $post_id = url_to_postid($url);
            if ($post_id) {
                if ($type === 'product_parent') {
                    $model = function_exists('get_field') ? get_field('product-no', $post_id) : get_post_meta($post_id, 'product-no', true);
                    if (!empty($model)) return $model;
                }
                if (in_array($type, ['standards_single', 'cases_single'])) {
                    $tags = get_the_terms($post_id, 'post_tag');
                    if (!empty($tags) && !is_wp_error($tags)) {
                        $names = array_map(function($t) { return $t->name; }, $tags);
                        return implode(', ', $names);
                    }
                }
            }
        }
        if (preg_match('/^Model:\s*(.+)$/m', $item['content'] ?? '', $m)) return trim($m[1]);
        return '—';
    }

    private static function parse_category($item) {
        $url = $item['source_url'] ?? '';
        if (!empty($url)) {
            $post_id = url_to_postid($url);
            if ($post_id) {
                $terms = get_the_terms($post_id, 'product');
                if (!empty($terms) && !is_wp_error($terms)) {
                    return implode(', ', array_map(function($t) { return $t->name; }, $terms));
                }
            }
        }
        // Fallback: parse from structured content
        if (preg_match('/^Category:\s*(.+)$/m', $item['content'] ?? '', $m)) {
            return trim($m[1]);
        }
        return '—';
    }

    public function column_default($item, $column_name) {
        switch ($column_name) {
            case 'source_type':
                $labels = [
                    'product_parent'   => '产品',
                    'standards_single' => '标准',
                    'cases_single'     => '案例',
                    'page_single'      => '页面',
                    'manual_correction' => '人工修正',
                ];
                $type = $item['source_type'] ?? '';
                return '<span style="background:#f0f6fc;border:1px solid #c5d9ed;border-radius:3px;padding:2px 6px;font-size:11px;">' . esc_html($labels[$type] ?? $type) . '</span>';
            case 'source_title':
                $title = $item['source_title'] ?? '—';
                $view_url = admin_url('admin.php?page=lisun-online-chat-knowledge&action=view&chunk_id=' . (int) $item['id']);
                return '<strong><a href="' . esc_url($view_url) . '">' . esc_html($title) . '</a></strong>';
            case 'model':
                return '<code style="background:#e8f0fe;padding:2px 6px;border-radius:3px;font-size:12px;">' .
                    esc_html(self::parse_model($item)) . '</code>';
            case 'category':
                return esc_html(self::parse_category($item));
            case 'content':
                $text = wp_strip_all_tags($item['content'] ?? '');
                // Show Summary line, fallback to first 100 chars
                if (preg_match('/^Summary:\s*(.+)$/m', $text, $m)) {
                    $summary = trim($m[1]);
                    return esc_html(mb_substr($summary, 0, 100) . (mb_strlen($summary) > 100 ? '...' : ''));
                }
                $text = preg_replace('/^##\s*.+?\n\n/s', '', $text);
                return esc_html(mb_substr(trim($text), 0, 100) . (mb_strlen($text) > 100 ? '...' : ''));
            case 'is_active':
                $active = (int) ($item['is_active'] ?? 1);
                return $active
                    ? '<span style="color:#22c55e;">● 已启用</span>'
                    : '<span style="color:#ef4444;">● 已停用</span>';
            default:
                return '';
        }
    }

    public function get_bulk_actions() {
        return ['delete' => '删除'];
    }

    protected function get_views() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $base = admin_url('admin.php?page=lisun-online-chat-knowledge');

        $active = $_GET['chunk_status'] ?? '';
        $model_filter = sanitize_text_field($_GET['model'] ?? '');
        $cat_filter = sanitize_text_field($_GET['cat'] ?? '');

        // Build WHERE for these counts (parent records only)
        $where = "WHERE source_type IN ('product_parent','standards_single','cases_single','page_single','manual_correction')";
        $all_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} {$where}");
        $active_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} {$where} AND is_active=1");
        $inactive_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} {$where} AND is_active=0");

        return [
            'all'      => '<a href="' . $base . '" class="' . ($active === '' ? 'current' : '') . '">全部 <span class="count">(' . $all_count . ')</span></a>',
            'active'   => '<a href="' . $base . '&chunk_status=active" class="' . ($active === 'active' ? 'current' : '') . '">已启用 <span class="count">(' . $active_count . ')</span></a>',
            'inactive' => '<a href="' . $base . '&chunk_status=inactive" class="' . ($active === 'inactive' ? 'current' : '') . '">已停用 <span class="count">(' . $inactive_count . ')</span></a>',
        ];
    }

    public function process_bulk_action() {
        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';
        $ids = array_map('intval', $_GET['id'] ?? []);

        if (empty($ids)) return;

        if ($this->current_action() === 'delete') {
            // Delete parent + all children
            foreach ($ids as $id) {
                $row = $wpdb->get_row($wpdb->prepare("SELECT source_url FROM {$table} WHERE id=%d", $id), ARRAY_A);
                if ($row && !empty($row['source_url'])) {
                    $wpdb->delete($table, ['source_url' => $row['source_url']], ['%s']);
                }
            }
            echo '<div class="notice notice-success"><p>已删除 ' . count($ids) . ' 条记录（含子字段）。</p></div>';
        }
    }

    public function prepare_items() {
        $this->process_bulk_action();

        global $wpdb;
        $table = $wpdb->prefix . 'lisun_knowledge_chunks';

        $per_page = 30;
        $page     = $this->get_pagenum();
        $search   = sanitize_text_field($_GET['s'] ?? '');
        $status   = sanitize_text_field($_GET['chunk_status'] ?? '');
        $model_filter = sanitize_text_field($_GET['model'] ?? '');
        $cat_filter = sanitize_text_field($_GET['cat'] ?? '');
        $type_filter = sanitize_text_field($_GET['type'] ?? '');

        // ── Only show parent/single records (no child chunks) ──
        if (!empty($type_filter)) {
            $where = ['source_type = %s'];
            $params = [$type_filter];
        } else {
            $where = ["source_type IN ('product_parent','standards_single','cases_single','page_single','manual_correction')"];
            $params = [];
        }

        if (!empty($search)) {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(source_title LIKE %s OR content LIKE %s)';
            $params[] = $like;
            $params[] = $like;
        }

        if ($status === 'active') {
            $where[] = 'is_active = 1';
        } elseif ($status === 'inactive') {
            $where[] = 'is_active = 0';
        }

        if (!empty($model_filter) || !empty($cat_filter)) {
            // Query WordPress posts matching the filters, then filter chunks by URL
            $wp_args = [
                'post_type'      => 'products',
                'post_status'    => 'publish',
                'posts_per_page' => -1,
                'fields'         => 'ids',
            ];
            if (!empty($model_filter)) {
                $wp_args['meta_key'] = 'product-no';
                $wp_args['meta_value'] = $model_filter;
                $wp_args['meta_compare'] = 'LIKE';
            }
            if (!empty($cat_filter)) {
                $wp_args['tax_query'] = [[
                    'taxonomy' => 'product',
                    'field'    => 'slug',
                    'terms'    => $cat_filter,
                ]];
            }
            $matching_ids = get_posts($wp_args);
            $matching_urls = [];
            foreach ($matching_ids as $pid) {
                $u = get_permalink($pid);
                if ($u) $matching_urls[] = $u;
            }
            if (!empty($matching_urls)) {
                $placeholders = implode(',', array_fill(0, count($matching_urls), '%s'));
                $where[] = "source_url IN ({$placeholders})";
                $params = array_merge($params, $matching_urls);
            } else {
                // No matches — return empty
                $where[] = '1=0';
            }
        }

        $where_sql = 'WHERE ' . implode(' AND ', $where);

        // ── Total count ──
        $total_sql = "SELECT COUNT(*) FROM {$table} {$where_sql}";
        $total = (int) $wpdb->get_var($wpdb->prepare($total_sql, $params));

        // ── Ordering ──
        $orderby = sanitize_text_field($_GET['orderby'] ?? 'source_title');
        $order   = sanitize_text_field($_GET['order'] ?? 'ASC');
        $allowed_orderby = ['id', 'source_title', 'source_type', 'last_updated'];
        if (!in_array($orderby, $allowed_orderby, true)) $orderby = 'source_title';
        if (!in_array($order, ['ASC', 'DESC'], true)) $order = 'ASC';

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
        $this->_column_headers = [$columns, $hidden, $sortable, 'source_title'];

        $this->set_pagination_args([
            'total_items' => $total,
            'per_page'    => $per_page,
            'total_pages' => ceil($total / $per_page),
        ]);
    }

    /**
     * Add model + category filters above the table.
     */
    protected function extra_tablenav($which) {
        if ($which !== 'top') return;

        $current_model = sanitize_text_field($_GET['model'] ?? '');
        $current_cat = sanitize_text_field($_GET['cat'] ?? '');
        $current_type = sanitize_text_field($_GET['type'] ?? '');

        // Get all product taxonomy terms for category filter
        $all_cats = get_terms(['taxonomy' => 'product', 'hide_empty' => true]);
        if (is_wp_error($all_cats)) $all_cats = [];

        $types = [
            ''                 => '全部类型',
            'product_parent'   => '产品',
            'standards_single' => '标准',
            'cases_single'     => '案例',
            'page_single'      => '页面',
        ];
        ?>
        <select name="type" style="float:left; margin-left:8px;">
            <?php foreach ($types as $val => $label): ?>
                <option value="<?php echo esc_attr($val); ?>" <?php selected($current_type, $val); ?>><?php echo esc_html($label); ?></option>
            <?php endforeach; ?>
        </select>
        <select name="cat" style="float:left; margin-left:8px;">
            <option value="">全部分类 (<?php echo count($all_cats); ?>)</option>
            <?php foreach ($all_cats as $cat): ?>
                <option value="<?php echo esc_attr($cat->slug); ?>" <?php selected($current_cat, $cat->slug); ?>><?php echo esc_html($cat->name) . ' (' . $cat->count . ')'; ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="model" value="<?php echo esc_attr($current_model); ?>" placeholder="型号..." style="float:left; margin-left:8px; width:120px;" />
        <input type="submit" class="button" value="筛选" style="float:left; margin-left:6px;" />
        <?php
    }
}
