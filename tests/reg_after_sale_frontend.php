<?php
/**
 * 售后前端门槛已移除（2026-12-15）
 *
 * 以前 lisun-chat.js 在 after_sale 时用 React state（Oe）在本地拦 PI，
 * 刷新页面后 state 丢了 → 已经验证过的客户还会被 canned 文案重复问 PI。
 * 现在前端不再拦，一切由后端 class-after-sale.php 的硬门槛决定。
 */
$root = dirname(__DIR__);
$js = file_get_contents($root . '/assets/js/lisun-chat.js');
$fail = 0;
function check($label, $ok, $detail = '') {
    global $fail;
    if (!$ok) $fail++;
    printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : '');
}

echo "[1] frontend after_sale gate removed\n";
check('no `after_sale\"&&!Oe` gate condition', strpos($js, 'after_sale"&&!Oe') === false);
check('canned "To proceed with after-sales support" branch is dead', strpos($js, 'L==="after_sale"&&!Oe') === false);
check('script is still there (length)', strlen($js) > 100000, strlen($js) . ' bytes');

echo "\n[2] API messages[] consumed, typed rendering\n";
check('frontend reads ie.messages', strpos($js, 'Array.isArray(ie.messages)') !== false);
check('falls back to xm(response)', strpos($js, 'Array.isArray(ie.messages)&&ie.messages.length?ie.messages:xm(ie.response)') !== false);
check('bubbles carry a mtype', strpos($js, 'mtype:') !== false);
check('/lead submit sends consultType (else after-sale greeting never triggers)', strpos($js, 'consultType:L,phone:_e') !== false);
check('status is rendered as a normal bubble (no special status style)', strpos($js, 'c.mtype==="status"') === false && strpos($js, 'className:"msg-bubble-agent px-3.5 py-2.5"') !== false);

echo "\n[3] cache-busting version for the chat script\n";
$embed = file_get_contents($root . '/includes/class-embed.php');
    check('chat script version has .29 suffix', preg_match("/wp_enqueue_script\('lisun-online-chat'[^;]+\\\$js_ver\s*\.\s*'\.29'/", $embed) === 1);

$upload = file_get_contents($root . '/assets/js/lisun-upload.js');
check('image lightbox exists (click thumb to enlarge)', strpos($upload, 'lisun-img-lightbox') !== false && strpos($upload, "classList.contains('lisun-img-thumb')") !== false);
$css = file_get_contents($root . '/assets/js/lisun-upload.css');
check('lightbox CSS present', strpos($css, '.lisun-img-lightbox {') !== false);
check('upload asset version bumped to .13', strpos($embed, "LISUN_ONLINE_CHAT_VERSION . '.13'") !== false);

echo "\n[4] greeting delay + after-sale copies\n";
check('greeting bubbles use the awaited chunk delay loop', strpos($js, 'const gs=nvRes.messages;for(let gi=0') !== false && strpos($js, 'nvRes.messages.forEach') === false);
check('nudge reads after-sale copy from config', strpos($js, 'B.aftersaleNudgeMsg') !== false);
check('close fallback reads after-sale copy from config', strpos($js, 'B.aftersaleCloseMsg') !== false);
check('embed passes after-sale nudge/close config', strpos($embed, "'aftersaleNudgeMsg'") !== false && strpos($embed, "'aftersaleCloseMsg'") !== false);
check('API failure uses the configured short fallback, not the old regex rules', strpos($js, 'B.fallbackMsg') !== false && strpos($js, 'lv(ee)') === false);
check('client-visible text sync helper exists', strpos($js, 'lisunSyncTranscript') !== false && strpos($js, '/chat/transcript') !== false);
check('nudge is reported to the transcript', strpos($js, 'lisunSyncTranscript("nudge"') !== false);
check('fallback is reported to the transcript', strpos($js, 'lisunSyncTranscript("fallback"') !== false);
check('close fallback is reported to the transcript', strpos($js, 'lisunSyncTranscript("close"') !== false);

if (trim((string) shell_exec('node -v 2>NUL')) !== '') {
    echo "\n[3] node syntax check\n";
    exec('node --check ' . escapeshellarg($root . '/assets/js/lisun-chat.js') . ' 2>&1', $out, $rc);
    check('lisun-chat.js parses', $rc === 0, implode(' | ', array_slice($out, 0, 2)));
}

echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
