<?php
/**
 * Thank-You Page Template
 *
 * This template is used for the /thank-you.html page.
 * It shows a confirmation message and embeds the AI chat widget.
 *
 * Usage: Create a WordPress page with the slug "thank-you" and assign this template.
 *
 * Template Name: LISUN Thank You
 *
 * @package LISUN_Online_Chat
 */

get_header();
?>

<div style="max-width:720px;margin:60px auto;padding:0 20px;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
    <div style="text-align:center;margin-bottom:40px;">
        <div style="font-size:48px;margin-bottom:16px;">&#x2705;</div>
        <h1 style="font-size:28px;color:#1c1c1e;margin:0 0 8px;">Thank You for Your Inquiry!</h1>
        <p style="font-size:16px;color:#6e6e73;line-height:1.6;margin:0;">
            Your message has been received. Our sales team will get back to you within <strong>24 hours</strong>.
        </p>
    </div>

    <div style="background:#f5f5f7;border-radius:12px;padding:24px;margin-bottom:24px;">
        <h2 style="font-size:18px;color:#1c1c1e;margin:0 0 12px;">Need immediate assistance?</h2>
        <p style="font-size:14px;color:#6e6e73;line-height:1.5;margin:0 0 16px;">
            Chat with our AI assistant below. It can answer product questions, recommend instruments,
            and help you find technical specifications.
        </p>
        <p style="font-size:13px;color:#8e8e93;margin:0;">
            &#x1F4E7; <strong>Email:</strong> Sales@Lisungroup.com &nbsp;&middot;&nbsp;
            &#x1F4DE; <strong>Phone:</strong> +86(21)5108-3341 &nbsp;&middot;&nbsp;
            &#x1F4F1; <strong>WhatsApp:</strong> +86 138 1866 3384
        </p>
    </div>

    <?php
    // Render the AI chat widget inline
    echo do_shortcode('[lisun_chat inline="1"]');
    ?>
</div>

<script>
// Auto-open the chat widget after a short delay
(function() {
    // Restore session from cookie or URL parameter
    var urlParams = new URLSearchParams(window.location.search);
    var sid = urlParams.get('lisun_sid');
    if (sid) {
        document.cookie = 'lisun_sid=' + sid + ';path=/;max-age=86400;SameSite=Lax';
    }

    // Wait for chat widget to mount, then auto-open
    var attempts = 0;
    var interval = setInterval(function() {
        attempts++;
        if (window.LisunChat && window.LisunChat.open) {
            window.LisunChat.open();
            clearInterval(interval);
        } else if (attempts > 30) {
            clearInterval(interval);
        }
    }, 500);
})();
</script>

<?php
get_footer();
