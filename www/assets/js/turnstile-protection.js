(() => {
  'use strict';

  function showError(scope) {
    const node = scope.querySelector('[data-turnstile-error]');
    if (node) node.textContent = scope.dataset.errorMessage || 'Verification failed.';
  }

  function renderContact(scope) {
    const widget = scope.querySelector('[data-turnstile-widget]');
    if (!widget) return;
    const cards = {
      phone: document.querySelector('[data-contact-phone]'),
      email: document.querySelector('[data-contact-email]')
    };
    window.turnstile.render(widget, {
      sitekey: widget.dataset.sitekey,
      action: 'contact_reveal',
      execution: 'render',
      callback: async token => {
        try {
          const response = await fetch(scope.dataset.revealUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store',
            body: new URLSearchParams({ 'cf-turnstile-response': token })
          });
          if (!response.ok) throw new Error('Verification was rejected');
          const details = await response.json();
          if (typeof details.phone !== 'string' || typeof details.email !== 'string') throw new Error('Invalid response');
          if (cards.phone) {
            const value = cards.phone.querySelector('[data-contact-value]');
            if (value) value.textContent = details.phone;
            if (details.phone) cards.phone.href = 'tel:' + details.phone.replace(/[^+0-9]/g, '');
            cards.phone.removeAttribute('aria-busy');
          }
          if (cards.email) {
            const value = cards.email.querySelector('[data-contact-value]');
            if (value) value.textContent = details.email;
            if (details.email) cards.email.href = 'mailto:' + details.email;
            cards.email.removeAttribute('aria-busy');
          }
        } catch (_error) {
          showError(scope);
        }
      },
      'error-callback': () => showError(scope),
      'timeout-callback': () => showError(scope)
    });
  }

  function renderForm(scope) {
    const form = scope.querySelector('form');
    const widget = scope.querySelector('[data-turnstile-widget]');
    if (!form || !widget) return;
    let submitter = null;
    let verified = false;
    let executing = false;
    const widgetId = window.turnstile.render(widget, {
      sitekey: widget.dataset.sitekey,
      action: widget.dataset.action,
      execution: 'execute',
      callback: () => {
        executing = false;
        verified = true;
        if (submitter && submitter.form === form) {
          form.requestSubmit(submitter);
        } else {
          form.requestSubmit();
        }
      },
      'error-callback': () => {
        executing = false;
        showError(scope);
      },
      'timeout-callback': () => {
        executing = false;
        showError(scope);
      }
    });
    form.addEventListener('submit', event => {
      if (verified) {
        verified = false;
        return;
      }
      if (!form.checkValidity()) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      if (executing) return;
      executing = true;
      submitter = event.submitter;
      const message = scope.querySelector('[data-turnstile-error]');
      if (message) message.textContent = '';
      window.turnstile.execute(widgetId);
    }, true);
  }

  document.addEventListener('DOMContentLoaded', () => {
    if (!window.turnstile) {
      // Failing closed: contact data never appears, and the server rejects forms.
      document.querySelectorAll('[data-turnstile-contact], [data-turnstile-form]').forEach(showError);
      return;
    }
    document.querySelectorAll('[data-turnstile-contact]').forEach(renderContact);
    document.querySelectorAll('[data-turnstile-form]').forEach(renderForm);
  });
})();
