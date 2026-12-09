<?php
/**
 * 补齐知识库缺失的向量（显式 CLI，不要通过 Web 请求触发）。
 *
 * 为什么需要：知识库 chunk 的向量由后台 cron 分批生成，而 cron 只在
 * `admin_init` 时才会被排期。一个只接访客、没人登录后台的站点，爬虫写入的
 * 新 chunk 就一直不会有向量，语义检索静默退化成关键词匹配。
 * 实测 web1：1749 条 product_parent 没有向量，爬虫 2026-12-06 跑过，
 * embedding cron 从未被排期。
 *
 * 用法：
 *   php tools/embed-backfill.php --wp-load=/www/wwwroot/site/wp-load.php --stats
 *   php tools/embed-backfill.php --wp-load=/www/wwwroot/site/wp-load.php --run --batch=20
 *   php tools/embed-backfill.php --wp-load=/www/wwwroot/site/wp-load.php --run --max=200
 *
 * 退出码：0 完成 / 1 出错或没有进展 / 2 参数不合法。
 *
 * @package LISUN_Online_Chat
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$args = array_slice($argv ?? [], 1);
$wpLoad = null;
$doRun = false;
$doStats = false;
$batch = 20;
$max = 0; // 0 = 跑到没有待处理为止

foreach ($args as $arg) {
    if (strpos($arg, '--wp-load=') === 0) {
        $wpLoad = substr($arg, 10);
    } elseif (strpos($arg, '--batch=') === 0) {
        $batch = max(1, min(200, (int) substr($arg, 8)));
    } elseif (strpos($arg, '--max=') === 0) {
        $max = max(0, (int) substr($arg, 6));
    } elseif ($arg === '--run') {
        $doRun = true;
    } elseif ($arg === '--stats') {
        $doStats = true;
    } else {
        fwrite(STDERR, "Unknown argument: {$arg}\n");
        exit(2);
    }
}

if (!$doRun && !$doStats) $doStats = true;

if (!defined('ABSPATH')) {
    if (!$wpLoad || !is_file($wpLoad)) {
        fwrite(STDERR, "Specify --wp-load=/absolute/path/to/wp-load.php\n");
        exit(2);
    }
    require_once $wpLoad;
}

$class = 'LISUN_Online_Chat_Text_Embedding';
if (!class_exists($class)) {
    fwrite(STDERR, "Text embedding class not loaded; is the plugin active?\n");
    exit(2);
}

try {
    $stats = $class::get_stats();
    printf("knowledge chunks: total=%d embedded=%d pending=%d\n",
        $stats['total'], $stats['total'] - $stats['remaining'], $stats['remaining']);

    if ($doStats) exit(0);

    if ($stats['remaining'] <= 0) {
        echo "Nothing pending.\n";
        exit(0);
    }

    $processedTotal = 0;
    $errorTotal = 0;
    for ($round = 1; ; $round++) {
        $r = $class::process_batch($batch);
        $processedTotal += $r['processed'];
        $errorTotal     += $r['errors'];
        printf("round=%-3d processed=%-3d errors=%-3d remaining=%d\n",
            $round, $r['processed'], $r['errors'], $r['remaining']);

        if ($r['done']) break;
        if ($r['processed'] === 0) {
            throw new RuntimeException(
                'no progress; pending rows are failing to embed (check API key/quota; '
                . 'errors=' . $errorTotal . ')'
            );
        }
        if ($max > 0 && $processedTotal >= $max) {
            echo "Reached --max={$max}; rerun to continue.\n";
            break;
        }
    }

    $after = $class::get_stats();
    printf("done: embedded %d this run, %d errors, pending now %d\n",
        $processedTotal, $errorTotal, $after['remaining']);
    exit($after['remaining'] > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
