(() => {
  'use strict';

  const form = document.querySelector('.booking-form form');
  const calendar = document.querySelector('.booking-calendar');
  const code = form?.elements.namedItem('voucher_code');
  const status = form?.querySelector('[data-voucher-status]');
  const details = form?.querySelector('[data-voucher-details]');
  const minimumText = document.querySelector('[data-booking-minimum]');
  const standardMinimum = minimumText?.textContent;
  const intro = form.querySelector('.booking-quote__intro');
  const standardIntro = intro?.textContent;
  if (!form || !calendar || !(code instanceof HTMLInputElement) || !status || !details) return;

  const isEnglish = calendar.dataset.locale === 'en';
  const messages = JSON.parse(calendar.dataset.messages || '{}');
  const t = (key, values = {}) => (messages[key] || key).replace(/\{(\w+)\}/g,
    (_, name) => String(values[name] ?? ''));
  const plural = (name, count) => {
    const kind = new Intl.PluralRules(isEnglish ? 'en' : 'sk').select(count);
    const suffix = kind === 'one' ? 'One' : kind === 'few' ? 'Few' : 'Many';
    return t(name + suffix, { count });
  };
  const fields = ['wellness', 'breakfast', 'romance', 'frizzante', 'canvas_bag'];
  let requestId = 0;
  let timer;

  function applyVoucher(voucher) {
    const wasVoucher = form.dataset.voucherValid === 'true';
    form.dataset.voucherNights = voucher ? String(voucher.nights) : '';
    form.dataset.voucherValid = voucher ? 'true' : 'false';
    form.dataset.voucherExpires = voucher ? voucher.expires : '';
    if (minimumText) {
      minimumText.textContent = voucher ? plural('voucherStay', voucher.nights) : standardMinimum;
    }

    if (intro) {
      intro.textContent = voucher ? t('includedServicesIntro') : standardIntro;
    }

    for (const name of fields) {
      const field = form.elements.namedItem(name);
      if (!(field instanceof HTMLInputElement)) continue;
      field.disabled = Boolean(voucher);
      if (!voucher) {
        if (wasVoucher) {
          if (field.type === 'checkbox') field.checked = false;
          else field.value = '0';
        }
        continue;
      }

      if (field.type === 'checkbox') {
        field.checked = (name === 'wellness' && voucher.wellness)
          || (name === 'breakfast' && voucher.breakfast)
          || (name === 'romance' && voucher.romance);
      } else {
        field.value = name === 'frizzante' && voucher.wine ? '1' : '0';
      }
    }

    if (voucher) {
      details.textContent = plural('voucherDetails', voucher.nights);
      details.hidden = false;
    } else {
      details.textContent = '';
      details.hidden = true;
    }

    form.dispatchEvent(new Event('voucher:change'));
  }

  function showStatus(text, error = false) {
    status.textContent = text;
    status.dataset.state = error ? 'error' : 'ok';
  }

  async function verify(id, value) {
    try {
      const url = new URL(calendar.dataset.voucherCheckUrl, window.location.href);
      url.searchParams.set('code', value);
      const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
      if (!response.ok) throw new Error('Voucher check failed');
      const result = await response.json();
      if (id !== requestId || code.value.trim().toUpperCase() !== value) return;
      if (!result.valid || !Number.isInteger(result.nights) || result.nights < 1 || result.nights > 30 || !/^\d{4}-\d{2}-\d{2}$/.test(result.expires)) {
        applyVoucher(null);
        showStatus(t('voucherInvalid'), true);
        return;
      }
      applyVoucher(result);
      showStatus(t('voucherVerified'));
    } catch (_) {
      if (id !== requestId) return;
      applyVoucher(null);
      showStatus(t('voucherCheckFailed'), true);
    }
  }

  function changed() {
    const id = ++requestId;
    clearTimeout(timer);
    applyVoucher(null);
    const value = code.value.trim().toUpperCase();
    if (!value) { showStatus(''); return; }
    showStatus(t('voucherChecking'));
    timer = setTimeout(() => verify(id, value), 350);
  }

  form.addEventListener('submit', (event) => {
    if (code.value.trim() && form.dataset.voucherValid !== 'true') {
      event.preventDefault();
      showStatus(t('voucherRequired'), true);
      code.focus();
    }
  });

  code.addEventListener('input', changed);
  changed();
})();
