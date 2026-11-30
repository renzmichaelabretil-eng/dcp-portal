(() => {
  const formatBytes = bytes => bytes < 1048576 ? `${(bytes / 1024).toFixed(1)} KB` : `${(bytes / 1048576).toFixed(1)} MB`;
  document.querySelectorAll('form[data-inventory-processing][enctype="multipart/form-data"]').forEach(form => {
    if(form.dataset.uploadProgressBound==='1')return;
    form.dataset.uploadProgressBound='1';
    const fileInput=form.querySelector('input[type="file"]');
    fileInput?.addEventListener('change',()=>{
      form.querySelector('.excel-upload-selection')?.remove();
      const selected=[...(fileInput.files||[])];
      if(!selected.length)return;
      const total=selected.reduce((sum,file)=>sum+file.size,0);
      const notice=document.createElement('div');notice.className='excel-upload-selection';
      notice.innerHTML=`<strong>${selected.length} workbook${selected.length===1?'':'s'} ready to upload</strong><span>${formatBytes(total)} total · Progress will appear here after you click Extract and Preview.</span>`;
      fileInput.closest('.wide')?.append(notice);
    });
    form.addEventListener('submit', event => {
      event.preventDefault();
      if (form.dataset.uploading === '1') return;
      form.dataset.uploading = '1';
      const files = [...(fileInput?.files || [])];
      const button = form.querySelector('button[type="submit"]');
      const originalButton = button?.innerHTML || '';
      const totalSize = files.reduce((sum, file) => sum + file.size, 0);
      const status = document.createElement('div');
      status.className = 'excel-upload-progress';
      status.setAttribute('role', 'status'); status.setAttribute('aria-live', 'polite');
      status.innerHTML = '<div class="excel-upload-progress-head"><div><strong data-upload-title></strong><span data-upload-detail></span></div><b data-upload-percent>0%</b></div><div class="excel-upload-progress-track"><i data-upload-bar></i></div><small data-upload-state>Please keep this page open while the upload completes.</small>';
      form.append(status);
      const title=status.querySelector('[data-upload-title]'),detail=status.querySelector('[data-upload-detail]'),percent=status.querySelector('[data-upload-percent]'),bar=status.querySelector('[data-upload-bar]'),state=status.querySelector('[data-upload-state]');
      title.textContent=`Uploading ${files.length} workbook${files.length===1?'':'s'}...`; detail.textContent=`0 KB of ${formatBytes(totalSize)}`;
      if(button){button.disabled=true;button.innerHTML='<span class="button-spinner" aria-hidden="true"></span> Uploading 0%';}
      status.scrollIntoView({behavior:'smooth',block:'nearest'});
      const request=new XMLHttpRequest();
      request.open((form.method||'POST').toUpperCase(),form.action||location.href,true);
      request.upload.addEventListener('progress',progress=>{if(!progress.lengthComputable)return;const value=Math.min(100,Math.round(progress.loaded/progress.total*100));percent.textContent=`${value}%`;bar.style.width=`${value}%`;detail.textContent=`${formatBytes(progress.loaded)} of ${formatBytes(progress.total)}`;if(button)button.innerHTML=`<span class="button-spinner" aria-hidden="true"></span> Uploading ${value}%`;});
      request.upload.addEventListener('load',()=>{percent.textContent='100%';bar.style.width='100%';title.textContent='Upload complete';detail.textContent=`${files.length} workbook${files.length===1?'':'s'} transferred`;state.textContent='Reading sheets, validating School IDs, and checking duplicate records...';status.classList.add('is-processing');if(button)button.innerHTML='<span class="button-spinner" aria-hidden="true"></span> Processing workbooks...';});
      request.addEventListener('load',()=>{if(request.status>=200&&request.status<400){location.href=request.responseURL||location.href;return;}form.dataset.uploading='0';status.classList.add('has-error');title.textContent='Upload failed';state.textContent=`The server returned error ${request.status}. Please try again.`;if(button){button.disabled=false;button.innerHTML=originalButton;}});
      request.addEventListener('error',()=>{form.dataset.uploading='0';status.classList.add('has-error');title.textContent='Connection interrupted';state.textContent='Check the connection and upload the workbooks again.';if(button){button.disabled=false;button.innerHTML=originalButton;}});
      const payload=new FormData(form);
      if(event.submitter?.name)payload.set(event.submitter.name,event.submitter.value);
      request.send(payload);
    });
  });
})();
