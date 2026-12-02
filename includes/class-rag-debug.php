<?php
/**
 * RAG Retrieval Debug / Test Page
 *
 * Lets admins type a query and see the top-k results the RAG engine would
 * retrieve — and the exact context it would build for the LLM — to help tune
 * top_k, keywords, and ranking.
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_RAG_Debug {

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'add_submenu'], 20);
        add_action('wp_ajax_lisun_test_rag', [__CLASS__, 'ajax_search']);
        add_action('wp_ajax_lisun_embed_progress', [__CLASS__, 'ajax_embed_progress']);
    }

    public static function add_submenu() {
        add_submenu_page(
            'lisun-online-chat-settings',
            '召回测试',
            '召回测试',
            'manage_options',
            'lisun-online-chat-rag-debug',
            [__CLASS__, 'render']
        );
    }

    public static function render() {
        $default_top_k = (int) get_option('lisun_online_search_top_k', 5);
        $nonce = wp_create_nonce('lisun_test_rag');
        ?>
        <div class="wrap">
            <h1>召回测试 <span style="font-size:13px;color:#646970;font-weight:400;">RAG Retrieval Debug</span></h1>
            <p style="max-width:760px;color:#646970;">
                输入任意查询，模拟客服消息实际触发的召回（知识库 chunks + 产品库 + 话术），
                返回 Top-K 结果与最终拼给 AI 的 context，方便你判断检索效果并调参。
                当前全局 Top-K 设置：<strong><?php echo $default_top_k; ?></strong>
            </p>

            <div style="display:flex;gap:16px;align-items:stretch;flex-wrap:wrap;margin:12px 0;">
                <div style="flex:1;min-width:340px;background:#fff;border:1px solid #ccd0d4;border-radius:6px;padding:16px 18px;">
                    <h2 style="margin:0 0 8px;font-size:14px;">召回查询</h2>
                    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                        <input type="text" id="lisun-rag-query" placeholder="输入查询，例如：我需要测试 LED 路灯的光通量" style="flex:1;min-width:260px;padding:8px 10px;font-size:14px;" />
                        <label style="font-size:13px;color:#50575e;">Top-K
                            <input type="number" id="lisun-rag-topk" value="<?php echo $default_top_k; ?>" min="1" max="50" style="width:64px;padding:6px 8px;font-size:14px;" />
                        </label>
                        <button type="button" id="lisun-rag-run" class="button button-primary">搜索</button>
                    </div>
                    <div id="lisun-rag-status" style="margin-top:10px;color:#646970;font-size:13px;display:none;">查询中…</div>
                </div>

                <?php $embed_rows = self::embed_progress(); if (!empty($embed_rows)): ?>
                <div style="flex:1;min-width:340px;background:#fff;border:1px solid #ccd0d4;border-radius:6px;padding:16px 18px;">
                    <h2 style="margin:0 0 8px;font-size:14px;">Embedding 进度
                        <span style="font-size:12px;color:#646970;font-weight:400;">后台每 2 分钟处理一批 · 本页每 30 秒自动刷新</span>
                    </h2>
                    <?php foreach ($embed_rows as $key => $e): ?>
                    <div class="lisun-embed-row" data-key="<?php echo esc_attr($key); ?>" style="margin:12px 0;">
                        <div style="display:flex;justify-content:space-between;align-items:baseline;font-size:13px;margin-bottom:4px;">
                            <strong><?php echo esc_html($e['label']); ?></strong>
                            <span class="lisun-embed-num" style="color:#646970;">加载中…</span>
                        </div>
                        <div style="background:#f0f0f1;border-radius:10px;height:14px;overflow:hidden;">
                            <div class="lisun-embed-bar" style="width:0%;height:100%;background:#2271b1;transition:width .5s;"></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <div id="lisun-rag-results"></div>
        </div>

        <style>
            .rag-result { background:#fff;border:1px solid #ccd0d4;border-radius:6px;padding:14px 16px;margin:10px 0; }
            .rag-result-head { display:flex;align-items:center;gap:10px;flex-wrap:wrap; }
            .rag-score { font-weight:700;font-size:13px;padding:2px 8px;border-radius:10px;color:#fff; }
            .rag-type { font-size:11px;padding:2px 8px;border-radius:4px;background:#f0f0f1;color:#50575e; }
            .rag-title { font-weight:600; }
            .rag-url { font-size:12px;color:#2271b1;margin-top:2px; }
            .rag-content { margin-top:8px;font-size:13px;line-height:1.5;color:#1d2327;background:#f9f9fb;border:1px solid #e5e5e9;border-radius:4px;padding:10px 12px;max-height:220px;overflow:auto;white-space:pre-wrap;word-wrap:break-word;overflow-wrap:break-word; }
        </style>

        <script>
        (function(){
            var btn = document.getElementById('lisun-rag-run');
            var q = document.getElementById('lisun-rag-query');
            var k = document.getElementById('lisun-rag-topk');
            var status = document.getElementById('lisun-rag-status');
            var out = document.getElementById('lisun-rag-results');
            var nonce = '<?php echo $nonce; ?>';

            function esc(s){ var d = document.createElement('div'); d.textContent = (s == null) ? '' : String(s); return d.innerHTML; }

            function scoreColor(v){
                if (v >= 0.7) return '#1a7f37';
                if (v >= 0.4) return '#bf8700';
                return '#8e8e93';
            }
            function typeLabel(t){
                var m = {
                    'sales_script':'话术',
                    'product':'产品',
                    'product_parent':'产品(父)',
                    'product_child':'产品(子)',
                    'products':'产品库',
                    'standards':'标准',
                    'cases':'案例',
                    'page':'页面',
                    'post':'文章',
                    'pdf':'PDF',
                    'video':'视频',
                    'manual_correction':'人工修正'
                };
                return m[t] || t || '其他';
            }

            function render(data){
                var html = '';
                var rs = data.results || [];
                html += '<h2>结果 <span style="color:#646970;font-size:13px;font-weight:400;">共 ' + rs.length + ' 条 / 请求 Top-K ' + data.top_k + ' / 知识库 ' + data.knowledge_count + ' 条</span></h2>';
                if (!rs.length) {
                    html += '<div style="color:#999;padding:16px 0;">没有召回任何结果。</div>';
                }
                rs.forEach(function(r, i){
                    var url = r.source_url || '';
                    html += '<div class="rag-result">'
                        + '<div class="rag-result-head">'
                        +   '<span style="color:#646970;font-size:13px;width:18px;">#' + (i + 1) + '</span>'
                        +   '<span class="rag-score" style="background:' + scoreColor(r.score) + ';">' + (r.score == null ? '-' : Number(r.score).toFixed(3)) + '</span>'
                        +   '<span class="rag-type">' + esc(typeLabel(r.source_type)) + '</span>'
                        +   '<span class="rag-title">' + esc(r.source_title) + '</span>'
                        + '</div>'
                        + (url ? '<div class="rag-url"><a href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(url) + '</a></div>' : '')
                        + '<div class="rag-content">' + esc(r.content) + '</div>'
                        + '</div>';
                });
                out.innerHTML = html;

                if (data.context) {
                    var d = document.createElement('details');
                    d.style.cssText = 'margin:16px 0;';
                    var s = document.createElement('summary');
                    s.textContent = '查看最终构建给 AI 的 context';
                    s.style.cssText = 'cursor:pointer;font-weight:600;';
                    var pre = document.createElement('pre');
                    pre.textContent = data.context;
                    pre.style.cssText = 'white-space:pre-wrap;word-wrap:break-word;overflow-wrap:break-word;background:#f9f9fb;border:1px solid #e5e5e9;border-radius:4px;padding:12px;max-height:400px;overflow:auto;font-size:12px;';
                    d.appendChild(s); d.appendChild(pre);
                    out.appendChild(d);
                }
            }

            function run(){
                var query = q.value.trim();
                if (!query) { status.textContent = '请输入查询内容。'; status.style.display = 'block'; return; }
                var topk = parseInt(k.value, 10) || 0;
                status.textContent = '查询中…'; status.style.display = 'block';
                var body = 'action=lisun_test_rag&_ajax_nonce=' + nonce + '&query=' + encodeURIComponent(query) + '&top_k=' + topk;
                fetch(ajaxurl, {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:body})
                    .then(function(r){ return r.json(); })
                    .then(function(res){
                        status.style.display = 'none';
                        if (res && res.success) render(res.data);
                        else out.innerHTML = '<div style="color:#d63638;">' + esc((res && res.data) || '查询失败') + '</div>';
                    })
                    .catch(function(e){ status.style.display = 'none'; out.innerHTML = '<div style="color:#d63638;">请求出错：' + esc(e.message) + '</div>'; });
            }

            btn.addEventListener('click', run);
            q.addEventListener('keydown', function(e){ if (e.key === 'Enter') run(); });
        })();

        (function(){
            var nonce = '<?php echo $nonce; ?>';
            function renderEmbeds(data){
                Object.keys(data || {}).forEach(function(key){
                    var e = data[key];
                    var row = document.querySelector('.lisun-embed-row[data-key="' + key + '"]');
                    if (!row) return;
                    var bar = row.querySelector('.lisun-embed-bar');
                    var num = row.querySelector('.lisun-embed-num');
                    var pct = (e.total > 0) ? Math.round(e.done / e.total * 100) : 0;
                    if (bar) bar.style.width = pct + '%';

                    var txt = '';
                    if (e.total === 0) {
                        txt = '暂无数据';
                    } else if (e.remaining === 0) {
                        txt = '✅ 完成 ' + e.done + '/' + e.total;
                    } else {
                        txt = e.done + '/' + e.total + ' · 剩 ' + e.remaining;
                        txt += e.scheduled ? ' · 运行中' : ' · ⚠️ cron 未调度';
                    }
                    if (e.last_run > 0) {
                        var secs = Math.floor(Date.now() / 1000 - e.last_run);
                        txt += (secs < 60) ? ' · 刚刚运行' : (secs < 3600) ? ' · ' + Math.floor(secs / 60) + ' 分钟前运行' : ' · ' + Math.floor(secs / 3600) + ' 小时前运行';
                    }
                    if (num) num.textContent = txt;
                });
            }
            function refreshEmbeds(){
                fetch(ajaxurl, {method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'action=lisun_embed_progress&_ajax_nonce=' + nonce})
                    .then(function(r){ return r.json(); })
                    .then(function(res){ if (res && res.success) renderEmbeds(res.data); })
                    .catch(function(){});
            }
            refreshEmbeds();
            setInterval(refreshEmbeds, 30000);
        })();
        </script>
        <?php
    }

    /**
     * Unified progress snapshot for the three embedding subsystems, normalized to
     * {label, total, done, remaining, ready, scheduled, last_run}.
     */
    private static function embed_progress() {
        $out = [];

        if (class_exists('LISUN_Online_Chat_Text_Embedding')) {
            $s = LISUN_Online_Chat_Text_Embedding::get_stats();
            $out['text'] = [
                'label'     => '文本 Embedding（知识库 chunks）',
                'total'     => (int) ($s['total'] ?? 0),
                'done'      => (int) ($s['embedded'] ?? 0),
                'remaining' => (int) ($s['remaining'] ?? 0),
                'ready'     => LISUN_Online_Chat_Text_Embedding::is_ready(),
                'scheduled' => (bool) wp_next_scheduled('lisun_text_embed_cron'),
                'last_run'  => (int) get_option('lisun_text_embed_last_run', 0),
            ];
        }

        if (class_exists('LISUN_Online_Chat_Product_Embedding')) {
            $s = LISUN_Online_Chat_Product_Embedding::get_stats();
            $out['product'] = [
                'label'     => '产品 Embedding（products.json）',
                'total'     => (int) ($s['total'] ?? 0),
                'done'      => (int) ($s['embedded'] ?? 0),
                'remaining' => (int) ($s['remaining'] ?? 0),
                'ready'     => LISUN_Online_Chat_Product_Embedding::is_ready(),
                'scheduled' => (bool) wp_next_scheduled('lisun_product_embed_cron'),
                'last_run'  => (int) get_option('lisun_product_embed_last_run', 0),
            ];
        }

        if (class_exists('LISUN_Online_Chat_Image_Embedding')) {
            $s = LISUN_Online_Chat_Image_Embedding::get_stats();
            $out['image'] = [
                'label'     => '图片 Embedding（产品图片描述）',
                'total'     => (int) ($s['total_products'] ?? 0),
                'done'      => (int) ($s['processed'] ?? 0),
                'remaining' => (int) ($s['remaining'] ?? 0),
                'ready'     => ((int) ($s['processed'] ?? 0) > 0),
                'scheduled' => (bool) wp_next_scheduled('lisun_image_embed_cron'),
                'last_run'  => (int) get_option('lisun_image_embed_last_run', 0),
            ];
        }

        return $out;
    }

    /**
     * AJAX: return the normalized embedding progress snapshot.
     */
    public static function ajax_embed_progress() {
        check_ajax_referer('lisun_test_rag');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');
        wp_send_json_success(self::embed_progress());
    }

    public static function ajax_search() {
        check_ajax_referer('lisun_test_rag');
        if (!current_user_can('manage_options')) wp_send_json_error('权限不足。');

        $query = isset($_POST['query']) ? sanitize_text_field(wp_unslash($_POST['query'])) : '';
        if ($query === '') wp_send_json_error('查询内容不能为空。');

        $top_k = isset($_POST['top_k']) ? (int) $_POST['top_k'] : 0;
        if ($top_k > 50) $top_k = 50;

        $results = LISUN_Online_Chat_RAG::search($query, $top_k);

        wp_send_json_success([
            'query'           => $query,
            'top_k'           => $top_k > 0 ? $top_k : (int) get_option('lisun_online_search_top_k', 5),
            'count'           => count($results),
            'results'         => $results,
            'context'         => LISUN_Online_Chat_RAG::build_context($results),
            'knowledge_count' => LISUN_Online_Chat_RAG::get_knowledge_count(),
        ]);
    }
}
