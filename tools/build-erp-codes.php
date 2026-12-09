<?php
/**
 * 生成 data/erp-codes.json：ERP 里真实存在的型号代码白名单。
 *
 * 为什么需要它
 *   线上"型号门禁"把"不在 data/products.json 里"当成"AI 编造"，于是把
 *   ESD61000-2C / LSP-3KVAS / EMI-9KC 这类真实存在的细分型号改写成
 *   "suitable model"。业务规则是"细分型号不上官网，只在 ERP 里"，所以
 *   识别真实 ERP 代码和编造型号必须分开处理。
 *
 * 数据来源
 *   1. ERP 导出文件（--erp=...）的 code 列。只取代码，不复制任何产品文本。
 *   2. 业务确认清单：2026-12-09 用 88 封真实客户邮件复跑时，人工确认属于
 *      LISUN ERP、但导出快照里缺失的细分型号。之所以要单独列，是因为磁盘上
 *      那份 all_products_1816_*.json 导出并不完整：1900 行其实是同一页 100 个
 *      产品的 19 次重复，其余型号没有落到文件里。
 *
 * 用法
 *   php tools/build-erp-codes.php --erp=D:\path\all_products_1816_2026-06-26.json
 *   php tools/build-erp-codes.php --erp=... --out=data/erp-codes.json
 *
 * 输出：一个纯字符串数组，按字母序排列；引擎在 data/erp-codes.json 缺失时
 * 退回"只信官网目录"的严格行为，不会因此放行编造型号。
 *
 * @package LISUN_Online_Chat
 */

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

$opts = [
    'erp' => '',
    'out' => dirname(__DIR__) . '/data/erp-codes.json',
];
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--erp=') === 0)      $opts['erp'] = substr($arg, 6);
    elseif (strpos($arg, '--out=') === 0)  $opts['out'] = substr($arg, 6);
    elseif ($arg === '--help')             { echo "see file header\n"; exit(0); }
    else { fwrite(STDERR, "Unknown argument: {$arg}\n"); exit(2); }
}
if ($opts['erp'] === '' || !is_file($opts['erp'])) {
    fwrite(STDERR, "--erp=/path/to/all_products_*.json is required\n");
    exit(2);
}

/**
 * 业务确认的 ERP 细分型号（2026-12-09 邮件复跑清单）。
 *
 * 这 15 个代码在 data/products.json 里都不是独立 SKU（官网只收主型号），
 * 但业务确认它们在 ERP 中真实存在，因此绝不能被门禁改写。
 */
const BUSINESS_CONFIRMED = [
    'ESD61000-2C', 'LSP-3KVAS', 'LSG-1800B', 'LSG-1800A', 'LSG-1700B',
    'LSG-1800BCCD', 'LMS-7000VIS-NIR', 'LMS-7000UV-VIS-NIR', 'EMI-9KC',
    'RSB-WC1', 'RSB-WC2', 'LS-DDT2-AB', 'OSP3202E', 'SUG255PX-20KV', 'T440V100A',
];

/**
 * 业务报告过的编造型号：绝不能因为本文件而变成"真实型号"。
 */
const MUST_NOT_CONTAIN = ['LSG-5060', 'ZRS-3HN', 'D-UV-2', 'XD-80X', 'LSG-6800'];

$raw = json_decode((string) file_get_contents($opts['erp']), true);
if (!is_array($raw) || !isset($raw['root']) || !is_array($raw['root'])) {
    fwrite(STDERR, "ERP export has no top-level \"root\" array\n");
    exit(1);
}

// ERP 导出是"每行 = 产品 + 若干列描述符"的结构，code 列和 chk 列第 3 项都带代码。
$erp_codes = [];
foreach ($raw['root'] as $row) {
    if (!is_array($row)) continue;
    foreach ($row as $col) {
        if (!is_array($col)) continue;
        $name = (string) ($col['columnName'] ?? '');
        $values = $col['columnValues'] ?? [];
        if (!is_array($values)) continue;
        if ($name === 'code') {
            $code = trim((string) ($values[0] ?? ''));
        } elseif ($name === 'chk') {
            $code = trim((string) ($values[2] ?? ''));
        } else {
            continue;
        }
        if ($code !== '') $erp_codes[$code] = true;
    }
}

$codes = array_keys($erp_codes);
$from_erp = count($codes);
foreach (BUSINESS_CONFIRMED as $code) {
    $codes[] = $code;
}

// 大小写不敏感去重，保留第一次出现的拼写（ERP 拼写优先）。
$unique = [];
foreach ($codes as $code) {
    $key = strtoupper($code);
    if (!isset($unique[$key])) $unique[$key] = $code;
}
$codes = array_values($unique);

$bytes = 0;
foreach ($codes as $code) $bytes += strlen($code);
printf("ERP 导出唯一代码: %d\n业务确认补充: %d\n合并后: %d（代码字符数 %d）\n",
    $from_erp, count(BUSINESS_CONFIRMED), count($codes), $bytes);

// 安全断言：编造型号不能被写进白名单。
$lower = array_map('strtoupper', $codes);
foreach (MUST_NOT_CONTAIN as $fake) {
    if (in_array(strtoupper($fake), $lower, true)) {
        fwrite(STDERR, "REFUSING: fabricated code {$fake} would be whitelisted\n");
        exit(1);
    }
}

sort($codes, SORT_STRING | SORT_FLAG_CASE);
$json = json_encode(array_values($codes), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
if (@file_put_contents($opts['out'], $json) === false) {
    fwrite(STDERR, "Cannot write {$opts['out']}\n");
    exit(1);
}
printf("已写入 %s（%d 字节）\n", $opts['out'], strlen($json));
exit(0);
