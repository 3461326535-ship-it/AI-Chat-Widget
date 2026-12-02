/**
 * lisun online chat - FAB Loader (真正一键打开 + 消息气泡)
 * 独立 FAB 始终控制面板，React 组件自己的 FAB 被隐藏。
 * 第一次点击：加载组件 + 打开面板（一键）
 * 后续点击：切换面板开/关
 */
(function() {
  'use strict';

  if (window.__LISUN_FAB_INIT__) return;
  window.__LISUN_FAB_INIT__ = true;

  // 调试：页面可见标记
  var debugDiv = document.createElement('div');
  debugDiv.id = 'lisun-debug';
  debugDiv.style.cssText = 'display:none;position:fixed;top:0;left:0;z-index:2147483647;background:red;color:#fff;padding:4px 10px;font-size:11px;font-family:monospace;';
  debugDiv.textContent = 'FAB v1.2.15 OK';
  document.body.appendChild(debugDiv);

  var cfg = window.LISUN_CHAT_CONFIG || {};
  var loaded = false;
  var fab = null;
  var bubble = null;
  var redDot = null;
  var bubbleTimer = null;
  var proactiveShown = false;
  // ── 创建 FAB 按钮 ──
  function createFAB() {
    var btn = document.createElement('button');
    btn.id = 'lisun-fab';
    btn.setAttribute('aria-label', 'Open chat');
    // 聊天气泡图标 + 关闭图标
    btn.innerHTML = '<svg class="lisun-fab-chat-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>' +
      '<svg class="lisun-fab-close-icon" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="position:absolute;opacity:0;transform:rotate(90deg) scale(0.5);transition:transform 0.3s,opacity 0.3s;"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';

    // 红点
    var dot = document.createElement('span');
    dot.id = 'lisun-fab-dot';
    dot.style.cssText = 'display:none;position:absolute;top:-3px;right:-3px;width:10px;height:10px;background:#ff3b30;border-radius:50%;border:2px solid #fff;z-index:1;';
    btn.appendChild(dot);

    document.body.appendChild(btn);

    // 注入样式
    var s = document.createElement('style');
    s.textContent =
      '#lisun-fab{position:fixed;bottom:24px;right:24px;z-index:2147483640;width:56px;height:56px;border-radius:50%;background:'+(cfg.primaryColor||'#0088cc')+'!important;border:none;box-shadow:0 4px 16px rgba(0,0,0,0.2);cursor:pointer;display:flex;align-items:center;justify-content:center;transition:transform 0.2s,box-shadow 0.2s,opacity 0.3s;-webkit-tap-highlight-color:transparent;}' +
      '#lisun-fab:hover{transform:scale(1.08);box-shadow:0 6px 20px rgba(0,0,0,0.25);}' +
      '#lisun-fab:active{transform:scale(0.96);}' +
      '#lisun-fab.lisun-fab-open{background:#000!important;}' +
      '#lisun-fab.lisun-fab-open .lisun-fab-chat-icon{opacity:0;transform:rotate(90deg) scale(0.5);position:absolute;}' +
      '#lisun-fab.lisun-fab-open .lisun-fab-close-icon{opacity:1!important;transform:rotate(0)!important;position:static;}#lisun-fab svg,#lisun-fab svg line,#lisun-fab svg path{stroke:#fff!important;fill:none!important;}' +
      '.lisun-fab-chat-icon{transition:transform 0.3s,opacity 0.3s;}' +
      '#lisun-fab-bubble{position:fixed;bottom:92px;right:20px;z-index:2147483645;max-width:280px;background:#fff;border-radius:12px;padding:12px 36px 12px 16px;box-shadow:0 4px 16px rgba(0,0,0,0.15);font-size:13px;line-height:1.45;color:#1c1c1e;cursor:pointer;animation:lisunBubbleIn 0.35s cubic-bezier(0.34,1.56,0.64,1);transition:opacity 0.3s,transform 0.3s;display:none;}' +
      '#lisun-fab-bubble.lisun-bubble-show{display:block;}' +
      '#lisun-fab-bubble.lisun-bubble-hide{opacity:0;transform:translateY(8px);pointer-events:none;}' +
      '#lisun-fab-bubble:after{content:"";position:absolute;bottom:-8px;right:18px;width:16px;height:16px;background:#fff;transform:rotate(45deg);box-shadow:4px 4px 6px -4px rgba(0,0,0,0.1);}' +
      '#lisun-fab-bubble-close{position:absolute;top:4px;right:8px;background:none;border:none;font-size:16px;color:#c7c7cc;cursor:pointer;padding:0 4px;line-height:1;}' +
      '#lisun-fab-bubble-close:hover{color:#8e8e93;}' +
      '@keyframes lisunBubbleIn{0%{opacity:0;transform:translateY(12px) scale(0.9);}100%{opacity:1;transform:translateY(0) scale(1);}}' +
      '/* 面板圆角 */' +
      '@media(min-width:481px){#lisun-chat-root .chat-panel{border-radius:16px!important;}}' +
      '/* 隐藏 React 组件自带的 FAB，用我们的替代 */' +
      '.chat-fab{opacity:0!important;position:fixed!important;bottom:24px!important;right:24px!important;width:56px!important;height:56px!important;z-index:2147483639!important;pointer-events:all!important;}' +
      '/* 国旗和区号缩小 */' +
      '#lisun-chat-root img[src*="flagcdn"]{width:15px!important;height:11px!important}' +
      '#lisun-chat-root [class*="flex items-center gap-1"]{font-size:12px!important}' +
      '/* 下拉框提高层级 + 防裁剪（跳过带 rounded 的元素，它们需要 overflow:hidden 来保留圆角） */' +
      '#lisun-chat-root .z-\\[9999\\],.z-\\[99999\\]{z-index:2147483645!important}' +
      '' +
      '/* 输入框加高 */' +
      '#lisun-chat-root input[placeholder*="Tell us your"]{padding-top:10px!important;padding-bottom:10px!important}' +
      '#lisun-chat-root textarea.prechat-input{min-height:80px!important}' +
      '@media(max-width:480px){#lisun-fab{bottom:16px;right:16px;width:50px;height:50px;}#lisun-fab-bubble{right:8px;bottom:78px;max-width:240px;}}';
    document.head.appendChild(s);

	    // DEBUG: 诊断 FAB 图标颜色问题
	    setTimeout(function() {
	      var svgs = btn.querySelectorAll("svg");
	      for (var i = 0; i < svgs.length; i++) {
	        var cs = getComputedStyle(svgs[i]);
	        console.log("[LISUN FAB DEBUG] SVG#" + i,
	          "fill:", cs.fill,
	          "stroke:", cs.stroke,
	          "opacity:", cs.opacity,
	          "filter:", cs.filter,
	          "mixBlendMode:", cs.mixBlendMode,
	          "backgroundColor:", cs.backgroundColor
	        );
	        var el = svgs[i];
	        while (el && el !== document.body) {
	          var pcs = getComputedStyle(el);
	          if (pcs.filter !== "none" || pcs.mixBlendMode !== "normal" || pcs.opacity !== "1") {
	            console.log("[LISUN FAB DEBUG] Ancestor", el.tagName + (el.id ? "#"+el.id : "") + (el.className ? "."+el.className.split(" ")[0] : ""),
	              "filter:", pcs.filter,
	              "mixBlendMode:", pcs.mixBlendMode,
	              "opacity:", pcs.opacity
	            );
	          }
	          el = el.parentElement;
	        }
	      }
	      var bcs = getComputedStyle(btn);
	      console.log("[LISUN FAB DEBUG] Button",
	        "background:", bcs.backgroundColor,
	        "opacity:", bcs.opacity,
	        "filter:", bcs.filter,
	        "mixBlendMode:", bcs.mixBlendMode
	      );
	    }, 500);

    return btn;
  }

  // ── 创建消息气泡 ──
  function createBubble() {
    var msg = cfg.proactiveMessage || '';
    if (!msg) return null;

    var b = document.createElement('div');
    b.id = 'lisun-fab-bubble';

    var closeBtn = document.createElement('button');
    closeBtn.id = 'lisun-fab-bubble-close';
    closeBtn.setAttribute('aria-label', 'Dismiss');
    closeBtn.innerHTML = '&times;';

    var text = document.createElement('span');
    text.textContent = msg;

    b.appendChild(closeBtn);
    b.appendChild(text);
    document.body.appendChild(b);

    closeBtn.addEventListener('click', function(e) {
      e.stopPropagation();
      dismissBubble();
    });

    b.addEventListener('click', function(e) {
      if (e.target === closeBtn) return;
      dismissBubble();
      ensureLoadedThenOpen();
    });

    return b;
  }

  // ── 关闭气泡 ──
  function dismissBubble() {
    proactiveShown = false;
    if (bubbleTimer) { clearTimeout(bubbleTimer); bubbleTimer = null; }
    if (bubble) {
      bubble.classList.add('lisun-bubble-hide');
      bubble.classList.remove('lisun-bubble-show');
      setTimeout(function() {
        if (bubble) bubble.style.display = 'none';
      }, 300);
    }
  }

  // ── 显示气泡 ──
  function showBubble() {
    var panel = document.querySelector('.chat-panel');
    if (proactiveShown || (panel && panel.classList.contains('chat-panel--open'))) return;
    proactiveShown = true;
    if (bubble) {
      bubble.style.display = 'block';
      bubble.offsetHeight;
      bubble.classList.add('lisun-bubble-show');
      bubble.classList.remove('lisun-bubble-hide');
    }
    if (redDot) redDot.style.display = 'block';
  }

  // ── 辅助：通过 React 内部 FAB 同步状态，避免 React state 与 DOM 不一致 ──
  function clickReactFab() {
    var reactFab = document.querySelector('.chat-fab');
    if (reactFab) {
      reactFab.click();
      return true;
    }
    return false;
  }

  // ── 打开面板 ──
  function showPanel() {
    var panel = document.querySelector('.chat-panel');
    var isOpen = panel && panel.classList.contains('chat-panel--open');
    if (panel && !isOpen) {
      if (!clickReactFab()) {
        panel.classList.add('chat-panel--open');
        fab.classList.add('lisun-fab-open');
        fab.setAttribute('aria-label', 'Close chat');
      }
    }
    if (redDot) redDot.style.display = 'none';
    dismissBubble();
  }

  // ── 关闭面板 ──
  function hidePanel() {
    var panel = document.querySelector('.chat-panel');
    var isOpen = panel && panel.classList.contains('chat-panel--open');
    if (panel && isOpen) {
      if (!clickReactFab()) {
        panel.classList.remove('chat-panel--open');
        fab.classList.remove('lisun-fab-open');
        fab.setAttribute('aria-label', 'Open chat');
      }
    }
  }

  // ── 切换面板 ──
  function togglePanel() {
    var panel = document.querySelector('.chat-panel');
    var isOpen = panel && panel.classList.contains('chat-panel--open');
    if (isOpen) {
      hidePanel();
    } else {
      showPanel();
    }
  }

  // ── 确保组件已加载，然后切换面板 ──
  function ensureLoadedThenOpen() {
    if (!loaded) {
      loadWidget();
      return;
    }
    // 已加载，切换面板开/关
    togglePanel();
  }

  // ── FAB 点击处理 ──
  function onFabClick(e) {
    if (e) { e.stopPropagation(); }
    dismissBubble();
    ensureLoadedThenOpen();
  }

  // ── 加载 React 组件 ──
  function loadWidget() {
    if (loaded) return;
    loaded = true;

    var mountCfg = Object.assign({}, cfg, { proactiveDelay: 0, proactiveMessage: '' });

    function onReady() {
      // 等 React 渲染完再打开面板
      waitForPanel(function() {
        showPanel();
      });
    }

    if (window.LisunChat && window.LisunChat.mount) {
      window.LisunChat.mount(mountCfg);
      onReady();
      return;
    }

    // 等 UMD 加载
    var maxWait = 10000;
    var startTime = Date.now();
    var interval = setInterval(function() {
      if (window.LisunChat && window.LisunChat.mount) {
        clearInterval(interval);
        window.LisunChat.mount(mountCfg);
        onReady();
      }
      if (Date.now() - startTime > maxWait) {
        clearInterval(interval);
        loaded = false;
        console.warn('[LISUN Chat] Widget UMD failed to load within ' + maxWait/1000 + 's');
      }
    }, 200);
  }

  // ── 下拉框点击标记（选中国家后 React 删除了 DOM 元素，contains() 误判导致关面板） ──
  // 必须用 capture 阶段：React 在 bubble 阶段处理事件并同步移除下拉框 DOM，
  // 等到 bubble 阶段的 document listener 触发时，下拉框已不在 DOM 中，
  // closest() 找不到祖先 → lastDropdownClick 没设置 → 面板不会重开。
  // 选择器用 [class*="z-[9999]"] 同时匹配 z-[9999] 和 z-[99999]（Tailwind 可能只生成前者）。
  var lastDropdownClick = 0;
  document.addEventListener('click', function(e) {
    if (e.target && e.target.closest && e.target.closest('[class*="z-[9999]"]')) {
      lastDropdownClick = Date.now();
    }
  }, true); // capture phase — fires BEFORE React removes the dropdown DOM

  // ── 监听 React 面板状态变化（同步 FAB 图标） ──
  function watchPanelState() {
    var observer = new MutationObserver(function(mutations) {
      mutations.forEach(function(m) {
        if (m.type === 'attributes' && m.attributeName === 'class') {
          var panel = m.target;
          var nowOpen = panel.classList.contains('chat-panel--open');
          if (nowOpen) {
            fab.classList.add('lisun-fab-open');
            fab.setAttribute('aria-label', 'Close chat');
            if (redDot) redDot.style.display = 'none';
            dismissBubble();
          } else {
            // 500ms 内刚点过下拉框 → React 误关，重开
            if (Date.now() - lastDropdownClick < 500) {
              showPanel();
              return;
            }
            fab.classList.remove('lisun-fab-open');
            fab.setAttribute('aria-label', 'Open chat');
          }
        }
      });
    });
    // Start observing once panel exists
    var checkTimer = setInterval(function() {
      var panel = document.querySelector('.chat-panel');
      if (panel) {
        clearInterval(checkTimer);
        observer.observe(panel, { attributes: true, attributeFilter: ['class'] });
      }
    }, 200);
    // Stop checking after 10s
    setTimeout(function() { clearInterval(checkTimer); }, 10000);
  }

  // ── 等待 React 面板渲染完成 ──
  function waitForPanel(callback) {
    var attempts = 0;
    var maxAttempts = 50;
    var timer = setInterval(function() {
      attempts++;
      var panel = document.querySelector('.chat-panel');
      if (panel) {
        clearInterval(timer);
        fixStyles(); // 修复国旗、下拉等样式
        setTimeout(callback, 150);
      }
      if (attempts >= maxAttempts) {
        clearInterval(timer);
      }
    }, 100);
  }

  // ── 直接操作 DOM 修复样式（严格限定在 #lisun-chat-root 内） ──
  function fixStyles() {
    var root = document.querySelector('#lisun-chat-root');
    if (!root) {
      return;
    }

    // 面板圆角（仅桌面端）
    var panel = root.querySelector('.chat-panel');
    if (panel && window.innerWidth > 480) {
      panel.style.setProperty('border-radius', '16px', 'important');
      var header = panel.querySelector('header');
      if (header) {
        header.style.setProperty('border-radius', '16px 16px 0 0', 'important');
      }
    }

    // 缩小国旗
    var flags = root.querySelectorAll('img[src*="flagcdn"]');
    for (var i = 0; i < flags.length; i++) {
      flags[i].style.width = '15px';
      flags[i].style.height = '11px';
    }

    // 提高下拉框 z-index（限定在 root 内）
    var zElements = root.querySelectorAll('[class*="z-[99999]"], [class*="z-[9999]"]');
    for (var i = 0; i < zElements.length; i++) {
      zElements[i].style.setProperty('z-index', '2147483645', 'important');
    }

    // 下拉框父链 z-index（严格限制：只在 root 内，最多 2 层）
    // 不修改 position 属性 — 防止破坏宿主页面布局
    var dd = root.querySelector('[class*="z-[99999]"], [class*="z-[9999]"]');
    if (dd && !dd.dataset.lisunFixed) {
      var el = dd.parentElement;
      for (var lvl = 0; lvl < 2 && el && el !== root && el !== document.body; lvl++) {
        // 只调 z-index，不改 position（避免破坏宿主页面元素定位）
        var cs = getComputedStyle(el);
        if (cs.position !== 'static' || el === panel) {
          el.style.setProperty('z-index', String(50 - lvl * 10), 'important');
        }
        el = el.parentElement;
      }
      dd.dataset.lisunFixed = '1';
    }

    // 监听后续 DOM 变化（下拉框打开时才渲染）
    // 所有查询严格限定在 root 内
    var observer = new MutationObserver(function() {
      // Re-apply panel border-radius
      if (window.innerWidth > 480) {
        var p = root.querySelector('.chat-panel');
        if (p && p.style.borderRadius !== '16px') {
          p.style.setProperty('border-radius', '16px', 'important');
          var hdr = p.querySelector('header');
          if (hdr) hdr.style.setProperty('border-radius', '16px 16px 0 0', 'important');
        }
      }
      var newFlags = root.querySelectorAll('img[src*="flagcdn"]');
      for (var j = 0; j < newFlags.length; j++) {
        if (newFlags[j].style.width !== '15px') {
          newFlags[j].style.width = '15px';
          newFlags[j].style.height = '11px';
        }
      }
      var zz = root.querySelectorAll('[class*="z-[99999]"], [class*="z-[9999]"]');
      for (var k = 0; k < zz.length; k++) {
        zz[k].style.setProperty('z-index', '2147483645', 'important');
      }
      // Dropdown parent z-index (root-scoped, max 2 levels, no position override)
      var dd2 = root.querySelector('[class*="z-[99999]"], [class*="z-[9999]"]');
      if (dd2 && !dd2.dataset.lisunFixed) {
        var el2 = dd2.parentElement;
        for (var lvl2 = 0; lvl2 < 2 && el2 && el2 !== root && el2 !== document.body; lvl2++) {
          var cs2 = getComputedStyle(el2);
          if (cs2.position !== 'static' || el2 === root.querySelector('.chat-panel')) {
            el2.style.setProperty('z-index', String(50 - lvl2 * 10), 'important');
          }
          el2 = el2.parentElement;
        }
        dd2.dataset.lisunFixed = '1';
      }
    });
    observer.observe(root, { childList: true, subtree: true });
  }

  function updateDebug(msg) {
    var d = document.getElementById('lisun-debug');
    if (d) d.textContent = 'FAB v1.2.15 | ' + msg;
  }

  // ── 点击页面其他地方关闭面板 ──
  function setupOutsideClick() {
    document.addEventListener('click', function(e) {
      var panel = document.querySelector('.chat-panel');
      if (!panel || !panel.classList.contains('chat-panel--open')) return;
      if (fab && fab.contains(e.target)) return;
      if (panel.contains(e.target)) return;
      // 跳过已被 React 从 DOM 移除的元素（如下拉框选中后立即消失）
      // 必须 stopImmediatePropagation：React em 组件自己也注册了 document click
      // 监听器（在 useEffect 中），且注册顺序在我们的监听器之后。当下拉框 DOM
      // 被移除后，React 的监听器会误判为「面板外点击」而关闭面板。
      // 我们的监听器先触发，在此拦截并阻止后续 React 监听器收到此事件。
      if (!document.contains(e.target) || (Date.now() - lastDropdownClick < 500)) {
        e.stopImmediatePropagation();
        return;
      }
      if (e.target && e.target.closest && e.target.closest('.chat-fab')) return;
      hidePanel();
    });
  }


  // ── 初始化 ──
  function init() {
    // 内联模式：直接嵌入表单，不显示 FAB
    if (cfg.inline) {
      initInlineMode();
      return;
    }

    fab = createFAB();
    redDot = document.getElementById('lisun-fab-dot');
    bubble = createBubble();

    fab.addEventListener('click', onFabClick);
    setupOutsideClick();
    watchPanelState();

    var delay = Number(cfg.proactiveDelay) || 0;
    if (delay > 0 && cfg.proactiveMessage) {
      bubbleTimer = setTimeout(showBubble, delay * 1000);
    }
  }

  // ── 内联模式：面板直接显示在页面容器中 ──
  function initInlineMode() {
    // 隐藏调试标记
    var dbg = document.getElementById('lisun-debug');
    if (dbg) dbg.style.display = 'none';

    var containerId = cfg.containerId;
    if (!containerId) return;

    var container = document.getElementById(containerId);
    if (!container) return;

    // 先给容器加标记类，mount 后容器 id 会变成 lisun-chat-root
    container.classList.add('lisun-inline-root');

    // 注入内联面板样式（用 .lisun-inline-root 选择器，mount 后依然有效）
    var inlineCSS = document.createElement('style');
    inlineCSS.textContent =
      '.lisun-inline-root .chat-panel,' +
      '.lisun-inline-root .chat-panel--open{' +
        'position:relative!important;' +
        'width:100%!important;' +
        'height:520px!important;' +
        'max-height:70vh!important;' +
        'bottom:auto!important;' +
        'right:auto!important;' +
        'opacity:1!important;' +
        'transform:none!important;' +
        'pointer-events:all!important;' +
        'z-index:auto!important;' +
        'box-shadow:0 2px 12px rgba(0,0,0,0.1)!important;' +
        'border:1px solid #e5e7eb!important;' +
        'margin:0!important;' +
      '}' +
      '.lisun-inline-root .chat-fab{display:none!important;}' +
      '.lisun-inline-root .fab-tooltip{display:none!important;}' +
      '.lisun-inline-root{overflow:visible!important;}' +
      '@media(max-width:480px){' +
        '.lisun-inline-root .chat-panel,' +
        '.lisun-inline-root .chat-panel--open{' +
          'height:80vh!important;' +
          'max-height:80vh!important;' +
          'border-radius:16px!important;' +
        '}' +
      '}';
    document.head.appendChild(inlineCSS);

    // 直接调用 UMD mount，它会找到容器并渲染
    function doMount() {
      window.LisunChat.mount(cfg);
      // mount 后自动打开面板（React 初始状态是关闭的，需要点一下 FAB）
      var openAttempts = 0;
      var openTimer = setInterval(function() {
        openAttempts++;
        var reactFab = document.querySelector('.chat-fab');
        if (reactFab) {
          reactFab.click();
          clearInterval(openTimer);
        }
        if (openAttempts >= 80) clearInterval(openTimer);
      }, 100);
    }

    if (window.LisunChat && window.LisunChat.mount) {
      doMount();
    } else {
      // UMD 还没加载，等它加载完再 mount
      var waitTimer = setInterval(function() {
        if (window.LisunChat && window.LisunChat.mount) {
          clearInterval(waitTimer);
          doMount();
        }
      }, 100);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
