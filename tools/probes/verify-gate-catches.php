<?php
/**
 * 验证 tests/reg_admin_init_cost.php 真能抓到"admin_init 上扫全站"的回归。
 *
 * 做法：临时把 get_stats() 改回旧形态（调 collect_product_images()），
 * 跑一次门槛，然后**无论如何都恢复原文件**（register_shutdown_function 兜底）。
 *
 * 注意：这个脚本会短暂把线上文件改成坏版本，只在 demo1 这类测试站用。
 */
$file   = '/www/wwwroot/demo1.lisungroup.com/wp-content/plugins/lisun-online-chat/includes/class-image-embedding.php';
$backup = '/tmp/ce-restore-' . getmypid() . '.php';
$gate   = '/tmp/reg_cost.php';

if (!is_file($file)) { fwrite(STDERR, "找不到插件文件\n"); exit(1); }
if (!is_file($gate)) { fwrite(STDERR, "找不到门槛脚本 {$gate}\n"); exit(1); }

copy($file, $backup);
if (!is_file($backup)) { fwrite(STDERR, "备份失败，放弃注入\n"); exit(1); }

// 无论如何都恢复
register_shutdown_function(function () use ($backup, $file) {
    if (is_file($backup)) {
        copy($backup, $file);
        @unlink($backup);
        echo "\n[兜底] 已恢复原文件\n";
    }
});

$src  = file_get_contents($file);
$good = 'return self::build_stats((int) $counts[\'rows\'], $counts);';
$bad  = 'return self::build_stats(count(self::collect_product_images()), $counts);';

if (strpos($src, $good) === false) {
    fwrite(STDERR, "没找到目标行，放弃注入\n");
    exit(1);
}
file_put_contents($file, str_replace($good, $bad, $src));
echo "已注入旧形态\n";
echo str_repeat('=', 70), "\n";

// 跑门槛（独立进程，需要 SAVEQUERIES）
$out = [];
$code = -1;
exec('php ' . escapeshellarg($gate) . ' 2>/dev/null', $out, $code);
echo implode("\n", $out), "\n";
echo str_repeat('=', 70), "\n";

$failed = ($code !== 0);
echo $failed
    ? "✅ 门槛抓到了回归（exit={$code}）\n"
    : "❌ 门槛没抓到 —— 说明这个用例是摆设，需要加强\n";

// 立刻恢复（不等 shutdown）
copy($backup, $file);
@unlink($backup);
echo "已恢复原文件（校验中…）\n";

$restored = file_get_contents($file);
echo (strpos($restored, $good) !== false && strpos($restored, $bad) === false)
    ? "✅ 恢复正确\n"
    : "❌ 恢复异常，请手工检查 {$file}\n";

exit($failed ? 0 : 1);
