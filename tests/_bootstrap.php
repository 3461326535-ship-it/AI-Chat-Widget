<?php
/**
 * 测试引导：为本地环境补齐 mbstring / WP 依赖的最小替身。
 *
 * 本地 PHP 只有 json 扩展（无 mbstring / curl / openssl），而插件代码
 * 大量使用 mb_* —— 服务器上都有，本地测试需要替身才不会 Fatal。
 *
 * 用法：在每个用例文件顶部
 *   require_once __DIR__ . '/_bootstrap.php';
 */

if (!function_exists('mb_strlen')) {
    function mb_strlen($s, $enc = null) { return strlen((string) $s); }
}
if (!function_exists('mb_substr')) {
    function mb_substr($s, $start, $len = null, $enc = null) {
        return $len === null ? substr((string) $s, $start) : substr((string) $s, $start, $len);
    }
}
if (!function_exists('mb_strtolower')) {
    function mb_strtolower($s, $enc = null) { return strtolower((string) $s); }
}
if (!function_exists('mb_strtoupper')) {
    function mb_strtoupper($s, $enc = null) { return strtoupper((string) $s); }
}
if (!function_exists('mb_strpos')) {
    function mb_strpos($h, $n, $offset = 0, $enc = null) { return strpos((string) $h, (string) $n, $offset); }
}
if (!function_exists('mb_strrpos')) {
    function mb_strrpos($h, $n, $offset = 0, $enc = null) { return strrpos((string) $h, (string) $n); }
}
if (!function_exists('mb_str_split')) {
    function mb_str_split($s, $len = 1, $enc = null) { return str_split((string) $s, $len); }
}
if (!function_exists('mb_convert_encoding')) {
    function mb_convert_encoding($s, $to, $from = null) { return $s; }
}
if (!function_exists('mb_str_split')) {
    function mb_str_split($s, $len = 1) { return str_split((string) $s, $len); }
}
