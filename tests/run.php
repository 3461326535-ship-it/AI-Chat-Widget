#!/usr/bin/env php
<?php
/**
 * 回归测试入口
 *
 * 用法:
 *   php tests/run.php           跑全部用例
 *   php tests/run.php stage     只跑名称含 stage 的用例
 *
 * 约定：每个 tests/repro_*.php 都是一个独立用例，
 * 退出码 0 = 通过，非 0 = 失败/发现问题。
 */

$root  = dirname(__DIR__);
$filter = $argv[1] ?? '';

// 用例命名约定：
//   repro_*.php  已复现的缺陷（修复前失败、修复后应通过）
//   reg_*.php    回归保护（必须始终通过）
$files = array_merge(
    glob(__DIR__ . '/repro_*.php') ?: [],
    glob(__DIR__ . '/reg_*.php') ?: []
);
sort($files);
if ($filter !== '') {
    $files = array_values(array_filter($files, fn($f) => stripos(basename($f), $filter) !== false));
}

if (empty($files)) {
    fwrite(STDERR, "没有找到匹配的用例文件\n");
    exit(2);
}

$total = 0; $failed = 0; $failedNames = [];

echo str_repeat('=', 72), "\n";
echo "LISUN AI Chat — 回归测试\n";
echo "时间: ", date('Y-m-d H:i:s'), "  用例数: ", count($files), "\n";
echo str_repeat('=', 72), "\n\n";

foreach ($files as $file) {
    $name = basename($file, '.php');
    $total++;
    echo "▶ {$name}\n";
    echo str_repeat('-', 72), "\n";

    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    echo implode("\n", $output), "\n";

    if ($code !== 0) {
        $failed++;
        $failedNames[] = $name;
        echo "\n→ 结果: 失败 (exit={$code})\n";
    } else {
        echo "\n→ 结果: 通过\n";
    }
    echo "\n";
}

echo str_repeat('=', 72), "\n";
echo "汇总: {$total} 个用例，通过 ", ($total - $failed), "，失败 {$failed}\n";
if ($failed > 0) {
    echo "失败用例: ", implode(', ', $failedNames), "\n";
}
echo str_repeat('=', 72), "\n";

exit($failed > 0 ? 1 : 0);
