(() => {
  const root = document.querySelector('[data-product-intake]');
  if (!root) return;

  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
  const typeInputs = [...root.querySelectorAll('[data-intake-type]')];
  const startButton = root.querySelector('[data-intake-start]');
  const message = root.querySelector('[data-intake-message]');
  const uploadPanel = root.querySelector('[data-intake-upload]');
  const reviewPanel = root.querySelector('[data-intake-review]');
  const nextPanel = root.querySelector('[data-intake-next]');
  const filePicker = root.querySelector('[data-intake-file-picker]');
  const folderPicker = root.querySelector('[data-intake-folder-picker]');
  const processButton = root.querySelector('[data-intake-process]');
  const clearButton = root.querySelector('[data-intake-clear]');
  const fileList = root.querySelector('[data-intake-file-list]');
  const reviewList = root.querySelector('[data-intake-review-list]');
  const editorHost = root.querySelector('[data-intake-editor-host]');
  const editorStatus = root.querySelector('[data-intake-editor-status]');
  const detailsButton = root.querySelector('[data-intake-details]');
  const modal = document.querySelector('[data-intake-file-modal]');
  const modalTitle = modal.querySelector('[data-intake-file-title]');
  const modalReport = modal.querySelector('[data-intake-file-report]');
  const modalConfirm = modal.querySelector('[data-intake-file-confirm]');
  const modalReject = modal.querySelector('[data-intake-file-reject]');
  const state = { sessionId: root.dataset.sessionId || null, type: root.dataset.productType || null, files: [], primaryIndex: 0, processing: false, activeIngestionId: null, archiveEntries: [], editorUrl: null, courseUrl: null, filesReviewed: false };
  const setEditorStatus = (value) => {
    let target = document.querySelector('[data-intake-editor-status], [data-intake-message], [data-product-workspace-status]');
    if (!target) {
      const workspace = document.querySelector('.product-editor');
      if (workspace) {
        target = document.createElement('p');
        target.className = 'product-ingestion-info';
        target.dataset.productWorkspaceStatus = '';
        target.setAttribute('role', 'status');
        target.setAttribute('aria-live', 'polite');
        const heading = workspace.querySelector('.store-section-head');
        (heading || workspace).appendChild(target);
      }
    }
    if (target) target.textContent = value;
  };
  const currentWorkspace = (selector) => editorHost?.querySelector(selector) || document.querySelector(selector);

  const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;',
  }[ch]));
  const bytes = (value) => {
    const n = Number(value || 0);
    if (n < 1024) return n.toFixed(0) + ' بایت';
    if (n < 1048576) return (n / 1024).toFixed(1) + ' کیلوبایت';
    if (n < 1073741824) return (n / 1048576).toFixed(2) + ' مگابایت';
    return (n / 1073741824).toFixed(2) + ' گیگابایت';
  };
  const url = (template, token, value) => template.replace(token, encodeURIComponent(value));
  const selectedType = () => typeInputs.find((input) => input.checked)?.value || 'digital_file';
  const request = async (target, options = {}) => {
    const response = await fetch(target, {
      credentials: 'same-origin',
      cache: 'no-store',
      ...options,
      headers: {
        'Accept': 'application/json',
        ...(options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
        'X-CSRF-TOKEN': csrf,
        ...(options.headers || {}),
      },
    });
    const payload = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(payload.message || 'درخواست انجام نشد.');
    return payload;
  };


  const dropOverlay = root.querySelector('[data-intake-drop-overlay]');
  let dragDepth = 0;
  const collectEntry = (entry, parent = '') => new Promise((resolve) => {
    if (entry.isFile) {
      entry.file((file) => {
        Object.defineProperty(file, 'relativePath', { value: parent + file.name, configurable: true });
        resolve([file]);
      }, () => resolve([]));
      return;
    }
    if (!entry.isDirectory) { resolve([]); return; }
    const reader = entry.createReader();
    const readBatch = async (all = []) => {
      reader.readEntries(async (batch) => {
        if (!batch.length) { resolve(all); return; }
        for (const child of batch) all.push(...await collectEntry(child, parent + entry.name + '/'));
        readBatch(all);
      }, () => resolve(all));
    };
    readBatch();
  });
  const extractDroppedFiles = async (dataTransfer) => {
    const items = [...(dataTransfer?.items || [])];
    if (!items.length) return [...(dataTransfer?.files || [])];
    const collected = [];
    for (const item of items) {
      if (item.kind !== 'file') continue;
      const entry = item.webkitGetAsEntry?.();
      if (entry) collected.push(...await collectEntry(entry));
      else {
        const file = item.getAsFile?.();
        if (file) collected.push(file);
      }
    }
    return collected;
  };
  document.addEventListener('dragenter', (event) => {
    if (!state.sessionId || state.processing || ![...(event.dataTransfer?.types || [])].includes('Files')) return;
    event.preventDefault();
    dragDepth++;
    dropOverlay.hidden = false;
  });
  document.addEventListener('dragover', (event) => {
    if (!state.sessionId || state.processing || ![...(event.dataTransfer?.types || [])].includes('Files')) return;
    event.preventDefault();
    if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
    dropOverlay.hidden = false;
  });
  document.addEventListener('dragleave', (event) => {
    if (!state.sessionId || ![...(event.dataTransfer?.types || [])].includes('Files')) return;
    dragDepth = Math.max(0, dragDepth - 1);
    if (dragDepth === 0) dropOverlay.hidden = true;
  });
  document.addEventListener('drop', async (event) => {
    if (!state.sessionId || ![...(event.dataTransfer?.types || [])].includes('Files')) return;
    event.preventDefault();
    dragDepth = 0;
    dropOverlay.hidden = true;
    try {
      const dropped = await extractDroppedFiles(event.dataTransfer);
      addFiles(dropped);
      if (dropped.length) {
        uploadPanel.hidden = false;
        uploadPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        message.textContent = dropped.length + ' فایل از دراپ‌و‌دراپ به فهرست انتخاب افزوده شد.';
      }
    } catch (error) {
      message.textContent = error.message || 'خواندن فایل‌های رهاشده ممکن نشد.';
    }
  });

  const renderSelected = () => {
    const total = state.files.reduce((sum, file) => sum + file.size, 0);
    const dirs = new Set(state.files.map(file => (file.webkitRelativePath || '').split('/').slice(0, -1).join('/')).filter(Boolean));
    const archiveCount = state.files.filter(file => /\.(zip|tar|gz|bz2)$/i.test(file.name)).length;
    root.querySelector('[data-stat-files]').textContent = String(state.files.length);
    root.querySelector('[data-stat-folders]').textContent = String(dirs.size);
    root.querySelector('[data-stat-archives]').textContent = String(archiveCount);
    root.querySelector('[data-stat-size]').textContent = bytes(total);
    fileList.innerHTML = state.files.map((file, index) => (
      '<div><span>' + escapeHtml(file.relativePath || file.webkitRelativePath || file.name) + '</span><small>' + bytes(file.size) +
      (state.type === 'digital_file' ? (index === state.primaryIndex ? ' · فایل اصلی' : '') : '') + '</small>' +
      (state.type === 'digital_file' ? '<label><input type="radio" name="intake-primary" data-primary-index="' + index + '"' +
        (index === state.primaryIndex ? ' checked' : '') + '> فایل اصلی</label>' : '') + '</div>'
    )).join('');
    processButton.disabled = state.files.length === 0 || state.processing;
  };

  const addFiles = (files) => {
    const incoming = [...files].filter(file => file && file.size > 0);
    const known = new Set(state.files.map(file => (file.relativePath || file.webkitRelativePath || file.name) + ':' + file.size + ':' + file.lastModified));
    for (const file of incoming) {
      const key = (file.relativePath || file.webkitRelativePath || file.name) + ':' + file.size + ':' + file.lastModified;
      if (!known.has(key)) { state.files.push(file); known.add(key); }
    }
    renderSelected();
  };

  modalReport.addEventListener('click', (event) => {
    const row = event.target.closest('[data-archive-entry-index]');
    if (!row) return;
    const entry = state.archiveEntries[Number(row.dataset.archiveEntryIndex)];
    const detail = modalReport.querySelector('[data-intake-entry-detail]');
    if (!entry || !detail) return;
    const metadata = entry.metadata && typeof entry.metadata === 'object' ? entry.metadata : {};
    const fields = [
      ['نام و مسیر', entry.name || '—'],
      ['نوع', entry.type === 'directory' ? 'پوشه' : 'فایل'],
      ['حجم بازشده', bytes(entry.size_bytes)],
      ['حجم فشرده', bytes(entry.compressed_bytes)],
      ['وضعیت بررسی محتوا', entry.content_scan || '—'],
      ...Object.entries(metadata).map(([key, value]) => [key, value]),
    ];
    detail.innerHTML = '<h4>جزئیات مورد انتخاب‌شده</h4><dl>' + fields.map(([key, value]) =>
      '<div><dt>' + escapeHtml(key) + '</dt><dd>' + escapeHtml(value) + '</dd></div>'
    ).join('') + '</dl>';
    detail.hidden = false;
  });

  const showInspection = (file, payload) => new Promise((resolve) => {
    const inspection = payload.inspection || {};
    const details = [
      ['نوع شناسایی‌شده', inspection.detected_type || 'نامشخص'],
      ['حجم واقعی', bytes(payload.file?.size_bytes || file.size)],
      ['نوع MIME', inspection.mime || payload.file?.mime || 'نامشخص'],
      ['تعداد صفحات', inspection.page_count ?? '—'],
      ['ابعاد', inspection.dimensions ? JSON.stringify(inspection.dimensions) : '—'],
      ['تعداد اعضای آرشیو', inspection.archive_entry_count ?? 0],
      ['حجم بازشده آرشیو', inspection.archive_expanded_bytes ? bytes(inspection.archive_expanded_bytes) : '—'],
      ['سطح ریسک ساختاری', inspection.risk_level || 'نامشخص'],
      ['SHA-256', payload.file?.sha256 || '—'],
      ['موتور بررسی', inspection.scan_label || 'بررسی ساختاری داخلی فراست'],
    ];
    const entries = Array.isArray(inspection.archive_entries) ? inspection.archive_entries : [];
    const entryRows = entries.slice(0, 200).map(entry => {
      const metadata = entry.metadata && typeof entry.metadata === 'object'
        ? Object.entries(entry.metadata).filter(([, value]) => value !== null && value !== '').map(([key, value]) => key + ': ' + value).join(' · ')
        : '';
      return '<tr tabindex="0" role="button" data-archive-entry-index="' + entries.indexOf(entry) + '"><td>' + escapeHtml(entry.name || '—') + '</td><td>' +
        escapeHtml(entry.type === 'directory' ? 'پوشه' : 'فایل') + '</td><td>' +
        bytes(entry.size_bytes) + '</td><td>' + escapeHtml(metadata || 'برای مشاهده جزئیات کلیک کنید') + '</td></tr>';
    }).join('');
    state.archiveEntries = entries;
    const metadataNotes = Array.isArray(inspection.metadata_notes) ? inspection.metadata_notes : [];
    const metadataNotesHtml = metadataNotes.length
      ? '<h4>فراداده و یادداشت‌های فایل</h4>' + metadataNotes.map(note => '<p class="product-ingestion-info">' + escapeHtml(note) + '</p>').join('')
      : '';
    const archiveTable = entries.length
      ? '<h4>محتویات آرشیو (' + entries.length + ' مورد؛ برای جزئیات روی ردیف کلیک کنید)</h4><div class="intake-archive-table-wrap"><table class="intake-archive-table"><thead><tr><th>نام و مسیر</th><th>نوع</th><th>حجم بازشده</th><th>فراداده شناسایی‌شده</th></tr></thead><tbody>' +
        entryRows + '</tbody></table>' + (entries.length > 200 ? '<p>برای جلوگیری از سنگین‌شدن صفحه، ۲۰۰ مورد نخست نمایش داده شده‌اند.</p>' : '') + '</div><section data-intake-entry-detail hidden></section>'
      : '';
    modalTitle.textContent = file.webkitRelativePath || file.name;
    modalReport.innerHTML = '<div class="product-ingestion-report-grid">' + details.map(([label, value]) =>
      '<div><small>' + escapeHtml(label) + '</small><b>' + escapeHtml(value) + '</b></div>'
    ).join('') + '</div>' + metadataNotesHtml + archiveTable +
      (inspection.safe ? '<p>فایل از بررسی ساختاری عبور کرد. این نتیجه به‌معنی اسکن آنتی‌ویروس کامل نیست.</p>' : '<p class="product-ingestion-warning">فایل از بررسی ساختاری عبور نکرده و ذخیره نمی‌شود.</p>') +
      (Array.isArray(inspection.findings) ? inspection.findings.map(item => '<div class="product-ingestion-warning">' + escapeHtml(item) + '</div>').join('') : '') +
      (Array.isArray(inspection.warnings) ? inspection.warnings.map(item => '<div class="product-ingestion-warning">' + escapeHtml(item) + '</div>').join('') : '');
    modal.hidden = false;
    modalConfirm.disabled = !inspection.safe;
    modalConfirm.textContent = 'تأیید و انتقال به فضای مدیریت‌شده';
    modalReject.textContent = 'رد فایل';
    const finish = (confirmed) => {
      modalConfirm.removeEventListener('click', onConfirm);
      modalReject.removeEventListener('click', onReject);
      modal.hidden = true;
      resolve(confirmed);
    };
    const onConfirm = () => finish(true);
    const onReject = () => finish(false);
    modalConfirm.addEventListener('click', onConfirm);
    modalReject.addEventListener('click', onReject);
  });

  const preflightOne = async (file, index) => {
    const form = new FormData();
    form.append('file', file, file.name);
    form.append('relative_path', file.relativePath || file.webkitRelativePath || file.name);
    form.append('is_primary', state.type === 'digital_file' && index === state.primaryIndex ? '1' : '0');
    const target = url(root.dataset.preflightUrlTemplate, '__SESSION__', state.sessionId);
    const preflight = await request(target, { method: 'POST', body: form });
    if (!preflight.inspection?.safe) throw new Error('فایل ' + file.name + ' از بررسی ساختاری عبور نکرد.');
    const accepted = await showInspection(file, preflight);
    if (!accepted) {
      const cancelTarget = url(url(root.dataset.cancelUrlTemplate, '__SESSION__', state.sessionId), '__INGESTION__', preflight.ingestion_id);
      await request(cancelTarget, { method: 'DELETE' });
      throw new Error('فایل ' + file.name + ' توسط کاربر رد شد.');
    }
    const confirmTarget = url(url(root.dataset.confirmUrlTemplate, '__SESSION__', state.sessionId), '__INGESTION__', preflight.ingestion_id);
    await request(confirmTarget, { method: 'POST' });
  };

  const renderProgress = (payload) => {
    const session = payload.session || {};
    const progress = payload.progress || {};
    root.querySelector('[data-intake-session-status]').textContent = session.status || 'در حال بررسی';
    root.querySelector('[data-progress-uploaded]').textContent = String(progress.uploaded_count || 0);
    root.querySelector('[data-progress-reviewed]').textContent = String(progress.review_completed_count || 0);
    root.querySelector('[data-progress-pending]').textContent = String(progress.review_pending_count || 0);
    root.querySelector('[data-progress-attention]').textContent = String(progress.review_blocked_count || 0);
    reviewList.innerHTML = (progress.files || []).map(file => {
      const retryable = ['failed', 'awaiting_supervisor'].includes(file.supervisor_status)
        || (file.supervisor_status === 'manual_review_required' && file.review_reason === 'supervisor_dispatch_failed');
      const retryButton = retryable
        ? '<button type="button" class="store-outline-btn" data-intake-retry="' + escapeHtml(file.id) + '">تلاش مجدد بازبینی</button>'
        : '';
      const cancelButton = ['inspected', 'uploaded'].includes(file.status)
        ? '<button type="button" class="product-danger" data-intake-cancel="' + escapeHtml(file.id) + '">حذف از این فرایند</button>'
        : '';
      return '<div><span>' + escapeHtml(file.name) + '</span><small>' + bytes(file.size_bytes) + ' · ' +
        escapeHtml(file.supervisor_status || file.status) + '</small>' + retryButton + cancelButton + '</div>';
    }).join('');
    const allDone = progress.file_count > 0
      && progress.uploaded_count === progress.file_count
      && progress.review_completed_count === progress.file_count
      && session.status === 'files_reviewed';
    nextPanel.hidden = !allDone;
    root.querySelector('[data-intake-attention]').hidden = !(progress.review_blocked_count > 0);
    state.filesReviewed = allDone;
    filePicker.disabled = allDone;
    folderPicker.disabled = allDone;
    clearButton.disabled = allDone;
    processButton.disabled = state.processing || allDone || state.files.length === 0;
    const editorForm = root.closest('form');
    if (root.dataset.embedded === '1' && editorForm) {
      editorForm.dataset.intakeFilesReviewed = allDone ? '1' : '0';
    }
    if (allDone) {
      if (root.dataset.embedded === '1') {
        message.textContent = 'بازبینی همه فایل‌ها کامل شد. اکنون می‌توانید به مرحله پنجم بروید.';
        if (editorStatus) editorStatus.textContent = 'همه فایل‌ها با موفقیت بررسی و ذخیره شده‌اند.';
      } else {
        const detailsLink = root.querySelector('[data-intake-details]');
        if (detailsLink) detailsLink.href = url(root.dataset.detailsUrlTemplate, '__SESSION__', state.sessionId);
        message.textContent = 'بازبینی همه فایل‌ها کامل شد. اکنون می‌توانید مشخصات واقعی محصول را وارد کنید.';
      }
    }
  };

  let editorLoaded = false;
  let editorLoading = false;
  const loadProductEditor = async (targetOverride = null) => {
    if (editorLoading || (!targetOverride && (editorLoaded || !state.sessionId))) return;
    editorLoading = true;
    if (detailsButton) detailsButton.disabled = true;
    setEditorStatus('در حال آماده‌سازی فرم مشخصات در همین فضای کاری…');
    try {
      const target = targetOverride || state.editorUrl || url(root.dataset.detailsUrlTemplate, '__SESSION__', state.sessionId);
      const response = await fetch(target, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
      });
      const html = await response.text();
      if (!response.ok) {
        let messageText = 'بارگذاری فرم مشخصات انجام نشد.';
        try {
          const parsed = new DOMParser().parseFromString(html, 'text/html');
          messageText = parsed.querySelector('[data-error-message]')?.textContent?.trim() || messageText;
        } catch (_) {}
        throw new Error(messageText);
      }
      const parsed = new DOMParser().parseFromString(html, 'text/html');
      const editor = parsed.querySelector('.product-editor');
      if (!editor || !editor.querySelector('#productEditorForm')) {
        throw new Error('ساختار فرم محصول از پاسخ سرور دریافت نشد؛ اطلاعات این مرحله تغییر نکرده است.');
      }

      const nonceSource = document.querySelector('script[nonce]');
      parsed.querySelectorAll('style').forEach((style, index) => {
        const key = 'product-intake-editor-style-' + index;
        if (document.getElementById(key)) return;
        const copy = document.createElement('style');
        copy.id = key;
        if (style.nonce || nonceSource?.nonce) copy.nonce = style.nonce || nonceSource.nonce;
        copy.textContent = style.textContent || '';
        document.head.appendChild(copy);
      });

      const mountedEditor = document.importNode(editor, true);
      if (editorHost) {
        editorHost.replaceChildren(mountedEditor);
      } else {
        const currentEditor = document.querySelector('.product-editor');
        if (!currentEditor) throw new Error('فضای کاری فعلی برای جایگزینی فرم محصول پیدا نشد.');
        currentEditor.replaceWith(mountedEditor);
      }
      for (const sourceScript of parsed.querySelectorAll('script[data-product-editor-asset][src]')) {
        const runtimeAsset = document.createElement('script');
        runtimeAsset.src = sourceScript.src;
        runtimeAsset.defer = sourceScript.defer;
        if (sourceScript.nonce || nonceSource?.nonce) runtimeAsset.nonce = sourceScript.nonce || nonceSource.nonce;
        await new Promise((resolve, reject) => {
          runtimeAsset.onload = resolve;
          runtimeAsset.onerror = () => reject(new Error('بارگذاری یکی از ماژول‌های فرم محصول ناموفق بود.'));
          document.body.appendChild(runtimeAsset);
        });
      }
      parsed.querySelectorAll('script[data-product-editor-script]').forEach((editorScript, index) => {
        const runtime = document.createElement('script');
        runtime.dataset.intakeEditorRuntime = String(Date.now()) + '-' + index;
        if (editorScript.nonce || nonceSource?.nonce) runtime.nonce = editorScript.nonce || nonceSource.nonce;
        runtime.textContent = editorScript.textContent || '';
        document.body.appendChild(runtime);
      });

      editorLoaded = true;
      if (targetOverride) state.editorUrl = targetOverride;
      if (detailsButton) detailsButton.hidden = true;
      setEditorStatus('فرم محصول در همین فضای کاری بارگذاری شد.');
      mountedEditor.scrollIntoView({ behavior: 'smooth', block: 'start' });
      return true;
    } catch (error) {
      if (targetOverride) {
        editorLoaded = false;
        if (detailsButton) detailsButton.hidden = false;
      }
      setEditorStatus(error.message || 'بارگذاری فرم مشخصات ممکن نشد؛ می‌توانید دوباره تلاش کنید.');
      return false;
    } finally {
      editorLoading = false;
      if (detailsButton) detailsButton.disabled = false;
    }
  };
  detailsButton?.addEventListener('click', () => loadProductEditor(state.editorUrl));

  let courseLoading = false;
  const loadCourseWorkspace = async (target) => {
    if (!target || courseLoading) return false;
    courseLoading = true;
    setEditorStatus('در حال بارگذاری ساختار دوره در همین فضای کاری…');
    try {
      const response = await fetch(target, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'Accept': 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
      });
      const html = await response.text();
      if (!response.ok) throw new Error('بارگذاری ساختار دوره انجام نشد.');
      const parsed = new DOMParser().parseFromString(html, 'text/html');
      const workspace = parsed.querySelector('.course-admin');
      if (!workspace) throw new Error('ساختار مدیریت دوره در پاسخ سرور یافت نشد.');
      const nonceSource = document.querySelector('script[nonce]');
      parsed.querySelectorAll('link[rel="stylesheet"][href]').forEach((link) => {
        const exists = [...document.querySelectorAll('link[rel="stylesheet"]')].some((current) => current.href === link.href);
        if (!exists) {
          const copy = document.createElement('link');
          copy.rel = 'stylesheet';
          copy.href = link.href;
          document.head.appendChild(copy);
        }
      });
      parsed.querySelectorAll('style').forEach((style, index) => {
        const key = 'product-intake-course-style-' + index;
        if (document.getElementById(key)) return;
        const copy = document.createElement('style');
        copy.id = key;
        if (style.nonce || nonceSource?.nonce) copy.nonce = style.nonce || nonceSource.nonce;
        copy.textContent = style.textContent || '';
        document.head.appendChild(copy);
      });
      const existing = currentWorkspace('.course-admin');
      const mounted = document.importNode(workspace, true);
      if (existing) existing.replaceWith(mounted);
      else if (editorHost) editorHost.appendChild(mounted);
      else {
        const currentEditor = document.querySelector('.product-editor');
        if (!currentEditor) throw new Error('فضای کاری برای نمایش ساختار دوره پیدا نشد.');
        currentEditor.insertAdjacentElement('afterend', mounted);
      }
      parsed.querySelectorAll('script[data-product-editor-script]').forEach((sourceScript, index) => {
        const runtime = document.createElement('script');
        runtime.dataset.intakeEditorRuntime = 'course-' + String(Date.now()) + '-' + index;
        if (sourceScript.nonce || nonceSource?.nonce) runtime.nonce = sourceScript.nonce || nonceSource.nonce;
        runtime.textContent = sourceScript.textContent || '';
        document.body.appendChild(runtime);
      });
      state.courseUrl = target;
      setEditorStatus('تنظیمات، فصل‌ها، جلسات و منابع دوره اکنون در همین فضای کاری در دسترس‌اند.');
      return true;
    } catch (error) {
      setEditorStatus(error.message || 'ساختار دوره بارگذاری نشد؛ می‌توانید دوباره تلاش کنید.');
      return false;
    } finally {
      courseLoading = false;
    }
  };

  document.addEventListener('click', (event) => {
    const link = event.target.closest('a[data-course-workspace-url]');
    if (!link || !document.contains(link) || event.defaultPrevented || event.button !== 0
      || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.target) return;
    event.preventDefault();
    loadCourseWorkspace(link.dataset.courseWorkspaceUrl || link.href);
  });

  document.addEventListener('click', (event) => {
    const link = event.target.closest('a[data-product-workspace-url]');
    if (!link || !document.contains(link) || event.defaultPrevented || event.button !== 0
      || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || link.target) return;
    event.preventDefault();
    const existingEditor = currentWorkspace('.product-editor');
    if (existingEditor) {
      existingEditor.scrollIntoView({ behavior: 'smooth', block: 'start' });
      return;
    }
    loadProductEditor(link.dataset.productWorkspaceUrl || link.href);
  });

  document.addEventListener('submit', async (event) => {
    if (event.defaultPrevented) return;
    const form = event.target.closest('form');
    if (!form || !document.contains(form) || form.target || form.method.toLowerCase() !== 'post' || form.dataset.noAjax !== undefined) return;
    if (!form.closest('.product-editor, .course-admin')) return;
    event.preventDefault();
    const isProductForm = form.id === 'productEditorForm';
    const button = event.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
    if (button?.dataset.workspaceSubmitting === '1') return;
    if (button) {
      button.dataset.workspaceSubmitting = '1';
      button.disabled = true;
      button.setAttribute('aria-busy', 'true');
    }
    setEditorStatus(isProductForm
      ? 'در حال ذخیره محصول در همین فضای کاری…'
      : 'در حال ثبت تغییرات این بخش؛ فضای کاری حفظ می‌شود…');
    try {
      const response = await fetch(form.action, {
        method: (form.method || 'POST').toUpperCase(),
        body: new FormData(form),
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          'Accept': isProductForm ? 'application/json' : 'text/html',
          'X-Requested-With': 'XMLHttpRequest',
          'X-CSRF-TOKEN': csrf,
        },
      });
      if (isProductForm) {
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) {
          const firstError = Object.values(payload.errors || {}).flat()[0];
          throw new Error(firstError || payload.message || 'ذخیره محصول انجام نشد.');
        }
        if (!payload.edit_url) throw new Error('سرور نشانی ادامه ویرایش محصول را برنگرداند.');
        if (payload.created) {
          state.editorUrl = payload.edit_url;
          setEditorStatus('محصول به‌صورت پیش‌نویس خصوصی ذخیره شد؛ در حال بازکردن گام‌های تکمیلی…');
          const mounted = await loadProductEditor(payload.edit_url);
          if (!mounted) throw new Error('محصول ثبت شد، اما فرم مرحلهٔ بعد بارگذاری نشد؛ از تلاش مجدد استفاده کنید.');
          if (payload.product_type === 'course' && payload.course_url) {
            state.courseUrl = payload.course_url;
            const courseMounted = await loadCourseWorkspace(payload.course_url);
            if (!courseMounted) throw new Error('محصول ثبت شد؛ ساختار دوره بارگذاری نشد و از پیوند مدیریت دوره می‌توانید دوباره تلاش کنید.');
          }
          window.history.replaceState({}, '', payload.edit_url);
          setEditorStatus(payload.product_type === 'course'
            ? 'مشخصات و ساختار دوره در همین فضای کاری بارگذاری شدند.'
            : 'مشخصات محصول ذخیره شد؛ رسانه‌ها و فایل‌ها را در همین فضای کاری تکمیل کنید.');
        } else {
          setEditorStatus('تغییرات محصول ذخیره شد؛ فضای کاری و بخش‌های باز فعلی حفظ شدند.');
        }
        return;
      }

      const html = await response.text();
      if (!response.ok) {
        let messageText = 'ثبت تغییرات انجام نشد.';
        try {
          const payload = JSON.parse(html);
          messageText = Object.values(payload.errors || {}).flat()[0] || payload.message || messageText;
        } catch (_) {
          const parsedError = new DOMParser().parseFromString(html, 'text/html');
          messageText = parsedError.querySelector('[data-error-message], .store-alert.error')?.textContent?.trim() || messageText;
        }
        throw new Error(messageText);
      }
      const parsed = new DOMParser().parseFromString(html, 'text/html');
      const courseForm = Boolean(form.closest('.course-admin'));
      const selector = courseForm ? '.course-admin' : '.product-editor';
      const refreshed = parsed.querySelector(selector);
      const current = currentWorkspace(selector);
      if (!refreshed || !current) throw new Error('پاسخ ذخیره دریافت شد اما بخش به‌روز‌شده برای نمایش پیدا نشد.');
      const mounted = document.importNode(refreshed, true);
      current.replaceWith(mounted);
      const nonceSource = document.querySelector('script[nonce]');
      parsed.querySelectorAll('style').forEach((style, index) => {
        const key = (courseForm ? 'product-intake-course-style-' : 'product-intake-editor-style-') + index;
        if (document.getElementById(key)) return;
        const copy = document.createElement('style');
        copy.id = key;
        if (style.nonce || nonceSource?.nonce) copy.nonce = style.nonce || nonceSource.nonce;
        copy.textContent = style.textContent || '';
        document.head.appendChild(copy);
      });
      parsed.querySelectorAll('script[data-product-editor-script]').forEach((sourceScript, index) => {
        const runtime = document.createElement('script');
        runtime.dataset.intakeEditorRuntime = String(Date.now()) + '-' + index;
        if (sourceScript.nonce || nonceSource?.nonce) runtime.nonce = sourceScript.nonce || nonceSource.nonce;
        runtime.textContent = sourceScript.textContent || '';
        document.body.appendChild(runtime);
      });
      const feedback = mounted.querySelector('.store-alert.success, .store-alert.error');
      setEditorStatus(feedback?.textContent?.trim() || 'تغییرات ثبت شد و بخش مربوطه در همین فضای کاری تازه‌سازی شد.');
    } catch (error) {
      setEditorStatus(error.message || 'ثبت تغییرات انجام نشد؛ اطلاعات فرم حفظ شده‌اند.');
    } finally {
      if (button && button.isConnected) {
        button.disabled = false;
        button.removeAttribute('aria-busy');
        button.dataset.workspaceSubmitting = '0';
        button.dataset.submitting = '0';
      }
    }
  });

  root.addEventListener('product-intake:session-ready', (event) => {
    const sessionId = event.detail?.sessionId;
    const productType = event.detail?.productType;
    if (!sessionId || !productType) return;
    state.sessionId = String(sessionId);
    state.type = productType;
    root.dataset.sessionId = state.sessionId;
    root.dataset.productType = state.type;
    uploadPanel.hidden = false;
    reviewPanel.hidden = false;
    root.querySelector('[data-intake-type-label]').textContent = state.type === 'course' ? 'دوره آموزشی' : 'فایل دیجیتال';
    message.textContent = 'نشست خصوصی ایجاد شد. فایل‌ها را در همین مرحله انتخاب کنید.';
    pollProgress();
  });

  const pollProgress = async () => {
    if (!state.sessionId) return;
    const target = url(root.dataset.progressUrlTemplate, '__SESSION__', state.sessionId);
    try {
      const payload = await request(target);
      renderProgress(payload);
      const status = payload.session?.status;
      if (!['files_reviewed', 'review_attention', 'review_failed', 'submitted'].includes(status)) {
        window.setTimeout(pollProgress, 3000);
      }
    } catch (error) {
      message.textContent = error.message || 'دریافت وضعیت فرایند ممکن نشد.';
    }
  };

  startButton?.addEventListener('click', async () => {
    startButton.disabled = true;
    try {
      state.type = selectedType();
      const payload = await request(root.dataset.startUrl, {
        method: 'POST',
        body: JSON.stringify({ product_type: state.type }),
      });
      state.sessionId = payload.intake_session_id;
      uploadPanel.hidden = false;
      reviewPanel.hidden = false;
      root.querySelector('[data-intake-type-label]').textContent = state.type === 'course' ? 'دوره آموزشی' : 'فایل دیجیتال';
      message.textContent = 'فرایند خصوصی ایجاد شد. فایل‌ها را انتخاب کنید.';
      uploadPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      pollProgress();
    } catch (error) {
      message.textContent = error.message || 'شروع فرایند ممکن نشد.';
      startButton.disabled = false;
    }
  });

  filePicker.addEventListener('change', () => addFiles(filePicker.files));
  folderPicker.addEventListener('change', () => addFiles(folderPicker.files));
  reviewList.addEventListener('click', async (event) => {
    const cancelButton = event.target.closest('[data-intake-cancel]');
    if (cancelButton && !cancelButton.disabled) {
      cancelButton.disabled = true;
      try {
        const target = url(url(root.dataset.cancelUrlTemplate, '__SESSION__', state.sessionId), '__INGESTION__', cancelButton.dataset.intakeCancel);
        const cancellation = await request(target, { method: 'DELETE' });
        message.textContent = cancellation.cleanup_pending
          ? 'فایل از فرایند حذف شد؛ پاک‌سازی فیزیکی آن به‌دلیل اختلال موقت در صف تلاش مجدد قرار گرفت.'
          : 'فایل از فرایند حذف شد؛ فایل‌های دیگر دست‌نخورده باقی ماندند.';
        await pollProgress();
      } catch (error) {
        message.textContent = error.message || 'حذف فایل از فرایند ممکن نشد.';
        cancelButton.disabled = false;
      }
      return;
    }

    const button = event.target.closest('[data-intake-retry]');
    if (!button || button.disabled) return;
    button.disabled = true;
    try {
      const target = url(url(root.dataset.retryUrlTemplate, '__SESSION__', state.sessionId), '__INGESTION__', button.dataset.intakeRetry);
      await request(target, { method: 'POST' });
      message.textContent = 'بازبینی دوباره در صف قرار گرفت.';
      await pollProgress();
    } catch (error) {
      message.textContent = error.message || 'ارسال مجدد بازبینی ممکن نشد.';
      button.disabled = false;
    }
  });

  fileList.addEventListener('change', (event) => {
    const radio = event.target.closest('[data-primary-index]');
    if (!radio) return;
    state.primaryIndex = Number(radio.dataset.primaryIndex);
    renderSelected();
  });
  clearButton.addEventListener('click', () => {
    state.files = [];
    state.primaryIndex = 0;
    filePicker.value = '';
    folderPicker.value = '';
    renderSelected();
  });

  processButton.addEventListener('click', async () => {
    if (state.processing || state.files.length === 0) return;
    state.processing = true;
    processButton.disabled = true;
    if (startButton) startButton.disabled = true;
    reviewPanel.hidden = false;
    try {
      for (let i = 0; i < state.files.length; i++) {
        message.textContent = 'در حال بررسی فایل ' + (i + 1) + ' از ' + state.files.length + ': ' + state.files[i].name;
        await preflightOne(state.files[i], i);
        await pollProgress();
      }
      message.textContent = 'انتقال فایل‌ها تمام شد؛ در انتظار تکمیل بازبینی ناظر هستیم.';
      pollProgress();
    } catch (error) {
      message.textContent = error.message || 'فرایند بررسی فایل متوقف شد.';
    } finally {
      state.processing = false;
      processButton.disabled = state.files.length === 0 || state.filesReviewed;
    }
  });

  renderSelected();
  if (state.sessionId) {
    uploadPanel.hidden = false;
    reviewPanel.hidden = false;
    pollProgress();
  }
})();
