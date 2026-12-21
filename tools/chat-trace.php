#!/usr/bin/env php
<?php
// Read recent chat traces. Run on the WordPress host:
//   php tools/chat-trace.php --limit=10
//   php tools/chat-trace.php --limit=1 --json
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$args = getopt('', ['limit::', 'date::', 'json']);
$limit = max(1, (int) ($args['limit'] ?? 10));
$date = $args['date'] ?? null;
$root = getenv('LISUN_WP_ROOT') ?: '/www/wwwroot/demo1.lisungroup.com';
if (!is_file($root . '/wp-load.php')) { fwrite(STDERR, "wp-load.php not found under {$root}\n"); exit(2); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once $root . '/wp-load.php';
$records = class_exists('LISUN_Chat_Trace') ? LISUN_Chat_Trace::recent($limit, $date) : [];
if (isset($args['json'])) { echo json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"; exit(0); }
foreach ($records as $r) {
    $tools = [];
    $guards = 0; $timing = 0;
    foreach (($r['events'] ?? []) as $e) {
        if (($e['type'] ?? '') === 'tool_call') $tools[] = ($e['flow'] ?? '') . ':' . ($e['name'] ?? '');
        if (($e['type'] ?? '') === 'guard' && !empty($e['rejected'])) $guards++;
        if (($e['type'] ?? '') === 'timing') $timing++;
    }
    printf("%s %s %s/%s %dms source=%s tools=%s guards=%d timings=%d\n",
        substr((string) ($r['turn_id'] ?? ''), 0, 8),
        (string) ($r['started_at'] ?? ''),
        (string) ($r['entry'] ?? ''),
        (string) ($r['context']['consult_type'] ?? '?'),
        (int) ($r['duration_ms'] ?? 0),
        (string) ($r['outcome']['source'] ?? $r['outcome']['status'] ?? '?'),
        $tools ? implode(',', $tools) : '-',
        $guards, $timing);
}
