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

/**
 * Child processes do not inherit `-d` flags from this runner, so a machine
 * where extensions are loaded per-invocation (e.g. `php -d extension=mbstring
 * tests/run.php`) would run every case without mbstring. Reproduce the parent
 * runtime for the children instead of silently degrading to byte-based stubs.
 *
 * Extensions are probed through a temporary script file: passing PHP code via
 * `-r` breaks on Windows cmd quoting, which silently produced an empty flag set.
 */
function lisun_child_php_args(): string {
    static $args = null;
    if ($args !== null) return $args;
    $args = '';

    $required = ['mbstring', 'mysqli'];

    // tempnam() returns false when the temp dir is missing or unwritable, and
    // raises a notice when it has to fall back to the system temp dir (seen on
    // PHP 8.0 with E_ALL). Silence the notice; still guard the false return.
    $probe_file = @tempnam(sys_get_temp_dir(), 'lisun_ext_');
    if ($probe_file === false || $probe_file === '') {
        $probe_file = __DIR__ . DIRECTORY_SEPARATOR . '.ext_probe_' . getmypid() . '.php';
    }
    $probe_src = '<?php echo implode(",", array_map("strtolower", get_loaded_extensions()));';
    if (@file_put_contents($probe_file, $probe_src) === false) {
        // Cannot write a probe file: run the cases without extra flags rather
        // than crashing the whole suite. Each case still fails loudly on its own
        // if a required extension is genuinely missing.
        return $args;
    }

    // Probe the child as it would run with no flags: the parent may have loaded
    // extensions through -d, which children never inherit.
    $output = [];
    $code = -1;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe_file) . ' 2>&1', $output, $code);
    if ($code !== 0) {
        @unlink($probe_file);
        return $args;
    }
    $child_exts = explode(',', trim(implode('', $output)));
    $missing    = array_values(array_diff($required, $child_exts));
    if (empty($missing)) {
        @unlink($probe_file);
        return $args;
    }

    $ext_dir = ini_get('extension_dir');
    $candidate = '';
    if ($ext_dir !== '' && is_dir($ext_dir)) {
        $candidate .= ' -d ' . escapeshellarg('extension_dir=' . $ext_dir);
    }
    foreach ($missing as $ext) {
        $candidate .= ' -d ' . escapeshellarg('extension=' . $ext);
    }

    $output = [];
    $code = 1;
    exec(escapeshellarg(PHP_BINARY) . $candidate . ' ' . escapeshellarg($probe_file) . ' 2>&1', $output, $code);
    $present = explode(',', trim(implode('', $output)));
    @unlink($probe_file);

    if ($code === 0 && count(array_intersect($required, $present)) === count($required)) {
        $args = $candidate;
    }
    return $args;
}

$child_php_args = lisun_child_php_args();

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

    $cmd = escapeshellarg(PHP_BINARY) . $child_php_args . ' ' . escapeshellarg($file) . ' 2>&1';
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
