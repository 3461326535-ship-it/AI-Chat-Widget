<?php
/**
 * Email Notifications via wp_mail()
 * Replaces app/server/emailService.ts (raw SMTP)
 *
 * @package LISUN_Online_Chat
 */

class LISUN_Online_Chat_Email {
    private static function suppressed($sid, $profile) {
        if (in_array($profile['chatPreference'] ?? '', ['no_followup', 'no_quote'], true)) return true;
        // Queued work may have captured the profile before the refusal.
        if (!method_exists('LISUN_Online_Chat_Session', 'set_chat_preference')) return false;
        $fresh = LISUN_Online_Chat_Session::get_profile($sid);
        return in_array($fresh['chatPreference'] ?? '', ['no_followup', 'no_quote'], true);
    }


    /**
     * Initialize SMTP configuration hook.
     */
    public static function init() {
        add_action('phpmailer_init', [__CLASS__, 'configure_smtp']);
    }

    /**
     * Configure PHPMailer with SMTP settings from plugin options.
     * Hooked into 'phpmailer_init'.
     *
     * @param PHPMailer $phpmailer
     */
    public static function configure_smtp($phpmailer) {
        $host = get_option('lisun_online_smtp_host', '');
        if (empty($host)) {
            return; // Use WordPress default mail configuration
        }

        $phpmailer->isSMTP();
        $phpmailer->Host       = $host;
        $phpmailer->Port       = (int) get_option('lisun_online_smtp_port', 465);
        $phpmailer->SMTPAuth   = true;
        $phpmailer->Username   = get_option('lisun_online_smtp_username', '');
        $phpmailer->Password   = get_option('lisun_online_smtp_password', '');
        $phpmailer->SMTPSecure = get_option('lisun_online_smtp_secure', 'ssl');

        // Set From address to match SMTP user if configured
        $from_email = get_option('lisun_online_email_sender_email', '');
        if (!empty($from_email)) {
            $phpmailer->From = $from_email;
        }
        $from_name = get_option('lisun_online_email_sender_name', 'lisun online bot');
        if (!empty($from_name)) {
            $phpmailer->FromName = $from_name;
        }
    }

    /**
     * Send lead notification email with iMessage-style transcript.
     *
     * @param string $session_id
     * @param array  $profile      Profile data array
     * @param array  $messages     Array of message rows [{role, content, timestamp?}]
     * @return bool Success/failure
     */
    public static function send_lead_notification($session_id, $profile, $messages, $for_handoff = false) {
        // A customer who declined marketing follow-up can still ask for help
        // or be transferred because the manual has no answer. The internal
        // team notification is part of that service, not a marketing email to
        // the customer, so do not turn it into a permanent delivery failure.
        if (!$for_handoff && self::suppressed($session_id, $profile)) return false;
        $default_to = get_option('lisun_online_email_recipient_to', '');
        $cc         = get_option('lisun_online_email_recipient_cc', '');
        $from_name  = get_option('lisun_online_email_sender_name', 'lisun online bot');
        $from_email = get_option('lisun_online_email_sender_email', '');

        // ── Route by consultation type ──
        $consult_type = $profile['consultationType'] ?? ($profile['consultation_type'] ?? '');
        if ($consult_type === 'pre_sale') {
            $presale_to = get_option('lisun_online_email_recipient_presale', '');
            $to = !empty($presale_to) ? $presale_to : $default_to;
            // Per-type sender override
            $sender_name  = get_option('lisun_online_email_sender_name_presale', '');
            $sender_email = get_option('lisun_online_email_sender_email_presale', '');
            if (!empty($sender_name))  $from_name  = $sender_name;
            if (!empty($sender_email)) $from_email = $sender_email;
        } elseif ($consult_type === 'after_sale') {
            $aftersale_to = get_option('lisun_online_email_recipient_aftersale', '');
            $to = !empty($aftersale_to) ? $aftersale_to : $default_to;
            // Per-type sender override
            $sender_name  = get_option('lisun_online_email_sender_name_aftersale', '');
            $sender_email = get_option('lisun_online_email_sender_email_aftersale', '');
            if (!empty($sender_name))  $from_name  = $sender_name;
            if (!empty($sender_email)) $from_email = $sender_email;
        } else {
            $to = $default_to;
        }

        error_log("[lisun online chat] Routing lead email: type={$consult_type} → to={$to}");
        if (empty($to)) {
            error_log("[lisun online chat] No recipient email configured. Set '收件人邮箱' in lisun online chat settings.");
            return false;
        }
        if (empty($from_email)) {
            error_log("[lisun online chat] No sender email configured.");
            return false;
        }
        if (empty($messages)) {
            error_log("[lisun online chat] No messages for session {$session_id}");
            // Don't block — allow resend even without messages (e.g. abandoned leads)
            $messages = [];
        }

        $host     = get_option('lisun_online_smtp_host', '');
        $port     = (int) get_option('lisun_online_smtp_port', 465);
        $secure   = get_option('lisun_online_smtp_secure', 'ssl');
        $username = get_option('lisun_online_smtp_username', '');
        $password = get_option('lisun_online_smtp_password', '');

        // Per-type SMTP credentials override
        if ($consult_type === 'pre_sale') {
            $u = get_option('lisun_online_smtp_username_presale', '');
            $p = get_option('lisun_online_smtp_password_presale', '');
            if (!empty($u)) $username = $u;
            if (!empty($p)) $password = $p;
        } elseif ($consult_type === 'after_sale') {
            $u = get_option('lisun_online_smtp_username_aftersale', '');
            $p = get_option('lisun_online_smtp_password_aftersale', '');
            if (!empty($u)) $username = $u;
            if (!empty($p)) $password = $p;
        }

        if (empty($host) || empty($username)) {
            error_log("[lisun online chat] SMTP not configured. Email to {$to} skipped.");
            return false;
        }

        // 来源站：gtranslate 虚拟子域下 home_url() 永远是 www，
        // 只有请求 Host 能反映 ru./de. 这类真实子域。
        // 优先用 profile 里存的（会话建立时抓的），cron 场景下也拿得到。
        $p = $profile ?: [];
        $site_host = (string) ($p['siteHost'] ?? '');
        if ($site_host === '') {
            $site_host = LISUN_Online_Chat_Session::detect_site_host();
        }
        $site_label = LISUN_Online_Chat_Session::site_label($site_host);

        // Build fields
        $fields = [];
        // 来源站放第一行：销售一打开就知道该用哪种语言回。
        if ($site_host !== '') {
            $fields['Source Site'] = $site_host;
        }
        if (!empty($p['name'])) $fields['Name'] = $p['name'];
        if (!empty($p['email'])) $fields['Email'] = $p['email'];
        if (!empty($p['company'])) $fields['Company'] = $p['company'];
        if (!empty($p['phone'])) $fields['Phone'] = $p['phone'];
        if (!empty($p['country'])) $fields['Country'] = $p['country'];
        $consult_type = $p['consultationType'] ?? ($p['consultation_type'] ?? '');
        if (!empty($consult_type)) {
            $type_label = ($consult_type === 'pre_sale') ? 'Pre-sale' : (($consult_type === 'after_sale') ? 'After-sale' : $consult_type);
            $fields['Type'] = $type_label;
        }
        // Flag if this lead was previously abandoned (user filled form partially, left, came back)
        if (!empty($p['wasAbandoned']) || ($p['leadStatus'] ?? $p['lead_status'] ?? '') === 'abandoned') {
            $fields['⚠️ Note'] = 'Previously abandoned — user started filling the form earlier and left before submitting.';
        }

        // Requirements & Interested Products are handled by LLM summary — not regex.
        // Only include if explicitly and reliably provided.
        if (!empty($p['quantity'])) $fields['Quantity'] = $p['quantity'];

        // Subject: [LISUN {SITE}] {Pre-sale|After-sale|General Inquiry} - {Client Name} - {YYYY-MM-DD HH:mm}
        // $site_label 已在上面按请求 Host 算好，这里直接复用。
        $name = $p['name'] ?? ($p['email'] ?? 'Unknown');
        $consult_type = $p['consultationType'] ?? ($p['consultation_type'] ?? 'General');
        $consult_label = ($consult_type === 'pre_sale') ? 'Pre-sale' : (($consult_type === 'after_sale') ? 'After-sale' : 'General Inquiry');
        $date_label = current_time('Y-m-d H:i');
        $subject = "[LISUN {$site_label}] {$consult_label} - {$name} - {$date_label}";

        // Build HTML (summary via LLM)
        $summary = self::generate_summary($fields, $messages);
        $html = self::build_email_html($session_id, $fields, $messages, $summary, $p);
        list($html, $inline_images) = self::prepare_inline_images($html, $session_id);

        // Use PHPMailer directly for reliable delivery and error reporting
        // Ensure WordPress-bundled PHPMailer is loaded (lazy-loaded by wp_mail())
        if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        }
        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $host;
            $mail->Port       = $port;
            $mail->SMTPAuth   = true;
            $mail->Username   = $username;
            $mail->Password   = $password;
            $mail->SMTPSecure = $secure;
            $mail->CharSet    = 'UTF-8';
            $mail->Timeout    = 30;
            $mail->setFrom($from_email, $from_name);
            $mail->addAddress($to);
            if (!empty($cc)) {
                foreach (explode(',', $cc) as $cc_addr) {
                    $cc_addr = trim($cc_addr);
                    if (!empty($cc_addr)) $mail->addCC($cc_addr);
                }
            }
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $html;
            foreach ($inline_images as $inline) {
                $mail->addEmbeddedImage($inline['path'], $inline['cid'], $inline['name'], 'base64', $inline['mime']);
            }

            // Attach user-uploaded files (images are inline via CID now; documents stay attached)
            $inline_paths = [];
            foreach ($inline_images as $inline) $inline_paths[$inline['path']] = true;
            $attachments = self::collect_attachments_from_messages($messages);
            foreach ($attachments as $file_path => $display_name) {
                if (isset($inline_paths[$file_path])) continue;
                if (file_exists($file_path) && is_readable($file_path)) {
                    $mail->addAttachment($file_path, $display_name);
                }
            }

            $mail->send();
            error_log("[lisun online chat] Lead notification sent to {$to} (session: {$session_id})");
            return true;
        } catch (\Throwable $e) {
            error_log("[lisun online chat] Failed to send lead email to {$to}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Send a conversation recap email to the customer.
     *
     * Template: customer_chat_recap.html (plugin root)
     *
     * @param string $session_id
     * @param array  $profile      Profile data array
     * @param array  $messages     Array of message rows [{role, content, timestamp?}]
     * @return bool  Success/failure
     */
    public static function send_customer_recap($session_id, $profile, $messages) {
        if (self::suppressed($session_id, $profile)) return false;
        $customer_email = $profile['email'] ?? '';
        if (empty($customer_email)) {
            error_log("[lisun online chat] Customer recap skipped: no customer email for session {$session_id}");
            return false;
        }

        $from_name  = get_option('lisun_online_email_sender_name', 'lisun online bot');
        $from_email = get_option('lisun_online_email_sender_email', '');

        // Per-type sender overrides (same as send_lead_notification)
        $consult_type = $profile['consultationType'] ?? ($profile['consultation_type'] ?? '');
        if ($consult_type === 'pre_sale') {
            $sn = get_option('lisun_online_email_sender_name_presale', '');
            $se = get_option('lisun_online_email_sender_email_presale', '');
            if (!empty($sn)) $from_name  = $sn;
            if (!empty($se)) $from_email = $se;
        } elseif ($consult_type === 'after_sale') {
            $sn = get_option('lisun_online_email_sender_name_aftersale', '');
            $se = get_option('lisun_online_email_sender_email_aftersale', '');
            if (!empty($sn)) $from_name  = $sn;
            if (!empty($se)) $from_email = $se;
        }

        $host     = get_option('lisun_online_smtp_host', '');
        $port     = (int) get_option('lisun_online_smtp_port', 465);
        $secure   = get_option('lisun_online_smtp_secure', 'ssl');
        $username = get_option('lisun_online_smtp_username', '');
        $password = get_option('lisun_online_smtp_password', '');

        if ($consult_type === 'pre_sale') {
            $u = get_option('lisun_online_smtp_username_presale', '');
            $p = get_option('lisun_online_smtp_password_presale', '');
            if (!empty($u)) $username = $u;
            if (!empty($p)) $password = $p;
        } elseif ($consult_type === 'after_sale') {
            $u = get_option('lisun_online_smtp_username_aftersale', '');
            $p = get_option('lisun_online_smtp_password_aftersale', '');
            if (!empty($u)) $username = $u;
            if (!empty($p)) $password = $p;
        }

        if (empty($host) || empty($username)) {
            error_log("[lisun online chat] SMTP not configured. Customer recap to {$customer_email} skipped.");
            return false;
        }

        // Build HTML from template
        $html = self::build_customer_recap_html($session_id, $profile, $messages);
        list($html, $inline_images) = self::prepare_inline_images($html, $session_id);

        $name = $profile['name'] ?? $customer_email;
        $subject = 'Your Conversation Recap — LISUN GROUP';

        // Use PHPMailer directly
        if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        }
        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $host;
            $mail->Port       = $port;
            $mail->SMTPAuth   = true;
            $mail->Username   = $username;
            $mail->Password   = $password;
            $mail->SMTPSecure = $secure;
            $mail->CharSet    = 'UTF-8';
            $mail->Timeout    = 30;
            $mail->setFrom($from_email, $from_name);
            $mail->addAddress($customer_email);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $html;
            foreach ($inline_images as $inline) {
                $mail->addEmbeddedImage($inline['path'], $inline['cid'], $inline['name'], 'base64', $inline['mime']);
            }

            // Set Reply-To to sales team so customer can reply
            $reply_to = get_option('lisun_online_email_recipient_to', get_option('admin_email'));
            if (!empty($reply_to)) {
                $mail->addReplyTo($reply_to);
            }

            $mail->send();
            error_log("[lisun online chat] Customer recap sent to {$customer_email} (session: {$session_id})");
            return true;
        } catch (\Throwable $e) {
            error_log("[lisun online chat] Failed to send customer recap to {$customer_email}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Build the customer recap HTML email body.
     *
     * Follows the design of customer_chat_recap.html with dynamic data.
     */
    private static function build_customer_recap_html($session_id, $profile, $messages) {
        $first_name = '';
        $full_name  = $profile['name'] ?? '';
        if (!empty($full_name)) {
            $parts = explode(' ', trim($full_name));
            $first_name = $parts[0];
        }
        if (empty($first_name)) {
            $first_name = 'there';
        }

        // Date in Shanghai timezone
        try {
            $dt = new DateTime('now', new DateTimeZone('Asia/Shanghai'));
            $date_label = $dt->format('M j, Y · H:i') . ' CST';
        } catch (\Throwable $e) {
            $date_label = current_time('M j, Y · H:i') . ' CST';
        }

        // Location
        $city    = $profile['geoCity'] ?? ($profile['city'] ?? '');
        $country = $profile['geoCountry'] ?? ($profile['country'] ?? '');
        $location = '';
        if (!empty($city) && !empty($country)) {
            $location = $city . ', ' . $country;
        } elseif (!empty($country)) {
            $location = $country;
        } elseif (!empty($city)) {
            $location = $city;
        } else {
            $location = 'Shanghai, China';
        }

        // Build chat log HTML from real messages
        $chat_log = self::format_customer_transcript($messages);

        // Website URL
        $site_url = home_url();

        // Email open tracking pixel (1×1 transparent GIF)
        $tracking_url = rest_url('lisun/v1/email/open');
        $tracking_url = add_query_arg('sid', urlencode($session_id), $tracking_url);

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>LISUN GROUP - Conversation Recap</title>
</head>
<body style="margin:0;padding:0;background:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2937;">

<div style="max-width:600px;margin:0 auto;padding:24px;">
  <!-- Header -->
  <div style="background:#111827;border-radius:12px 12px 0 0;padding:28px 24px;text-align:center;">
    <div style="font-size:22px;font-weight:700;color:#fff;letter-spacing:-0.5px;">LISUN GROUP</div>
    <div style="font-size:13px;color:#9ca3af;margin-top:6px;">Lighting &amp; Electrical Test Instruments</div>
  </div>

  <!-- Greeting -->
  <div style="background:#fff;padding:28px 24px;border-left:1px solid #e5e7eb;border-right:1px solid #e5e7eb;">
    <div style="font-size:15px;line-height:1.6;color:#374151;">
      Hi <strong>{$first_name}</strong>,<br><br>
      Thanks for reaching out. Here's a summary of our conversation for your reference.
    </div>
  </div>

  <!-- Meta Bar — plain text only, no SVG/flexbox for email client compat -->
  <div style="background:#f3f4f6;padding:14px 24px;border-left:1px solid #e5e7eb;border-right:1px solid #e5e7eb;font-size:12px;color:#6b7280;line-height:1.8;">
    {$date_label}<br>
    {$location}
  </div>

  <!-- Chat Log -->
  <div style="background:#fff;padding:24px;border-left:1px solid #e5e7eb;border-right:1px solid #e5e7eb;border-bottom:1px solid #e5e7eb;border-radius:0 0 12px 12px;">
    {$chat_log}
  </div>

  <!-- Footer -->
  <div style="text-align:center;padding:20px 0;">
    <div style="font-size:12px;color:#9ca3af;line-height:1.6;">
      This is an automated conversation recap.<br>
      Reply to this email or <a href="{$site_url}" style="color:#3b82f6;text-decoration:none;">visit our website</a>.
    </div>
  </div>
</div>

<!-- Open tracking pixel -->
<img src="{$tracking_url}" width="1" height="1" alt="">

</body>
</html>
HTML;
    }

    /**
     * Bubbles for one stored message. New messages persist the same messages[]
     * array the widget rendered (incl. the 'status' bubble). Old messages fall
     * back to splitting the text on blank lines.
     */
    private static function message_bubbles($msg) {
        $raw = $msg['bubbles'] ?? null;
        $arr = null;
        if (is_string($raw) && $raw !== '') $arr = json_decode($raw, true);
        elseif (is_array($raw)) $arr = $raw;
        if (!is_array($arr) || empty($arr)) {
            $content = (string) ($msg['content'] ?? '');
            if ($content === '') return [];
            if (($msg['role'] ?? '') !== 'user' && class_exists('LISUN_Online_Chat_After_Sale')) {
                $arr = LISUN_Online_Chat_After_Sale::text_to_messages($content);
            } else {
                $arr = [['type' => 'text', 'content' => $content]];
            }
        }
        $out = [];
        foreach ($arr as $b) {
            if (is_array($b)) {
                $text = $b['content'] ?? ($b['text'] ?? '');
                $out[] = ['type' => (string) ($b['type'] ?? 'text'), 'content' => (string) $text];
            } elseif (is_string($b) && $b !== '') {
                $out[] = ['type' => 'text', 'content' => $b];
            }
        }
        return $out;
    }

    /**
     * Format messages as customer-facing chat bubbles.
     * Uses the stored messages[] bubbles (multiple bubbles stay multiple,
     * including the 'One moment…' one). Bubble width fits its content, like
     * the internal notification mail, instead of a fixed 460px block.
     */
    private static function format_customer_transcript($messages) {
        if (empty($messages)) {
            return '<p style="color:#999;font-size:13px;text-align:center;padding:12px 0;">No conversation recorded.</p>';
        }

        $html = '';
        foreach ($messages as $msg) {
            $is_user  = ($msg['role'] ?? '') === 'user';

            // Time
            $timestamp = $msg['created_at'] ?? $msg['timestamp'] ?? '';
            $time = '';
            if (is_numeric($timestamp) && $timestamp > 1000000000000) {
                $time = gmdate('H:i', (int)($timestamp / 1000));
            } elseif ($timestamp && !is_numeric($timestamp)) {
                try {
                    $dt = new DateTime($timestamp, new DateTimeZone('Asia/Shanghai'));
                    $time = $dt->format('H:i');
                } catch (\Throwable $e) { $time = ''; }
            }

            $bubbles = self::message_bubbles($msg);
            if (!$bubbles) $bubbles = [['type' => 'text', 'content' => (string) ($msg['content'] ?? '')]];
            $n = count($bubbles);
            foreach ($bubbles as $bi => $b) {
                $btext = esc_html($b['content'] ?? '');
                $btext = nl2br($btext);
                $btext = self::render_attachments_in_text($btext);
                $mb = ($bi === $n - 1) ? '20px' : '4px';
                $time_html = $bi === 0
                    ? '<div style="font-size:11px;color:#9ca3af;margin-bottom:4px;padding:0 4px;' . ($is_user ? 'text-align:right;' : '') . '">' . $time . '</div>'
                    : '';
                if ($is_user) {
                    $html .= <<<BUBBLE
    <div style="margin-bottom:{$mb};display:flex;flex-direction:column;align-items:flex-end;">
      {$time_html}
      <div style="max-width:460px;background:#3b82f6;padding:12px 16px;border-radius:16px 16px 4px 16px;font-size:14px;line-height:1.5;color:#fff;">
        {$btext}
      </div>
    </div>
BUBBLE;
                } else {
                    $html .= <<<BUBBLE
    <div style="margin-bottom:{$mb};display:flex;flex-direction:column;align-items:flex-start;">
      {$time_html}
      <div style="max-width:460px;background:#f3f4f6;padding:12px 16px;border-radius:16px 16px 16px 4px;font-size:14px;line-height:1.5;color:#374151;">
        {$btext}
      </div>
    </div>
BUBBLE;
                }
            }
        }

        return $html;
    }

    /* ── HTML Email Template ── */

    /**
     * Build the full HTML email body matching the modern iMessage-style template.
     */
    private static function build_email_html($session_id, $fields, $messages, $summary = '', $profile = null) {
        $now = current_time('mysql');

        // ── Customer Profile ──
        $profile_html = self::build_profile_grid($fields);

        // ── Visitor Tracking ──
        $tracking_html = '';
        if ($profile) {
            $tracking_html = self::build_tracking_html($profile);
        }

        // ── Conversation Transcript ──
        $transcript = self::format_transcript($messages);

        // ── Conversation Summary ──
        $summary_html = '';
        if (!empty($summary)) {
            $summary_text = nl2br(esc_html($summary));
            $summary_html = <<<SUMMARY
  <div style="padding:24px 32px;border-bottom:1px solid #f1f5f9;">
    <table cellpadding="0" cellspacing="0" border="0" style="margin-bottom:16px;"><tr>
      <td style="width:28px;height:28px;background-color:#2563eb;border-radius:8px;text-align:center;color:#ffffff;font-size:13px;font-weight:700;">03</td>
      <td style="padding-left:10px;font-size:16px;font-weight:700;color:#1e293b;">Conversation Summary</td>
    </tr></table>
    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:18px 20px;font-size:14px;line-height:1.7;color:#475569;">
      {$summary_text}
    </div>
  </div>
SUMMARY;
        }

        return <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background-color:#e5e9f0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;">
<div style="max-width:680px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,0.06);">

  <!-- Header -->
  <div style="background:#1a1a2e;padding:28px 32px;">
    <div style="font-size:20px;font-weight:600;color:#ffffff;letter-spacing:0.3px;margin-bottom:4px;">New Lead Notification</div>
    <div style="font-size:13px;color:#a0aec0;">lisun online chatbot &middot; {$now}</div>
  </div>

  <!-- 01 Customer Profile -->
  <div style="padding:24px 32px;border-bottom:1px solid #f1f5f9;">
    <table cellpadding="0" cellspacing="0" border="0" style="margin-bottom:16px;"><tr>
      <td style="width:28px;height:28px;background-color:#2563eb;border-radius:8px;text-align:center;color:#ffffff;font-size:13px;font-weight:700;">01</td>
      <td style="padding-left:10px;font-size:16px;font-weight:700;color:#1e293b;">Customer Profile</td>
    </tr></table>
    {$profile_html}
  </div>

  <!-- 02 Entry User Journey -->
  {$tracking_html}

  <!-- 03 Conversation Summary -->
  {$summary_html}

  <!-- 04 Conversation Details -->
  <div style="padding:24px 32px 24px;border-bottom:1px solid #f1f5f9;">
    <table cellpadding="0" cellspacing="0" border="0" style="margin-bottom:16px;"><tr>
      <td style="width:28px;height:28px;background-color:#2563eb;border-radius:8px;text-align:center;color:#ffffff;font-size:13px;font-weight:700;">04</td>
      <td style="padding-left:10px;font-size:16px;font-weight:700;color:#1e293b;">Conversation Details</td>
    </tr></table>
    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:16px 12px;">
      {$transcript}
    </div>
  </div>

  <!-- Footer -->
  <div style="padding:14px 32px;background:#f8fafc;border-top:1px solid #f1f5f9;text-align:center;">
    <div style="font-size:11px;color:#94a3b8;font-family:Menlo,Monaco,monospace;">Session: {$session_id}</div>
  </div>

</div>
</body>
</html>
HTML;
    }

    /**
     * Build customer profile table rows with proper link formatting.
     */
    private static function build_profile_grid($fields) {
        if (empty($fields)) {
            return '<p style="color:#94a3b8;font-size:13px;text-align:center;padding:12px 0;">No profile data collected yet.</p>';
        }

        $cells = [];
        foreach ($fields as $key => $val) {
            $display_val = esc_html($val);
            if ($key === 'Email') {
                $display_val = '<a href="mailto:' . esc_attr($val) . '" style="color:#2563eb;text-decoration:none;">' . esc_html($val) . '</a>';
            }
            if ($key === 'Phone') {
                $display_val = '<a href="tel:' . esc_attr($val) . '" style="color:#2563eb;text-decoration:none;">' . esc_html($val) . '</a>';
            }
            if ($key === 'Type') {
                $is_presale = (stripos($val, 'pre-sale') !== false || stripos($val, '售前') !== false);
                $bg = $is_presale ? '#dbeafe' : '#fef3c7';
                $fg = $is_presale ? '#1d4ed8' : '#92400e';
                $display_val = '<span style="display:inline-block;padding:3px 10px;background:' . $bg . ';color:' . $fg . ';border-radius:20px;font-size:12px;font-weight:600;">' . esc_html($val) . '</span>';
            }
            $cells[] = ['label' => esc_html($key), 'value' => $display_val];
        }

        $rows = '';
        $count = count($cells);
        for ($i = 0; $i < $count; $i += 2) {
            $rows .= '<tr>';
            for ($j = 0; $j < 2; $j++) {
                if (isset($cells[$i + $j])) {
                    $c = $cells[$i + $j];
                    $rows .= '<td style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;vertical-align:top;width:50%;">'
                        . '<div style="font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.6px;color:#94a3b8;margin-bottom:4px;">' . $c['label'] . '</div>'
                        . '<div style="font-size:14px;font-weight:600;color:#1e293b;">' . $c['value'] . '</div>'
                        . '</td>';
                } else {
                    $rows .= '<td style="width:50%;"></td>';
                }
            }
            $rows .= '</tr>';
        }

        return '<table cellspacing="10" cellpadding="0" border="0" width="100%">' . $rows . '</table>';
    }

    /**
     * Generate summary via LLM from profile + messages.
     * Falls back to a simple template if all providers fail.
     * Sensitive fields (email, phone) are masked before sending to LLM.
     */
    private static function generate_summary($fields, $messages) {
        if (empty($messages)) {
            return '';
        }

        $name    = $fields['Name'] ?? '';
        $company = $fields['Company'] ?? '';
        $country = $fields['Country'] ?? '';
        $email   = self::mask_email($fields['Email'] ?? '');
        $phone   = self::mask_phone($fields['Phone'] ?? '');
        $type    = $fields['Type'] ?? '';

        // Build conversation transcript (plain text)
        $transcript_lines = [];
        foreach ($messages as $msg) {
            $role  = ($msg['role'] ?? '') === 'user' ? 'Customer' : 'LISUN AI';
            $content = $msg['content'] ?? '';
            $transcript_lines[] = "[{$role}] {$content}";
        }
        $transcript = implode("\n", $transcript_lines);

        // Build system prompt
        $system_prompt = <<<PROMPT
你是销售助理，为内部团队总结客户咨询。
用中文写一段简洁的摘要（3-5条要点）：
1. 客户是谁（姓名、公司、国家）
2. 咨询类型（售前或售后）
3. 关注的产品或标准
4. 讨论和推荐了哪些产品
5. 销售团队需要采取的行动
6. 未确认的关键信息（AI 只是假设、需要业务员跟客户确认的选型参数，如样品尺寸、温度范围、标准条款）；没有就写「无」

纯文本输出，不要 markdown 和 HTML。每条 1-2 句话。
PROMPT;

        // Build user message with profile (masked) & transcript
        $user_msg = "Customer Profile:\n";
        if (!empty($name))    $user_msg .= "- Name: {$name}\n";
        if (!empty($company)) $user_msg .= "- Company: {$company}\n";
        if (!empty($country)) $user_msg .= "- Country: {$country}\n";
        if (!empty($email))   $user_msg .= "- Email: {$email}\n";
        if (!empty($phone))   $user_msg .= "- Phone: {$phone}\n";
        if (!empty($type))    $user_msg .= "- Inquiry Type: {$type}\n";
        $user_msg .= "\nConversation Transcript:\n{$transcript}";

        $llm_messages = [
            ['role' => 'system', 'content' => $system_prompt],
            ['role' => 'user',   'content' => $user_msg],
        ];

        try {
            $failover = new LISUN_Online_Chat_LLM_Failover();
            if ($failover->has_providers()) {
                $result = $failover->generate($system_prompt, $llm_messages);
                if ($result && !empty($result['response'])) {
                    error_log('[lisun online chat] Summary generated via ' . ($result['source'] ?? 'LLM'));
                    return trim($result['response']);
                }
            }
        } catch (\Throwable $e) {
            error_log('[lisun online chat] LLM summary failed: ' . $e->getMessage());
        }

        // Fallback: simple template (no sensitive data exposed)
        $fallback = '';
        if (!empty($name) && !empty($type)) {
            $type_label = (stripos($type, 'after') !== false) ? 'after-sales' : 'pre-sales';
            $fallback = "{$name} from {$company} ({$country}) submitted a {$type_label} inquiry.\n\n";
        }
        $fallback .= "Please review the conversation details below and follow up with the customer.";
        return $fallback;
    }

    /**
     * Send a correction recap to the customer — used when an admin manually
     * corrects an AI response and wants to notify the customer.
     *
     * @param string $session_id
     * @param array  $profile
     * @param string $corrected_content  The corrected response text
     * @param string $original_content   The original (incorrect) AI response
     * @return bool
     */
    public static function send_correction_recap($session_id, $profile, $corrected_content) {
        if (self::suppressed($session_id, $profile)) return false;
        $customer_email = $profile['email'] ?? '';
        if (empty($customer_email)) {
            error_log("[lisun online chat] Correction recap skipped: no customer email for session {$session_id}");
            return false;
        }

        $first_name = '';
        $full_name  = $profile['name'] ?? '';
        if (!empty($full_name)) {
            $parts = explode(' ', trim($full_name));
            $first_name = $parts[0];
        }
        if (empty($first_name)) $first_name = 'there';

        $from_name  = get_option('lisun_online_email_sender_name', 'lisun online bot');
        $from_email = get_option('lisun_online_email_sender_email', '');

        $host     = get_option('lisun_online_smtp_host', '');
        $port     = (int) get_option('lisun_online_smtp_port', 465);
        $secure   = get_option('lisun_online_smtp_secure', 'ssl');
        $username = get_option('lisun_online_smtp_username', '');
        $password = get_option('lisun_online_smtp_password', '');

        if (empty($host) || empty($username)) {
            error_log("[lisun online chat] SMTP not configured. Correction recap skipped.");
            return false;
        }

        $site_url = home_url();
        $reply_to = get_option('lisun_online_email_recipient_to', get_option('admin_email'));
        $corrected_html = nl2br(esc_html($corrected_content));

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2937;">
<div style="max-width:600px;margin:0 auto;padding:24px;">

  <div style="background:#111827;border-radius:12px 12px 0 0;padding:28px 24px;text-align:center;">
    <div style="font-size:22px;font-weight:700;color:#fff;letter-spacing:-0.5px;">LISUN GROUP</div>
    <div style="font-size:13px;color:#9ca3af;margin-top:6px;">Lighting &amp; Electrical Test Instruments</div>
  </div>

  <div style="background:#fff;padding:28px 24px;border-left:1px solid #e5e7eb;border-right:1px solid #e5e7eb;border-bottom:1px solid #e5e7eb;border-radius:0 0 12px 12px;">
    <div style="font-size:15px;line-height:1.7;color:#374151;">
      Hi <strong>{$first_name}</strong>,<br><br>

      I'm Jacky, the engineering supervisor at LISUN. After reviewing your case, I found that some technical details in our previous response were incorrect. I've corrected them below. Apologies for the confusion — please refer to this updated version going forward.<br><br>

      <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:18px 20px;margin:16px 0;font-size:14px;line-height:1.7;color:#334155;">
        {$corrected_html}
      </div>

      If you have any further questions, please don't hesitate to reach out.<br><br>

      Best regards,<br>
      <strong>Jacky</strong><br>
      Engineering Supervisor<br>
      LISUN GROUP
    </div>
  </div>

  <div style="text-align:center;padding:20px 0;">
    <div style="font-size:12px;color:#9ca3af;line-height:1.6;">
      Reply to this email or <a href="{$site_url}" style="color:#3b82f6;text-decoration:none;">visit our website</a>.
    </div>
  </div>

</div>
</body>
</html>
HTML;

        $subject = 'Correction to Our Previous Response — LISUN GROUP';

        if (!class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
            require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
        }
        try {
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $host;
            $mail->Port       = $port;
            $mail->SMTPAuth   = true;
            $mail->Username   = $username;
            $mail->Password   = $password;
            $mail->SMTPSecure = $secure;
            $mail->CharSet    = 'UTF-8';
            $mail->Timeout    = 30;
            $mail->setFrom($from_email, $from_name);
            $mail->addAddress($customer_email);
            if (!empty($reply_to)) $mail->addReplyTo($reply_to);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $html;
            $mail->send();
            error_log("[lisun online chat] Correction recap sent to {$customer_email} (session: {$session_id})");
            return true;
        } catch (\Throwable $e) {
            error_log("[lisun online chat] Correction recap failed to {$customer_email}: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Extract customer requirements from conversation using LLM.
     *
     * Unlike regex extraction which just grabs the first user message,
     * this analyzes the full transcript to identify what the customer
     * actually needs (products, standards, applications, quantities).
     *
     * @param array $profile  Profile array with name/company/country
     * @param array $messages Conversation messages
     * @return string  Extracted requirements (1-2 sentences), or empty string
     */
    public static function extract_requirements_llm($profile, $messages) {
        if (empty($messages)) return '';

        // Build conversation transcript (plain text)
        $transcript_lines = [];
        $user_msg_count = 0;
        $total_user_chars = 0;
        foreach ($messages as $msg) {
            $role = ($msg['role'] ?? '') === 'user' ? 'Customer' : 'LISUN AI';
            $content = $msg['content'] ?? '';
            $transcript_lines[] = "[{$role}] {$content}";
            if (($msg['role'] ?? '') === 'user') {
                $user_msg_count++;
                $total_user_chars += mb_strlen($content);
            }
        }
        $transcript = implode("\n", $transcript_lines);

        // Skip if no meaningful user input (just greetings or very short)
        if ($user_msg_count <= 1 && $total_user_chars < 20) return '';

        $name    = $profile['name'] ?? '';
        $company = $profile['company'] ?? '';
        $country = $profile['country'] ?? '';

        $system_prompt = <<<PROMPT
You are a sales assistant. Extract the customer's actual requirements from this conversation.

Output ONLY a 1-2 sentence summary in English covering:
- What products/standards they need
- What they want to test or measure
- Any specific application or use case mentioned

If the conversation contains no real requirements (only greetings or small talk), output "NONE".

Output plain text only. No markdown, no bullet points.
PROMPT;

        $user_msg = '';
        if (!empty($name))    $user_msg .= "Customer: {$name}\n";
        if (!empty($company)) $user_msg .= "Company: {$company}\n";
        if (!empty($country)) $user_msg .= "Country: {$country}\n";
        $user_msg .= "\nConversation:\n{$transcript}";

        $llm_messages = [
            ['role' => 'system', 'content' => $system_prompt],
            ['role' => 'user',   'content' => $user_msg],
        ];

        try {
            $failover = new LISUN_Online_Chat_LLM_Failover();
            if ($failover->has_providers()) {
                $result = $failover->generate($system_prompt, $llm_messages);
                if ($result && !empty($result['response'])) {
                    $req = trim($result['response']);
                    if ($req === 'NONE' || $req === 'None' || $req === 'none' || empty($req)) {
                        return '';
                    }
                    error_log('[lisun online chat] Requirements extracted via ' . ($result['source'] ?? 'LLM') . ': ' . $req);
                    return $req;
                }
            }
        } catch (\Throwable $e) {
            error_log('[lisun online chat] LLM requirement extraction failed: ' . $e->getMessage());
        }

        return '';
    }

    /**
     * Mask email: 22250738@qq.com → 222***@qq.com
     */
    private static function mask_email($email) {
        if (empty($email)) return '';
        $parts = explode('@', $email);
        if (count($parts) !== 2) return $email;
        $local = $parts[0];
        $domain = $parts[1];
        if (mb_strlen($local) <= 3) {
            $masked = mb_substr($local, 0, 1) . '***';
        } else {
            $masked = mb_substr($local, 0, 3) . '***';
        }
        return $masked . '@' . $domain;
    }

    /**
     * Mask phone: +86 13500002312 → +86 135***2312
     */
    private static function mask_phone($phone) {
        if (empty($phone)) return '';
        // Strip non-digits except leading +
        $digits = preg_replace('/[^\d]/', '', $phone);
        $len = strlen($digits);
        if ($len <= 5) return $phone;
        // Show country code + first 3 + *** + last 4
        // E.g. 8613500002312 → 86 135***2312
        $prefix = substr($digits, 0, 2);       // country code (e.g. 86)
        $first3 = substr($digits, 2, 3);       // first 3 after country code
        $last4  = substr($digits, -4);         // last 4 digits
        return '+' . $prefix . ' ' . $first3 . '***' . $last4;
    }

    /**
     * Only keep sources whose model/name appears in the AI response content.
     *
     * Priority: pre-extracted `code` field → regex model extraction → word fallback.
     * The `code` field is set at source-build time (class-engine.php) for
     * reliable matching without re-running regex.
     */
    public static function filter_referenced_sources($sources, $ai_content) {
        if (empty($sources) || empty($ai_content)) return [];
        $content_lower = mb_strtolower($ai_content);

        $stop_words = ['portable', 'digital', 'system', 'device', 'instrument', 'equipment',
                       'standard', 'general', 'automatic', 'electronic', 'electrical', 'universal',
                       'high', 'accuracy', 'test', 'testing'];

        $filtered = [];
        foreach ($sources as $src) {
            // After-sales manual excerpts are the context the answer was built
            // from; we deliberately tell the model NOT to quote section numbers
            // or repeat the model code. The code-in-text heuristic below would
            // therefore hide the real references. Keep manual sources as-is.
            if (($src['categoryName'] ?? '') === 'Manual') { $filtered[] = $src; continue; }
            $matched  = false;
            $has_code = false;

            // 1) Pre-extracted code (most reliable)
            $code = $src['code'] ?? '';
            if (!empty($code)) {
                $has_code = true;
                $parts = preg_split('/[- ]/', $code);
                $escaped = array_map(function($p) { return preg_quote($p, '/'); }, $parts);
                $pattern = implode('[- ]?', $escaped);
                if (preg_match('/' . $pattern . '/i', $content_lower)) {
                    $matched = true;
                }
            }

            // 2) Regex fallback: scan the name/title for model codes
            if (!$matched) {
                $name = $src['nameEn'] ?? ($src['source_title'] ?? '');
                if (!empty($name) && preg_match_all('/\b([A-Z]{2,6}[- ]?\w[\w-]*\d\w*)\b/', $name, $models)) {
                    foreach ($models[1] as $model) {
                        $has_code = true;
                        $parts = preg_split('/[- ]/', $model);
                        $escaped = array_map(function($p) { return preg_quote($p, '/'); }, $parts);
                        $pattern = implode('[- ]?', $escaped);
                        if (preg_match('/' . $pattern . '/i', $content_lower)) {
                            $matched = true;
                            break;
                        }
                    }
                }
            }

            // 3) Word fallback: only when no code was found at all
            if (!$matched && !$has_code) {
                $name = $src['nameEn'] ?? ($src['source_title'] ?? '');
                $words = preg_split('/[\s\-|\(\)\/]+/', $name);
                $words = array_filter($words, function($w) {
                    return mb_strlen($w) >= 4;
                });
                $words = array_values($words);
                $matched_count = 0;
                foreach ($words as $w) {
                    if (in_array(mb_strtolower($w), $stop_words, true)) continue;
                    if (mb_stripos($content_lower, $w) !== false) $matched_count++;
                }
                // Need ≥2 matches AND ≥50% of meaningful words matched
                if ($matched_count >= 2 && $matched_count >= ceil(count($words) * 0.5)) {
                    $matched = true;
                }
            }

            if ($matched) {
                $filtered[] = $src;
            }
        }

        return $filtered;
    }

    /**
     * Render 📎 sources HTML for an AI message, filtered to only referenced ones.
     */
    private static function render_sources_html($msg) {
        if (empty($msg['sources'])) return '';

        $sources_data = is_string($msg['sources']) ? json_decode($msg['sources'], true) : $msg['sources'];
        if (!is_array($sources_data) || empty($sources_data)) return '';

        $ai_content = $msg['content'] ?? '';
        $referenced = self::filter_referenced_sources($sources_data, $ai_content);

        if (empty($referenced)) return '';

        $html = '<div style="margin-top:8px;padding-top:6px;border-top:1px solid rgba(0,0,0,0.1);font-size:10px;opacity:0.7;">';
        foreach ($referenced as $src) {
            $s_name = $src['nameEn'] ?? ($src['source_title'] ?? '');
            $s_url  = $src['url'] ?? '';
            $html .= '<div style="margin-top:2px;">📎 ' . ($s_url ? '<a href="' . esc_url($s_url) . '" style="color:inherit;">' . esc_html($s_name) . '</a>' : esc_html($s_name)) . '</div>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * Render [Image](url) and [Document](filename) markers as HTML.
     * Used by both email and admin detail views so attachments don't show raw.
     */
    public static function render_attachments_in_text($content) {
        // Render images as thumbnail cards
        $content = preg_replace(
            '/\[Image\]\(([^)]+)\)/',
            '<div style="display:inline-block;margin-top:6px;border-radius:8px;overflow:hidden;border:1px solid #e5e7eb;max-width:200px;background:#fff;"><img src="$1" style="display:block;width:100%;max-height:120px;object-fit:cover;"><span style="display:block;padding:3px 8px;font-size:10px;color:#6b7280;background:#f9fafb;">📷 Image</span></div>',
            $content
        );
        // Render documents as colored badges (format: [Document](url|filename) or legacy [Document](filename))
        $content = preg_replace_callback(
            '/\[Document\]\(([^)]+)\)/',
            function($m) {
                $parts = explode('|', $m[1]);
                $filename = $parts[1] ?? $parts[0];
                $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                $colors = ['pdf' => '#ef4444', 'docx' => '#2563eb', 'doc' => '#2563eb',
                           'xlsx' => '#16a34a', 'xls' => '#16a34a', 'txt' => '#6b7280'];
                $border_color = $colors[$ext] ?? '#9ca3af';
                return '<span style="display:inline-flex;align-items:center;gap:6px;padding:5px 10px;background:#fff;border:1px solid #e5e7eb;border-left:3px solid ' . $border_color . ';border-radius:6px;font-size:12px;color:#374151;margin-top:4px;">📄 ' . esc_html($filename) . '</span>';
            },
            $content
        );
        return $content;
    }

    /**
     * Convert remote <img src="http..."> tags to CID inline images for email and
     * wrap each in a link to the original URL (clicking opens the full-size file).
     *
     * @return array{0:string,1:array<int,array{path:string,cid:string,name:string,mime:string}>}
     */
    private static function prepare_inline_images($html, $session_id = '') {
        $embeds = [];
        $seen = [];
        if (stripos($html, '<img') === false) return [$html, $embeds];
        $html = preg_replace_callback('/<img\b[^>]*>/i', function ($m) use (&$embeds, &$seen, $session_id) {
            $tag = $m[0];
            if (!preg_match('/\bsrc=(["\'])(.*?)\1/i', $tag, $sm)) return $tag;
            $url = html_entity_decode($sm[2], ENT_QUOTES, 'UTF-8');
            if (stripos($url, 'http') !== 0) return $tag;
            $local = self::url_to_local_path($url);
            if (!$local || !is_readable($local)) return $tag;
            if (!self::is_valid_inline_image($url, $local, $session_id)) return $tag;
            if (!isset($seen[$url])) {
                $cid = 'lisun-img-' . substr(md5($url), 0, 16) . '@lisungroup.com';
                $seen[$url] = $cid;
                $ft = wp_check_filetype($local);
                $embeds[] = ['path' => $local, 'cid' => $cid, 'name' => basename($local),
                             'mime' => !empty($ft['type']) ? $ft['type'] : 'application/octet-stream'];
            }
            $cid = $seen[$url];
            $new = preg_replace('/\bsrc=(["\'])(.*?)\1/i', 'src="cid:' . $cid . '"', $tag, 1);
            return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener" style="display:inline-block;">' . $new . '</a>';
        }, $html);
        return [$html, $embeds];
    }

    /**
     * Collect user-uploaded files for email attachments.
     *
     * Two strategies:
     * 1. Parse [Image](url) markers from message content (reliable — has full URL)
     * 2. Scan today's lisun-chat uploads directory for ALL files (catches documents
     *    regardless of marker format)
     *
     * @param array $messages  Message rows [{role, content, ...}]
     * @return array  [local_path => display_name]
     */
    private static function collect_attachments_from_messages($messages) {
        $attachments = [];
        $upload_dir = wp_upload_dir();

        // Strategy 1: Extract [Image](url) from message content
        foreach ($messages as $msg) {
            $content = $msg['content'] ?? '';
            if (empty($content)) continue;

            if (preg_match_all('/\[Image\]\(([^)]+)\)/', $content, $img_matches)) {
                foreach ($img_matches[1] as $url) {
                    $local_path = self::url_to_local_path($url);
                    if ($local_path && file_exists($local_path) && is_readable($local_path)) {
                        $attachments[$local_path] = basename($local_path);
                    }
                }
            }

            // Also try [Document] markers (best-effort URL extraction)
            if (preg_match_all('/\[Document\]\(([^)]+)\)/', $content, $doc_matches)) {
                foreach ($doc_matches[1] as $raw) {
                    // Could be "url|filename" (new) or just "filename" (old)
                    if (preg_match('#^https?://#', $raw)) {
                        $parts = explode('|', $raw);
                        $local_path = self::url_to_local_path($parts[0]);
                        if ($local_path && file_exists($local_path) && is_readable($local_path)) {
                            $attachments[$local_path] = $parts[1] ?? basename($local_path);
                        }
                    }
                }
            }
        }

        // Strategy 2: Safety net — attach files from lisun-chat uploaded in last 2 hours.
        // Limits: max 8 files, each < 5MB, only files newer than 2 hours ago.
        $cutoff_time = time() - 7200;
        $today_dir = $upload_dir['basedir'] . '/lisun-chat/' . date('Y/m');
        if (is_dir($today_dir) && count($attachments) < 8) {
            $files = @glob($today_dir . '/*');
            if (is_array($files)) {
                // Sort by modification time (newest first)
                usort($files, function($a, $b) { return @filemtime($b) <=> @filemtime($a); });
                foreach ($files as $file) {
                    if (!is_file($file)) continue;
                    if (isset($attachments[$file])) continue;
                    if (count($attachments) >= 8) break;
                    // Only recent files
                    if (@filemtime($file) < $cutoff_time) continue;
                    // Max 5MB per file
                    $size = @filesize($file);
                    if ($size === false || $size > 5 * 1024 * 1024) continue;
                    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'docx', 'doc', 'xlsx', 'xls', 'txt', 'csv'])) {
                        $attachments[$file] = basename($file);
                    }
                }
            }
        }

        // Also check yesterday's dir (session might span midnight)
        $yesterday_dir = $upload_dir['basedir'] . '/lisun-chat/' . date('Y/m', strtotime('-1 day'));
        if (is_dir($yesterday_dir) && count($attachments) < 8) {
            $files = @glob($yesterday_dir . '/*');
            if (is_array($files)) {
                usort($files, function($a, $b) { return @filemtime($b) <=> @filemtime($a); });
                foreach ($files as $file) {
                    if (!is_file($file)) continue;
                    if (isset($attachments[$file])) continue;
                    if (count($attachments) >= 8) break;
                    if (@filemtime($file) < $cutoff_time) continue;
                    $size = @filesize($file);
                    if ($size === false || $size > 5 * 1024 * 1024) continue;
                    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'docx', 'doc', 'xlsx', 'xls', 'txt', 'csv'])) {
                        $attachments[$file] = basename($file);
                    }
                }
            }
        }

        error_log('[lisun online chat] Email attachments: ' . count($attachments) . ' files collected');
        return $attachments;
    }

    /**
     * Convert a WordPress upload URL to a local filesystem path.
     *
     * @param string $url  Full URL (e.g. https://ledsvip.com/wp-content/uploads/lisun-chat/2026/07/doc_abc.pdf)
     * @return string|null  Local path, or null
     */
    private static function url_to_local_path($url) {
        $upload_dir = wp_upload_dir();
        $base_url = trailingslashit($upload_dir['baseurl']);
        $base_dir = trailingslashit($upload_dir['basedir']);
        $url = preg_replace('/[?#].*$/', '', (string) $url);
        $candidate = null;

        // Strip the base URL to get relative path
        if (strpos($url, $base_url) === 0) {
            $rel_path = ltrim(substr($url, strlen($base_url)), '/');
            $candidate = $base_dir . $rel_path;
        } elseif (preg_match('#/wp-content/uploads/(.+)$#', $url, $m)) {
            // Try wp-content/uploads pattern (some URLs may use different format)
            $wp_content = defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
            $candidate = $wp_content . '/uploads/' . $m[1];
        }
        if ($candidate === null) return null;

        // Canonicalise and require the real file to stay inside uploads.
        // Without this, /uploads/lisun-chat/../../../wp-config.php would escape.
        $real = realpath($candidate);
        $base_real = realpath($base_dir);
        if ($real === false || $base_real === false) return null;
        if ($real !== $base_real && strpos($real, $base_real . DIRECTORY_SEPARATOR) !== 0) return null;
        return $real;
    }

    /** Is this a real, safely-contained image that belongs to this conversation? */
    private static function is_valid_inline_image($url, $local, $session_id) {
        $upload = wp_upload_dir();
        $chat_base = realpath(rtrim($upload['basedir'], '/\\') . '/lisun-chat');
        $real = realpath($local);
        if ($chat_base === false || $real === false) return false;
        if (strpos($real, $chat_base . DIRECTORY_SEPARATOR) !== 0) return false;

        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) return false;
        $ft = wp_check_filetype($real);
        if (empty($ft['type']) || strpos($ft['type'], 'image/') !== 0) return false;
        if (!@getimagesize($real)) return false;
        if (filesize($real) > 10 * 1024 * 1024) return false;

        // Ownership: uploaded by this session, or the assistant's own PI-location pictures.
        if ($session_id !== '' && class_exists('LISUN_Online_Chat_API')
            && method_exists('LISUN_Online_Chat_API', 'is_session_upload')
            && LISUN_Online_Chat_API::is_session_upload($session_id, $url)) return true;
        if (class_exists('LISUN_Online_Chat_After_Sale')) {
            foreach (LISUN_Online_Chat_After_Sale::pi_help_images() as $h) {
                if ($h === $url) return true;
            }
        }
        return false;
    }

    /**
     * Search the lisun-chat uploads directory for a file by name.
     *
     * @param string $filename
     * @return string|null  Full local path, or null
     */
    private static function find_file_in_uploads($filename) {
        $upload_dir = wp_upload_dir();
        $base = $upload_dir['basedir'] . '/lisun-chat';
        if (!is_dir($base)) return null;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getFilename() === $filename) {
                return $file->getPathname();
            }
        }

        return null;
    }

    /**
     * Format messages as iMessage-style chat bubbles.
     */
    private static function format_transcript($messages) {
        if (empty($messages)) {
            return '<p style="color:#999;font-size:13px;text-align:center;padding:12px 0;">No conversation recorded.</p>';
        }

        $total = count($messages);
        $html = '';

        foreach ($messages as $index => $msg) {
            $is_user   = ($msg['role'] ?? '') === 'user';
            $is_last   = ($index === $total - 1);
            $timestamp = $msg['created_at'] ?? $msg['timestamp'] ?? '';

            // Parse timestamp
            if (is_numeric($timestamp) && $timestamp > 1000000000000) {
                // JavaScript millisecond timestamp
                $timestamp = gmdate('Y-m-d H:i:s', (int)($timestamp / 1000));
            }
            if ($timestamp && !is_numeric($timestamp)) {
                try {
                    $dt = new DateTime($timestamp, new DateTimeZone('Asia/Shanghai'));
                    $time = $dt->format('H:i');
                } catch (\Throwable $e) {
                    $time = '';
                }
            } else {
                $time = '';
            }

            $bubble_bg   = $is_user ? '#4ea0fa' : '#f1f5f9';
            $text_color  = $is_user ? '#ffffff' : '#334155';
            $align       = $is_user ? 'flex-end' : 'flex-start';
            $radius      = $is_user ? '16px 16px 4px 16px' : '16px 16px 16px 4px';
            $border      = $is_user ? '' : 'border:1px solid #e2e8f0;';
            $label       = $is_user ? 'Customer' : 'LISUN AI';

            // Sources (AI messages only) — attached once, under the last bubble.
            $sources_html = self::render_sources_html($msg);

            $bubbles = self::message_bubbles($msg);
            if (!$bubbles) $bubbles = [['type' => 'text', 'content' => (string) ($msg['content'] ?? '')]];
            $nb = count($bubbles);
            foreach ($bubbles as $bi => $b) {
                $content = esc_html($b['content'] ?? '');
                $content = nl2br($content);
                $content = self::render_attachments_in_text($content);
                $content = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $content);
                $margin_one = ($is_last && $bi === $nb - 1) ? '0' : (($bi === $nb - 1) ? '16px' : '4px');
                $src_one = ($bi === $nb - 1) ? $sources_html : '';
                $label_html = $bi === 0
                    ? '<div style="font-size:10px;color:#94a3b8;margin-bottom:3px;padding:0 4px;">' . esc_html($label) . ' · ' . esc_html($time) . '</div>'
                    : '';
                $html .= <<<BUBBLE
<div style="margin-bottom:{$margin_one};display:flex;flex-direction:column;align-items:{$align};">
  {$label_html}
  <div style="max-width:80%;background:{$bubble_bg};color:{$text_color};padding:10px 14px;border-radius:{$radius};font-size:14px;line-height:1.5;{$border}">
    {$content}
    {$src_one}
  </div>
</div>
BUBBLE;
            }
        }

        return $html;
    }

    /**
     * Build Visitor Info & User Journey HTML section for email.
     *
     * @param array $profile  Includes tracking fields from save_profile().
     * @return string HTML
     */
    public static function build_tracking_html($profile, $is_abandoned = false) {
        $landing_url  = $profile['landingUrl'] ?? '';
        $source_url   = $profile['sourceUrl'] ?? '';
        $referrer     = $profile['referrer'] ?? '';
        $entry_source = $profile['entrySource'] ?? '';
        $geo_city     = $profile['geoCity'] ?? '';
        $geo_region   = $profile['geoRegion'] ?? '';
        $geo_country  = $profile['geoCountry'] ?? '';
        $utm_source   = $profile['utmSource'] ?? '';
        $utm_medium   = $profile['utmMedium'] ?? '';
        $utm_campaign = $profile['utmCampaign'] ?? '';
        $page_visits  = $profile['pageVisits'] ?? null;

        // Session duration from page_visits time span (more accurate than profile firstSeen)
        $duration_sec = 0;
        $visits_array = null;
        if (!empty($page_visits)) {
            $visits_array = is_string($page_visits) ? json_decode($page_visits, true) : $page_visits;
            if (is_array($visits_array) && count($visits_array) >= 2) {
                $first_ts = $visits_array[0]['ts'] ?? 0;
                $last_ts  = $visits_array[count($visits_array) - 1]['ts'] ?? 0;
                if ($first_ts > 0 && $last_ts > $first_ts) {
                    $duration_sec = (int) (($last_ts - $first_ts) / 1000);
                }
            }
        }
        // Fallback to profile timestamps
        if ($duration_sec === 0) {
            $first = $profile['firstSeen'] ?? 0;
            $last  = $profile['lastSeen'] ?? 0;
            if ($first > 0 && $last > 0) {
                $duration_sec = max(0, (int) (($last - $first) / 1000));
            }
        }

        // Skip entirely if no tracking data captured
        if (empty($source_url) && empty($landing_url) && empty($referrer) && empty($geo_country) && empty($page_visits)) {
            return '';
        }

        // ── Entry User Journey (WPForms-style) ──
        $entry_header = '';

        // Entry date/time from landing cookie or first page visit
        $entry_date = '';
        $entry_time = '';
        if (is_array($visits_array) && !empty($visits_array)) {
            $first_ts = $visits_array[0]['ts'] ?? 0;
            if ($first_ts > 0) {
                $entry_date = gmdate('m/d/Y', (int)($first_ts / 1000));
                $entry_time = gmdate('H:i', (int)($first_ts / 1000));
            }
        }

        // Traffic source label (search engine name if identifiable)
        $source_label = ucfirst($entry_source);
        if ($entry_source === 'search' && !empty($referrer)) {
            $ref_host = parse_url($referrer, PHP_URL_HOST);
            $ref_host = preg_replace('/^www\./', '', strtolower($ref_host ?: ''));
            $engines = ['google.com' => 'Google', 'bing.com' => 'Microsoft Bing',
                        'yahoo.com' => 'Yahoo', 'baidu.com' => 'Baidu',
                        'duckduckgo.com' => 'DuckDuckGo', 'yandex.com' => 'Yandex'];
            foreach ($engines as $domain => $name) {
                if (strpos($ref_host, $domain) !== false) { $source_label = $name; break; }
            }
        }

        // Entry header block
        if (!empty($entry_date)) {
            $entry_header .= '<div style="font-size:16px;font-weight:700;color:#1c1c1e;margin-bottom:6px;">' . esc_html($entry_date) . '</div>';
        }
        if (!empty($entry_time)) {
            $entry_header .= '<div style="font-size:13px;color:#555;margin-bottom:4px;">' . esc_html($entry_time) . '</div>';
        }
        if (!empty($entry_source)) {
            $badge_colors = [
                'search'  => ['bg' => '#e8f4fd', 'fg' => '#007AFF'],
                'social'  => ['bg' => '#e8f8f0', 'fg' => '#34C759'],
                'referral'=> ['bg' => '#fff3e0', 'fg' => '#FF9500'],
                'direct'  => ['bg' => '#f0f0f0', 'fg' => '#8E8E93'],
            ];
            $badge = $badge_colors[$entry_source] ?? $badge_colors['direct'];
            $src_text = $entry_source === 'search' ? 'Search - ' . $source_label : $source_label;
            $entry_header .= '<div style="margin-bottom:6px;">';
            $entry_header .= '<span style="display:inline-block;padding:3px 10px;background:' . $badge['bg'] . ';color:' . $badge['fg'] . ';border-radius:20px;font-size:12px;font-weight:600;">' . esc_html($src_text) . '</span>';
            $entry_header .= '</div>';
        }
        if (!empty($referrer)) {
            $entry_header .= '<div style="font-size:12px;color:#999;word-break:break-all;margin-bottom:10px;">' . esc_html($referrer) . '</div>';
        }

        // ── Page Journey Timeline ──
        $journey_html = '';
        $step_count = 0;
        if (is_array($visits_array) && count($visits_array) >= 1) {
            $step_count = count($visits_array);
            $total_visits = $step_count;
            $journey_html .= '<div style="border-left:2px solid #e0e0e0;padding-left:16px;">';
            foreach ($visits_array as $i => $page) {
                $p_url   = $page['url'] ?? '';
                $p_ts    = $page['ts'] ?? 0;
                $p_title = self::page_title_from_url($p_url);
                $time_str = $p_ts > 0 ? gmdate('H:i', (int) ($p_ts / 1000)) : '';
                // Dwell time
                $dwell_str = '';
                if ($i < $total_visits - 1 && $p_ts > 0) {
                    $next_ts = $visits_array[$i + 1]['ts'] ?? 0;
                    if ($next_ts > $p_ts) {
                        $dwell = (int) (($next_ts - $p_ts) / 1000);
                        if ($dwell < 3600) {
                            $dwell_str = $dwell >= 60 ? round($dwell / 60) . ' minutes' : $dwell . ' seconds';
                        }
                    }
                }
                $is_last = ($i === $total_visits - 1);
                $dot_color = $is_last ? '#f5a623' : '#007AFF';

                $journey_html .= '<div style="margin-bottom:8px;position:relative;">';
                $journey_html .= '<div style="position:absolute;left:-22px;top:5px;width:8px;height:8px;border-radius:50%;background:' . $dot_color . ';border:2px solid #fff;"></div>';
                $journey_html .= '<div style="font-size:11px;color:#8e8e93;">' . esc_html($time_str) . '</div>';
                $journey_html .= '<div style="font-size:13px;color:#1c1c1e;">' . esc_html($p_title);
                if ($dwell_str) {
                    $journey_html .= ' <span style="font-size:10px;color:#8e8e93;">(' . esc_html($dwell_str) . ')</span>';
                }
                $journey_html .= '</div></div>';
            }
            // Last entry: widget submitted / abandoned
            $final_label = $is_abandoned ? 'widget abandoned' : 'widget submitted';
            $final_color = $is_abandoned ? '#FF9500' : '#34C759';
            $journey_html .= '<div style="margin-bottom:4px;position:relative;">';
            $journey_html .= '<div style="position:absolute;left:-22px;top:5px;width:8px;height:8px;border-radius:50%;background:' . $final_color . ';border:2px solid #fff;"></div>';
            $journey_html .= '<div style="font-size:13px;color:' . $final_color . ';font-weight:600;">' . esc_html($final_label) . '</div>';
            $journey_html .= '</div>';
            $journey_html .= '</div>';
        }

        // Summary line
        $summary_line = '';
        if ($step_count > 0 && $duration_sec > 0) {
            $mins = floor($duration_sec / 60);
            $summary_line = 'User took <strong>' . $step_count . ' steps</strong> over <strong>' . $mins . ' minutes</strong>';
        }

        // ── Secondary info rows ──
        $rows = '';

        // Source URL = page where chat was opened
        $primary_url = !empty($source_url) ? $source_url : $landing_url;
        if (!empty($primary_url)) {
            $rows .= '<tr><td style="padding:6px 0;font-weight:600;color:#555;">Chat Page</td>';
            $rows .= '<td style="padding:6px 0;word-break:break-all;"><a href="' . esc_url($primary_url) . '" style="color:#007AFF;">' . esc_html($primary_url) . '</a></td></tr>';
        }

        // UTM
        $utm_parts = [];
        if (!empty($utm_source))   $utm_parts[] = 'Source: ' . esc_html($utm_source);
        if (!empty($utm_medium))   $utm_parts[] = 'Medium: ' . esc_html($utm_medium);
        if (!empty($utm_campaign)) $utm_parts[] = 'Campaign: ' . esc_html($utm_campaign);
        if (!empty($utm_parts)) {
            $rows .= '<tr><td style="padding:6px 0;font-weight:600;color:#555;">UTM</td>';
            $rows .= '<td style="padding:6px 0;font-size:12px;">' . implode(' &middot; ', $utm_parts) . '</td></tr>';
        }

        // GEO
        $geo_parts = array_filter([$geo_city, $geo_region, $geo_country]);
        if (!empty($geo_parts)) {
            $rows .= '<tr><td style="padding:6px 0;font-weight:600;color:#555;">Location</td>';
            $rows .= '<td style="padding:6px 0;">📍 ' . esc_html(implode(', ', $geo_parts)) . '</td></tr>';
        }

        // Nothing to show
        if (empty($entry_header) && empty($journey_html)) return '';

        return <<<TRACKING
  <div style="padding:24px 32px;border-bottom:1px solid #f1f5f9;">
    <table cellpadding="0" cellspacing="0" border="0" style="margin-bottom:16px;"><tr>
      <td style="width:28px;height:28px;background-color:#2563eb;border-radius:8px;text-align:center;color:#ffffff;font-size:13px;font-weight:700;">02</td>
      <td style="padding-left:10px;font-size:16px;font-weight:700;color:#1e293b;">Customer Journey</td>
    </tr></table>
    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:18px 20px;font-size:14px;line-height:1.5;color:#334155;">
      {$entry_header}
      {$journey_html}
      <div style="margin-top:12px;font-size:12px;color:#64748b;border-top:1px solid #e2e8f0;padding-top:10px;">{$summary_line}</div>
    </div>
    <table style="width:100%;border-collapse:collapse;font-size:12px;margin-top:12px;">{$rows}</table>
  </div>
TRACKING;
    }

    /**
     * Extract a readable page title from a URL.
     *
     * @param string $url
     * @return string
     */
    private static function page_title_from_url($url) {
        $path = parse_url($url, PHP_URL_PATH);
        if (empty($path) || $path === '/') return 'Homepage';
        // Remove trailing slash and get last segment
        $path = rtrim($path, '/');
        $segments = explode('/', $path);
        $last = end($segments);
        // Remove extensions like .html .php
        $last = preg_replace('/\.(html?|php|aspx?)$/', '', $last);
        // Replace hyphens and underscores with spaces, capitalize
        $last = str_replace(['-', '_'], ' ', $last);
        $last = ucwords($last);
        return $last ?: 'Page';
    }

    /**
     * Cron callback: resend lead notifications for chat sessions that have real
     * messages but were never successfully emailed — i.e. customers who chatted
     * and then left without clicking the close/submit button (the #1 cause of
     * "unsent" leads despite SMTP working fine).
     *
     * Only touches chat sessions whose last message is older than the threshold,
     * so it never races an in-progress conversation. Idempotent via the emailSent
     * / emailMsgCount flags (same dedup as handle_close).
     *
     * @param int $limit Max sessions to process per run.
     * @return int Number of leads successfully emailed.
     */
    public static function flush_unsent_leads($limit = 20) {
        global $wpdb;
        $t_sessions = $wpdb->prefix . 'lisun_sessions';
        $t_messages = $wpdb->prefix . 'lisun_messages';
        $t_profiles = $wpdb->prefix . 'lisun_profiles';

        $after_min = (int) get_option('lisun_online_resend_after_min', 30);
        if ($after_min < 5) $after_min = 30; // floor: never resend a live chat

        $limit = max(1, (int) $limit);

        // Candidates: chat sessions with ≥1 user message, never emailed, whose
        // last message is old enough to be considered abandoned.
        $t_checks = $wpdb->prefix . 'lisun_pi_checks';
        $pending_cond = "pc.session_id IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(pc.data, '$.flow.stage')) = 'handoff_pending'";
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.id,
                    COUNT(m.id) AS msg_cnt,
                    SUM(CASE WHEN m.role = 'user' THEN 1 ELSE 0 END) AS user_cnt,
                    MAX(m.created_at) AS last_msg,
                    MAX(CASE WHEN {$pending_cond} THEN 1 ELSE 0 END) AS handoff_pending
             FROM {$t_sessions} s
             INNER JOIN {$t_messages} m ON m.session_id = s.id
             LEFT JOIN {$t_profiles} p ON p.session_id = s.id
             LEFT JOIN {$t_checks} pc ON pc.session_id = s.id
             WHERE s.source = 'chat'
               AND p.chat_preference NOT IN ('no_followup','no_quote')
               AND ((p.email_sent = 0 OR p.email_sent IS NULL) OR ({$pending_cond}))
             GROUP BY s.id
             HAVING user_cnt > 0
                AND last_msg < DATE_SUB(NOW(), INTERVAL %d MINUTE)
             ORDER BY last_msg ASC
             LIMIT %d",
            $after_min, $limit
        ), ARRAY_A);

        if (empty($rows)) return 0;

        $sent = 0;
        foreach ($rows as $r) {
            $sid       = $r['id'];
            $msg_count = (int) $r['msg_cnt'];
            $profile   = LISUN_Online_Chat_Session::get_profile($sid);
            if (!$profile) $profile = [];
            $messages  = LISUN_Online_Chat_Session::get_messages($sid);
            $is_handoff_pending = !empty($r['handoff_pending']);

            // Re-check dedup in case a manual resend won the race. Only a
            // *successful* send (emailSent=1) counts — a failed attempt leaves
            // email_msg_count equal to msg_count and used to block retries forever.
            // A handoff that failed after an earlier notification was sent is
            // still pending: keep retrying it regardless of emailSent.
            if (!$is_handoff_pending && !empty($profile['emailSent']) && (int) ($profile['emailMsgCount'] ?? 0) >= $msg_count) {
                continue;
            }

            $ok = self::send_lead_notification($sid, $profile, $messages);
            if ($ok) {
                $profile['emailSent']     = true;
                $profile['emailSentAt']   = round(microtime(true) * 1000);
                $profile['emailMsgCount'] = $msg_count;
                $last_uid = 0;
                foreach ($messages as $m) {
                    if (($m['role'] ?? '') === 'user') $last_uid = max($last_uid, (int) ($m['id'] ?? 0));
                }
                $profile['emailLastUserMsgId'] = $last_uid;
            }

            // Only recap the customer once (skip on later retries after a failure).
            if (!empty($profile['email']) && empty($profile['customerEmailSent'])) {
                $cust = self::send_customer_recap($sid, $profile, $messages);
                if ($cust) {
                    $profile['customerEmailSent']   = true;
                    $profile['customerEmailSentAt'] = round(microtime(true) * 1000);
                }
            }

            LISUN_Online_Chat_Session::save_profile($sid, $profile);
            if ($ok && $is_handoff_pending && class_exists('LISUN_Online_Chat_After_Sale')) {
                LISUN_Online_Chat_After_Sale::mark_handoff_delivered($sid);
            }

            if ($ok) {
                $sent++;
                error_log('[lisun online chat] Cron resend sent for ' . $sid . ' (' . $msg_count . ' messages)');
            } else {
                error_log('[lisun online chat] Cron resend FAILED for ' . $sid . ' (' . $msg_count . ' messages)');
            }
        }

        return $sent;
    }
}
