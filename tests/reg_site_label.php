<?php
/**
 * 站点识别：邮件标题里的 [LISUN WWW] / [LISUN RU] / [LISUN DE]
 *
 * 只测纯逻辑（detect_site_host + site_label），不需要 WordPress。
 */
require_once dirname(__DIR__) . '/includes/class-session.php';

$S = 'LISUN_Online_Chat_Session';
$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

echo "[1] host → 站点标签\n";
foreach ([
    'www.lisungroup.com'  => 'WWW',
    'lisungroup.com'      => 'WWW',
    'ru.lisungroup.com'   => 'RU',
    'de.lisungroup.com'   => 'DE',
    'es.lisungroup.com'   => 'ES',
    'demo1.lisungroup.com' => 'DEMO1',
    ''                    => 'UNKNOWN',
] as $host => $expect) {
    $got = $S::site_label($host);
    check($host === '' ? '(空 host)' : $host, $got === $expect, "得到 {$got}，期望 {$expect}");
}

echo "\n[2] detect_site_host 读 HTTP_HOST\n";
$_SERVER['HTTP_HOST'] = 'ru.lisungroup.com';
check('俄语站', $S::detect_site_host() === 'ru.lisungroup.com', $S::detect_site_host());

$_SERVER['HTTP_HOST'] = 'DE.lisungroup.com';
check('大小写归一', $S::detect_site_host() === 'de.lisungroup.com', $S::detect_site_host());

$_SERVER['HTTP_HOST'] = 'ru.lisungroup.com:8080';
check('去掉端口', $S::detect_site_host() === 'ru.lisungroup.com', $S::detect_site_host());

echo "\n[3] Host 头防护\n";
$_SERVER['HTTP_HOST'] = 'evil.com"><script>alert(1)</script>';
check('拒绝注入字符', $S::detect_site_host() === '', $S::detect_site_host());

$_SERVER['HTTP_HOST'] = '';
unset($_SERVER['SERVER_NAME']);
check('空 host 返回空串', $S::detect_site_host() === '');

$_SERVER['HTTP_HOST'] = str_repeat('a', 200) . '.com';
check('超长 host 拒绝', $S::detect_site_host() === '');

echo "\n[4] 端到端：标题拼装\n";
$_SERVER['HTTP_HOST'] = 'ru.lisungroup.com';
$host = $S::detect_site_host();
$label = $S::site_label($host);
$name = 'Jam qqq';
$date = '2026-12-14 14:33';
$subject = "[LISUN {$label}] Pre-sale - {$name} - {$date}";
check('俄语站标题', $subject === '[LISUN RU] Pre-sale - Jam qqq - 2026-12-14 14:33', $subject);

$_SERVER['HTTP_HOST'] = 'www.lisungroup.com';
$subject2 = '[LISUN ' . $S::site_label($S::detect_site_host()) . '] Pre-sale - ' . $name . ' - ' . $date;
check('英语站标题', $subject2 === '[LISUN WWW] Pre-sale - Jam qqq - 2026-12-14 14:33', $subject2);

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
