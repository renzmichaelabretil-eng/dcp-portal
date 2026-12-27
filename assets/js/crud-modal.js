(() => {
  window.copySchoolId = async function (button) {
    const value = button?.dataset?.copy || '';
    if (!value) return;
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(value);
      } else {
        const input = document.createElement('textarea');
        input.value = value;
        input.style.position = 'fixed';
        input.style.opacity = '0';
        document.body.appendChild(input);
        input.select();
        document.execCommand('copy');
        input.remove();
      }
      const original = button.innerHTML;
      button.classList.add('copied');
      button.innerHTML = '<span class="button-icon-symbol" aria-hidden="true">check</span><b>Copied</b>';
      setTimeout(() => { button.classList.remove('copied'); button.innerHTML = original; }, 1600);
    } catch (error) {
      window.prompt(button.dataset.copyLabel === 'name' ? 'Copy the name:' : 'Copy the School ID:', value);
    }
  };  // Modal form pages must never create another modal inside themselves.
  if (window.self !== window.top) return;
  const dialog = document.createElement('dialog');
  dialog.className = 'crud-dialog';
  dialog.innerHTML = '<div class="crud-dialog-head"><div><h2 data-crud-title>Manage record</h2><p class="subtitle" data-crud-subtitle></p></div><button type="button" class="crud-dialog-close" aria-label="Close"><span class="material-symbols-rounded" aria-hidden="true">close</span></button></div><div class="crud-dialog-body" data-crud-body></div>';
  document.body.append(dialog);
  const body = dialog.querySelector('[data-crud-body]');
  const title = dialog.querySelector('[data-crud-title]');
  const subtitle = dialog.querySelector('[data-crud-subtitle]');
  const close = () => dialog.close();
  dialog.querySelector('.crud-dialog-close').addEventListener('click', close);
  dialog.addEventListener('click', event => { if (event.target === dialog && !body.querySelector('[data-crud-modal-form]')) close(); });

  const openContent = (heading, content, note = '') => {
    title.textContent = heading || 'Manage record';
    subtitle.textContent = note;
    body.replaceChildren(content);
    if (!dialog.open) dialog.showModal();
  };
  document.addEventListener('click', event => {
    const button = event.target.closest('.school-id-copy-button[data-copy]');
    if (!button) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    window.copySchoolId(button);
  }, true);
  const initializeTableSorting = () => {
    const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
    const excluded = /^(action|actions|select|documents?)$/i;
    const valueOf = cell => {
      const raw = (cell?.dataset.sortValue || cell?.innerText || '').replace(/\s+/g, ' ').trim();
      if (raw === '' || raw === '—' || /^not (recorded|specified|uploaded|validated)$/i.test(raw)) return { type:'blank', value:'' };
      const date = /(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{1,2},\s+\d{4}|\d{4}-\d{2}-\d{2}/i.test(raw) ? Date.parse(raw) : NaN;
      if (!Number.isNaN(date)) return { type:'number', value:date };
      const numeric = raw.replace(/[,₱%]/g, '').match(/^[-+]?\d+(?:\.\d+)?/);
      if (numeric) return { type:'number', value:Number(numeric[0]) };
      return { type:'text', value:raw };
    };
    document.querySelectorAll('.table-wrap table').forEach(table => {
      if (table.dataset.sortReady === '1') return;
      const body=table.tBodies[0], headers=[...(table.tHead?.rows[0]?.cells||[])];
      if(!body||body.rows.length<2||!headers.length)return;
      table.dataset.sortReady='1';
      headers.forEach((header,index)=>{
        const label=header.textContent.trim();
        if(!label||excluded.test(label)||header.dataset.noSort!==undefined)return;
        header.classList.add('sortable-column');const button=document.createElement('button');button.type='button';button.className='sort-button';button.append(...header.childNodes);header.append(button);header.setAttribute('aria-sort','none');header.title=`Sort by ${label}`;
        const sort=()=>{const direction=header.getAttribute('aria-sort')==='ascending'?'desc':'asc';headers.forEach(item=>{delete item.dataset.sortDirection;if(item!==header)item.setAttribute('aria-sort','none')});const rows=[...body.rows].map((row,originalIndex)=>({row,originalIndex,value:valueOf(row.cells[index])}));rows.sort((a,b)=>{if(a.value.type==='blank'&&b.value.type!=='blank')return 1;if(b.value.type==='blank'&&a.value.type!=='blank')return-1;const result=a.value.type==='number'&&b.value.type==='number'?a.value.value-b.value.value:collator.compare(String(a.value.value),String(b.value.value));return(direction==='asc'?result:-result)||a.originalIndex-b.originalIndex});rows.forEach(item=>body.append(item.row));header.dataset.sortDirection=direction;header.setAttribute('aria-sort',direction==='asc'?'ascending':'descending')};
        header.addEventListener('click',sort);
      });
    });
  };
  initializeTableSorting();
  const personnelAction = document.querySelector('form input[name="action"][value="save_school_personnel"]');
  if (personnelAction) {
    const form = personnelAction.form; form.id = form.id || 'school-personnel-form'; form.dataset.crudModalForm = '';
    form.dataset.crudTitle = new URLSearchParams(location.search).has('edit_personnel') ? 'Edit Personnel' : 'Add Personnel';
    form.dataset.crudAutoOpen = new URLSearchParams(location.search).has('edit_personnel') ? '1' : '0';
    const button = document.createElement('button'); button.type='button'; button.className='btn'; button.dataset.openCrudModal=form.id; button.textContent='Add Personnel';
    form.closest('section')?.querySelector('.panel-head .actions,.panel-head')?.append(button);
  }
  document.querySelectorAll('[data-crud-modal-form]').forEach(form => {
    const placeholder = document.createComment('crud form placeholder');
    form.before(placeholder);
    form._crudModalPlaceholder = placeholder;
    const heading = form.dataset.crudTitle || form.querySelector('h2,h3')?.textContent || 'Manage record';
    form.hidden = true;
    document.querySelectorAll(`[data-open-crud-modal="${form.id}"]`).forEach(button => button.addEventListener('click', event => {
      event.preventDefault(); form.hidden = false; openContent(heading, form);
    }));
    if (form.dataset.crudAutoOpen === '1') { form.hidden = false; openContent(heading, form); }
    dialog.addEventListener('close', () => { if (body.contains(form) || !form.isConnected) { form.hidden = true; placeholder.after(form); } });
  });

  const confirmText = element => {
    const source = element.getAttribute('onsubmit') || element.getAttribute('onclick') || '';
    const match = source.match(/confirm\((['"])(.*?)\1\)/);
    return element.dataset.confirm || (match ? match[2] : 'Continue with this action?');
  };
  const restoreDetachedForm = form => {
    const placeholder = form?._crudModalPlaceholder;
    if (form && !form.isConnected && placeholder?.isConnected) placeholder.after(form);
  };
  document.querySelectorAll('form[onsubmit*="confirm("],form[data-confirm]').forEach(form => {
    const message = confirmText(form); form.removeAttribute('onsubmit');
    form.addEventListener('submit', event => {
      if (form.dataset.modalConfirmed === '1') { delete form.dataset.modalConfirmed; return; }
      event.preventDefault();
      const inDialog = body.contains(form), heading = title.textContent;
      const box = document.createElement('div');
      box.innerHTML = '<p class="crud-confirm-message"></p><div class="actions"><button type="button" class="btn danger" data-confirm-yes>Confirm</button><button type="button" class="btn secondary" data-confirm-no>Cancel</button></div>';
      box.querySelector('.crud-confirm-message').textContent = message;
      box.querySelector('[data-confirm-no]').onclick = () => inDialog ? openContent(heading, form) : close();
      box.querySelector('[data-confirm-yes]').onclick = () => { form.dataset.modalConfirmed = '1'; close(); restoreDetachedForm(form); form.requestSubmit(); };
      openContent('Please confirm', box, 'Review this action before continuing.');
    });
  });
  document.querySelectorAll('button[onclick*="confirm("],a[onclick*="confirm("]').forEach(control => {
    const message = confirmText(control); control.removeAttribute('onclick');
    control.addEventListener('click', event => {
      event.preventDefault();
      const form = control.form;
      if (!form) return;
      const box = document.createElement('div');
      box.innerHTML = '<p class="crud-confirm-message"></p><div class="actions"><button type="button" class="btn danger" data-confirm-yes>Confirm</button><button type="button" class="btn secondary" data-confirm-no>Cancel</button></div>';
      box.querySelector('.crud-confirm-message').textContent = message;
      box.querySelector('[data-confirm-no]').onclick = close;
      box.querySelector('[data-confirm-yes]').onclick = () => { close(); restoreDetachedForm(form); form.requestSubmit(control); };
      openContent('Please confirm', box, 'Review this action before continuing.');
    });
  });

  const modalFormPages = new Set(['personnel-form', 'receipt-form', 'asset-form', 'school-form']);
  const frameCache = new Map();
  const preloadDock = document.createElement('div');
  preloadDock.className = 'crud-preload-dock';
  document.body.append(preloadDock);

  const prepareFrame = (link, destination, formPage) => {
    const cacheKey = destination.href;
    if (frameCache.has(cacheKey)) return frameCache.get(cacheKey);
    destination.searchParams.set('modal', '1');
    const frameShell = document.createElement('div');
    frameShell.className = 'crud-frame-shell is-loading';
    frameShell.innerHTML = '<div class="crud-frame-loader" role="status" aria-live="polite"><span class="crud-spinner" aria-hidden="true"></span><strong>Loading form…</strong><small>Please wait while the record is prepared.</small></div>';
    const frame = document.createElement('iframe');
    frame.className = 'crud-dialog-frame';
    frame.src = destination.href;
    frame.title = link.textContent.trim();
    frame.loading = 'eager';
    frameShell.append(frame);
    preloadDock.append(frameShell);
    const cached = { frameShell, frame, formPage, heading: link.textContent.trim(), ready: false };
    frameCache.set(cacheKey, cached);
    frame.addEventListener('load', () => {
      if (!cached.ready) {
        cached.ready = true;
        frameShell.classList.remove('is-loading');
        try {
          cached.heading = frame.contentDocument.querySelector('main .panel h2')?.textContent?.trim() || cached.heading;
          if (body.contains(frameShell)) title.textContent = cached.heading;
        } catch (_) {}
        return;
      }
      try {
        const current = new URL(frame.contentWindow.location.href);
        if (current.searchParams.get('modal') !== '1' || current.searchParams.get('page') !== formPage) {
          close();
          location.reload();
        }
      } catch (_) {}
    });
    frame.addEventListener('error', () => {
      frameShell.classList.remove('is-loading');
      frameShell.classList.add('has-error');
      const loader = frameShell.querySelector('.crud-frame-loader');
      loader.innerHTML = '<strong>The form could not be loaded.</strong><small>You can open it as a regular page instead.</small>';
      const fallback = document.createElement('a');
      fallback.className = 'btn secondary'; fallback.href = link.href; fallback.textContent = 'Open form page';
      loader.append(fallback);
    });
    return cached;
  };

  const modalLinks = [];
  document.querySelectorAll('a.btn[href*="page="]').forEach(link => {
    if (!/add|edit|update/i.test(link.textContent)) return;
    const destination = new URL(link.href, location.href);
    const formPage = destination.searchParams.get('page');
    if (!modalFormPages.has(formPage)) return;
    modalLinks.push({ link, destination, formPage });
    const preload = () => prepareFrame(link, new URL(destination.href), formPage);


    link.addEventListener('click', event => {
      event.preventDefault();
      const cached = preload();
      openContent(cached.heading, cached.frameShell, 'Complete the fields below and save your changes.');
    });
  });

  // Fetch modal content only when the user opens it.
})();
