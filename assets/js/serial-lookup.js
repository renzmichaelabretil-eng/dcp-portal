/*
 * Serial-number lookup for the admin "Add Asset" form and the school portal
 * "Add Laptop" form. A USB barcode scanner types the serial and presses Enter,
 * so Enter in the serial field runs the lookup instead of submitting the form.
 * The server repeats the same check on save, so this is a convenience layer.
 */
(() => {
  // Scroll to a newly saved row (rows carry class="row-highlight").
  const highlighted = document.querySelector('tr.row-highlight');
  if (highlighted) {
    setTimeout(() => highlighted.scrollIntoView({ block: 'center', behavior: 'smooth' }), 150);
  }

  const roots = document.querySelectorAll('[data-serial-lookup]');
  if (!roots.length) return;

  const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const schoolLabel = (row) => escapeHtml(`${row.school_code || ''} ${row.school_name ? '· ' + row.school_name : ''}`.trim());

  roots.forEach((root) => {
    const input = root.querySelector('[data-serial-input]');
    const button = root.querySelector('[data-serial-lookup-button]');
    const status = root.querySelector('[data-serial-lookup-status]');
    const form = root.closest('form');
    if (!input || !status || !form) return;
    if (input.dataset.lookupDisabled === '1') return; // editing an existing record
    const mode = root.dataset.lookupMode || 'asset';
    let lastSerial = '';
    let pending = null;

    const show = (tone, html) => {
      status.className = 'serial-lookup-status is-' + tone;
      status.innerHTML = html;
    };
    const fill = (name, value) => {
      const field = form.querySelector(`[name="${name}"]`);
      if (field && !field.readOnly && String(field.value || '').trim() === '' && value) field.value = value;
    };
    const openRecord = (id, message) => {
      show('found', `${message} <a href="${root.dataset.editUrl}${id}">Opening existing record…</a>`);
      setTimeout(() => { window.location.href = root.dataset.editUrl + id; }, 700);
    };

    const lookup = async () => {
      const serial = input.value.trim();
      if (!serial) { show('error', 'Enter or scan a serial number.'); input.focus(); return; }
      if (serial.toLowerCase() === lastSerial.toLowerCase() && pending) return;
      lastSerial = serial;
      show('busy', 'Looking up serial number…');
      const url = new URL(root.dataset.lookupUrl, window.location.href);
      url.searchParams.set('serial', serial);
      try {
        pending = fetch(url.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const response = await pending;
        if (!response.ok) throw new Error('HTTP ' + response.status);
        const data = await response.json();
        if (input.value.trim() !== serial) return; // field changed while waiting

        if (mode === 'asset') {
          if (data.asset) {
            openRecord(data.asset.id, `Serial <strong>${escapeHtml(data.asset.serial_no)}</strong> already belongs to asset #${data.asset.id} (${escapeHtml(data.asset.item_type)}) at ${schoolLabel(data.asset)}. No duplicate will be created.`);
          } else {
            show('new', 'No existing asset has this serial number. Continue to add it as a new asset.');
          }
          return;
        }

        // laptop mode
        if (data.laptop && data.laptop.same_school) {
          openRecord(data.laptop.id, `This laptop (${escapeHtml(data.laptop.brand)} ${escapeHtml(data.laptop.model)}) is already in your list.`);
          return;
        }
        const source = data.laptop || data.asset;
        if (source) {
          fill('brand', source.brand);
          fill('model', source.model);
          fill('property_number', source.property_number ?? source.property_no);
          fill('source_batch', source.source_batch ?? [source.package_type, Number(source.program_year) === 1970 ? '' : source.program_year].filter(Boolean).join(' · '));
          fill('date_issued', source.date_issued ?? (source.received_date === '1970-01-01' ? '' : source.received_date));
        }
        if (data.laptop) {
          show('warn', `Laptop record found at <strong>${schoolLabel(data.laptop)}</strong>. Saving will link that record to your school (its history is kept). No duplicate will be created.`);
        } else if (data.asset) {
          show('found', `Existing asset #${data.asset.id} found at ${schoolLabel(data.asset)}. Details were filled in and the laptop will be linked to that asset.`);
        } else {
          show('new', 'No existing record has this serial number. It will be saved as a new laptop.');
        }
      } catch (error) {
        show('error', 'Lookup failed. You can still save; duplicates are checked again on save.');
      } finally {
        pending = null;
      }
    };

    input.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') { event.preventDefault(); lookup(); }
    });
    input.addEventListener('change', () => { if (input.value.trim() && input.value.trim().toLowerCase() !== lastSerial.toLowerCase()) lookup(); });
    input.addEventListener('input', () => { if (status.innerHTML) { status.className = 'serial-lookup-status'; status.innerHTML = ''; } lastSerial = ''; });
    if (button) button.addEventListener('click', lookup);
  });

})();
