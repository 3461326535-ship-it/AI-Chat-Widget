<?php
// Verify email inline images become CID attachments wrapped in a link to the original.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
define('WP_USE_THEMES', false);
require_once '/www/wwwroot/demo1.lisungroup.com/wp-load.php';
$fail = 0;
function check($label, $ok, $detail = '') { global $fail; if (!$ok) $fail++; printf("  %s %s%s\n", $ok ? '✅' : '❌', $label, $detail !== '' ? " — {$detail}" : ''); }
$rc = new ReflectionClass('LISUN_Online_Chat_Email');
$m = $rc->getMethod('prepare_inline_images'); $m->setAccessible(true);
$src = 'https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/pi-location-invoice.png';
$html = '<div style="max-width:200px"><img src="' . $src . '" style="display:block;width:100%"></div>';
list($out, $embeds) = $m->invoke(null, $html);
echo '  out: ' . substr($out, 0, 400) . "\n";
check('img src rewritten to cid:', strpos($out, 'src="cid:lisun-img-') !== false);
check('image wrapped in link to original URL', strpos($out, '<a href="' . $src . '"') !== false);
check('one inline embed with existing file', count($embeds) === 1 && is_file($embeds[0]['path'] ?? ''));
echo '  embed: ' . json_encode($embeds) . "\n";
check('mime image/png', ($embeds[0]['mime'] ?? '') === 'image/png');

// Security (review P1): traversal and non-owned images must NOT be embedded.
$bad = '<div><img src="https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/../../../wp-config.php"></div>';
list($bout, $bemb) = $m->invoke(null, $bad, '');
check('path traversal URL is not embedded', strpos($bout, 'cid:') === false && count($bemb) === 0);
$other = '<div><img src="https://demo1.lisungroup.com/wp-content/uploads/lisun-chat/2026/12/img_6b1932a6c8918.png"></div>';
list($oout, $oemb) = $m->invoke(null, $other, '');
check('image not owned by this session is not embedded', strpos($oout, 'cid:') === false && count($oemb) === 0);

// Real send: internal lead notification for the screenshot session (QQ recipient only).
$sid = '723a056c-e0dc-40d3-9e53-149ac1be66a5';
$profile = LISUN_Online_Chat_Session::get_profile($sid);
$messages = LISUN_Online_Chat_Session::get_messages($sid);
$ok = LISUN_Online_Chat_Email::send_lead_notification($sid, $profile, $messages);
check('real lead email with CID inline images sends OK', $ok === true);
echo "\n" . str_repeat('-', 60) . "\n";
echo $fail === 0 ? "✅ 通过\n" : "❌ 失败 {$fail} 项\n";
exit($fail === 0 ? 0 : 1);
