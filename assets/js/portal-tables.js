(() => {
  const headerLabel = header => {
    const copy = header.cloneNode(true);
    copy.querySelectorAll('[aria-hidden="true"],.button-icon-symbol,.material-symbols-rounded,.material-symbols-outlined').forEach(el => el.remove());
    return copy.textContent.replace(/unfold_more|arrow_upward|arrow_downward|[↑↓↕⇅]/g, '').replace(/\s+/g, ' ').trim();
  };
  const enhance = table => {
    if (table.dataset.workspaceTable) return;
    const wrap = table.closest('.table-wrap,.table-responsive,.data-table-wrap');
    const head = table.tHead;
    if (!wrap || !head || !table.tBodies.length) return;
    table.dataset.workspaceTable = '1';
    wrap.classList.add('workspace-table');
    const headers = [...head.rows[0].cells];
    const simple = head.rows.length === 1 && headers.every(cell => cell.colSpan === 1 && cell.rowSpan === 1);
    const rows = [...table.tBodies].flatMap(body => [...body.rows]);
    // Row spacing and column choices only help on longer lists.
    if (rows.length < 6) { if (wrap.previousElementSibling?.matches('.portal-table-tools')) wrap.previousElementSibling.remove(); wrap.classList.add('short-table'); }
    const heading = wrap.closest('.panel,section')?.querySelector('h2,h3')?.textContent.trim() || 'Records';
    const oldTools = wrap.previousElementSibling?.matches('.portal-table-tools') ? wrap.previousElementSibling : null;
    const toolbar = oldTools || document.createElement('div');
    toolbar.className = 'portal-table-tools workspace-table-toolbar';
    if (!oldTools && rows.length > 5) wrap.before(toolbar);
    const caption = document.createElement('div');
    caption.className = 'workspace-table-caption';
    const label = document.createElement('strong'); label.textContent = 'Records';
    const count = document.createElement('span');
    const updateCount = () => {
      const shown = [...table.tBodies].flatMap(body => [...body.rows]).filter(row => !row.hidden && row.style.display !== 'none' && !row.querySelector('td.empty')).length;
      count.textContent = `${shown} row${shown === 1 ? '' : 's'} shown`;
    };
    caption.append(label, count); toolbar.prepend(caption); updateCount();
    let countFrame;
    new MutationObserver(() => { if (countFrame) return; countFrame = requestAnimationFrame(() => { countFrame = 0; updateCount(); }); }).observe(table, {subtree:true, childList:true, attributes:true, attributeFilter:['hidden','style']});
    if (!simple) return;
    const regularRows = rows.filter(row => row.cells.length === headers.length && [...row.cells].every(cell => cell.colSpan === 1 && cell.rowSpan === 1));
    // A column whose filled cells are all amounts lines up on the right, heading included.
    const allNumbers = index => {
      const values = regularRows.slice(0, 40).map(row => row.cells[index].textContent.trim()).filter(value => value && !/^[—–-]$/.test(value));
      return values.length > 0 && values.every(value => /^[₱+\-−]?[\d,]+(\.\d+)?%?$/.test(value));
    };
    headers.forEach((header, index) => {
      const title = headerLabel(header);
      let kind = '';
      if (/^(school|school name|recipient school|personnel \/ employee id|name|full name|personnel|admin|account|plan)$/i.test(title)) kind = 'identity';
      else if (/^20\d\d$/.test(title)) kind = 'year';
      else if (/^(action|actions|view)$/i.test(title)) kind = 'actions';
      else if (/^(school id|property number|serial number)$/i.test(title)) kind = 'identifier';
      else if (/^(teachers|receipts|total packages|quantity|packages|devices|amount|cost|value|teaching personnel)$/i.test(title)) kind = 'number';
      else if (/^(updated|date|date received)$/i.test(title)) kind = 'date';
      else if (!/\b(id|area|year|years|account|contact|no\.?|number|select|rank|psgc)\b/i.test(title) && allNumbers(index)) kind = 'number';
      else if (/^area$/i.test(title)) kind = 'area';
      else if (/\bdistrict$/i.test(title)) kind = 'place';
      if (kind) [header, ...regularRows.map(row => row.cells[index])].forEach(cell => cell.dataset.columnKind = kind);
    });
    if (regularRows.length === rows.length) {
      const identity = headers.findIndex(header => header.dataset.columnKind === 'identity');
      if (identity >= 0) [headers[identity], ...regularRows.map(row => row.cells[identity])].forEach(cell => cell.dataset.pinnedColumn = 'identity');
    }
    // On phones every list with four or more columns becomes a set of cards.
    if (headers.length >= 4 && !wrap.classList.contains('card-list')) {
      const titleIndex = Math.max(0, headers.findIndex(header => header.dataset.columnKind === 'identity'));
      regularRows.forEach(row => [...row.cells].forEach((cell, index) => {
        if (index === titleIndex) cell.classList.add('card-title');
        else if (cell.dataset.columnKind !== 'actions' && !cell.dataset.label) cell.dataset.label = headerLabel(headers[index]);
      }));
      wrap.classList.add('card-list', 'auto-cards', 'actions-below');
    }
    if (headers.length < 5 || regularRows.length !== rows.length) return;
    const menu = document.createElement('details'); menu.className = 'workspace-columns';
    const trigger = document.createElement('summary'); trigger.textContent = 'Columns';
    const options = document.createElement('div'); options.className = 'workspace-column-options';
    const title = document.createElement('strong'); title.textContent = 'Visible columns'; options.append(title);
    headers.forEach((header, index) => {
      const label = document.createElement('label');
      const input = document.createElement('input'); input.type = 'checkbox'; input.checked = true;
      input.disabled = index === 0 || header.dataset.columnKind === 'identity' || header.dataset.columnKind === 'actions';
      label.append(input, document.createTextNode(headerLabel(header) || `Column ${index + 1}`));
      input.onchange = () => [header,...regularRows.map(row => row.cells[index])].forEach(cell => cell.hidden = !input.checked);
      options.append(label);
    });
    menu.append(trigger, options); toolbar.append(menu);
    menu.addEventListener('keydown', event => { if(event.key === 'Escape') { menu.open = false; trigger.focus(); } });
    document.addEventListener('click', event => { if(!menu.contains(event.target)) menu.open = false; });
    trigger.setAttribute('aria-label', `Choose columns for ${heading}`);
  };
  document.querySelectorAll('table').forEach(enhance);
  document.querySelectorAll('.filters').forEach(form => {
    const selects = [...form.children].filter(el => el.matches('select'));
    if (selects.length < 3) return;
    const details = document.createElement('details'); details.className = 'workspace-filters';
    const summary = document.createElement('summary');
    const fields = document.createElement('div'); fields.className = 'workspace-filter-fields';
    const refresh = () => { const count = selects.filter(el => el.selectedIndex > 0).length; const name = form.dataset.filtersLabel || 'Filters'; summary.textContent = count ? `${name} · ${count} active` : name; };
    details.append(summary, fields); selects[0].before(details);
    selects.forEach(select => {
      const label = document.createElement('label');
      const text = document.createElement('span'); text.textContent = select.getAttribute('aria-label') || select.options[0]?.textContent || 'Filter';
      label.append(text, select); fields.append(label);
      select.addEventListener('change', refresh);
    });
    refresh();
    // Keep active filters visible when revisiting a filtered page.
    details.open = selects.some(el => el.selectedIndex > 0);
  });
  document.querySelectorAll('.badge').forEach(badge => {
    const text = badge.textContent.trim().toLowerCase();
    const categories = {'teaching':'teaching','teaching-related':'teaching-related','non-teaching':'non-teaching'};
    if (categories[text]) badge.dataset.personnelCategory = categories[text];
    if (text === 'oic') badge.dataset.designation = 'oic';
    if (['active','uploaded','approved','functional','completed'].includes(text)) badge.dataset.tableStatus = 'positive';
    else if (['inactive','not uploaded','pending','pending review','for inspection'].includes(text)) badge.dataset.tableStatus = 'pending';
    else if (['rejected','unserviceable','with issue','failed'].includes(text)) badge.dataset.tableStatus = 'negative';
    else badge.dataset.tableStatus = 'neutral';
  });
})();
