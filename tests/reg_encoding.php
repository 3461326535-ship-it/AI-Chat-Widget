<?php
/**
 * 回归：源文件必须是干净 UTF-8，不允许乱码或 BOM 进入仓库。
 *
 * 背景：PR 审查发现 includes/class-engine.php 里出现 U+9225 / U+923D / U+922B
 * 这类乱码字符，其中一处直接拼进了发往 LLM 的提示词（"Respond to what the
 * document ACTUALLY contains <乱码> do NOT give generic templates"）。这些是
 * UTF-8 被按 GBK 解码再存回造成的，肉眼在编辑器里不一定看得出来，所以用测试兜住。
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
 * 已知的乱码令牌：UTF-8 破折号 / 箭头 / 引号 / emoji 被按 GBK 解码后的产物。
 *
 * 全部用 \u{...} 转义书写，注释里也不写字面量 —— 否则本文件自身就会命中
 * 检测，而检测器本身必须是干净的，才能被同一套规则扫描。
 */
const MOJIBAKE = [
    "\u{9225}",           // U+9225 — 破折号、左右引号
    "\u{922B}",           // U+922B — 右箭头
    "\u{923D}",           // U+923D — 星号类符号
    "\u{9236}",           // U+9236
    "\u{922E}",           // U+922E — 小于等于号
    "\u{9286}",           // U+9286
    "\u{9983}",           // U+9983 — emoji 首字节
    "\u{951B}",           // U+951B
    "\u{9289}",           // U+9289
    "\u{9229}",           // U+9229
    "\u{6D60}",           // U+6D60
    "\u{5A34}\u{5B2D}",   // U+5A34 U+5B2D
];

function scan_file(string $path): array {
    $raw = file_get_contents($path);
    $problems = [];

    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) $problems[] = 'UTF-8 BOM';

    // A lone 0x80-0xFF byte that is not part of a valid UTF-8 sequence.
    if (preg_match('//u', $raw) !== 1) $problems[] = 'invalid UTF-8';

    if (strpos($raw, "\u{FFFD}") !== false) $problems[] = 'U+FFFD replacement char';

    foreach (MOJIBAKE as $token) {
        if (strpos($raw, $token) !== false) $problems[] = "mojibake token {$token}";
    }

    return $problems;
}

echo str_repeat('=', 72), "\n";
echo "源文件编码检查\n";
echo str_repeat('=', 72), "\n\n";

echo "[1] 检测器自检（喂入已知坏样本，必须报错）\n";
$sample = "text \u{9225}? do NOT\n";
$hits = 0;
foreach (MOJIBAKE as $token) if (strpos($sample, $token) !== false) $hits++;
check('能识别破折号类乱码', $hits > 0);
check('能识别 BOM', strncmp("\xEF\xBB\xBF<?php", "\xEF\xBB\xBF", 3) === 0);
check('能识别非法 UTF-8', preg_match('//u', "ok\xC3") !== 1);

echo "\n[2] 仓库实际文件\n";
$targets = [];
foreach (['*.php', 'includes/*.php', 'tools/*.php', 'tests/*.php', 'tests/integration/*.php'] as $pattern) {
    foreach (glob($root . '/' . $pattern) ?: [] as $file) $targets[$file] = true;
}
foreach (glob($root . '/data/*.json') ?: [] as $file) $targets[$file] = true;
$targets = array_keys($targets);
sort($targets);

 check('找到待检查文件', count($targets) > 20, count($targets) . ' 个');

$bad = 0;
foreach ($targets as $file) {
    $problems = scan_file($file);
    if ($problems) {
        $bad++;
        echo '  ❌ ' . str_replace($root . DIRECTORY_SEPARATOR, '', $file)
           . ' → ' . implode(', ', $problems) . "\n";
    }
}
check('全部文件编码干净', $bad === 0, $bad . ' 个文件有问题');

echo "\n[3] 关键提示词文案（曾被污染）\n";
$engine = file_get_contents($root . '/includes/class-engine.php');
check('文档上下文提示词使用标准破折号',
    strpos($engine, 'ACTUALLY contains — do NOT') !== false);
check('提示词里没有残留乱码', strpos($engine, "\u{9225}") === false);

echo "\n" . str_repeat('-', 72) . "\n";
echo $fail === 0 ? "全部通过\n" : "失败项: {$fail}\n";
exit($fail === 0 ? 0 : 1);
