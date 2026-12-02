=== lisun online chat ===
Contributors: lisunelectronics
Tags: chat, chatbot, ai, customer support, lead capture, deepseek
Requires at least: 5.8
Tested up to: 6.7
Stable tag: 1.2.19
Requires PHP: 7.4
License: GPL-2.0+
License URI: https://www.gnu.org/licenses/gpl-2.0.html

AI-powered customer support chatbot with automatic lead capture for LISUN Electronics. Powered by DeepSeek AI with RAG product search.

== Description ==

lisun online chat adds an intelligent chatbot to your WordPress site that answers customer questions about lighting and electrical testing instruments, collects lead information, and notifies your sales team via email.

**Features:**

* AI-powered chat with DeepSeek LLM and RAG product search
* Automatic lead capture (name, email, company, phone, country, product interests)
* iMessage-style chat widget with floating action button
* Admin leads management page with status tracking and CSV export
* HTML email notifications with conversation transcript
* Configurable SMTP settings for email delivery
* Embed via shortcode `[lisun_chat]` or auto-embed on all pages
* Standalone JavaScript snippet for non-WordPress sites
* 2500+ product catalog with model number detection
* Responsive design for mobile and desktop

== Installation ==

1. Upload the `lisun-online-chat` folder to `/wp-content/plugins/`
2. Activate the plugin through the 'Plugins' menu
3. Go to **LISUN Chat → Settings** and configure:
   * DeepSeek API Key (required for AI responses)
   * Email notification recipients
   * SMTP server settings (optional, uses WordPress default if blank)
4. Use the shortcode `[lisun_chat]` on any page or enable auto-embed

== Usage ==

**Shortcode:**
`[lisun_chat]` — Embed the chat widget on any page or post.

**PHP Template:**
`<?php if (function_exists('lisun_chat_embed')) lisun_chat_embed(); ?>`

**External Site Embed:**
Copy this snippet into any HTML page:

<script>
window.lisunChatConfig = {
    widgetUrl: 'https://your-site.com/wp-content/plugins/lisun-online-chat/assets/js/lisun-chat.umd.js',
    cssUrl:    'https://your-site.com/wp-content/plugins/lisun-online-chat/assets/css/lisun-chat.css',
    apiUrl:    'https://your-site.com/wp-json/lisun/v1',
    primaryColor: '#0088cc'
};
</script>
<script src="https://your-site.com/wp-content/plugins/lisun-online-chat/assets/js/lisun-standalone.js"></script>

== Configuration ==

**Email Notifications:**
Configure sender name, sender email, and recipient addresses for lead notifications.

**SMTP Server (Optional):**
Set up an external SMTP server (e.g., QQ Mail, Gmail) for reliable email delivery. Leave blank to use WordPress default mail settings.

**DeepSeek API:**
Enter your DeepSeek API key and adjust model parameters (temperature, max tokens).

**Chat Behavior:**
Control inactivity nudge timing, auto-close delay, history window size, and the AI system prompt.

**Widget Appearance:**
Customize primary color, logo, header text, and all chat messages.

**Embed Settings:**
Enable auto-embed on all pages or exclude specific page IDs.

== Leads Management ==

View all captured leads at **LISUN Chat → Leads**. Features:

* List view with name, email, company, phone, products, and status
* Filter by status: New, Contacted, Converted
* Detail view with full customer profile and conversation transcript
* Update lead status with one click
* Export all leads to CSV

== Frequently Asked Questions ==

= Does this require a DeepSeek API key? =

Yes. Sign up at https://platform.deepseek.com to get an API key. The chatbot uses DeepSeek for intelligent responses.

= Can I use this without AI? =

The plugin includes a fallback regex engine for basic Q&A, but the AI-powered responses require a DeepSeek API key.

= Where is lead data stored? =

All leads, messages, and sessions are stored in your WordPress database in custom tables (wp_lisun_sessions, wp_lisun_messages, wp_lisun_profiles).

= Is pricing information disclosed to customers? =

No. The AI is configured to never disclose pricing. All pricing inquiries are redirected to lead capture.

== Changelog ==

= 1.0.0 =
* Initial release
* AI chat with DeepSeek RAG
* Lead capture and management
* Email notifications with SMTP support
* Shortcode and standalone JS embed
* Admin settings and leads pages
