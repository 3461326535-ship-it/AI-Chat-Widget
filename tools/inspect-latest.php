<?php
// Inspect the most recently active leads + their recent messages (read-only).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
global $wpdb;
$p = $wpdb->prefix . 'lisun_profiles';
$s = $wpdb->prefix . 'lisun_sessions';
$m = $wpdb->prefix . 'lisun_messages';
$limit = (int) ($argv[1] ?? 12);
$rows = $wpdb->get_results($wpdb->prepare(
    "SELECT s.id, s.last_access, s.source, p.name, p.email, p.consultation_type, p.last_seen, p.lead_status,
            (SELECT COUNT(*) FROM {$m} m WHERE m.session_id = s.id) AS msg_count
     FROM {$s} s LEFT JOIN {$p} p ON p.session_id = s.id
     ORDER BY s.last_access DESC LIMIT %d", $limit), ARRAY_A);
foreach ($rows as $r) {
    echo str_repeat('=', 100) . "\n";
    echo "sid={$r['id']} | last_access={$r['last_access']} | type={$r['consultation_type']} | name={$r['name']} | email={$r['email']} | msgs={$r['msg_count']} | status={$r['lead_status']}\n";
    $msgs = $wpdb->get_results($wpdb->prepare(
        "SELECT id, role, content, sources, bubbles, created_at FROM {$m} WHERE session_id=%s ORDER BY id ASC", $r['id']), ARRAY_A);
    foreach ($msgs as $msg) {
        $content = str_replace(["\r", "\n"], ['', '\\n'], (string) $msg['content']);
        $sources = json_decode((string) $msg['sources'], true);
        $src_n = is_array($sources) ? count($sources) : 0;
        $bubbles = json_decode((string) ($msg['bubbles'] ?? ''), true);
        $bub_n = is_array($bubbles) ? count($bubbles) : 0;
        echo "  [{$msg['id']}] {$msg['created_at']} {$msg['role']} (src={$src_n}, bub={$bub_n}): " . mb_substr($content, 0, 700) . "\n";
        if ($bub_n > 1) {
            foreach ($bubbles as $b) {
                if (($b['type'] ?? 'text') === 'text') echo "        · " . mb_substr(str_replace(["\r", "\n"], ['', '\\n'], (string) ($b['content'] ?? '')), 0, 400) . "\n";
            }
        }
    }
}
