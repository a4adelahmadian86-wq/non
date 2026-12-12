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

  const makePanel = (title,index) => {
    const panel = document.createElement('section');
    panel.className = 'product-wizard-panel';
    panel.dataset.wizardPanel = String(index);
    panel.setAttribute('aria-label',title);
    return panel;
  };
  const identityPanel = makePanel('مشخصات و دسته‌بندی',0);
  identityHeading.parentNode.insertBefore(identityPanel,identityHeading);
  identityPanel.append(identityHeading,identityGrid);
  const pricingPanel = makePanel('قیمت‌گذاری',1);
  pricingHeading.parentNode.insertBefore(pricingPanel,pricingHeading);
  pricingPanel.append(pricingHeading,pricingGrid);

  const wrapRange = (start,end,title,index) => {
    const panel = makePanel(title,index);
    let node = start;
    while(node && node !== end) {
      const next = node.nextSibling;
      panel.appendChild(node);
      node = next;
    }
    form.insertBefore(panel,end || null);
    return panel;
  };
  const contentPanel = wrapRange(contentHeading,fileHeading || discoveryHeading,'محتوا و معرفی',2);
  const panels = [identityPanel,pricingPanel,contentPanel];
  if(fileHeading) panels.push(wrapRange(fileHeading,discoveryHeading,'فایل اصلی',3));
  panels.push(wrapRange(discoveryHeading,supervisorHeading,'نمایش در فروشگاه',panels.length));
  panels.push(wrapRange(supervisorHeading,null,'ناظر هوشمند',panels.length));

  const stepLinks = Array.from(nav?.querySelectorAll('a') || []);
  const linkToPanel = new Map();
  panels.forEach((panel,index) => {
    const anchor = panel.querySelector('[id]')?.id;
    const link = stepLinks.find(item => (item.getAttribute('href') || '').slice(1) === anchor);
    if(link) linkToPanel.set(link,index);
  });
  const titles = ['مشخصات و دسته‌بندی','قیمت‌گذاری','محتوا و معرفی',...(fileHeading?['فایل اصلی']:[]),'نمایش در فروشگاه','ناظر هوشمند'];
  let current = 0;
  const progress = document.createElement('div');
  progress.className = 'product-wizard-progress';
  progress.innerHTML = '<strong data-wizard-current-step></strong><span>هر مرحله را جداگانه تکمیل کنید؛ امکان بازگشت به مراحل قبلی وجود دارد.</span>';
  form.insertBefore(progress,panels[0]);

  const validatePanel = panel => {
    const fields = Array.from(panel.querySelectorAll('input,select,textarea'))
      .filter(field => !field.disabled && field.type !== 'hidden');
    const invalid = fields.find(field => !field.checkValidity());
    if(!invalid) return true;
    invalid.reportValidity();
    invalid.focus({preventScroll:false});
    return false;
  };
  const show = index => {
    current = Math.max(0,Math.min(index,panels.length-1));
    panels.forEach((panel,i) => {
      panel.hidden = i !== current;
      panel.setAttribute('aria-hidden',i === current ? 'false' : 'true');
    });
    stepLinks.forEach(link => {
      const step = linkToPanel.get(link);
      if(step === undefined) { link.hidden = false; link.removeAttribute('aria-disabled'); link.removeAttribute('aria-current'); link.tabIndex = 0; return; }
      const active = step === current, complete = step < current;
      link.hidden = false;
      link.setAttribute('aria-current',active ? 'step' : 'false');
      link.setAttribute('aria-disabled',step > current ? 'true' : 'false');
      link.tabIndex = step <= current ? 0 : -1;
      link.classList.toggle('is-complete',complete);
      const badge = link.querySelector('span');
      if(badge) badge.textContent = complete ? '✓' : String(step+1);
    });
    progress.querySelector('[data-wizard-current-step]').textContent =
      'گام '+(current+1)+' از '+panels.length+' · '+titles[current];
    panels.forEach(panel => {
      const back = panel.querySelector('[data-wizard-back]');
      const next = panel.querySelector('[data-wizard-next]');
      if(back) back.disabled = current === 0;
      if(next) next.textContent = current === panels.length-1 ? 'ثبت محصول' : 'مرحله بعد';
    });
  };

  panels.forEach((panel,index) => {
    const actions = document.createElement('div');
    actions.className = 'product-wizard-actions';
    const back = document.createElement('button');
    back.type = 'button'; back.className = 'product-wizard-back';
    back.dataset.wizardBack = ''; back.textContent = 'مرحله قبل';
    back.disabled = index === 0;
    back.addEventListener('click',() => show(current-1));
    actions.append(back);
    if(index < panels.length-1) {
      const next = document.createElement('button');
      next.type = 'button'; next.className = 'product-wizard-next';
      next.dataset.wizardNext = '';
      next.textContent = 'مرحله بعد';
      next.addEventListener('click',() => {
        if(!validatePanel(panel)) return;
        show(current+1);
        panels[current].scrollIntoView({behavior:'smooth',block:'start'});
      });
      actions.append(next);
    }
    panel.appendChild(actions);
  });
  stepLinks.forEach(link => link.addEventListener('click',event => {
    const step = linkToPanel.get(link);
    if(step === undefined) return;
    event.preventDefault();
    if(step <= current) show(step);
  }));

  form.noValidate = true;
  form.dataset.wizardReady = '1';
  form.addEventListener('submit',event => {
    if(current !== panels.length-1) {
      event.preventDefault();
      return;
    }
    const fields = Array.from(form.querySelectorAll('input,select,textarea'))
      .filter(field => !field.disabled && field.type !== 'hidden');
    const invalid = fields.find(field => !field.checkValidity());
    if(invalid) {
      event.preventDefault();
      const panel = invalid.closest('[data-wizard-panel]');
      const step = panels.indexOf(panel);
      if(step >= 0) show(step);
      invalid.reportValidity();
      invalid.focus({preventScroll:false});
      return;
    }
    const save = document.getElementById('productSaveButton');
    if(save) {
      save.disabled = true;
      save.setAttribute('aria-busy','true');
      save.textContent = 'در حال ذخیره اطلاعات…';
    }
  });
  form.dataset.wizardInitialized = '1';
  show(0);
})();
