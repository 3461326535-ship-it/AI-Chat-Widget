<?php
/**
 * 只读探测：当前配置的对话模型到底能不能"看见"图片。
 *
 * 为什么要单独测：代码里 DeepSeek provider 的 supports_vision() 是 false
 * （继承基类），但用户指出 v4.1 可能原生支持图片。谁是事实，只能实测。
 *
 * 用法：php tools/probe-vision.php --wp-load=... [--provider=deepseek|doubao]
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$wpLoad = ''; $only = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--wp-load=') === 0) $wpLoad = substr($arg, 10);
    elseif (strpos($arg, '--provider=') === 0) $only = substr($arg, 11);
}
if ($wpLoad === '' || !is_file($wpLoad)) { fwrite(STDERR, "need --wp-load=\n"); exit(2); }

if (!defined('WP_USE_THEMES')) define('WP_USE_THEMES', false);
require_once $wpLoad;

/**
 * 一张能"一眼看出内容"的测试图：用 GD 画一个红底蓝方块，
 * 同时生成 data URL，避免依赖外部网络。
 */
function make_test_image() {
    if (!function_exists('imagecreatetruecolor')) return null;
    $im = imagecreatetruecolor(120, 120);
    $red = imagecolorallocate($im, 220, 30, 30);
    $blue = imagecolorallocate($im, 30, 60, 220);
    imagefilledrectangle($im, 0, 0, 119, 119, $red);
    imagefilledrectangle($im, 40, 40, 80, 80, $blue);
    ob_start();
    imagepng($im);
    $png = ob_get_clean();
    imagedestroy($im);
    return ['png' => $png, 'b64' => base64_encode($png)];
}

/** 直接打 OpenAI 兼容接口，带 image_url */
function call_vision($endpoint, $apiKey, $model, $b64, $mime = 'image/png') {
    $body = json_encode([
        'model' => $model,
        'messages' => [[
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'What colors do you see in this image? Answer in 6 words or fewer.'],
                ['type' => 'image_url', 'image_url' => ['url' => "data:{$mime};base64,{$b64}"]],
            ],
        ]],
        'max_tokens' => 80,
    ]);

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
    ]);
    $raw = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    if (PHP_VERSION_ID < 80500) curl_close($ch);

    return ['http' => $code, 'raw' => $raw, 'err' => $err];
}

$img = make_test_image();
if (!$img) { fwrite(STDERR, "GD not available; cannot build test image\n"); exit(2); }
printf("test image: %d bytes PNG (red bg, blue square)\n\n", strlen($img['png']));

$targets = [
    'deepseek' => [
        'endpoint' => 'https://api.deepseek.com/chat/completions',
        'key_opt'  => 'lisun_online_deepseek_api_key',
        'model_opt'=> 'lisun_online_deepseek_model',
        'model_default' => 'deepseek-chat',
    ],
    'doubao' => [
        'endpoint' => 'https://ark.cn-beijing.volces.com/api/v3/chat/completions',
        'key_opt'  => 'lisun_online_doubao_api_key',
        'model_opt'=> 'lisun_online_doubao_model',
        'model_default' => '',
    ],
];

foreach ($targets as $name => $cfg) {
    if ($only !== '' && $only !== $name) continue;
    $key = (string) get_option($cfg['key_opt'], '');
    $model = (string) get_option($cfg['model_opt'], $cfg['model_default']);
    echo str_repeat('=', 70), "\n";
    echo "provider={$name}  model={$model}  key=" . ($key ? 'set(' . strlen($key) . ')' : 'MISSING') . "\n";
    if ($key === '') { echo "  skip: no key\n\n"; continue; }

    $r = call_vision($cfg['endpoint'], $key, $model, $img['b64']);
    echo "  HTTP {$r['http']}\n";
    if ($r['err']) echo "  curl error: {$r['err']}\n";
    $j = json_decode((string) $r['raw'], true);
    if (is_array($j)) {
        if (isset($j['choices'][0]['message']['content'])) {
            $c = $j['choices'][0]['message']['content'];
            if (is_array($c)) $c = json_encode($c, JSON_UNESCAPED_UNICODE);
            echo "  ANSWER: " . mb_substr((string) $c, 0, 200) . "\n";
        }
        if (isset($j['error'])) {
            echo "  ERROR: " . json_encode($j['error'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
    } else {
        echo "  RAW: " . mb_substr((string) $r['raw'], 0, 300) . "\n";
    }
    echo "\n";
}
