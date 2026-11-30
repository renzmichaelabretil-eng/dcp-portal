(() => {
  const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
  const excluded = /^(action|actions|select|documents?)$/i;

  const valueOf = cell => {
    const raw = (cell?.dataset.sortValue || cell?.innerText || '').replace(/\s+/g, ' ').trim();
    if (raw === '' || raw === '—' || /^not (recorded|specified|uploaded|validated)$/i.test(raw)) return { type: 'blank', value: '' };
    const numeric = raw.replace(/[,₱%]/g, '').match(/^[-+]?\d+(?:\.\d+)?/);
    if (numeric && !/^\d{4}[-/]\d{1,2}[-/]\d{1,2}/.test(raw)) return { type: 'number', value: Number(numeric[0]) };
    const date = /(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+\d{1,2},\s+\d{4}|\d{4}-\d{2}-\d{2}/i.test(raw) ? Date.parse(raw) : NaN;
    if (!Number.isNaN(date)) return { type: 'number', value: date };
    return { type: 'text', value: raw };
  };

  const compare = (left, right, direction) => {
    if (left.type === 'blank' && right.type !== 'blank') return 1;
    if (right.type === 'blank' && left.type !== 'blank') return -1;
    const result = left.type === 'number' && right.type === 'number'
      ? left.value - right.value
      : collator.compare(String(left.value), String(right.value));
    return direction === 'asc' ? result : -result;
  };

  document.querySelectorAll('.table-wrap table').forEach(table => {
    if (table.dataset.sortReady === '1') return;
    const body = table.tBodies[0];
    const headers = [...(table.tHead?.rows[0]?.cells || [])];
    if (!body || body.rows.length < 2 || !headers.length) return;
    table.dataset.sortReady = '1';
    headers.forEach((header, index) => {
      const label = header.textContent.trim();
      if (!label || excluded.test(label) || header.dataset.noSort !== undefined) return;
      header.classList.add('sortable-column');
      header.tabIndex = 0;
      header.setAttribute('role', 'button');
      header.setAttribute('aria-sort', 'none');
      header.title = `Sort by ${label}`;
      const sort = () => {
        const direction = header.getAttribute('aria-sort') === 'ascending' ? 'desc' : 'asc';
        headers.forEach(item => { item.removeAttribute('data-sort-direction'); if (item !== header) item.setAttribute('aria-sort', 'none'); });
        const rows = [...body.rows].map((row, originalIndex) => ({ row, originalIndex, value: valueOf(row.cells[index]) }));
        rows.sort((a, b) => compare(a.value, b.value, direction) || a.originalIndex - b.originalIndex);
        rows.forEach(item => body.append(item.row));
        header.dataset.sortDirection = direction;
        header.setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending');
      };
      header.addEventListener('click', sort);
      header.addEventListener('keydown', event => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        event.preventDefault(); sort();
      });
    });
  });
})();
