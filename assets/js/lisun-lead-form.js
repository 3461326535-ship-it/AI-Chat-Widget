/**
 * LISUN Lead Form — Dynamic JS Handler
 *
 * Handles the standalone lead form (WPForms replacement):
 * - Reads field config from window.LISUN_LEAD_FORM_CONFIG
 * - Dynamic validation based on field config
 * - Country code dropdown (phone picker)
 * - AJAX submission to /wp-json/lisun/v1/lead
 * - Auto-open FAB panel after successful submission
 *
 * No React dependency — pure vanilla JS.
 */
// ── Global functions (defined before IIFE so inline onclick always works) ──
window.__lisunLeadFormToggle = function(btn) {
  var list = btn.parentNode.querySelector('.iti__country-list');
  if (list) list.style.display = (list.style.display === 'block') ? 'none' : 'block';
};
window.__lisunLeadFormSelect = function(iso, code, placeholder) {
  var fn = window.__lisunLeadFormSelect_country;
  if (fn) fn({ iso: iso, code: code, placeholder: placeholder });
};

(function() {
  'use strict';

  if (window.__LISUN_LEAD_FORM_INIT__) return;
  window.__LISUN_LEAD_FORM_INIT__ = true;

  var cfg = window.LISUN_LEAD_FORM_CONFIG || {};
  var API_BASE = cfg.apiUrl || '/wp-json/lisun/v1';

  // ── State ──
  var selectedCountry = { iso: 'CN', code: '+86', placeholder: '138 0000 0000' };
  var submitting = false;

  // ── Helper: API fetch ──
  function apiUrl(path) {
    return API_BASE + path;
  }

  // ── Auto-detect country ──
  function detectCountry() {
    fetch('/wp-content/plugins/lisun-online-chat/geo.php',{cache:'no-cache'}).then(function(r){return r.json()}).then(function(d){
      if (d.country_code) setCountryByIso(d.country_code);
    }).catch(function(){});
  }


  function setCountryByIso(iso) {
    var form = document.getElementById('lisun-lead-form');
    if (!form) return;
    var list = form.querySelector('.iti__country-list');
    if (list) {
      var item = list.querySelector('[data-iso="' + iso.toUpperCase() + '"]');
      if (item) {
        selectCountry({
          iso: item.getAttribute('data-iso'),
          code: item.getAttribute('data-code'),
          placeholder: item.getAttribute('data-placeholder')
        });
        return;
      }
    }
    var flagImg = form.querySelector('.iti__selected-flag .iti__flag-img');
    if (flagImg) { flagImg.src = 'https://flagcdn.com/w20/' + iso.toLowerCase() + '.png'; flagImg.alt = iso; }
  }

  function selectCountry(c) {
    selectedCountry = c;
    var form = document.getElementById('lisun-lead-form');
    if (!form) return;

    var flagImg = form.querySelector('.iti__selected-flag .iti__flag-img');
    if (flagImg) {
      flagImg.src = 'https://flagcdn.com/w20/' + c.iso.toLowerCase() + '.png';
      flagImg.alt = c.iso;
    }

    var list = form.querySelector('.iti__country-list');
    if (list) {
      var items = list.querySelectorAll('.iti__country');
      for (var i = 0; i < items.length; i++) {
        items[i].classList.toggle('lisun-active', items[i].getAttribute('data-iso') === c.iso);
      }
    }
  }

  window.__lisunLeadFormSelect_country = function(c) { selectCountry(c); };

  function initPhoneDropdowns() {
    document.addEventListener('click', function(e) {
      var lists = document.querySelectorAll('.iti__country-list');
      for (var i = 0; i < lists.length; i++) {
        var list = lists[i];
        var flagBtn = list.parentNode.querySelector('.iti__selected-flag');
        // Guard: flagBtn may be null if this list belongs to a different widget
        if (!flagBtn) continue;
        if (!flagBtn.contains(e.target) && !list.contains(e.target)) {
          list.style.display = 'none';
        }
      }
    });
  }

  // ── Auto-populate hidden fields on page load ──
  function autoFillHiddenFields() {
    var form = document.getElementById('lisun-lead-form');
    if (!form) return;
    var hiddens = form.querySelectorAll('input[type="hidden"][data-auto]');
    for (var i = 0; i < hiddens.length; i++) {
      var el = hiddens[i];
      var expr = el.getAttribute('data-auto');
      if (!expr) continue;
      try {
        // Only auto-fill if the field is empty (server may have pre-filled it)
        if (!el.value) {
          var val = (new Function('return ' + expr))();
          if (val !== null && val !== undefined) {
            el.value = val;
          }
        }
      } catch(e) {
        // Silently skip invalid expressions
      }
    }
  }

  // ── Dynamic form validation (reads from config) ──
  function getFieldConfig() {
    return (cfg && cfg.fields && cfg.fields.length) ? cfg.fields : null;
  }

  function validateForm(form) {
    var fields = getFieldConfig();

    if (fields) {
      // ── Dynamic validation (config-driven) ──
      for (var i = 0; i < fields.length; i++) {
        var f = fields[i];
        if (f.hidden) continue;
        if (!f.required) continue;

        var input = form.querySelector('[name="' + f.name + '"]');
        if (!input) continue;
        if (!input.value.trim()) {
          var label = f.label || f.name;
          showStatus('error', 'Please fill in ' + label + '.');
          if (input) input.focus();
          return false;
        }

        // Email format check (RFC 5322 simplified)
        if (f.type === 'email') {
          var emailVal = input.value.trim();
          // More thorough regex: no angle brackets, no quotes, no commas, no semicolons
          if (!/^[^\s@<>",;]+@[^\s@<>",;]+\.[^\s@<>",;]{2,}$/i.test(emailVal)) {
            showStatus('error', 'Please enter a valid email address.');
            input.focus();
            return false;
          }
          // Domain must have at least one dot and a valid TLD
          var domainPart = emailVal.split('@')[1];
          if (!domainPart || !/\.[a-z]{2,}$/i.test(domainPart)) {
            showStatus('error', 'Please enter a valid email address.');
            input.focus();
            return false;
          }
        }

        // Phone format check (client-side pre-check, full validation on server)
        if (f.type === 'phone') {
          var phoneVal = input.value.trim();
          // Strip spaces, dashes, parentheses for length check
          var digitsOnly = phoneVal.replace(/[\s\-.()]/g, '');
          // With country code attached by JS, expect 8-16 digits total
          if (digitsOnly.length < 5) {
            var label = f.label || 'Phone';
            showStatus('error', 'Please enter a complete ' + label.toLowerCase() + ' number.');
            input.focus();
            return false;
          }
          if (digitsOnly.length > 16) {
            showStatus('error', 'Phone number is too long. Please check.');
            input.focus();
            return false;
          }
          // Should contain mostly digits (after stripping common separators)
          if (/[^\d+\s\-.()]/.test(phoneVal)) {
            showStatus('error', 'Phone number contains invalid characters.');
            input.focus();
            return false;
          }
        }
      }
    } else {
      // ── Fallback validation (hardcoded fields) ──
      var requiredNames = ['first_name', 'last_name', 'company', 'phone', 'email', 'message'];
      for (var i = 0; i < requiredNames.length; i++) {
        var input = form.querySelector('[name="' + requiredNames[i] + '"]');
        if (!input) {
          // Try camelCase variant (old form)
          input = form.querySelector('[name="' + requiredNames[i].replace(/_([a-z])/g, function(_,c){return c.toUpperCase()}) + '"]');
        }
        if (!input) continue;
        if (!input.value.trim()) {
          showStatus('error', 'Please fill in all required fields.');
          if (input) input.focus();
          return false;
        }
      }

      var emailInput = form.querySelector('[type="email"]');
      if (emailInput && emailInput.value.trim()) {
        var ev = emailInput.value.trim();
        if (!/^[^\s@<>",;]+@[^\s@<>",;]+\.[^\s@<>",;]{2,}$/i.test(ev)) {
          showStatus('error', 'Please enter a valid email address.');
          emailInput.focus();
          return false;
        }
      }

      // Phone basic pre-check in fallback mode
      var phoneInput = form.querySelector('[name="phone"], [type="tel"]');
      if (phoneInput && phoneInput.value.trim()) {
        var pv = phoneInput.value.trim();
        var pd = pv.replace(/[\s\-.()]/g, '');
        if (pd.length < 5) {
          showStatus('error', 'Please enter a complete phone number.');
          phoneInput.focus();
          return false;
        }
        if (pd.length > 16) {
          showStatus('error', 'Phone number is too long. Please check.');
          phoneInput.focus();
          return false;
        }
        if (/[^\d+\s\-.()]/.test(pv)) {
          showStatus('error', 'Phone number contains invalid characters.');
          phoneInput.focus();
          return false;
        }
      }
    }

    // Captcha validation (always required)
    var captcha = form.querySelector('[name="captcha"]');
    if (captcha && !captcha.value.trim()) {
      showStatus('error', 'Please solve the captcha.');
      captcha.focus();
      return false;
    }

    return true;
  }

  // ── Show status message ──
  function showStatus(type, msg) {
    var statusEl = document.querySelector('.lisun-form-status');
    if (!statusEl) return;
    statusEl.style.display = 'block';
    statusEl.textContent = msg;
    statusEl.className = 'lisun-form-status lisun-form-' + type;

    if (type === 'success') {
      setTimeout(function() {
        if (statusEl.classList.contains('lisun-form-success')) {
          statusEl.style.display = 'none';
        }
      }, 8000);
    }
  }

  // ── Build payload dynamically ──
  function buildPayload(form) {
    var fields = getFieldConfig();

    if (fields) {
      // ── Dynamic payload (config-driven) ──
      var payload = {};

      for (var i = 0; i < fields.length; i++) {
        var f = fields[i];
        if (f.hidden && f.name && f.name.indexOf('captcha') === -1) {
          // Hidden fields: include if they have a value
          var hiddenInput = form.querySelector('[name="' + f.name + '"]');
          if (hiddenInput && hiddenInput.value) {
            payload[f.name] = hiddenInput.value;
          }
          continue;
        }

        var input = form.querySelector('[name="' + f.name + '"]');
        if (!input) continue;

        var value = input.value.trim();

        // Phone: prepend country code
        if (f.type === 'phone' && value) {
          value = selectedCountry.code + ' ' + value;
        }

        // Select: get selected option
        if (input.tagName === 'SELECT') {
          value = input.options[input.selectedIndex].value;
        }

        if (value) {
          payload[f.name] = value;
        }
      }

      // Add captcha + consult_type
      var captchaInput = form.querySelector('[name="captcha"]');
      var captchaKeyInput = form.querySelector('[name="captcha_key"]');
      var consultInput = form.querySelector('[name="consult_type"]');

      if (captchaInput) payload.captcha = captchaInput.value.trim();
      if (captchaKeyInput) payload.captcha_key = captchaKeyInput.value;
      if (consultInput) payload.consultType = consultInput.value;

      return payload;

    } else {
      // ── Fallback payload (hardcoded) ──
      var payload = {
        lastName: form.querySelector('[name="last_name"]') ? form.querySelector('[name="last_name"]').value.trim() : '',
        firstName: form.querySelector('[name="first_name"]') ? form.querySelector('[name="first_name"]').value.trim() : '',
        company: form.querySelector('[name="company"]') ? form.querySelector('[name="company"]').value.trim() : '',
        phone: selectedCountry.code + ' ' + (form.querySelector('[name="phone"]') ? form.querySelector('[name="phone"]').value.trim() : ''),
        email: form.querySelector('[name="email"]') ? form.querySelector('[name="email"]').value.trim() : '',
        message: form.querySelector('[name="message"]') ? form.querySelector('[name="message"]').value.trim() : '',
        consultType: form.querySelector('[name="consult_type"]') ? form.querySelector('[name="consult_type"]').value : 'pre_sale',
        captcha: form.querySelector('[name="captcha"]') ? form.querySelector('[name="captcha"]').value.trim() : '',
        captcha_key: form.querySelector('[name="captcha_key"]') ? form.querySelector('[name="captcha_key"]').value : ''
      };
      return payload;
    }
  }

  // ── Submit handler ──
  async function handleSubmit(e) {
    e.preventDefault();
    if (submitting) return;

    var form = e.target.closest('#lisun-lead-form');
    if (!form) return;

    if (!validateForm(form)) return;

    submitting = true;
    var submitBtn = form.querySelector('.wpforms-submit');
    var originalText = submitBtn ? submitBtn.textContent : 'Submit';
    if (submitBtn) {
      submitBtn.textContent = 'Sending...';
      submitBtn.disabled = true;
    }
    showStatus('', '');

    var payload = buildPayload(form);

    try {
      var resp = await fetch(apiUrl('/lead'), {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      });

      if (!resp.ok) {
        var errData = null;
        try { errData = await resp.json(); } catch(e) {}
        var errMsg = (errData && errData.error) ? errData.error : ('Server error: ' + resp.status);
        throw new Error(errMsg);
      }

      var data = await resp.json();

      // Get first name for the success message (try multiple sources)
      var firstName = payload.firstName || payload.first_name || '';
      if (!firstName) {
        // Try to find a name field from the config
        var fields = getFieldConfig();
        if (fields) {
          for (var i = 0; i < fields.length; i++) {
            if (fields[i].name === 'first_name' && payload[fields[i].name]) {
              firstName = payload[fields[i].name];
              break;
            }
          }
        }
      }

      showStatus('success', 'Thank you' + (firstName ? ', ' + firstName : '') + '! Your inquiry has been received. Opening chat...');

      // Store lead session marker
      try {
        localStorage.setItem('lisun_lead_session', JSON.stringify({
          submittedAt: Date.now(),
          consultType: payload.consultType || 'pre_sale'
        }));
      } catch(e) {}

      window.__lisunConsultType = payload.consultType || 'pre_sale';

      // Get user message for chat
      var userMessage = payload.message || '';
      openFABPanel(userMessage);

      // Hide form after delay
      setTimeout(function() {
        var formEl = document.getElementById('lisun-lead-form');
        if (formEl) {
          var container = formEl.closest('.wpforms-container');
          if (container) {
            container.innerHTML = '<div class="lisun-form-status lisun-form-success" style="display:block;padding:40px 20px;text-align:center">' +
              '<p style="font-size:15px;font-weight:600;color:#333;margin-bottom:6px">Message Sent!</p>' +
              '<p style="font-size:13px;color:#666">Our support team has been notified. Continue the conversation in the chat window.</p>' +
              '</div>';
          }
        }
      }, 2000);

    } catch(err) {
      console.warn('[LISUN Lead Form] Submit error:', err);
      var msg = err.message || 'Failed to send. Please try again or email Sales@Lisungroup.com.';
      // Only mask 5xx server errors — 4xx validation errors carry useful messages
      if (/Server error:\s*5\d\d/.test(msg)) {
        msg = 'Failed to send. Please try again or email Sales@Lisungroup.com.';
      }
      showStatus('error', msg);
    } finally {
      submitting = false;
      if (submitBtn) {
        submitBtn.textContent = originalText;
        submitBtn.disabled = false;
      }
    }
  }

  // ── Open FAB panel after form submit ──
  function openFABPanel(userMessage) {
    if (window.LisunChat && window.LisunChat.remount) {
      window.LisunChat.remount();
    }

    var startTime = Date.now();
    var maxWait = 8000;
    var sentMessage = false;
    var panelOpened = false;

    var timer = setInterval(function() {
      var elapsed = Date.now() - startTime;
      var reactFab = document.querySelector('.chat-fab');
      var panel = document.querySelector('.chat-panel');

      if (!panelOpened && reactFab && panel) {
        panelOpened = true;
        if (!panel.classList.contains('chat-panel--open')) {
          setTimeout(function() { reactFab.click(); }, 100);
        }
      }

      if (!sentMessage && userMessage && userMessage.trim() && panelOpened) {
        var chatInput = document.querySelector('.chat-panel input[type="text"][placeholder*="inquiry"]');
        if (!chatInput) {
          var inputs = document.querySelectorAll('.chat-panel--open input[type="text"]');
          for (var i = 0; i < inputs.length; i++) {
            if (inputs[i].offsetParent !== null && !inputs[i].disabled) {
              chatInput = inputs[i];
              break;
            }
          }
        }
        if (chatInput && chatInput.offsetParent !== null && !chatInput.disabled) {
          sentMessage = true;
          clearInterval(timer);
          setTimeout(function() {
            sendChatMessage(userMessage.trim());
          }, 800);
          return;
        }
      }

      if (elapsed >= maxWait) {
        clearInterval(timer);
        if (!panelOpened) {
          var fab = document.getElementById('lisun-fab');
          if (fab) fab.click();
        }
        if (!sentMessage && userMessage && userMessage.trim()) {
          setTimeout(function() { sendChatMessage(userMessage.trim()); }, 2000);
        }
      }
    }, 150);
  }

  // ── Send a message through the React chat input ──
  function sendChatMessage(text) {
    if (!text) return;

    var chatInput = null;
    var selectors = [
      '.chat-panel--open input[type="text"][placeholder*="inquiry"]',
      '.chat-panel--open input[type="text"]:not([disabled])',
      '.chat-panel input[type="text"][placeholder*="inquiry"]',
      '.chat-panel input[type="text"]:not([disabled])'
    ];
    for (var s = 0; s < selectors.length; s++) {
      var el = document.querySelector(selectors[s]);
      if (el && el.offsetParent !== null) {
        chatInput = el;
        break;
      }
    }

    if (!chatInput) {
      setTimeout(function() { sendChatMessage(text); }, 500);
      return;
    }

    chatInput.focus();

    var nativeSetter = Object.getOwnPropertyDescriptor(
      window.HTMLInputElement.prototype, 'value'
    ).set;
    nativeSetter.call(chatInput, text);

    chatInput.dispatchEvent(new Event('input', { bubbles: true }));
    chatInput.dispatchEvent(new Event('change', { bubbles: true }));

    setTimeout(function() {
      var sendBtn = null;
      var form = chatInput.closest('form');
      if (form) {
        sendBtn = form.querySelector('button[type="submit"]');
      }
      if (!sendBtn) {
        sendBtn = document.querySelector('.chat-panel--open button[type="submit"]');
      }
      if (sendBtn && !sendBtn.disabled) {
        sendBtn.click();
      }
    }, 300);
  }

  // ── Init ──
  function init() {
    document.addEventListener('submit', function(e) {
      var form = e.target;
      if (form.id === 'lisun-lead-form' || form.classList.contains('lisun-lead-form')) {
        handleSubmit(e);
      }
    });

    initPhoneDropdowns();
    detectCountry();
    autoFillHiddenFields();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
