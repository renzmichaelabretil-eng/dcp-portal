// School ID -> package picker for asset forms. Packages are fetched per school
// instead of embedding every receipt in the page.
(() => {
  const cache = new Map();
  const loadPackages = code => {
    if (!cache.has(code)) {
      cache.set(code, fetch(`index.php?action=school_packages&school=${encodeURIComponent(code)}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(response => (response.ok ? response.json() : { packages: [] }))
        .catch(() => { cache.delete(code); return { packages: [], failed: true }; }));
    }
    return cache.get(code);
  };

  document.querySelectorAll('[data-school-picker]').forEach(form => {
    const schoolInput = form.querySelector('.school-id-entry');
    const schoolName = form.querySelector('.school-name-display');
    const packageSelect = form.querySelector('.school-package-select');
    const status = form.querySelector('.package-picker-status');
    if (!schoolInput || !packageSelect) return;

    let selected = packageSelect.dataset.selected || '';
    let request = 0;
    const setPrompt = text => {
      packageSelect.innerHTML = '';
      const prompt = document.createElement('option');
      prompt.value = '';
      prompt.textContent = text;
      packageSelect.appendChild(prompt);
    };

    const update = async () => {
      const code = schoolInput.value.trim();
      const current = packageSelect.value || selected;
      const ticket = ++request;
      if (!code) {
        setPrompt('Enter School ID first');
        if (schoolName) schoolName.value = '';
        if (status) status.textContent = 'Only packages belonging to the School ID will be shown.';
        return;
      }
      if (status) status.textContent = 'Loading packages…';
      const result = await loadPackages(code);
      if (ticket !== request) return; // a newer School ID was typed meanwhile
      const packages = result.packages || [];
      setPrompt(packages.length ? 'Select this school’s package' : 'No package found for this School ID');
      packages.forEach(item => {
        const option = document.createElement('option');
        option.value = item.value;
        option.textContent = item.text;
        if (item.value === current) option.selected = true;
        packageSelect.appendChild(option);
      });
      if (packages.length === 1 && !packageSelect.value) packageSelect.value = packages[0].value;
      selected = packageSelect.value;
      if (schoolName) schoolName.value = result.school_name || '';
      if (status) {
        status.textContent = result.failed
          ? 'Could not load packages. Check your connection and try again.'
          : packages.length
            ? `${packages.length} package record${packages.length === 1 ? '' : 's'} available for ${result.school_name}.`
            : 'School ID not found or this school has no package record.';
      }
    };

    let timer = 0;
    schoolInput.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(update, 250); });
    schoolInput.addEventListener('change', update);
    if (schoolInput.value.trim()) update();
  });
})();
