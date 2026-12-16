<?php
// Embed manual chunks (Doubao multimodal text embedding, 2048 dim) for semantic
// after-sales retrieval. Resumable: only rows with embedding_bin IS NULL are done.
// Usage: php tools/embed-manual-chunks.php [--limit=N] [--batch=8] [stats]
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';

$limit = 0;
$batch = 8;
foreach ($argv as $a) {
    if (preg_match('/^--limit=(\d+)$/', $a, $m)) $limit = (int) $m[1];
    if (preg_match('/^--batch=(\d+)$/', $a, $m)) $batch = max(1, (int) $m[1]);
}
global $wpdb;
$t = LISUN_Online_Chat_Manual_Index::table();
LISUN_Online_Chat_Manual_Index::ensure_embedding_columns();
if (in_array('stats', $argv, true)) {
    echo json_encode(LISUN_Online_Chat_Manual_Index::embedding_stats()) . "\n";
    exit(0);
}

$provider = new LISUN_Online_Chat_Doubao_Provider();
if (!$provider->has_credentials()) { fwrite(STDERR, "No Doubao credentials\n"); exit(1); }
$key = $provider->get_api_key();
$model = get_option('lisun_online_text_embedding_model', LISUN_Online_Chat_Text_Embedding::TEXT_EMBEDDING_MODEL);
$endpoint = LISUN_Online_Chat_Text_Embedding::TEXT_EMBEDDING_ENDPOINT;

$sql = "SELECT id, content FROM {$t} WHERE embedding_bin IS NULL ORDER BY id" . ($limit > 0 ? " LIMIT {$limit}" : '');
$rows = $wpdb->get_results($sql, ARRAY_A);
$total = count((array) $rows);
echo "queue={$total} batch={$batch} at " . date('H:i:s') . "\n";
flush();
$t0 = microtime(true);
$done = 0; $failed = 0;
$pending = $rows;
for ($attempt = 0; $attempt < 3 && $pending; $attempt++) {
    if ($attempt > 0) sleep(2);
    $next = [];
    foreach (array_chunk($pending, $batch) as $chunk) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($chunk as $r) {
            $body = json_encode([
                'model' => $model,
                'input' => [['type' => 'text', 'text' => (string) $r['content']]],
                'encoding_format' => 'float',
            ]);
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 90,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[spl_object_id($ch)] = ['ch' => $ch, 'row' => $r];
        }
        do {
            $st = curl_multi_exec($mh, $active);
            if ($active) curl_multi_select($mh, 1.0);
        } while ($active && $st === CURLM_OK);
        foreach ($handles as $h) {
            $ch = $h['ch']; $r = $h['row'];
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $out = curl_multi_getcontent($ch);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $data = json_decode((string) $out, true);
            $vec = $data['data']['embedding'] ?? ($data['data'][0]['embedding'] ?? null);
            if ($code === 200 && is_array($vec) && count($vec) === 2048) {
                $bin = LISUN_Online_Chat_Vector_Codec::encode($vec);
                if ($bin !== '') {
                    $wpdb->update($t, ['embedding_bin' => $bin], ['id' => (int) $r['id']], ['%s'], ['%d']);
                    $done++;
                    continue;
                }
            }
            $next[] = $r;
            echo "fail id={$r['id']} http={$code} " . substr(str_replace("\n", ' ', (string) $out), 0, 200) . "\n";
        }
        curl_multi_close($mh);
        if ((int) round(microtime(true) - $t0) % 15 < 2) {
            echo "progress done={$done} attempted=" . min($total, $done + count($next)) . " elapsed=" . round(microtime(true) - $t0) . "s\n";
            flush();
        }
    }
    $pending = $next;
}
$failed = count($pending);
echo "finished done={$done} failed={$failed} elapsed=" . round(microtime(true) - $t0) . "s " . date('H:i:s') . "\n";
echo json_encode(LISUN_Online_Chat_Manual_Index::embedding_stats()) . "\n";
exit($failed === 0 ? 0 : 2);
