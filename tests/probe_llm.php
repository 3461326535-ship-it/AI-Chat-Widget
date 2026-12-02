<?php
/**
 * 测试模型/Embedding 可用性
 * 用法: php tests/probe_llm.php
 *
 * 读取 data/config-bridge.json 里的 key，直接调用 API。
 */

$root = dirname(__DIR__);
$cfgFile = $root . '/data/config-bridge.json';
if (!is_file($cfgFile)) {
    fwrite(STDERR, "缺少 $cfgFile\n");
    exit(2);
}
$cfg = json_decode(file_get_contents($cfgFile), true);

echo str_repeat('=', 70), "\n";
echo "模型可用性测试\n";
echo str_repeat('=', 70), "\n\n";

// ── 1. DeepSeek 对话接口 ──
$dk = $cfg['deepseek']['api_key'] ?? '';
echo "[1] DeepSeek chat\n";
if (empty($dk)) {
    echo "  ❌ 未配置 key\n";
} else {
    echo "  key: " . substr($dk, 0, 10) . "...\n";
    $payload = json_encode([
        'model' => 'deepseek-chat',
        'messages' => [['role' => 'user', 'content' => 'Reply with exactly: OK']],
        'max_tokens' => 10,
    ]);

    $ch = curl_init('https://api.deepseek.com/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $dk,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    echo "  HTTP {$code}\n";
    if ($code === 200) {
        $j = json_decode($resp, true);
        $text = $j['choices'][0]['message']['content'] ?? '(无内容)';
        echo "  ✅ 可用，回复: " . trim($text) . "\n";
        if (isset($j['usage'])) {
            echo "  tokens: prompt={$j['usage']['prompt_tokens']} completion={$j['usage']['completion_tokens']}\n";
        }
    } else {
        echo "  ❌ 失败: " . substr($resp, 0, 200) . "\n";
    }
}

echo "\n[2] DeepSeek 结构化输出能力（判断 EUT 用）\n";
if (!empty($dk)) {
    $prompt = <<<'TXT'
你是一个产品识别助手。用户消息如下：
"Need a temperature humidity test chamber for electronic components"

请判断客户想买的是什么产品类别。只输出 JSON，不要解释：
{"product_line": "...", "confidence": 0.0-1.0, "is_test_equipment": true/false}
TXT;

    $payload = json_encode([
        'model' => 'deepseek-chat',
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'max_tokens' => 120,
        'temperature' => 0,
    ]);

    $ch = curl_init('https://api.deepseek.com/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $dk,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code === 200) {
        $j = json_decode($resp, true);
        $text = trim($j['choices'][0]['message']['content'] ?? '');
        echo "  回复: {$text}\n";
        $parsed = json_decode(preg_replace('/```json|```/', '', $text), true);
        echo $parsed ? "  ✅ JSON 可解析\n" : "  ⚠️ 非纯 JSON，需容错解析\n";
    } else {
        echo "  ❌ HTTP {$code}: " . substr($resp, 0, 150) . "\n";
    }
}

// ── 3. 火山引擎 Embedding ──
echo "\n[3] 火山引擎 Embedding（豆包）\n";
$doubao = $cfg['providers']['doubao']['api_key'] ?? '';
if (empty($doubao)) {
    echo "  ⚠️ 未配置 key（config-bridge.json 中 providers.doubao.api_key 为空）\n";
    echo "  说明：原包配置只填了 deepseek，豆包/Embedding 从未配置过\n";
} else {
    echo "  key: " . substr($doubao, 0, 10) . "...\n";
}

echo "\n" . str_repeat('=', 70), "\n";
