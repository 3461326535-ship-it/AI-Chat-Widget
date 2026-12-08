<?php
/**
 * 测试引导：真实扩展前置检查。
 *
 * 用例必须用真实 mbstring。按字节模拟 mb_* 会让"Unicode 正确"变成假通过，
 * 所以缺扩展直接 exit 2（不算通过）。
 *   php -d extension_dir=D:\ext -d extension=mbstring tests/run.php
 * run.php 会把同样的 -d 参数传给子进程。
 */
require_once __DIR__ . '/_reflect.php';

if (!extension_loaded('mbstring')) {
    fwrite(STDERR, "ERROR: regression tests require the real PHP mbstring extension; enable it in php.ini (no byte-based substitutes).\n");
    exit(2);
}
