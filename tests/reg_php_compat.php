<?php
/**
 * 回归：保持 PHP 8.0 兼容（CI 门禁用 8.0 跑，本地常是 8.2+ 所以无感）。
 *
 * 已经踩过的坑：
 *   · PHP ≤ 8.0 访问私有成员必须先 setAccessible(true)，否则抛
 *     "Trying to invoke private method ..."；8.1+ 又变成空操作，8.5 起
 *     还会报 Deprecated。统一走 tests/_reflect.php 的 lisun_method()/
 *     lisun_property()，本用例禁止用例里再直接 new ReflectionMethod/Property。
 *   · 只存在于 8.1/8.2 的函数在 8.0 上是 undefined function，运行时才炸。
 */
require_once __DIR__ . '/_bootstrap.php';

$root = dirname(__DIR__);
$fail = 0;
function check(string $label, bool $ok, string $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

/**
 * 8.1+ 才有的函数，8.0 调用会 fatal。
 *
 * 这份清单在真 PHP 8.0.30 上逐个用 function_exists() 核对过，只收 8.0 缺失的：
 *   MISSING  → array_is_list, fsync, fdatasync, memory_reset_peak_usage,
 *              enum_exists, sodium_crypto_stream_xchacha20, json_validate, mb_str_pad
 *   EXISTS   → mb_ord / mb_chr(7.2+), preg_last_error_msg / str_contains /
 *              str_starts_with / str_ends_with / get_debug_type / fdiv(8.0)
 * 别把 8.0 已有的加进来，否则守卫会误报。
 */
const PHP81_ONLY = [
    'array_is_list', 'fsync', 'fdatasync', 'memory_reset_peak_usage',
    'enum_exists', 'sodium_crypto_stream_xchacha20', 'json_validate', 'mb_str_pad',
];

echo str_repeat('=', 72), "\n";
echo "PHP 8.0 兼容性\n";
echo str_repeat('=', 72), "\n\n";

$files = [];
foreach (['*.php', 'includes/*.php', 'tools/*.php', 'tests/*.php', 'tests/integration/*.php'] as $pattern) {
    foreach (glob($root . '/' . $pattern) ?: [] as $f) $files[$f] = true;
}
$files = array_keys($files);
sort($files);

echo "[1] 反射调用必须走统一帮助函数\n";
$violations = [];
foreach ($files as $file) {
    $base = basename($file);
    if ($base === '_reflect.php') continue;      // 帮助函数自己就是唯一允许处
    $src = file_get_contents($file);
    if (preg_match('/new\s+Reflection(Method|Property)\s*\(/', $src, $m)) {
        $violations[] = $base . ' → ' . $m[0];
    }
}
check('没有用例直接 new ReflectionMethod/Property', $violations === [], implode(', ', $violations));

echo "\n[2] 帮助函数本身正确\n";
require_once __DIR__ . '/_reflect.php';

// 用本文件内的夹具，避免依赖插件的加载顺序。
if (!class_exists('Lisun_Reflect_Fixture')) {
    class Lisun_Reflect_Fixture {
        private static $secret = 'ok';
        private static function hidden(string $suffix): string { return self::$secret . $suffix; }
    }
}

check('lisun_method 已定义', function_exists('lisun_method'));
check('lisun_property 已定义', function_exists('lisun_property'));
$m = lisun_method('Lisun_Reflect_Fixture', 'hidden');
check('能取到私有方法', $m instanceof ReflectionMethod, $m->getName());
check('能调用私有方法', $m->invoke(null, '!') === 'ok!');
$p = lisun_property('Lisun_Reflect_Fixture', 'secret');
check('能读私有静态属性', $p->getValue() === 'ok');

echo "\n[3] 不得使用 8.1+ 才有的函数\n";
$hits = [];
foreach ($files as $file) {
    $src = file_get_contents($file);
    foreach (PHP81_ONLY as $fn) {
        if (preg_match('/(?<![\w>$:])' . preg_quote($fn, '/') . '\s*\(/', $src)) {
            $hits[] = basename($file) . " → {$fn}()";
        }
    }
}
check('没有 8.1+ 专用函数调用', $hits === [], implode(', ', array_slice($hits, 0, 5)));

echo "\n[4] 运行时版本\n";
check('当前 PHP ≥ 8.0', PHP_VERSION_ID >= 80000, PHP_VERSION);

echo "\n" . str_repeat('-', 72) . "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail === 0 ? 0 : 1);
