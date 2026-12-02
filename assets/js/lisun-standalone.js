/**
 * lisun online chat - Standalone Embed Script (One-click open)
 * For embedding the chat widget on non-WordPress sites.
 *
 * Usage:
 *   <script>
 *   window.lisunChatConfig = {
 *       widgetUrl: 'https://your-site.com/wp-content/plugins/lisun-online-chat/assets/js/lisun-chat.umd.js',
 *       cssUrl:    'https://your-site.com/wp-content/plugins/lisun-online-chat/assets/css/lisun-chat.css',
 *       apiUrl:    'https://your-site.com/wp-json/lisun/v1',
 *       primaryColor: '#0088cc',
 *       headerTitle: 'Customer Support',
 *       headerSubtitle: "We're online and here to help!",
 *       logoUrl: 'https://your-site.com/wp-content/plugins/lisun-online-chat/assets/logo.png'
 *   };
 *   </script>
 *   <script src="https://your-site.com/wp-content/plugins/lisun-online-chat/assets/js/lisun-standalone.js"></script>
 */
(function() {
  'use strict';

  if (window.__LISUN_STANDALONE_INIT__) return;
  window.__LISUN_STANDALONE_INIT__ = true;

  var cfg = window.lisunChatConfig || {};
  var primaryColor = cfg.primaryColor || '#0088cc';
  var widgetUrl = cfg.widgetUrl || '';
  var cssUrl = cfg.cssUrl || '';

  // Validate required URL
  if (!widgetUrl) {
    console.warn('[LISUN Chat] Missing widgetUrl in lisunChatConfig. Set it to the URL of lisun-chat.umd.js');
    return;
  }

  // Load CSS
  if (cssUrl) {
    var link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = cssUrl;
    document.head.appendChild(link);
  }

  // ── Create FAB button ──
  function createFAB() {
    var fab = document.createElement('button');
    fab.id = 'lisun-fab';
    fab.setAttribute('aria-label', 'Open chat');
    fab.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>';
    document.body.appendChild(fab);

    // Inject FAB styles
    var style = document.createElement('style');
    style.textContent =
      '#lisun-fab{position:fixed;bottom:24px;right:24px;z-index:999997;width:56px;height:56px;border-radius:50%;background:' + primaryColor + ';border:none;box-shadow:0 4px 16px rgba(0,0,0,0.2);cursor:pointer;display:flex;align-items:center;justify-content:center;transition:transform 0.2s,box-shadow 0.2s,opacity 0.3s;-webkit-tap-highlight-color:transparent;}' +
      '#lisun-fab:hover{transform:scale(1.08);box-shadow:0 6px 20px rgba(0,0,0,0.25);}' +
      '#lisun-fab:active{transform:scale(0.96);}' +
      '#lisun-fab.lisun-fab-hidden{opacity:0;pointer-events:none;transform:scale(0.5);}' +
      '@media(max-width:480px){#lisun-fab{bottom:16px;right:16px;width:50px;height:50px;}}';
    document.head.appendChild(style);

    return fab;
  }

  // ── Auto-open panel after React widget mounts ──
  function autoOpenPanel() {
    var attempts = 0;
    var maxAttempts = 50;
    var timer = setInterval(function() {
      attempts++;
      var reactFab = document.querySelector('.chat-fab');
      if (reactFab && reactFab.offsetParent !== null) {
        clearInterval(timer);
        setTimeout(function() { reactFab.click(); }, 100);
      }
      if (attempts >= maxAttempts) {
        clearInterval(timer);
      }
    }, 100);
  }

  // ── Load widget and auto-open ──
  function loadWidget() {
    if (window.__LISUN_WIDGET_LOADING__) return;
    window.__LISUN_WIDGET_LOADING__ = true;

    var fab = document.getElementById('lisun-fab');

    // If widget is already loaded, just mount
    if (window.LisunChat && window.LisunChat.mount) {
      window.LisunChat.mount(cfg);
      if (fab) fab.classList.add('lisun-fab-hidden');
      autoOpenPanel();
      return;
    }

    var script = document.createElement('script');
    script.src = widgetUrl;
    script.onload = function() {
      if (window.LisunChat && window.LisunChat.mount) {
        window.LisunChat.mount(cfg);
        if (fab) fab.classList.add('lisun-fab-hidden');
        autoOpenPanel();
      } else {
        console.error('[LISUN Chat] Widget script loaded but LisunChat.mount not found.');
      }
    };
    script.onerror = function() {
      console.error('[LISUN Chat] Failed to load widget script from: ' + widgetUrl);
      if (fab) {
        fab.style.opacity = '1';
        fab.style.pointerEvents = 'auto';
      }
      window.__LISUN_WIDGET_LOADING__ = false;
    };
    document.body.appendChild(script);
  }

  // ── Init on DOM ready ──
  function init() {
    var fab = createFAB();
    fab.addEventListener('click', loadWidget);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
