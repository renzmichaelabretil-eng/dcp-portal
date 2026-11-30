(() => {
  const endpoint = 'index.php?page=inventory-import';
  const uploadEndpoint = 'inventory-upload.php';
  const wait = milliseconds => new Promise(resolve => setTimeout(resolve, milliseconds));

  const fetchWithTimeout = async (url, options, timeoutMilliseconds = 90000) => {
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), timeoutMilliseconds);
    try {
      return await fetch(url, { ...options, signal: controller.signal });
    } catch (error) {
      if (error.name === 'AbortError') throw new Error('The server took too long to respond.');
      throw error;
    } finally {
      clearTimeout(timeout);
    }
  };

  const processingPanel = document.querySelector('[data-fast-batch-job]');
  if (processingPanel) {
    const csrf = processingPanel.dataset.csrf;
    const total = Number(processingPanel.dataset.total || 0);
    const message = processingPanel.querySelector('[data-batch-message]');
    const percent = processingPanel.querySelector('[data-batch-percent]');
    const bar = processingPanel.querySelector('[data-batch-bar]');
    const processed = processingPanel.querySelector('[data-batch-processed]');
    const completed = processingPanel.querySelector('[data-batch-completed]');
    const failed = processingPanel.querySelector('[data-batch-failed]');
    const processNext = async () => {
      try {
        const data = new FormData();
        data.set('csrf', csrf);
        data.set('action', 'process_fast_inventory_batch');
        const response = await fetchWithTimeout(endpoint, { method: 'POST', body: data, credentials: 'same-origin' }, 120000);
        if (!response.ok) throw new Error(`Server error ${response.status}`);
        const result = await response.json();
        const value = Math.min(100, Math.round((Number(result.processed) || 0) / Math.max(1, total) * 100));
        processed.textContent = result.processed || 0;
        completed.textContent = result.completed || 0;
        failed.textContent = result.failed || 0;
        percent.textContent = `${value}%`;
        bar.style.width = `${value}%`;
        message.textContent = result.file ? `${result.status}: ${result.file}` : 'Preparing the next workbook…';
        if (result.done) {
          message.textContent = 'Batch complete. Loading the final report…';
          setTimeout(() => location.reload(), 650);
          return;
        }
        setTimeout(processNext, 250);
      } catch (error) {
        message.textContent = `Processing paused: ${error.message}. Reload this page to resume.`;
        processingPanel.classList.add('has-error');
      }
    };
    processNext();
  }

  const form = document.querySelector('[data-fast-chunk-form]');
  if (!form) return;

  const input = form.querySelector('input[name="inventory_files[]"]');
  const feedback = form.querySelector('[data-fast-upload-feedback]');
  const status = form.querySelector('[data-fast-upload-status]');
  const detail = form.querySelector('[data-fast-upload-detail]');
  const percent = form.querySelector('[data-fast-upload-percent]');
  const bar = form.querySelector('[data-fast-upload-bar]');
  const retryableStatuses = new Set([403, 408, 429, 500, 502, 503, 504]);

  const showProgress = () => {
    feedback.hidden = false;
    feedback.classList.add('is-uploading');
    feedback.classList.remove('has-error', 'is-complete');
    document.body.classList.add('fast-upload-active');
  };

  const updateProgress = (fileIndex, fileFraction, totalFiles, message, secondary = '') => {
    const value = Math.min(99, Math.max(0, Math.round(((fileIndex + fileFraction) / Math.max(1, totalFiles)) * 100)));
    status.textContent = message;
    detail.textContent = secondary || `Workbook ${fileIndex + 1} of ${totalFiles}`;
    percent.textContent = `${value}%`;
    bar.style.width = `${value}%`;
  };

  const readResult = async response => {
    const responseText = await response.text();
    try {
      return { response, result: JSON.parse(responseText) };
    } catch (error) {
      const message = response.status === 403
        ? 'Hostinger blocked this workbook upload.'
        : `Server returned ${response.status || 'an invalid response'}.`;
      const failure = new Error(message);
      failure.status = response.status;
      throw failure;
    }
  };

  const uploadFormData = (data, onProgress) => new Promise((resolve, reject) => {
    const request = new XMLHttpRequest();
    request.open('POST', uploadEndpoint, true);
    request.timeout = 90000;
    request.upload.addEventListener('progress', event => {
      if (event.lengthComputable) onProgress(event.loaded / Math.max(1, event.total));
    });
    request.addEventListener('load', () => {
      let result;
      try {
        result = JSON.parse(request.responseText || '');
      } catch (error) {
        const failure = new Error(request.status === 403 ? 'Hostinger blocked this workbook upload.' : `Server returned ${request.status || 'an invalid response'}.`);
        failure.status = request.status;
        reject(failure);
        return;
      }
      if (request.status < 200 || request.status >= 300 || !result.ok) {
        const failure = new Error(result.message || `Server error ${request.status}`);
        failure.status = request.status;
        reject(failure);
        return;
      }
      resolve(result);
    });
    request.addEventListener('timeout', () => {
      const failure = new Error('The server did not respond within 90 seconds.');
      failure.status = 408;
      reject(failure);
    });
    request.addEventListener('error', () => {
      const failure = new Error('The connection was interrupted during upload.');
      failure.status = 0;
      reject(failure);
    });
    request.send(data);
  });

  const encodeFileName = name => btoa(Array.from(new TextEncoder().encode(name), byte => String.fromCharCode(byte)).join('')).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');

  const buildUploadGroups = files => {
    const groups = [];
    const maximumFiles = 20;
    const maximumBytes = 50 * 1024 * 1024;
    let group = [];
    let bytes = 0;
    files.forEach((file, index) => {
      if (group.length && (group.length >= maximumFiles || bytes + file.size > maximumBytes)) {
        groups.push(group);
        group = [];
        bytes = 0;
      }
      group.push({ file, index });
      bytes += file.size;
    });
    if (group.length) groups.push(group);
    return groups;
  };

  const sendUploadGroup = async (group, groupNumber, groupCount, files, token, reset, overwrite, completedBefore) => {
    let lastError;
    const firstNumber = group[0].index + 1;
    const lastNumber = group[group.length - 1].index + 1;
    const groupLabel = firstNumber === lastNumber ? `workbook ${firstNumber}` : `workbooks ${firstNumber}–${lastNumber}`;
    for (let attempt = 1; attempt <= 3; attempt++) {
      const retryLabel = attempt > 1 ? `Retry ${attempt - 1} of 2` : 'Uploading';
      updateProgress(completedBefore, 0.02, files.length, `${group[0].file.name}${group.length > 1 ? ` and ${group.length - 1} more` : ''}`, `${retryLabel} ${groupLabel} · upload group ${groupNumber + 1} of ${groupCount}`);
      const metadata = {
        csrf: form.querySelector('input[name="csrf"]').value,
        batch_token: token,
        batch_total: files.length,
        batch_reset: reset,
        fast_overwrite: overwrite,
        files: group.map(item => ({ index: item.index, size: item.file.size, name: encodeFileName(item.file.name) }))
      };
      const header = new TextEncoder().encode(JSON.stringify(metadata));
      const payload = new Blob([`DCPUPLOAD1:${header.byteLength}\n`, header, ...group.map(item => item.file)], { type: 'application/octet-stream' });

      try {
        return await uploadFormData(payload, fraction => {
          updateProgress(completedBefore, Math.min(0.95, fraction) * group.length, files.length, `${group[0].file.name}${group.length > 1 ? ` and ${group.length - 1} more` : ''}`, `${retryLabel} ${groupLabel} · upload group ${groupNumber + 1} of ${groupCount}`);
        });
      } catch (error) {
        lastError = error;
        const statusCode = Number(error.status || 0);
        if (attempt === 3 || (statusCode && !retryableStatuses.has(statusCode) && statusCode !== 405)) break;
        const delaySeconds = attempt * 15;
        updateProgress(completedBefore, 0.02, files.length, `Hostinger paused upload group ${groupNumber + 1}`, `${error.message} Cooling down for ${delaySeconds} seconds before retry…`);
        await wait(delaySeconds * 1000);
      }
    }
    throw lastError || new Error('Upload failed.');
  };
  const finalizeBatch = async (token, skipped, mode) => {
    const data = new URLSearchParams();
    data.set('csrf', form.querySelector('input[name="csrf"]').value);
    data.set('action', mode === 'review' ? 'finalize_review_inventory_upload' : 'finalize_fast_inventory_upload');
    data.set('batch_token', token);
    data.set('client_errors', JSON.stringify(skipped));
    const parsed = await readResult(await fetchWithTimeout(endpoint, {
      method: 'POST',
      body: data,
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest'
      }
    }, mode === 'review' ? 180000 : 90000));
    if (!parsed.response.ok || !parsed.result.ok) throw new Error(parsed.result.message || `Server error ${parsed.response.status}`);
    return parsed.result;
  };

  form.addEventListener('submit', async event => {
    const submitter = event.submitter;
    const mode = submitter?.value === 'review' ? 'review' : (submitter?.value === 'fast' ? 'fast' : '');
    if (!mode) return;

    const files = [...(input?.files || [])];
    if (!files.length) return;
    event.preventDefault();
    event.stopImmediatePropagation();

    if (files.length > 30) {
      window.alert('Fast Batch Import accepts a maximum of 30 workbooks.');
      return;
    }

    const oversized = files.find(file => file.size > 25 * 1024 * 1024);
    if (oversized) {
      window.alert(`${oversized.name} exceeds the 25 MB per-workbook limit.`);
      return;
    }

    const buttons = [...form.querySelectorAll('button')];
    buttons.forEach(button => { button.disabled = true; });
    showProgress();
    const token = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
    const overwrite = form.querySelector('select[name="fast_overwrite"]').value;
    const skipped = [];
    let queued = 0;
    let batchStarted = false;

    try {
      const groups = buildUploadGroups(files);
      let completedFiles = 0;
      for (let groupIndex = 0; groupIndex < groups.length; groupIndex++) {
        const group = groups[groupIndex];
        try {
          const groupResult = await sendUploadGroup(group, groupIndex, groups.length, files, token, !batchStarted, overwrite, completedFiles);
          batchStarted = true;
          queued += Number(groupResult.queued || 0);
          if (Array.isArray(groupResult.errors)) skipped.push(...groupResult.errors);
        } catch (error) {
          group.forEach(item => skipped.push({ file: item.file.name, message: error.message || 'Hostinger rejected the upload group.' }));
        }
        completedFiles += group.length;
        updateProgress(completedFiles, 0, files.length, `${queued} workbook${queued === 1 ? '' : 's'} queued`, skipped.length ? `${skipped.length} skipped · continuing safely` : (groupIndex < groups.length - 1 ? 'Cooling down before the next upload group…' : 'Preparing the selected operation…'));
        if (groupIndex < groups.length - 1) await wait(15000);
      }

      if (!batchStarted || queued === 0) throw new Error('Hostinger rejected every selected workbook. Try a smaller workbook or contact the host.');
      status.textContent = `Queued ${queued} of ${files.length} workbooks`;
      detail.textContent = mode === 'review'
        ? `Extracting the first workbook for review${skipped.length ? ` · ${skipped.length} blocked workbook(s) skipped` : ''}…`
        : `Preparing the import${skipped.length ? ` · ${skipped.length} blocked workbook(s) will be listed as skipped` : ''}…`;
      percent.textContent = '100%';
      bar.style.width = '100%';
      const result = await finalizeBatch(token, skipped, mode);
      feedback.classList.remove('is-uploading');
      feedback.classList.add('is-complete');
      document.body.classList.remove('fast-upload-active');
      window.location.href = result.redirect || endpoint;
    } catch (error) {
      status.textContent = 'Upload stopped';
      detail.textContent = error.message;
      feedback.classList.remove('is-uploading');
      feedback.classList.add('has-error');
      document.body.classList.remove('fast-upload-active');
      buttons.forEach(button => { button.disabled = false; });
      window.alert(`${mode === 'review' ? 'Review' : 'Fast Batch'} upload stopped: ${error.message}`);
    }
  }, true);
})();