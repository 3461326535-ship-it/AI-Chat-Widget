(function(){
  console.log('[lisun-upload] Loaded');
  var injected = false, selectedFile = null, previewUrl = null, pendingImages = null, pendingDocuments = null;

  /* ── Helpers ── */

  function getFileIcon(filename) {
    var ext = (filename || '').split('.').pop().toLowerCase();
    // PDF icon (red)
    if (ext === 'pdf') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="#ef4444"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6z"/><polyline points="14 2 14 8 20 8" fill="none" stroke="#ef4444" stroke-width="1.5"/><line x1="8" y1="13" x2="16" y2="13" stroke="#ef4444" stroke-width="1.5"/><line x1="8" y1="17" x2="12" y2="17" stroke="#ef4444" stroke-width="1.5"/></svg>';
    }
    // DOCX icon (blue)
    if (ext === 'docx' || ext === 'doc') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="#2563eb"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6z"/><polyline points="14 2 14 8 20 8" fill="none" stroke="#2563eb" stroke-width="1.5"/><line x1="8" y1="13" x2="16" y2="13" stroke="#2563eb" stroke-width="1.5"/><line x1="8" y1="17" x2="12" y2="17" stroke="#2563eb" stroke-width="1.5"/></svg>';
    }
    // XLSX icon (green)
    if (ext === 'xlsx' || ext === 'xls') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="#16a34a"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6z"/><polyline points="14 2 14 8 20 8" fill="none" stroke="#16a34a" stroke-width="1.5"/><line x1="8" y1="13" x2="16" y2="13" stroke="#16a34a" stroke-width="1.5"/><line x1="8" y1="17" x2="12" y2="17" stroke="#16a34a" stroke-width="1.5"/></svg>';
    }
    // TXT icon (gray)
    if (ext === 'txt' || ext === 'csv') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="#6b7280"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6z"/><polyline points="14 2 14 8 20 8" fill="none" stroke="#6b7280" stroke-width="1.5"/><line x1="8" y1="13" x2="16" y2="13" stroke="#6b7280" stroke-width="1.5"/><line x1="8" y1="17" x2="12" y2="17" stroke="#6b7280" stroke-width="1.5"/></svg>';
    }
    // Generic file icon
    return '<svg width="18" height="18" viewBox="0 0 24 24" fill="#6b7280"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6z"/><polyline points="14 2 14 8 20 8" fill="none" stroke="#6b7280" stroke-width="1.5"/></svg>';
  }

  function formatFileSize(bytes) {
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1048576) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / 1048576).toFixed(1) + ' MB';
  }

  /* ── Image/Document Rendering in Chat Bubbles ── */

  function renderAttachments() {
    var all = document.querySelectorAll('[class*="msg-bubble"] [class*="text-"]');
    all.forEach(function(el){
      if (el.dataset.ir) return;
      el.dataset.ir = '1';
      var h = el.innerHTML;
      var changed = false;
      // Render images
      if (h.indexOf('[Image](') !== -1) {
        h = h.replace(/\[Image\]\(([^)]+)\)/g, function(m,url){
          return '<br><div class="lisun-img-card">' +
            '<img src="'+url+'" class="lisun-img-thumb" alt="" title="Click to view larger image">' +
            '<span class="lisun-img-label">📷 Image</span></div>';
        });
        changed = true;
      }
      // Render documents (format: [Document](url|filename) or legacy [Document](filename))
      if (h.indexOf('[Document](') !== -1) {
        h = h.replace(/\[Document\]\(([^)]+)\)/g, function(m,content){
          var parts = content.split('|');
          var filename = parts[1] || parts[0]; // parts[0] is url, parts[1] is filename
          var ext = (filename || '').split('.').pop().toLowerCase();
          return '<br><span class="lisun-doc-badge lisun-doc-badge--' + ext + '">' +
            getFileIcon(filename) +
            '<span class="lisun-doc-badge-name">' + filename + '</span></span>';
        });
        changed = true;
      }
      if (changed) el.innerHTML = h;
    });
  }
  new MutationObserver(function(){ renderAttachments(); }).observe(document.body, {childList:true,subtree:true});

  /* ── Image lightbox: click a chat image to view it full-size ── */

  function lisunOpenLightbox(src) {
    var lb = document.getElementById('lisun-img-lightbox');
    if (!lb) {
      lb = document.createElement('div');
      lb.id = 'lisun-img-lightbox';
      lb.className = 'lisun-img-lightbox';
      lb.innerHTML = '<img class="lisun-img-lightbox-img" alt="">' +
        '<span class="lisun-img-lightbox-close" role="button" aria-label="Close">×</span>';
      document.body.appendChild(lb);
      // The chat widget closes itself on a document mousedown "outside" its panel.
      // The lightbox lives on <body>, so stop those events in the capture phase —
      // otherwise closing the picture also closes the chat window.
      ['mousedown', 'pointerdown', 'touchstart'].forEach(function(evt){
        lb.addEventListener(evt, function(e){ e.stopPropagation(); }, true);
      });
      lb.addEventListener('click', function(e){ e.stopPropagation(); e.preventDefault(); lb.style.display = 'none'; }, true);
      document.addEventListener('keydown', function(e){ if (e.key === 'Escape') lb.style.display = 'none'; });
    }
    var big = lb.querySelector('.lisun-img-lightbox-img');
    big.src = src;
    lb.style.display = 'flex';
  }
  document.addEventListener('click', function(e){
    var t = e.target;
    if (t && t.classList && t.classList.contains('lisun-img-thumb')) {
      e.preventDefault();
      lisunOpenLightbox(t.currentSrc || t.src);
    }
  });

  /* ── Inject Upload UI ── */

  function injectUploadBtn(){
    var inp = document.querySelector('[placeholder="Tell us your inquiry"]');
    if(!inp){ setTimeout(injectUploadBtn,500); return; }
    var fm = inp.closest('form');
    if(!fm || injected) return;
    injected = true;
    console.log('[lisun-upload] Form found');

    var fi = document.createElement('input');
    fi.type = 'file'; fi.accept = 'image/*,.pdf,.docx,.doc,.xlsx,.xls,.txt,.csv'; fi.style.display = 'none';
    fm.appendChild(fi);

    var sb = fm.querySelector('button[type="submit"]');
    var btn = document.createElement('button');
    btn.type = 'button'; btn.title = 'Attach file';
    btn.style.cssText = 'background:none;border:none;cursor:pointer;padding:2px 4px;color:#9ca3af;flex-shrink:0;';
    btn.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.44 11.05l-9.19 9.19a6 6 0 01-8.49-8.49l9.19-9.19a4 4 0 015.66 5.66l-9.2 9.19a2 2 0 01-2.83-2.83l8.49-8.48"/></svg>';
    sb.before(btn);
    btn.addEventListener('mouseenter', function(){ btn.style.color = '#0088cc'; });
    btn.addEventListener('mouseleave', function(){ btn.style.color = '#9ca3af'; });

    var pv = document.createElement('div');
    pv.id = 'lisun-img-preview';
    pv.style.cssText = 'display:none;padding:4px 0;';
    fm.parentElement.insertBefore(pv, fm);

    btn.addEventListener('click', function(){ fi.click(); });

    /* ── File Selection: Preview ── */

    fi.addEventListener('change', function(e){
      if(e.target.files.length > 0){
        selectedFile = e.target.files[0];
        var isImage = selectedFile.type.indexOf('image/') === 0;

        if (isImage) {
          previewUrl = URL.createObjectURL(selectedFile);
          pv.innerHTML = '<div style="position:relative;display:inline-block;margin:2px;"><img src="'+previewUrl+'" style="max-height:60px;border-radius:6px;border:1px solid #e5e5ea;"><button class="lisun-remove-img" style="position:absolute;top:-6px;right:-6px;background:#ef4444;color:#fff;border:none;border-radius:50%;width:18px;height:18px;cursor:pointer;font-size:11px;line-height:1;">x</button></div>';
        } else {
          // Document preview — show filename + icon
          previewUrl = null;
          var icon = getFileIcon(selectedFile.name);
          pv.innerHTML = '<div class="lisun-doc-preview">' +
            icon +
            '<span class="lisun-doc-preview-name">' + selectedFile.name + '</span>' +
            '<span class="lisun-doc-preview-size">' + formatFileSize(selectedFile.size) + '</span>' +
            '<button class="lisun-remove-img" style="background:#ef4444;color:#fff;border:none;border-radius:50%;width:18px;height:18px;cursor:pointer;font-size:11px;line-height:1;flex-shrink:0;">x</button></div>';
        }
        pv.style.display = 'block';

        var removeBtn = pv.querySelector('.lisun-remove-img');
        if (removeBtn) {
          removeBtn.addEventListener('click', function(){
            selectedFile = null;
            if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
            pv.style.display = 'none'; pv.innerHTML = ''; fi.value = '';
          });
        }
      }
    });

    /* ── Form Submit: Upload + Re-submit ── */

    var ns = Object.getOwnPropertyDescriptor(inp.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype, 'value').set;

    fm.addEventListener('submit', function(e){
      if(!selectedFile) return;
      e.preventDefault(); e.stopPropagation();
      var msg = inp.value.trim();
      // 只发图片、不写字时，原来的 `if(!msg) return;` 会让整个提交静默失效：
      // 上面已经 preventDefault() 拦掉了正常发送，这里又直接返回，什么都不发生。
      // 线上表现就是"点了发送没反应"。没有文字时给一句占位，让图片照常发出去。
      if(!msg) msg = 'Please look at this image.';
      var fd = new FormData(); fd.append('file', selectedFile);
      var base = (window.LISUN_CHAT_CONFIG && window.LISUN_CHAT_CONFIG.apiUrl) || '/wp-json/lisun/v1';
      fetch(base + '/upload', { method:'POST', credentials:'include', body:fd })
        .then(function(r){ return r.json(); })
        .then(function(d){
          if(d.error){ alert(d.error); return; }

          if (d.type === 'document') {
            // ── Document upload ──
            pendingDocuments = [{
              url: d.url,
              filename: d.filename,
              mime: d.mime,
              text: d.text
            }];
            selectedFile = null;
            if (previewUrl) { URL.revokeObjectURL(previewUrl); previewUrl = null; }
            pv.style.display = 'none'; pv.innerHTML = '';
            ns.call(inp, msg + '\n\n[Document](' + d.url + '|' + d.filename + ')');
            inp.dispatchEvent(new Event('input', {bubbles:true}));
            setTimeout(function(){ fm.dispatchEvent(new Event('submit', {bubbles:true, cancelable:true})); }, 100);
          } else {
            // ── Image upload (existing behavior) ──
            pendingImages = [d.url];
            selectedFile = null;
            if(previewUrl){ URL.revokeObjectURL(previewUrl); previewUrl = null; }
            pv.style.display = 'none'; pv.innerHTML = '';
            ns.call(inp, msg + '\n\n[Image](' + d.url + ')');
            inp.dispatchEvent(new Event('input', {bubbles:true}));
            setTimeout(function(){ fm.dispatchEvent(new Event('submit', {bubbles:true, cancelable:true})); }, 100);
          }
        })
        .catch(function(err){ alert('Upload failed: ' + err.message); });
    }, true);
  }

  /* ── Fetch Monkey-Patch: Inject Attachments into /chat API Calls ── */

  var of = window.fetch;
  window.fetch = function(url, opts){
    var us = typeof url === 'string' ? url : (url.url || '');
    if(us.indexOf('/chat') !== -1 && us.indexOf('/chat/close') === -1 && opts && opts.body){
      try {
        var b = JSON.parse(opts.body);
        var changed = false;
        if (pendingDocuments && pendingDocuments.length) {
          b.documents = pendingDocuments;
          console.log('[lisun-upload] Injected docs:', pendingDocuments);
          pendingDocuments = null;
          changed = true;
        }
        if (pendingImages && pendingImages.length) {
          b.images = pendingImages;
          console.log('[lisun-upload] Injected images:', pendingImages);
          pendingImages = null;
          changed = true;
        }
        if (changed) opts.body = JSON.stringify(b);
      } catch(e){}
    }
    return of.call(this, url, opts);
  };

  injectUploadBtn();
  setInterval(renderAttachments, 1000);

  /* ── Abandoned Form Auto-Save ── */
  (function() {
    var saveTimer = null;
    var savedFields = {};
    var formActive = false;

    function savePartial() {
      // Collect ALL text-like inputs in the pre-chat form (direct .prechat-input or inside one)
      var containers = document.querySelectorAll('#lisun-chat-root .prechat-input');
      if (!containers.length) return;

      var fields = {};
      var hasContent = false;

      containers.forEach(function(el) {
        // Get the actual input element (might be the element itself or a child)
        var inp = el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' ? el : el.querySelector('input, textarea');
        if (!inp) return;

        var val = inp.value.trim();
        if (!val) return;
        hasContent = true;
        var ph = (inp.placeholder || '').toLowerCase();
        var type = (inp.type || '').toLowerCase();
        var key = '';

        // Match by input type + placeholder signature
        if (type === 'email') key = 'email';
        else if (type === 'tel') key = 'phone';
        else if (inp.tagName === 'TEXTAREA') key = 'message';
        else if (ph.indexOf('john') !== -1) key = 'firstName';
        else if (ph.indexOf('smith') !== -1) key = 'lastName';
        else if (ph.indexOf('company') !== -1) key = 'company';
        else return; // unknown field

        if (key) fields[key] = val;
      });

      if (!hasContent) return;

      // Only save if something changed
      var changed = false;
      for (var k in fields) {
        if (fields[k] !== savedFields[k]) { changed = true; break; }
      }
      if (!changed) return;

      savedFields = fields;
      console.log('[lisun-upload] Saving partial:', fields);
      var base = (window.LISUN_CHAT_CONFIG && window.LISUN_CHAT_CONFIG.apiUrl) || '/wp-json/lisun/v1';
      fetch(base + '/lead/partial', {
        method: 'POST',
        credentials: 'include',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({fields: fields})
      }).then(function(r){ return r.json(); }).then(function(d){
        console.log('[lisun-upload] Partial saved:', d);
      }).catch(function(e){
        console.log('[lisun-upload] Partial save failed:', e);
      });
    }

    // Attach auto-save listeners to pre-chat form inputs
    function attachFormListeners() {
      var containers = document.querySelectorAll('#lisun-chat-root .prechat-input');
      if (containers.length < 4) return;
      containers.forEach(function(el) {
        // Get the actual input (might be the .prechat-input itself or a child)
        var inp = el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' ? el : el.querySelector('input, textarea');
        if (!inp || inp.dataset.lisunAbandon) return;
        inp.dataset.lisunAbandon = '1';
        inp.addEventListener('blur', function() {
          clearTimeout(saveTimer);
          saveTimer = setTimeout(savePartial, 1500);
        });
        inp.addEventListener('input', function() {
          clearTimeout(saveTimer);
          saveTimer = setTimeout(savePartial, 3000);
        });
      });
      if (!formActive) {
        formActive = true;
        console.log('[lisun-upload] Abandoned form tracking started');
      }
    }

    // Strategy 1: MutationObserver for React rendering
    var obs = new MutationObserver(function() {
      attachFormListeners();
      // Form closed — reset
      var currentInputs = document.querySelectorAll('#lisun-chat-root .prechat-input');
      if (currentInputs.length === 0 && formActive) {
        formActive = false;
        savedFields = {};
        console.log('[lisun-upload] Form closed, tracking reset');
      }
    });
    obs.observe(document.body, {childList: true, subtree: true});

    // Strategy 2: Polling fallback (every 2s) — catches any missed MutationObserver events
    setInterval(attachFormListeners, 2000);
  })();
})();
