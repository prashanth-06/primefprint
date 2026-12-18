/**
 * PrimeFPrint Unified Form Mailer & Google reCAPTCHA Client Handler
 * -----------------------------------------------------------------
 * TO ENABLE GOOGLE RECAPTCHA:
 *  1. Replace YOUR_RECAPTCHA_SITE_KEY_HERE with your Google reCAPTCHA Site Key.
 *  2. Set enabled: true below.
 *  3. Set mode: 'v2' (Checkbox widget) or 'v3' (Invisible background score).
 *  4. Also set RECAPTCHA_ENABLED = true & RECAPTCHA_SECRET_KEY in send_mail.php.
 */
(function () {
  'use strict';

  window.PRIMEFPRINT_MAIL_CONFIG = {
    endpoint: 'send_mail.php',
    recaptcha: {
      enabled: false,
      mode: 'v2', // 'v2' or 'v3'
      siteKey: 'YOUR_RECAPTCHA_SITE_KEY_HERE'
    }
  };

  let recaptchaScriptLoaded = false;
  let recaptchaScriptLoading = false;
  const widgetQueue = [];

  function isRecaptchaConfigured() {
    const cfg = window.PRIMEFPRINT_MAIL_CONFIG.recaptcha;
    return Boolean(cfg && cfg.enabled && cfg.siteKey && cfg.siteKey !== 'YOUR_RECAPTCHA_SITE_KEY_HERE');
  }

  function renderAllRecaptchaSlots() {
    const cfg = window.PRIMEFPRINT_MAIL_CONFIG.recaptcha;
    if (!isRecaptchaConfigured() || cfg.mode !== 'v2' || typeof window.grecaptcha === 'undefined') {
      return;
    }

    document.querySelectorAll('form[data-primefprint-form] .recaptcha-slot').forEach((slot) => {
      const form = slot.closest('form');
      if (!form || form.dataset.recaptchaRendered === 'true') return;

      slot.style.marginBottom = '14px';
      const widgetId = window.grecaptcha.render(slot, {
        sitekey: cfg.siteKey,
        theme: 'light'
      });
      form.dataset.recaptchaWidgetId = String(widgetId);
      form.dataset.recaptchaRendered = 'true';
    });
  }

  function loadRecaptchaScript() {
    if (!isRecaptchaConfigured() || recaptchaScriptLoaded || recaptchaScriptLoading) return;
    recaptchaScriptLoading = true;

    const cfg = window.PRIMEFPRINT_MAIL_CONFIG.recaptcha;
    const script = document.createElement('script');
    script.async = true;
    script.defer = true;

    if (cfg.mode === 'v3') {
      script.src = 'https://www.google.com/recaptcha/api.js?render=' + encodeURIComponent(cfg.siteKey);
      script.onload = function () {
        recaptchaScriptLoaded = true;
      };
    } else {
      window.__primefprintOnRecaptchaLoad = function () {
        recaptchaScriptLoaded = true;
        renderAllRecaptchaSlots();
        while (widgetQueue.length) {
          const cb = widgetQueue.shift();
          if (typeof cb === 'function') cb();
        }
      };
      script.src = 'https://www.google.com/recaptcha/api.js?onload=__primefprintOnRecaptchaLoad&render=explicit';
    }

    document.head.appendChild(script);
  }

  function ensureStatusBox(form) {
    let box = form.querySelector('.form-status-msg');
    if (!box) {
      box = document.createElement('div');
      box.className = 'form-status-msg';
      box.setAttribute('aria-live', 'polite');
      const submitBtn = form.querySelector('button[type="submit"]');
      if (submitBtn && submitBtn.parentNode) {
        submitBtn.parentNode.insertBefore(box, submitBtn);
      } else {
        form.appendChild(box);
      }
    }
    return box;
  }

  function showFormStatus(box, ok, message) {
    box.textContent = message;
    box.style.display = 'block';
    box.style.padding = '12px 14px';
    box.style.borderRadius = '8px';
    box.style.fontSize = '13.5px';
    box.style.fontWeight = '600';
    box.style.marginBottom = '14px';
    box.style.lineHeight = '1.5';

    if (ok) {
      box.style.background = '#ecfdf5';
      box.style.color = '#065f46';
      box.style.border = '1px solid #a7f3d0';
    } else {
      box.style.background = '#fef2f2';
      box.style.color = '#991b1b';
      box.style.border = '1px solid #fecaca';
    }
  }

  async function resolveRecaptchaToken(form) {
    const cfg = window.PRIMEFPRINT_MAIL_CONFIG.recaptcha;
    if (!isRecaptchaConfigured()) return null;

    if (typeof window.grecaptcha === 'undefined') {
      throw new Error('Security verification is still loading. Please try again in a moment.');
    }

    if (cfg.mode === 'v3') {
      const actionName = (form.querySelector('input[name="form_type"]')?.value || 'submit').replace(/[^a-zA-Z0-9_]/g, '_');
      return new Promise((resolve, reject) => {
        window.grecaptcha.ready(function () {
          window.grecaptcha.execute(cfg.siteKey, { action: actionName })
            .then(resolve)
            .catch(() => reject(new Error('Could not complete reCAPTCHA verification.')));
        });
      });
    }

    // v2 Checkbox
    const widgetId = form.dataset.recaptchaWidgetId !== undefined
      ? parseInt(form.dataset.recaptchaWidgetId, 10)
      : undefined;
    const token = widgetId !== undefined
      ? window.grecaptcha.getResponse(widgetId)
      : window.grecaptcha.getResponse();

    if (!token) {
      throw new Error('Please complete the "I am not a robot" reCAPTCHA check.');
    }
    return token;
  }

  async function handleFormSubmit(e) {
    e.preventDefault();
    const form = e.currentTarget;
    const statusBox = ensureStatusBox(form);
    const submitBtn = form.querySelector('button[type="submit"]');
    const originalBtnHtml = submitBtn ? submitBtn.innerHTML : '';

    statusBox.style.display = 'none';

    try {
      const formData = new FormData(form);
      const token = await resolveRecaptchaToken(form);
      if (token) {
        formData.set('g-recaptcha-response', token);
      }

      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.style.opacity = '0.75';
        submitBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> <span>Sending Request...</span>';
      }

      const endpoint = form.getAttribute('action') || window.PRIMEFPRINT_MAIL_CONFIG.endpoint;
      const response = await fetch(endpoint, {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      });

      const contentType = response.headers.get('content-type') || '';
      let result = null;
      if (contentType.includes('application/json')) {
        result = await response.json();
      } else {
        throw new Error('PHP mail handler is not active on this server yet. Deploy on a PHP server to send emails.');
      }

      if (!response.ok || !result || !result.ok) {
        throw new Error((result && result.message) || 'Could not send your request. Please try again.');
      }

      showFormStatus(statusBox, true, result.message);
      form.reset();

      if (isRecaptchaConfigured() && window.PRIMEFPRINT_MAIL_CONFIG.recaptcha.mode === 'v2' && typeof window.grecaptcha !== 'undefined') {
        const wid = form.dataset.recaptchaWidgetId !== undefined ? parseInt(form.dataset.recaptchaWidgetId, 10) : undefined;
        window.grecaptcha.reset(wid);
      }

      if (form.closest('#enquiryModal') && typeof window.closeEnquiryModal === 'function') {
        setTimeout(function () {
          window.closeEnquiryModal();
          statusBox.style.display = 'none';
        }, 2200);
      }
    } catch (err) {
      showFormStatus(statusBox, false, err.message || 'Submission failed. Please call +91 94418 21998.');
    } finally {
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.style.opacity = '';
        submitBtn.innerHTML = originalBtnHtml;
      }
    }
  }

  // Unified Modal Helpers across all pages
  window.openEnquiryModal = function (serviceHint) {
    const modal = document.getElementById('enquiryModal');
    const selectEl = document.getElementById('modalService');
    if (selectEl && serviceHint) {
      const lower = serviceHint.toLowerCase();
      if (lower.includes('doorstep')) {
        selectEl.value = 'doorstep';
      } else if (lower.includes('finra')) {
        selectEl.value = 'finra';
      } else if (lower.includes('medical') || lower.includes('gaming') || lower.includes('criminal') || lower.includes('fbi')) {
        selectEl.value = 'licensing';
      } else {
        selectEl.value = 'pcc';
      }
    }
    if (modal) {
      modal.classList.add('active');
      document.body.style.overflow = 'hidden';
      renderAllRecaptchaSlots();
    }
  };

  window.closeEnquiryModal = function () {
    const modal = document.getElementById('enquiryModal');
    if (modal) {
      modal.classList.remove('active');
      document.body.style.overflow = 'auto';
    }
  };

  window.handleOverlayClick = function (e) {
    if (e.target && e.target.id === 'enquiryModal') {
      window.closeEnquiryModal();
    }
  };

  document.addEventListener('DOMContentLoaded', function () {
    loadRecaptchaScript();

    document.querySelectorAll('form[data-primefprint-form]').forEach(function (form) {
      form.addEventListener('submit', handleFormSubmit);
    });

    // Display non-AJAX redirect status if redirected back from send_mail.php
    const params = new URLSearchParams(window.location.search);
    const mailStatus = params.get('mail_status');
    const mailMsg = params.get('mail_msg');
    if (mailStatus && mailMsg) {
      const firstForm = document.querySelector('form[data-primefprint-form]');
      if (firstForm) {
        const box = ensureStatusBox(firstForm);
        showFormStatus(box, mailStatus === 'success', mailMsg);
        firstForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }
  });
})();
