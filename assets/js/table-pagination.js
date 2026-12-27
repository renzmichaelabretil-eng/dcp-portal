(() => {
  const PAGE_SIZES = [10, 20, 30, 50, 100];
  const DEFAULT_PAGE_SIZE = matchMedia('(max-width: 900px)').matches ? 10 : 20;

  const pageSequence = (current, total) => {
    if (total <= 7) return Array.from({ length: total }, (_, index) => index + 1);
    const items = [1];
    let start = Math.max(2, current - 1);
    let end = Math.min(total - 1, current + 1);
    if (current <= 4) end = Math.min(total - 1, 5);
    if (current >= total - 3) start = Math.max(2, total - 4);
    if (start > 2) items.push('ellipsis');
    for (let page = start; page <= end; page++) items.push(page);
    if (end < total - 1) items.push('ellipsis');
    items.push(total);
    return items;
  };

  const initializeTablePagination = table => {
    if (table.dataset.paginationReady === '1' || table.dataset.noPagination !== undefined) return;
    const body = table.tBodies[0];
    const wrap = table.closest('.table-wrap');
    if (!body || !wrap || wrap.nextElementSibling?.classList.contains('pagination')) return;

    let rows = [...body.rows];
    if (rows.length <= PAGE_SIZES[0]) return;
    table.dataset.paginationReady = '1';

    let currentPage = 1;
    let pageSize = DEFAULT_PAGE_SIZE;
    const controls = document.createElement('div');
    controls.className = 'pagination modern-pagination table-pagination';
    controls.innerHTML = '<div class="pagination-summary"><span data-page-summary></span><label>Rows:<select aria-label="Rows per page" data-page-size></select></label></div><nav class="pagination-pages" aria-label="Table pages" data-page-links></nav>';
    wrap.after(controls);

    const summary = controls.querySelector('[data-page-summary]');
    const sizeSelect = controls.querySelector('[data-page-size]');
    const pageLinks = controls.querySelector('[data-page-links]');
    PAGE_SIZES.forEach(size => {
      const option = document.createElement('option');
      option.value = String(size);
      option.textContent = String(size);
      option.selected = size === pageSize;
      sizeSelect.append(option);
    });

    const pageButton = (label, className, disabled, onClick, ariaLabel = '') => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = className;
      button.disabled = disabled;
      if (ariaLabel) button.setAttribute('aria-label', ariaLabel);
      button.innerHTML = label;
      if (!disabled) button.addEventListener('click', onClick);
      return button;
    };

    const goToPage = page => {
      currentPage = page;
      render();
      wrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const render = () => {
      const pageCount = Math.max(1, Math.ceil(rows.length / pageSize));
      currentPage = Math.min(Math.max(1, currentPage), pageCount);
      const start = (currentPage - 1) * pageSize;
      const end = Math.min(start + pageSize, rows.length);
      rows.forEach((row, index) => { row.hidden = index < start || index >= end; });
      summary.textContent = `Showing ${start + 1}–${end} of ${rows.length} records`;
      pageLinks.replaceChildren();
      pageLinks.append(pageButton('<span class="button-icon-symbol" aria-hidden="true">chevron_left</span>', 'pagination-arrow', currentPage === 1, () => goToPage(currentPage - 1), 'Previous page'));
      pageSequence(currentPage, pageCount).forEach(item => {
        if (item === 'ellipsis') {
          const ellipsis = document.createElement('span');
          ellipsis.className = 'pagination-ellipsis';
          ellipsis.textContent = '…';
          pageLinks.append(ellipsis);
          return;
        }
        const button = pageButton(String(item), `pagination-page${item === currentPage ? ' active' : ''}`, false, () => goToPage(item), `Page ${item}`);
        if (item === currentPage) button.setAttribute('aria-current', 'page');
        pageLinks.append(button);
      });
      pageLinks.append(pageButton('<span class="button-icon-symbol" aria-hidden="true">chevron_right</span>', 'pagination-arrow', currentPage === pageCount, () => goToPage(currentPage + 1), 'Next page'));
    };

    sizeSelect.addEventListener('change', () => {
      pageSize = Number(sizeSelect.value) || DEFAULT_PAGE_SIZE;
      currentPage = 1;
      render();
    });

    table.tHead?.addEventListener('click', event => {
      if (!event.target.closest('.sortable-column')) return;
      setTimeout(() => { rows = [...body.rows]; currentPage = 1; render(); }, 0);
    });
    table.tHead?.addEventListener('keydown', event => {
      if (!['Enter', ' '].includes(event.key) || !event.target.closest('.sortable-column')) return;
      setTimeout(() => { rows = [...body.rows]; currentPage = 1; render(); }, 0);
    });
    render();
  };

  document.querySelectorAll('.table-wrap table').forEach(initializeTablePagination);
})();