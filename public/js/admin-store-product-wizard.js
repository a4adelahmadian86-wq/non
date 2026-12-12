(() => {
  const form = document.getElementById('productEditorForm');
  if (!form || form.dataset.wizardInitialized === '1') return;

  const editorRoot = form.closest('.product-editor');
  const nav = editorRoot?.querySelector('.product-workflow');
  const identityHeading = form.querySelector('#product-identity');
  const pricingHeading = form.querySelector('#product-pricing');
  const contentHeading = form.querySelector('#product-content');
  const fileHeading = form.querySelector('#product-upload-step');
  const discoveryHeading = form.querySelector('#product-discovery');
  const supervisorHeading = form.querySelector('#product-ai-supervisor');
  const identityGrid = identityHeading?.nextElementSibling;
  const pricingGrid = pricingHeading?.nextElementSibling;

  if (!identityHeading || !pricingHeading || !contentHeading || !discoveryHeading || !supervisorHeading
      || !identityGrid?.classList.contains('product-editor-grid')
      || !pricingGrid?.classList.contains('product-editor-grid')) return;

  const makePanel = (title, index) => {
    const panel = document.createElement('section');
    panel.className = 'product-wizard-panel';
    panel.dataset.wizardPanel = String(index);
    panel.setAttribute('aria-label', title);
    return panel;
  };

  const identityPanel = makePanel('مشخصات و دسته‌بندی', 0);
  identityHeading.parentNode.insertBefore(identityPanel, identityHeading);
  identityPanel.append(identityHeading, identityGrid);

  const pricingPanel = makePanel('قیمت‌گذاری', 1);
  pricingHeading.parentNode.insertBefore(pricingPanel, pricingHeading);
  pricingPanel.append(pricingHeading, pricingGrid);

  const wrapRange = (start, end, title, index) => {
    const panel = makePanel(title, index);
    let node = start;
    while (node && node !== end) {
      const next = node.nextSibling;
      panel.appendChild(node);
      node = next;
    }
    form.insertBefore(panel, end || null);
    return panel;
  };

  const contentPanel = wrapRange(contentHeading, fileHeading || discoveryHeading, 'محتوا و معرفی', 2);
  const panels = [identityPanel, pricingPanel, contentPanel];
  if (fileHeading) panels.push(wrapRange(fileHeading, discoveryHeading, 'فایل اصلی', 3));
  const discoveryPanel = wrapRange(discoveryHeading, supervisorHeading, 'نمایش در فروشگاه', panels.length);
  panels.push(discoveryPanel);
  const supervisorPanel = wrapRange(supervisorHeading, null, 'ناظر هوشمند', panels.length);
  panels.push(supervisorPanel);

  const stepLinks = Array.from(nav?.querySelectorAll('a') || []);
  const linkToPanel = new Map();
  panels.forEach((panel, index) => {
    const target = panel.querySelector('[id]')?.id;
    const link = stepLinks.find(item => (item.getAttribute('href') || '').slice(1) === target);
    if (link) linkToPanel.set(link, index);
  });
  // Intake files are inspected before product details by the secure backend flow.
  // The fourth panel is a confirmation checkpoint, not a second upload mechanism.
  let current = 0;

  const progress = document.createElement('div');
  progress.className = 'product-wizard-progress';
  progress.innerHTML = '<strong data-wizard-current-step></strong><span>هر مرحله را جداگانه تکمیل کنید؛ امکان بازگشت به مراحل قبلی وجود دارد.</span>';
  form.insertBefore(progress, panels[0]);

  const validatePanel = panel => {
    const fields = Array.from(panel.querySelectorAll('input,select,textarea'))
      .filter(field => !field.disabled && field.type !== 'hidden');
    const invalid = fields.find(field => !field.checkValidity());
    if (!invalid) return true;
    invalid.reportValidity();
    invalid.focus({ preventScroll: false });
    return false;
  };

  const show = index => {
    current = Math.max(0, Math.min(index, panels.length - 1));
    panels.forEach((panel, panelIndex) => {
      panel.hidden = panelIndex !== current;
      panel.setAttribute('aria-hidden', panelIndex === current ? 'false' : 'true');
    });
    stepLinks.forEach(link => {
      const panelIndex = linkToPanel.get(link);
      if (panelIndex === undefined) {
        link.hidden = true;
        return;
      }
      const active = panelIndex === current;
      const complete = panelIndex < current;
      link.hidden = false;
      link.setAttribute('aria-current', active ? 'step' : 'false');
      link.setAttribute('aria-disabled', panelIndex > current ? 'true' : 'false');
      link.tabIndex = panelIndex <= current ? 0 : -1;
      link.classList.toggle('is-complete', complete);
      const badge = link.querySelector('span');
      if (badge) badge.textContent = complete ? '✓' : String(panelIndex + 1);
    });
    const label = progress.querySelector('[data-wizard-current-step]');
    const titles = ['مشخصات و دسته‌بندی','قیمت‌گذاری','محتوا و معرفی', ...(fileHeading ? ['فایل اصلی'] : []),'نمایش در فروشگاه','ناظر هوشمند'];
    label.textContent = 'گام ' + (current + 1) + ' از ' + panels.length + ' · ' + titles[current];
    form.querySelectorAll('[data-wizard-back],[data-wizard-next]').forEach(button => {
      if (button.hasAttribute('data-wizard-back')) button.disabled = current === 0;
      if (button.hasAttribute('data-wizard-next')) button.textContent = current === panels.length - 1 ? 'ثبت محصول' : 'مرحله بعد';
    });
  };

  panels.forEach((panel, index) => {
    const actions = document.createElement('div');
    actions.className = 'product-wizard-actions';
    const back = document.createElement('button');
    back.type = 'button';
    back.className = 'product-wizard-back';
    back.dataset.wizardBack = '';
    back.textContent = 'مرحله قبل';
    back.disabled = index === 0;
    back.addEventListener('click', () => show(current - 1));

    const next = document.createElement('button');
    next.type = 'button';
    next.className = 'product-wizard-next';
    next.dataset.wizardNext = '';
    next.textContent = index === panels.length - 1 ? 'ثبت محصول' : 'مرحله بعد';
    next.addEventListener('click', () => {
      if (!validatePanel(panel)) return;
      if (current < panels.length - 1) {
        show(current + 1);
        panels[current].scrollIntoView({ behavior: 'smooth', block: 'start' });
        return;
      }
      form.requestSubmit();
    });
    actions.append(back, next);
    panel.appendChild(actions);
  });

  stepLinks.forEach(link => link.addEventListener('click', event => {
    event.preventDefault();
    const target = linkToPanel.get(link);
    if (target !== undefined && target <= current) show(target);
  }));

  form.noValidate = true;
  form.addEventListener('submit', event => {
    const fields = Array.from(form.querySelectorAll('input,select,textarea'))
      .filter(field => !field.disabled && field.type !== 'hidden');
    const invalid = fields.find(field => !field.checkValidity());
    if (invalid) {
      event.preventDefault();
      const panel = invalid.closest('[data-wizard-panel]');
      const index = panels.indexOf(panel);
      if (index >= 0) show(index);
      invalid.reportValidity();
      invalid.focus({ preventScroll: false });
      return;
    }
    const save = document.getElementById('productSaveButton');
    if (save) {
      save.disabled = true;
      save.setAttribute('aria-busy', 'true');
      save.textContent = 'در حال ذخیره اطلاعات…';
    }
  });

  form.dataset.wizardInitialized = '1';
  show(0);
})();
