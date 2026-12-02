<?php
/**
 * Standalone geo endpoint — bypasses WordPress caching entirely.
 * GET /wp-content/plugins/lisun-online-chat/geo.php
 */
header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('Access-Control-Allow-Origin: *');

// Resolve client IP
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    $forwarded = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
    $ip = trim($forwarded[0]);
}

// Try ipapi.co (no API key, free)
$cc = null;
if ($ip !== '127.0.0.1' && $ip !== '::1') {
    $ctx = stream_context_create(['http' => ['timeout' => 5]]);

    // Primary: ipapi.co
    $resp = @file_get_contents('https://ipapi.co/' . urlencode($ip) . '/json/', false, $ctx);
    if ($resp) {
        $data = json_decode($resp, true);
        if (is_array($data) && empty($data['error']) && !empty($data['country_code'])) {
            $cc = strtoupper(trim($data['country_code']));
        }
    }

    // Fallback: ipgeolocation.io (optional — key lives outside the repo)
    $geo_cfg_file = __DIR__ . '/data/geo-config.php';
    $geo_key = '';
    if (is_file($geo_cfg_file)) {
        $geo_cfg = include $geo_cfg_file;
        if (is_array($geo_cfg) && !empty($geo_cfg['ipgeolocation_key'])) {
            $geo_key = (string) $geo_cfg['ipgeolocation_key'];
        }
    }
    if ((!$cc || strlen($cc) !== 2) && $geo_key !== '') {
        $url = 'https://api.ipgeolocation.io/ipgeo?apiKey=' . urlencode($geo_key) . '&ip=' . urlencode($ip);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp) {
            $data = json_decode($resp, true);
            if (is_array($data) && empty($data['message']) && !empty($data['country_code2'])) {
                $cc = strtoupper(trim($data['country_code2']));
            }
        }
    }
}

echo json_encode(['country_code' => $cc ?: null]);
