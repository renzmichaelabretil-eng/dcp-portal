(() => {
  const sidebar = document.querySelector('.layout > .sidebar');
  const main = document.querySelector('.layout > main');
  if (main && sidebar) {
    document.body.classList.add('portal-ui-ready');
    main.id = main.id || 'portal-main';
    const skip = document.createElement('a');
    skip.className = 'portal-skip'; skip.href = '#' + main.id; skip.textContent = 'Skip to content';
    main.tabIndex = -1; document.body.prepend(skip);
    sidebar.id = sidebar.id || 'portal-navigation';
    const toggle = main.querySelector('.portal-menu-button') || document.createElement('button');
    toggle.type = 'button'; toggle.className = 'portal-menu-button';
    toggle.innerHTML = '<span class="material-symbols-rounded" aria-hidden="true">menu</span>Menu'; toggle.setAttribute('aria-controls', sidebar.id);
    toggle.setAttribute('aria-expanded', 'false');
    if (!toggle.isConnected) main.prepend(toggle);
    const close = document.createElement('button');
    close.type = 'button'; close.className = 'portal-menu-close'; close.innerHTML = '<span class="material-symbols-rounded" aria-hidden="true">close</span>Close menu';
    sidebar.prepend(close);
    const shade = document.createElement('div'); shade.className = 'portal-menu-shade'; shade.hidden = true;
    document.body.append(shade);
    const small = matchMedia('(max-width: 900px)');
    let opened = false;
    const setOpen = value => {
      opened = value && small.matches;
      document.body.classList.toggle('portal-nav-open', opened);
      toggle.setAttribute('aria-expanded', String(opened));
      shade.hidden = !opened;
      sidebar.inert = small.matches && !opened;
      main.inert = opened;
      if (opened) {
        sidebar.setAttribute('role', 'dialog');
        sidebar.setAttribute('aria-modal', 'true');
        sidebar.setAttribute('aria-label', 'Navigation menu');
      } else {
        sidebar.removeAttribute('role');
        sidebar.removeAttribute('aria-modal');
        sidebar.removeAttribute('aria-label');
      }
      if (opened) requestAnimationFrame(() => { if (opened) close.focus(); });
    };
    toggle.onclick = () => setOpen(true);
    const dismiss = () => { setOpen(false); toggle.focus(); };
    close.onclick = dismiss; shade.onclick = dismiss;
    small.addEventListener('change', () => setOpen(false));
    document.addEventListener('keydown', event => {
      if (!opened) return;
      if (event.key === 'Escape') { event.preventDefault(); dismiss(); }
      if (event.key === 'Tab') {
        const items = [...sidebar.querySelectorAll('a[href],button:not(:disabled),input')].filter(el => el.getClientRects().length);
        const first = items[0], last = items[items.length - 1];
        if (!sidebar.contains(document.activeElement)) { event.preventDefault(); first.focus(); }
        else if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
      }
    });
    setOpen(false);
    document.querySelectorAll('.nav a.active').forEach(link => link.setAttribute('aria-current', 'page'));
    const nav = sidebar.querySelector('.nav');
    const links = nav ? [...nav.querySelectorAll('a')] : [];
    if (links.length > 15) {
      const box = document.createElement('div'); box.className = 'nav-search';
      const find = document.createElement('input'); find.type = 'search'; find.placeholder = 'Find a page'; find.setAttribute('aria-label', 'Find a page in the menu');
      const none = document.createElement('p'); none.textContent = 'No page with that name.'; none.hidden = true; none.setAttribute('role', 'status');
      find.oninput = () => {
        const words = find.value.trim().toLowerCase().split(/\s+/);
        links.forEach(link => { const text = link.lastElementChild.textContent.toLowerCase(); link.hidden = !words.every(word => text.includes(word)); });
        nav.querySelectorAll('.nav-group').forEach(group => { group.hidden = !group.querySelector('a:not([hidden])'); });
        none.hidden = links.some(link => !link.hidden);
      };
      find.onkeydown = event => {
        if (event.key === 'Enter') { event.preventDefault(); if (find.value.trim()) links.find(link => !link.hidden)?.click(); }
        if (event.key === 'Escape' && find.value) { event.stopPropagation(); find.value = ''; find.oninput(); }
      };
      box.append(find, none); nav.prepend(box);
    }
    const current = nav?.querySelector('a.active');
    if (current) for (let el = current.parentElement; el && el !== document.body; el = el.parentElement) {
      if (el.scrollHeight > el.clientHeight + 4 && /auto|scroll/.test(getComputedStyle(el).overflowY)) {
        // Leave the menu alone when the current page is already in view.
        const spot = current.getBoundingClientRect(), box = el.getBoundingClientRect();
        if (spot.top < box.top || spot.bottom > box.bottom - 40) el.scrollTop += spot.top - box.top - el.clientHeight / 2;
        break;
      }
    }
  }
  // On phones the tab row scrolls sideways: bring the open tab into view.
  document.querySelectorAll('.portal-section-tabs,.personnel-tabs,.dashboard-section-nav').forEach(row => {
    const tab = row.querySelector('.active,[aria-current],.btn:not(.secondary)');
    if (tab && row.scrollWidth > row.clientWidth + 4) row.scrollLeft += tab.getBoundingClientRect().left - row.getBoundingClientRect().left - 16;
  });
  document.querySelectorAll('input[type="password"]').forEach((input, index) => {
    if (input.closest('.portal-password')) return;
    input.id ||= 'portal-password-' + index;
    const wrap = document.createElement('div'); wrap.className = 'portal-password';
    input.before(wrap); wrap.append(input);
    const button = document.createElement('button'); button.type = 'button';
    button.className = 'portal-password-toggle'; button.textContent = 'Show';
    button.setAttribute('aria-label', 'Show password'); button.setAttribute('aria-controls', input.id);
    button.setAttribute('aria-pressed', 'false');
    button.onclick = () => {
      const show = input.type === 'password'; input.type = show ? 'text' : 'password';
      button.textContent = show ? 'Hide' : 'Show'; button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      button.setAttribute('aria-pressed', String(show));
    };
    wrap.append(button);
  });
  document.querySelectorAll('.flash').forEach(el => el.setAttribute('role', el.classList.contains('error') ? 'alert' : 'status'));
  document.querySelectorAll('label:not([for])').forEach((label, index) => {
    const control = label.nextElementSibling;
    if (!label.querySelector('input,select,textarea') && control?.matches('input:not([type="hidden"]),select,textarea')) {
      control.id ||= 'portal-field-' + index;
      label.htmlFor = control.id;
    }
  });
  document.querySelectorAll('.filters input:not([type="hidden"]), .filters select').forEach(control => {
    if (control.labels?.length || control.hasAttribute('aria-label')) return;
    const first = control.options?.[0]?.textContent.trim() || '';
    const known = {'Elementary & Secondary':'School level', 'All received years':'Year received', 'All secondary offerings':'Secondary offering'};
    const plain = first.replace(/^(all|any|select|choose)\s+(an?\s+|the\s+)?/i, '');
    const single = known[first] || (plain === first ? '' : plain.replace(/ies$/, 'y').replace(/(us|x)es$/, '$1').replace(/([^su])s$/, '$1'));
    const label = control.placeholder || single.charAt(0).toUpperCase() + single.slice(1) || control.name.replaceAll('_', ' ').replace(/^./, c => c.toUpperCase());
    if (label) control.setAttribute('aria-label', label);
  });
  document.querySelectorAll('.table-wrap').forEach((wrap, index) => {
    wrap.tabIndex = 0;
    wrap.setAttribute('role', 'region');
    wrap.setAttribute('aria-label', (wrap.closest('.panel')?.querySelector('h2')?.textContent || 'Data table') + ' — scroll to view columns');
    if (!wrap.querySelector('tbody') || wrap.closest('dialog')) return;
    const tools = document.createElement('div'); tools.className = 'portal-table-tools';
    const label = document.createElement('label'); label.textContent = 'Row spacing';
    const select = document.createElement('select'); select.id = 'portal-density-' + index;
    label.htmlFor = select.id;
    select.innerHTML = '<option value="comfortable">Comfortable</option><option value="compact">Compact</option>';
    select.onchange = () => { wrap.dataset.density = select.value; };
    tools.append(label, select); wrap.before(tools);
  });
})();
