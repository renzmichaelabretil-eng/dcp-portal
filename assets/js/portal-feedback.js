(() => {
  const notice = document.createElement('div');
  notice.className = 'portal-feedback';
  notice.setAttribute('role', 'status');
  notice.setAttribute('aria-live', 'polite');
  notice.hidden = true;
  document.body.append(notice);
  let timer;
  const reset = () => {
    clearTimeout(timer);
    notice.hidden = true;
    document.querySelectorAll('[data-portal-pending]').forEach(button => {
      button.removeAttribute('data-portal-pending');
      button.removeAttribute('aria-busy');
    });
  };
  const pending = (message, button) => {
    reset();
    notice.replaceChildren();
    const label = document.createElement('span');
    label.textContent = message;
    notice.append(label);
    const skeleton = document.createElement('span');
    skeleton.className = 'portal-feedback-skeleton';
    skeleton.setAttribute('aria-hidden', 'true');
    notice.append(skeleton);
    notice.hidden = false;
    if (button) {
      button.dataset.portalPending = '1';
      button.setAttribute('aria-busy', 'true');
    }
    timer = setTimeout(() => {
      reset();
      notice.textContent = 'Still waiting for the server. Check the connection before trying again.';
      notice.hidden = false;
    }, 20000);
  };
  document.addEventListener('click', event => {
    const link = event.target.closest('a[href]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || link.target || link.hasAttribute('download')) return;
    const url = new URL(link.href, location.href);
    if (url.origin !== location.origin || url.hash || url.searchParams.has('action') || !link.closest('.sidebar')) return;
    pending(`Opening ${link.querySelector('span:last-child')?.textContent.trim() || 'page'}…`);
  });
  document.addEventListener('submit', event => {
    const form = event.target;
    // Upload and modal handlers already own their progress and completion states.
    if (event.defaultPrevented || form.target || form.matches('[data-inventory-processing]') || form.closest('[role="dialog"], .crud-modal') || form.querySelector('input[type="file"]')) return;
    pending(form.method.toLowerCase() === 'get' ? 'Updating results…' : 'Submitting… Waiting for confirmation.', event.submitter);
  });
  document.querySelectorAll('button[aria-label]:not([title]), a[aria-label]:not([title])').forEach(control => {
    control.title = control.getAttribute('aria-label');
  });
  window.addEventListener('pageshow', reset);
})();
