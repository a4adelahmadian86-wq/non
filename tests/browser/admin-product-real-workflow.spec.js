const { test, expect } = require('@playwright/test');

async function signInAsSeededAdmin(page) {
  const password = String(process.env.GITHUB_RUN_ID || 'local') + '-farast-e2e';

  await page.goto('/login?continue=%2Fadmin%2Fstore%2Fcreate');
  await page.locator('input[name="mobile"]').fill('09151234567');

  const phoneResponsePromise = page.waitForResponse(response =>
    response.url().endsWith('/login/phone') && response.request().method() === 'POST'
  );
  await page.getByRole('button', { name: /ادامه با شماره موبایل/ }).click();
  const phoneResponse = await phoneResponsePromise;
  expect(phoneResponse.ok()).toBeTruthy();

  await expect(page).toHaveURL(/\/login\/password/);
  await page.locator('input[name="password"]').fill(password);
  await page.getByRole('button', { name: 'ورود به حساب' }).click();
  await expect(page).toHaveURL(/\/admin\/store\/create(?:[?#].*)?$/);
}

async function signInAsSeededRole(page, mobile = '09150000001') {
  const password = String(process.env.GITHUB_RUN_ID || 'local') + '-farast-employee';

  await page.goto('/login?continue=%2Fdashboard');
  await page.locator('input[name="mobile"]').fill(mobile);

  const phoneResponsePromise = page.waitForResponse(response =>
    response.url().endsWith('/login/phone') && response.request().method() === 'POST'
  );
  await page.getByRole('button', { name: /ادامه با شماره موبایل/ }).click();
  const phoneResponse = await phoneResponsePromise;
  expect(phoneResponse.ok()).toBeTruthy();

  await expect(page).toHaveURL(/\/login\/password/);
  await page.locator('input[name="password"]').fill(password);
  await page.getByRole('button', { name: 'ورود به حساب' }).click();
  await expect(page).toHaveURL(/\/dashboard(?:[?#].*)?$/);
}

async function advanceProductWizardToReview(page) {
  for (const [current, next] of [[2, 3], [3, 4]]) {
    await page.locator(`[data-wizard-panel="${current}"] .product-wizard-next`).click();
    await expect(page.locator(`[data-wizard-panel="${next}"]`)).toBeVisible();
  }
}

test.describe('Real admin product workflow', () => {
  test('product editor wizard reveals one step at a time, locks future steps, preserves back navigation, and submits only at the end', async ({ page }) => {
    await page.setContent(`
      <main class="product-editor">
        <nav class="product-workflow" aria-label="مراحل ثبت محصول">
          <a href="#product-identity"><span>۱</span>مشخصات</a>
          <a href="#product-pricing"><span>۲</span>قیمت</a>
          <a href="#product-content"><span>۳</span>محتوا</a>
          <a href="#product-upload-step"><span>۴</span>فایل اصلی</a>
          <a href="#product-discovery"><span>۵</span>نمایش</a>
          <a href="#product-ai-supervisor"><span>۶</span>ناظر</a>
          <a href="#product-media"><span>رسانه</span></a>
        </nav>
        <form id="productEditorForm">
          <div class="product-editor-heading" id="product-identity"><h2>مشخصات</h2></div>
          <div class="product-editor-grid">
            <label>عنوان<input id="wizard-title" name="title" required></label>
            <label>دسته<select name="category_id" required><option value="">انتخاب</option><option value="1">آزمایشی</option></select></label>
          </div>
          <div class="product-editor-subhead" id="product-pricing">قیمت‌گذاری</div>
          <div class="product-editor-grid"><label>قیمت<input name="price_rials" type="number" min="0" required></label></div>
          <div class="product-editor-subhead" id="product-content">محتوا</div>
          <label>توضیح<textarea name="description"></textarea></label>
          <section id="product-upload-step"><h2>فایل اصلی</h2><p>فایل بررسی شده است.</p></section>
          <div class="product-editor-subhead" id="product-discovery">نمایش</div>
          <label>عنوان سئو<input name="seo_title"></label>
          <section id="product-ai-supervisor"><h2>ناظر هوشمند</h2>
            <button type="submit" id="productSaveButton">ثبت محصول</button>
          </section>
        </form>
        <section id="product-media"><h2>رسانه محصول</h2></section>
      </main>`);
    await page.evaluate(() => {
      document.querySelector('#productEditorForm').addEventListener('submit', event => {
        event.preventDefault();
        window.__wizardSubmitted = true;
      });
    });
    await page.addScriptTag({ path: 'public/js/admin-store-product-wizard.js' });

    const visiblePanels = page.locator('[data-wizard-panel]:visible');
    await expect(visiblePanels).toHaveCount(1);
    await expect(page.locator('[data-wizard-panel="0"]')).toBeVisible();
    await expect(page.locator('[data-wizard-panel="1"]')).toBeHidden();
    await page.locator('.product-workflow a[href="#product-media"]').click();
    await expect(page).toHaveURL(/#product-media$/);
    await page.locator('.product-workflow a[href="#product-ai-supervisor"]').click();
    await expect(page.locator('[data-wizard-panel="0"]')).toBeVisible();
    await expect(page).toHaveURL(/#product-media$/);

    const blockedSubmit = await page.evaluate(() => {
      const form = document.querySelector('#productEditorForm');
      const event = new SubmitEvent('submit', { bubbles: true, cancelable: true });
      form.dispatchEvent(event);
      return event.defaultPrevented;
    });
    expect(blockedSubmit).toBe(true);
    await page.evaluate(() => { window.__wizardSubmitted = false; });
    await expect(page.locator('[data-wizard-panel="0"]')).toBeVisible();

    await page.locator('[data-wizard-panel="0"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="0"]')).toBeVisible();
    await page.locator('#wizard-title').fill('محصول آزمایشی');
    await page.locator('[name="category_id"]').selectOption('1');
    await page.locator('[data-wizard-panel="0"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="1"]')).toBeVisible();
    await expect(visiblePanels).toHaveCount(1);

    await page.locator('[data-wizard-panel="1"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="1"]')).toBeVisible();
    await page.locator('[name="price_rials"]').fill('125000');
    await page.locator('[data-wizard-panel="1"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="2"]')).toBeVisible();

    await page.locator('[data-wizard-panel="2"] .product-wizard-back').click();
    await expect(page.locator('[data-wizard-panel="1"]')).toBeVisible();
    await expect(page.locator('[name="price_rials"]')).toHaveValue('125000');
    await page.locator('[data-wizard-panel="1"] .product-wizard-next').click();

    for (const step of [2, 3, 4]) {
      await expect(page.locator(`[data-wizard-panel="${step}"]`)).toBeVisible();
      await expect(visiblePanels).toHaveCount(1);
      await page.locator(`[data-wizard-panel="${step}"] .product-wizard-next`).click();
    }
    await expect(page.locator('[data-wizard-panel="5"]')).toBeVisible();
    await expect(visiblePanels).toHaveCount(1);
    await page.locator('#productSaveButton').click();
    await expect.poll(() => page.evaluate(() => window.__wizardSubmitted === true)).toBe(true);
  });

  test('creates the private intake session after step one and places file selection only in step four', async ({ page }) => {
    test.setTimeout(60_000);
    await signInAsSeededAdmin(page);
    await page.goto('/admin/store/create');

    const form = page.locator('#productEditorForm');
    await expect(form).toBeVisible();
    await expect(page.locator('[data-wizard-panel="0"]')).toBeVisible();
    await expect(page.locator('[data-intake-file-picker]')).toBeHidden();
    await form.locator('input[name="title"]').fill('دوره آزمایشی مرحله‌ای');
    await form.locator('select[name="type"]').selectOption('course');
    await form.locator('select[name="category_id"]').selectOption({ index: 1 });

    const startResponse = page.waitForResponse(response =>
      response.url().includes('/store/intakes') &&
      response.request().method() === 'POST'
    );
    await page.locator('[data-wizard-panel="0"] .product-wizard-next').click();
    const started = await startResponse;
    expect(started.status()).toBe(201);
    const sessionPayload = await started.json();
    expect(sessionPayload.success).toBe(true);
    expect(sessionPayload.product_type).toBe('course');
    await expect(page.locator('[data-wizard-panel="1"]')).toBeVisible();
    await expect(page.locator('[data-intake-file-picker]')).toBeHidden();
    await expect(form).toHaveAttribute('action', new RegExp('/store/intakes/.+/submit$'));

    await form.locator('input[name="price_rials"]').fill('125000');
    await page.locator('[data-wizard-panel="1"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="2"]')).toBeVisible();
    await expect(page.locator('[data-intake-file-picker]')).toBeHidden();
    await form.locator('textarea[name="description"]').fill('توضیح آزمایشی برای محصول دوره‌ای.');

    await page.locator('[data-wizard-panel="2"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="3"]')).toBeVisible();
    await expect(page.locator('[data-intake-upload]')).toBeVisible();
    await expect(page.locator('[data-intake-file-picker]')).toBeVisible();

    await page.locator('[data-intake-file-picker]').setInputFiles({
      name: 'course-outline.txt',
      mimeType: 'text/plain',
      buffer: Buffer.from('A small course outline used to verify local file selection.'),
    });
    await expect(page.locator('[data-intake-file-list]')).toContainText('course-outline.txt');
    await expect(page.locator('[data-intake-process]')).toBeEnabled();
    await expect(page.locator('[data-stat-files]')).toHaveText('1');

    // The next step stays locked until private inspection and supervisor review finish.
    await page.locator('[data-wizard-panel="3"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="3"]')).toBeVisible();
    await expect(page.locator('[data-wizard-panel="4"]')).toBeHidden();
    await expect(page.locator('[data-intake-message]')).toContainText('تا تکمیل بازرسی');
    await expect(page).toHaveURL(/\/admin\/store\/create(?:[?#].*)?$/);
  });

  test('creates, replies to, closes, and rates a real support ticket', async ({ page }) => {
    test.setTimeout(120_000);
    page.setDefaultTimeout(15_000);
    const runId = String(process.env.GITHUB_RUN_ID || 'local').replace(/[^a-zA-Z0-9-]/g, '');
    const subject = `تیکت آزمون سرتاسری ${runId}`;
    const firstMessage = 'برای بررسی چرخه واقعی پشتیبانی این پیام آزمایشی ثبت می‌شود.';
    const reply = 'پاسخ آزمایشی برای تأیید ذخیره واقعی پیام در گفتگو.';

    await signInAsSeededAdmin(page);
    await page.goto('/support/create');
    const form = page.locator('#createTicketForm');
    await expect(form).toBeVisible();

    await form.locator('select[name="department"]').selectOption('support');
    await form.locator('select[name="priority"]').selectOption('normal');
    await form.locator('#topicAreaChips label.tk-chip').filter({ hasText: 'خدمات' }).click();
    await expect(form.locator('#servicesBlock')).toBeVisible();
    await form.locator('#servicesBlock label.tk-chip').filter({ hasText: 'تایپ آنلاین' }).click();
    await expect(form.locator('input[name="related_service"][value="typing"]')).toBeChecked();
    await form.locator('input[name="subject"]').fill(subject);
    await form.locator('textarea[name="body"]').fill(firstMessage);

    const createResponsePromise = page.waitForResponse(response =>
      response.url().includes('/support/tickets') &&
      response.request().method() === 'POST' &&
      !/\/messages(?:\/|$)/.test(new URL(response.url()).pathname)
    );
    await form.getByRole('button', { name: 'ثبت تیکت' }).click();
    const createResponse = await createResponsePromise;
    expect(createResponse.status()).toBe(302);
    await expect(page).toHaveURL(/\/support\/tickets\/\d+$/);
    await expect(page.getByRole('heading', { name: subject })).toBeVisible();
    await expect(page.locator('#chatMessages')).toContainText(firstMessage);

    const ticketUrl = page.url();
    await page.locator('#composerBody').fill(reply);
    const replyResponsePromise = page.waitForResponse(response =>
      response.url().includes('/messages') && response.request().method() === 'POST'
    );
    await page.locator('#sendBtn').click();
    const replyResponse = await replyResponsePromise;
    expect(replyResponse.status()).toBe(200);
    const replyPayload = await replyResponse.json();
    expect(replyPayload.ok).toBe(true);
    expect(replyPayload.message.body).toBe(reply);
    await expect(page.locator('#chatMessages')).toContainText(reply);

    await page.locator('#openCloseDialog').click();
    const closeDialog = page.locator('#closeTicketDialog');
    await expect(closeDialog).toBeVisible();
    const closeResponsePromise = page.waitForResponse(response =>
      response.url().includes('/close') && response.request().method() === 'POST'
    );
    await closeDialog.getByRole('button', { name: 'بستن تیکت' }).click();
    const closeResponse = await closeResponsePromise;
    expect(closeResponse.status()).toBe(302);
    await expect(page).toHaveURL(ticketUrl);
    await expect(page.locator('#replyBox')).toHaveCount(0);
    await expect(page.locator('#chatComposer')).toHaveCount(0);
    await expect(page.locator('#csatForm')).toBeVisible();

    await page.locator('.csat-star[data-score="5"]').click();
    await expect(page.locator('#csatSubmit')).toBeEnabled();
    await page.locator('#csatForm textarea[name="comment"]').fill('پاسخ‌گویی آزمایشی قابل قبول بود.');
    const csatResponsePromise = page.waitForResponse(response =>
      response.url().includes('/csat') && response.request().method() === 'POST'
    );
    await page.locator('#csatSubmit').click();
    const csatResponse = await csatResponsePromise;
    expect(csatResponse.status()).toBe(302);
    await expect(page.getByText('امتیاز شما: 5 از ۵')).toBeVisible();
    await expect(page.getByText('پاسخ‌گویی آزمایشی قابل قبول بود.')).toBeVisible();
  });

  test('internal support notes stay private from customer pages and polling', async ({ browser }) => {
    test.setTimeout(120_000);
    const baseURL = process.env.FARAST_E2E_URL || 'http://127.0.0.1:8000';
    const runId = String(process.env.GITHUB_RUN_ID || 'local').replace(/[^a-zA-Z0-9-]/g, '');
    const subject = `حریم یادداشت داخلی ${runId}`;
    const firstMessage = 'درخواست مشتری برای بررسی محرمانگی یادداشت داخلی.';
    const internalNote = `یادداشت محرمانه کارشناسان ${runId}`;

    const customerContext = await browser.newContext({ baseURL });
    const adminContext = await browser.newContext({ baseURL });
    const customerPage = await customerContext.newPage();
    const adminPage = await adminContext.newPage();

    try {
      customerPage.setDefaultTimeout(15_000);
      adminPage.setDefaultTimeout(15_000);

      // The seeded employee is a regular support customer, not a support manager.
      await signInAsSeededRole(customerPage, '09150000001');
      await customerPage.goto('/support/create');
      const form = customerPage.locator('#createTicketForm');
      await expect(form).toBeVisible();
      await form.locator('select[name="department"]').selectOption('support');
      await form.locator('select[name="priority"]').selectOption('normal');
      await form.locator('#topicAreaChips label.tk-chip').filter({ hasText: 'خدمات' }).click();
      await form.locator('#servicesBlock label.tk-chip').filter({ hasText: 'تایپ آنلاین' }).click();
      await form.locator('input[name="subject"]').fill(subject);
      await form.locator('textarea[name="body"]').fill(firstMessage);

      const createResponsePromise = customerPage.waitForResponse(response =>
        new URL(response.url()).pathname === '/support/tickets' &&
        response.request().method() === 'POST'
      );
      await form.getByRole('button', { name: 'ثبت تیکت' }).click();
      const createResponse = await createResponsePromise;
      expect(createResponse.status()).toBe(302);
      await expect(customerPage).toHaveURL(/\/support\/tickets\/\d+$/);
      const ticketId = Number(new URL(customerPage.url()).pathname.split('/').pop());
      expect(ticketId).toBeGreaterThan(0);
      await expect(customerPage.locator('#chatMessages')).toContainText(firstMessage);

      await signInAsSeededAdmin(adminPage);
      const adminResponse = await adminPage.goto(`/admin/support-management?ticket=${ticketId}`);
      expect(adminResponse?.status()).toBe(200);
      await expect(adminPage.getByRole('heading', { name: subject })).toBeVisible();
      await adminPage.locator('#adminReplyBody').fill(internalNote);
      await adminPage.locator('#adminInternalNote').check();
      await expect(adminPage.locator('#adminReplyStatus')).toBeDisabled();

      const noteResponsePromise = adminPage.waitForResponse(response =>
        new URL(response.url()).pathname === `/admin/tickets/${ticketId}/reply` &&
        response.request().method() === 'POST'
      );
      await adminPage.getByRole('button', { name: 'ارسال پاسخ' }).click();
      const noteResponse = await noteResponsePromise;
      expect(noteResponse.status()).toBe(302);
      await expect(adminPage.locator('#adminThread')).toContainText(internalNote);
      await expect(adminPage.locator('#adminThread')).toContainText('یادداشت داخلی');

      // Customer HTML and incremental polling must both omit the internal note.
      await customerPage.reload();
      await expect(customerPage.locator('#chatMessages')).toContainText(firstMessage);
      await expect(customerPage.locator('#chatMessages')).not.toContainText(internalNote);

      const pollResult = await customerPage.evaluate(async ticket => {
        const response = await fetch(`/support/tickets/${ticket}/messages?after_id=0`, {
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
        });
        return { status: response.status, payload: await response.json() };
      }, ticketId);
      expect(pollResult.status).toBe(200);
      expect(JSON.stringify(pollResult.payload)).not.toContain(internalNote);

      const deniedResponse = await customerPage.goto(`/admin/support-management?ticket=${ticketId}`);
      expect(deniedResponse?.status()).toBe(403);
    } finally {
      await customerContext.close();
      await adminContext.close();
    }
  });

  test('admin can open the role console, change a role permission, and verify persistence', async ({ page }) => {
    await signInAsSeededAdmin(page);
    const response = await page.goto('/admin/access');
    expect(response?.status()).toBe(200);
    await expect(page.getByText('مدیریت نقش‌ها و مجوزها')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'مدیر سازمان', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'سرپرست تیم', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'کارمند', exact: true })).toBeVisible();

    const employeeRole = page.locator('.role-access-role').filter({
      has: page.getByRole('heading', { name: 'کارمند', exact: true }),
    });
    const permission = employeeRole.locator('input[name="permissions[]"][value="reports.ai"]');
    await expect(permission).not.toBeChecked();
    await permission.check();

    const saveResponsePromise = page.waitForResponse(result =>
      new URL(result.url()).pathname === '/admin/access/roles/employee' &&
      result.request().method() === 'POST'
    );
    await employeeRole.getByRole('button', { name: 'ذخیره مجوزهای کارمند' }).click();
    const saveResponse = await saveResponsePromise;
    expect(saveResponse.status()).toBe(302);
    await expect(page.getByText('مجوزهای نقش ذخیره شد.')).toBeVisible();

    await page.reload();
    const persistedRole = page.locator('.role-access-role').filter({
      has: page.getByRole('heading', { name: 'کارمند', exact: true }),
    });
    const persistedPermission = persistedRole.locator('input[name="permissions[]"][value="reports.ai"]');
    await expect(persistedPermission).toBeChecked();
    await persistedPermission.uncheck();

    const restoreResponsePromise = page.waitForResponse(result =>
      new URL(result.url()).pathname === '/admin/access/roles/employee' &&
      result.request().method() === 'POST'
    );
    await persistedRole.getByRole('button', { name: 'ذخیره مجوزهای کارمند' }).click();
    const restoreResponse = await restoreResponsePromise;
    expect(restoreResponse.status()).toBe(302);
    await expect(persistedPermission).not.toBeChecked();
  });

  test('admin sidebar destinations render without client-visible server errors', async ({ page }) => {
    await signInAsSeededAdmin(page);
    await page.goto('/admin');
    const sidebar = page.locator('aside.farast-admin-nav');
    await expect(sidebar).toBeVisible();
    await expect(sidebar).toHaveAttribute('aria-label', 'ناوبری مرکز عملیات');

    const destinations = await sidebar.locator('a[href]').evaluateAll(anchors => {
      const unique = new Set();
      for (const anchor of anchors) {
        const url = new URL(anchor.href);
        if (url.pathname.startsWith('/admin/')) unique.add(url.pathname + url.search);
      }
      return [...unique];
    });
    expect(destinations.length).toBeGreaterThan(10);

    const unlabeledLinks = await sidebar.locator('a[href]').evaluateAll(anchors =>
      anchors.filter(anchor => !anchor.innerText.trim() && !anchor.getAttribute('aria-label')).map(anchor => anchor.href)
    );
    expect(unlabeledLinks).toEqual([]);

    const failures = [];
    for (const destination of destinations) {
      const response = await page.request.get(new URL(destination, page.url()).toString(), { maxRedirects: 0 });
      if (response.status() >= 400) failures.push({ destination, status: response.status() });
    }
    expect(failures).toEqual([]);
  });

  test('employee, organization manager, and team supervisor cannot open the role permission console', async ({ page }) => {
    for (const mobile of ['09150000001', '09150000002', '09150000003']) {
      await signInAsSeededRole(page, mobile);
      await expect(page).toHaveURL(/dashboard/);
      const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
      const response = await page.goto('/admin/access');
      expect(response?.status()).toBe(403);
      await page.evaluate(async token => fetch('/logout', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' },
        credentials: 'same-origin',
      }), csrf);
    }
  });

  test('free storefront checkout grants a library entitlement and a secure file download', async ({ page }) => {
    await signInAsSeededAdmin(page);
    await page.goto('/store/product/demo-free');
    await expect(page.getByRole('heading', { name: 'فایل آزمایشی رایگان' })).toBeVisible();

    const addButton = page.locator('.add-to-cart[data-product-id]');
    const addResponsePromise = page.waitForResponse(response =>
      new URL(response.url()).pathname.startsWith('/cart/products/') &&
      response.request().method() === 'POST'
    );
    await addButton.click();
    const addResponse = await addResponsePromise;
    expect(addResponse.status()).toBe(200);
    await expect(addButton).toContainText('در سبد خرید قرار گرفت');

    await page.goto('/cart');
    await expect(page.locator('.store-cart-row').filter({ hasText: 'فایل آزمایشی رایگان' })).toHaveCount(1);
    const checkoutForm = page.locator('form.store-checkout-form');
    await checkoutForm.locator('input[name="accept_terms"]').check();

    const checkoutResponsePromise = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/cart/checkout' &&
      response.request().method() === 'POST'
    );
    await checkoutForm.getByRole('button', { name: 'دریافت رایگان' }).click();
    const checkoutResponse = await checkoutResponsePromise;
    expect(checkoutResponse.status()).toBe(302);
    await expect(page).toHaveURL(/\/library(?:[?#].*)?$/);
    await expect(page.locator('.store-alert.success[role="status"]')).toContainText('سفارش رایگان ثبت شد');

    const downloadButton = page.locator('.library-download');
    await expect(downloadButton).toBeVisible();
    const downloadPromise = page.waitForEvent('download');
    await downloadButton.click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toBe('demo-free.txt');
    expect(await download.failure()).toBeNull();
  });

  test('admin and employee exchange real messages through the internal messenger UI', async ({ page }) => {
    test.setTimeout(90_000);
    const firstMessage = 'پیام آزمایشی مدیر برای آزمون ارتباط داخلی واقعی.';
    const reply = 'پاسخ آزمایشی کارمند برای آزمون دریافت زنده پیام.';

    await signInAsSeededAdmin(page);
    await page.goto('/messenger');
    await expect(page.getByRole('heading', { name: 'مرکز پیام‌رسانی' })).toBeVisible();

    await page.locator('[data-open-compose]').click();
    const compose = page.locator('dialog[data-compose]');
    await expect(compose).toBeVisible();
    const employeeOption = compose.locator('select[name="participant_ids[]"] option').filter({ hasText: 'کارمند آزمون رابط' });
    const employeeId = await employeeOption.getAttribute('value');
    expect(employeeId).toBeTruthy();
    await compose.locator('select[name="type"]').selectOption('direct');
    await compose.locator('select[name="participant_ids[]"]').selectOption(employeeId);

    const createResponsePromise = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/messenger/conversations' &&
      response.request().method() === 'POST'
    );
    await compose.getByRole('button', { name: 'ایجاد گفت‌وگو' }).click();
    const createResponse = await createResponsePromise;
    expect(createResponse.status()).toBe(302);
    await expect(page).toHaveURL(/\/messenger\/conversations\/\d+$/);
    const conversationUrl = page.url();

    const composer = page.locator('#fm-composer');
    await composer.locator('textarea[name="body"]').fill(firstMessage);
    const firstSendPromise = page.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith('/messages') &&
      response.request().method() === 'POST'
    );
    await composer.getByRole('button', { name: 'ارسال پیام' }).click();
    const firstSend = await firstSendPromise;
    expect(firstSend.status()).toBe(201);
    await expect(page.locator('#fm-messages')).toContainText(firstMessage);

    const employeeContext = await page.context().browser().newContext();
    const employeePage = await employeeContext.newPage();
    try {
      await signInAsSeededRole(employeePage);
      const conversationResponse = await employeePage.goto(conversationUrl);
      expect(conversationResponse?.status()).toBe(200);
      await expect(employeePage.locator('#fm-messages')).toContainText(firstMessage);

      const employeeComposer = employeePage.locator('#fm-composer');
      await employeeComposer.locator('textarea[name="body"]').fill(reply);
      const replyPromise = employeePage.waitForResponse(response =>
        new URL(response.url()).pathname.endsWith('/messages') &&
        response.request().method() === 'POST'
      );
      await employeeComposer.getByRole('button', { name: 'ارسال پیام' }).click();
      const replyResponse = await replyPromise;
      expect(replyResponse.status()).toBe(201);
      await expect(employeePage.locator('#fm-messages')).toContainText(reply);

      // The admin page remains open; its authenticated polling loop must receive the employee's message.
      await expect(page.locator('#fm-messages')).toContainText(reply, { timeout: 12_000 });
    } finally {
      await employeeContext.close();
    }
  });

  test('mobile product intake fits the viewport and its primary controls are keyboard reachable', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });

    await page.goto('/admin/store/create');
    await expect(page).toHaveURL(/\/login/);

    await signInAsSeededAdmin(page);
    const dimensions = await page.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
    }));
    expect(dimensions.document).toBeLessThanOrEqual(dimensions.viewport + 1);

    const fileType = page.locator('[data-intake-type][value="digital_file"]');
    await fileType.focus();
    await expect(fileType).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.locator('[data-intake-start]')).toBeFocused();
  });
});
));

    await form.locator('input[name="price_rials"]').fill('125000');
    await page.locator('[data-wizard-panel="1"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="2"]')).toBeVisible();
    await form.locator('textarea[name="description"]').fill('توضیح آزمایشی برای محصول دوره‌ای.');

    await page.locator('[data-wizard-panel="2"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="3"]')).toBeVisible();
    await expect(page.locator('[data-intake-upload]')).toBeVisible();
    await expect(page.locator('[data-intake-file-picker]')).toBeVisible();

    await page.locator('[data-intake-file-picker]').setInputFiles({
      name: 'course-outline.txt',
      mimeType: 'text/plain',
      buffer: Buffer.from('A small course outline used to verify local file selection.'),
    });
    await expect(page.locator('[data-intake-file-list]')).toContainText('course-outline.txt');
    await expect(page.locator('[data-intake-process]')).toBeEnabled();
    await expect(page.locator('[data-stat-files]')).toHaveText('1');

    // The next step stays locked until private inspection and supervisor review finish.
    await page.locator('[data-wizard-panel="3"] .product-wizard-next').click();
    await expect(page.locator('[data-wizard-panel="3"]')).toBeVisible();
    await expect(page.locator('[data-wizard-panel="4"]')).toBeHidden();
    await expect(page.locator('[data-intake-message]')).toContainText('تا تکمیل بازرسی');
    await expect(page).toHaveURL(/\/admin\/store\/create(?:[?#].*)?$/);
  });

  test('creates, replies to, closes, and rates a real support ticket', async ({ page }) => {
    test.setTimeout(120_000);
    page.setDefaultTimeout(15_000);
    const runId = String(process.env.GITHUB_RUN_ID || 'local').replace(/[^a-zA-Z0-9-]/g, '');
    const subject = `تیکت آزمون سرتاسری ${runId}`;
    const firstMessage = 'برای بررسی چرخه واقعی پشتیبانی این پیام آزمایشی ثبت می‌شود.';
    const reply = 'پاسخ آزمایشی برای تأیید ذخیره واقعی پیام در گفتگو.';

    await signInAsSeededAdmin(page);
    await page.goto('/support/create');
    const form = page.locator('#createTicketForm');
    await expect(form).toBeVisible();

    await form.locator('select[name="department"]').selectOption('support');
    await form.locator('select[name="priority"]').selectOption('normal');
    await form.locator('#topicAreaChips label.tk-chip').filter({ hasText: 'خدمات' }).click();
    await expect(form.locator('#servicesBlock')).toBeVisible();
    await form.locator('#servicesBlock label.tk-chip').filter({ hasText: 'تایپ آنلاین' }).click();
    await expect(form.locator('input[name="related_service"][value="typing"]')).toBeChecked();
    await form.locator('input[name="subject"]').fill(subject);
    await form.locator('textarea[name="body"]').fill(firstMessage);

    const createResponsePromise = page.waitForResponse(response =>
      response.url().includes('/support/tickets') &&
      response.request().method() === 'POST' &&
      !/\/messages(?:\/|$)/.test(new URL(response.url()).pathname)
    );
    await form.getByRole('button', { name: 'ثبت تیکت' }).click();
    const createResponse = await createResponsePromise;
    expect(createResponse.status()).toBe(302);
    await expect(page).toHaveURL(/\/support\/tickets\/\d+$/);
    await expect(page.getByRole('heading', { name: subject })).toBeVisible();
    await expect(page.locator('#chatMessages')).toContainText(firstMessage);

    const ticketUrl = page.url();
    await page.locator('#composerBody').fill(reply);
    const replyResponsePromise = page.waitForResponse(response =>
      response.url().includes('/messages') && response.request().method() === 'POST'
    );
    await page.locator('#sendBtn').click();
    const replyResponse = await replyResponsePromise;
    expect(replyResponse.status()).toBe(200);
    const replyPayload = await replyResponse.json();
    expect(replyPayload.ok).toBe(true);
    expect(replyPayload.message.body).toBe(reply);
    await expect(page.locator('#chatMessages')).toContainText(reply);

    await page.locator('#openCloseDialog').click();
    const closeDialog = page.locator('#closeTicketDialog');
    await expect(closeDialog).toBeVisible();
    const closeResponsePromise = page.waitForResponse(response =>
      response.url().includes('/close') && response.request().method() === 'POST'
    );
    await closeDialog.getByRole('button', { name: 'بستن تیکت' }).click();
    const closeResponse = await closeResponsePromise;
    expect(closeResponse.status()).toBe(302);
    await expect(page).toHaveURL(ticketUrl);
    await expect(page.locator('#replyBox')).toHaveCount(0);
    await expect(page.locator('#chatComposer')).toHaveCount(0);
    await expect(page.locator('#csatForm')).toBeVisible();

    await page.locator('.csat-star[data-score="5"]').click();
    await expect(page.locator('#csatSubmit')).toBeEnabled();
    await page.locator('#csatForm textarea[name="comment"]').fill('پاسخ‌گویی آزمایشی قابل قبول بود.');
    const csatResponsePromise = page.waitForResponse(response =>
      response.url().includes('/csat') && response.request().method() === 'POST'
    );
    await page.locator('#csatSubmit').click();
    const csatResponse = await csatResponsePromise;
    expect(csatResponse.status()).toBe(302);
    await expect(page.getByText('امتیاز شما: 5 از ۵')).toBeVisible();
    await expect(page.getByText('پاسخ‌گویی آزمایشی قابل قبول بود.')).toBeVisible();
  });

  test('internal support notes stay private from customer pages and polling', async ({ browser }) => {
    test.setTimeout(120_000);
    const baseURL = process.env.FARAST_E2E_URL || 'http://127.0.0.1:8000';
    const runId = String(process.env.GITHUB_RUN_ID || 'local').replace(/[^a-zA-Z0-9-]/g, '');
    const subject = `حریم یادداشت داخلی ${runId}`;
    const firstMessage = 'درخواست مشتری برای بررسی محرمانگی یادداشت داخلی.';
    const internalNote = `یادداشت محرمانه کارشناسان ${runId}`;

    const customerContext = await browser.newContext({ baseURL });
    const adminContext = await browser.newContext({ baseURL });
    const customerPage = await customerContext.newPage();
    const adminPage = await adminContext.newPage();

    try {
      customerPage.setDefaultTimeout(15_000);
      adminPage.setDefaultTimeout(15_000);

      // The seeded employee is a regular support customer, not a support manager.
      await signInAsSeededRole(customerPage, '09150000001');
      await customerPage.goto('/support/create');
      const form = customerPage.locator('#createTicketForm');
      await expect(form).toBeVisible();
      await form.locator('select[name="department"]').selectOption('support');
      await form.locator('select[name="priority"]').selectOption('normal');
      await form.locator('#topicAreaChips label.tk-chip').filter({ hasText: 'خدمات' }).click();
      await form.locator('#servicesBlock label.tk-chip').filter({ hasText: 'تایپ آنلاین' }).click();
      await form.locator('input[name="subject"]').fill(subject);
      await form.locator('textarea[name="body"]').fill(firstMessage);

      const createResponsePromise = customerPage.waitForResponse(response =>
        new URL(response.url()).pathname === '/support/tickets' &&
        response.request().method() === 'POST'
      );
      await form.getByRole('button', { name: 'ثبت تیکت' }).click();
      const createResponse = await createResponsePromise;
      expect(createResponse.status()).toBe(302);
      await expect(customerPage).toHaveURL(/\/support\/tickets\/\d+$/);
      const ticketId = Number(new URL(customerPage.url()).pathname.split('/').pop());
      expect(ticketId).toBeGreaterThan(0);
      await expect(customerPage.locator('#chatMessages')).toContainText(firstMessage);

      await signInAsSeededAdmin(adminPage);
      const adminResponse = await adminPage.goto(`/admin/support-management?ticket=${ticketId}`);
      expect(adminResponse?.status()).toBe(200);
      await expect(adminPage.getByRole('heading', { name: subject })).toBeVisible();
      await adminPage.locator('#adminReplyBody').fill(internalNote);
      await adminPage.locator('#adminInternalNote').check();
      await expect(adminPage.locator('#adminReplyStatus')).toBeDisabled();

      const noteResponsePromise = adminPage.waitForResponse(response =>
        new URL(response.url()).pathname === `/admin/tickets/${ticketId}/reply` &&
        response.request().method() === 'POST'
      );
      await adminPage.getByRole('button', { name: 'ارسال پاسخ' }).click();
      const noteResponse = await noteResponsePromise;
      expect(noteResponse.status()).toBe(302);
      await expect(adminPage.locator('#adminThread')).toContainText(internalNote);
      await expect(adminPage.locator('#adminThread')).toContainText('یادداشت داخلی');

      // Customer HTML and incremental polling must both omit the internal note.
      await customerPage.reload();
      await expect(customerPage.locator('#chatMessages')).toContainText(firstMessage);
      await expect(customerPage.locator('#chatMessages')).not.toContainText(internalNote);

      const pollResult = await customerPage.evaluate(async ticket => {
        const response = await fetch(`/support/tickets/${ticket}/messages?after_id=0`, {
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
        });
        return { status: response.status, payload: await response.json() };
      }, ticketId);
      expect(pollResult.status).toBe(200);
      expect(JSON.stringify(pollResult.payload)).not.toContain(internalNote);

      const deniedResponse = await customerPage.goto(`/admin/support-management?ticket=${ticketId}`);
      expect(deniedResponse?.status()).toBe(403);
    } finally {
      await customerContext.close();
      await adminContext.close();
    }
  });

  test('admin can open the role console, change a role permission, and verify persistence', async ({ page }) => {
    await signInAsSeededAdmin(page);
    const response = await page.goto('/admin/access');
    expect(response?.status()).toBe(200);
    await expect(page.getByText('مدیریت نقش‌ها و مجوزها')).toBeVisible();
    await expect(page.getByRole('heading', { name: 'مدیر سازمان', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'سرپرست تیم', exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'کارمند', exact: true })).toBeVisible();

    const employeeRole = page.locator('.role-access-role').filter({
      has: page.getByRole('heading', { name: 'کارمند', exact: true }),
    });
    const permission = employeeRole.locator('input[name="permissions[]"][value="reports.ai"]');
    await expect(permission).not.toBeChecked();
    await permission.check();

    const saveResponsePromise = page.waitForResponse(result =>
      new URL(result.url()).pathname === '/admin/access/roles/employee' &&
      result.request().method() === 'POST'
    );
    await employeeRole.getByRole('button', { name: 'ذخیره مجوزهای کارمند' }).click();
    const saveResponse = await saveResponsePromise;
    expect(saveResponse.status()).toBe(302);
    await expect(page.getByText('مجوزهای نقش ذخیره شد.')).toBeVisible();

    await page.reload();
    const persistedRole = page.locator('.role-access-role').filter({
      has: page.getByRole('heading', { name: 'کارمند', exact: true }),
    });
    const persistedPermission = persistedRole.locator('input[name="permissions[]"][value="reports.ai"]');
    await expect(persistedPermission).toBeChecked();
    await persistedPermission.uncheck();

    const restoreResponsePromise = page.waitForResponse(result =>
      new URL(result.url()).pathname === '/admin/access/roles/employee' &&
      result.request().method() === 'POST'
    );
    await persistedRole.getByRole('button', { name: 'ذخیره مجوزهای کارمند' }).click();
    const restoreResponse = await restoreResponsePromise;
    expect(restoreResponse.status()).toBe(302);
    await expect(persistedPermission).not.toBeChecked();
  });

  test('admin sidebar destinations render without client-visible server errors', async ({ page }) => {
    await signInAsSeededAdmin(page);
    await page.goto('/admin');
    const sidebar = page.locator('aside.farast-admin-nav');
    await expect(sidebar).toBeVisible();
    await expect(sidebar).toHaveAttribute('aria-label', 'ناوبری مرکز عملیات');

    const destinations = await sidebar.locator('a[href]').evaluateAll(anchors => {
      const unique = new Set();
      for (const anchor of anchors) {
        const url = new URL(anchor.href);
        if (url.pathname.startsWith('/admin/')) unique.add(url.pathname + url.search);
      }
      return [...unique];
    });
    expect(destinations.length).toBeGreaterThan(10);

    const unlabeledLinks = await sidebar.locator('a[href]').evaluateAll(anchors =>
      anchors.filter(anchor => !anchor.innerText.trim() && !anchor.getAttribute('aria-label')).map(anchor => anchor.href)
    );
    expect(unlabeledLinks).toEqual([]);

    const failures = [];
    for (const destination of destinations) {
      const response = await page.request.get(new URL(destination, page.url()).toString(), { maxRedirects: 0 });
      if (response.status() >= 400) failures.push({ destination, status: response.status() });
    }
    expect(failures).toEqual([]);
  });

  test('employee, organization manager, and team supervisor cannot open the role permission console', async ({ page }) => {
    for (const mobile of ['09150000001', '09150000002', '09150000003']) {
      await signInAsSeededRole(page, mobile);
      await expect(page).toHaveURL(/dashboard/);
      const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content');
      const response = await page.goto('/admin/access');
      expect(response?.status()).toBe(403);
      await page.evaluate(async token => fetch('/logout', {
        method: 'POST',
        headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' },
        credentials: 'same-origin',
      }), csrf);
    }
  });

  test('free storefront checkout grants a library entitlement and a secure file download', async ({ page }) => {
    await signInAsSeededAdmin(page);
    await page.goto('/store/product/demo-free');
    await expect(page.getByRole('heading', { name: 'فایل آزمایشی رایگان' })).toBeVisible();

    const addButton = page.locator('.add-to-cart[data-product-id]');
    const addResponsePromise = page.waitForResponse(response =>
      new URL(response.url()).pathname.startsWith('/cart/products/') &&
      response.request().method() === 'POST'
    );
    await addButton.click();
    const addResponse = await addResponsePromise;
    expect(addResponse.status()).toBe(200);
    await expect(addButton).toContainText('در سبد خرید قرار گرفت');

    await page.goto('/cart');
    await expect(page.locator('.store-cart-row').filter({ hasText: 'فایل آزمایشی رایگان' })).toHaveCount(1);
    const checkoutForm = page.locator('form.store-checkout-form');
    await checkoutForm.locator('input[name="accept_terms"]').check();

    const checkoutResponsePromise = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/cart/checkout' &&
      response.request().method() === 'POST'
    );
    await checkoutForm.getByRole('button', { name: 'دریافت رایگان' }).click();
    const checkoutResponse = await checkoutResponsePromise;
    expect(checkoutResponse.status()).toBe(302);
    await expect(page).toHaveURL(/\/library(?:[?#].*)?$/);
    await expect(page.locator('.store-alert.success[role="status"]')).toContainText('سفارش رایگان ثبت شد');

    const downloadButton = page.locator('.library-download');
    await expect(downloadButton).toBeVisible();
    const downloadPromise = page.waitForEvent('download');
    await downloadButton.click();
    const download = await downloadPromise;
    expect(download.suggestedFilename()).toBe('demo-free.txt');
    expect(await download.failure()).toBeNull();
  });

  test('admin and employee exchange real messages through the internal messenger UI', async ({ page }) => {
    test.setTimeout(90_000);
    const firstMessage = 'پیام آزمایشی مدیر برای آزمون ارتباط داخلی واقعی.';
    const reply = 'پاسخ آزمایشی کارمند برای آزمون دریافت زنده پیام.';

    await signInAsSeededAdmin(page);
    await page.goto('/messenger');
    await expect(page.getByRole('heading', { name: 'مرکز پیام‌رسانی' })).toBeVisible();

    await page.locator('[data-open-compose]').click();
    const compose = page.locator('dialog[data-compose]');
    await expect(compose).toBeVisible();
    const employeeOption = compose.locator('select[name="participant_ids[]"] option').filter({ hasText: 'کارمند آزمون رابط' });
    const employeeId = await employeeOption.getAttribute('value');
    expect(employeeId).toBeTruthy();
    await compose.locator('select[name="type"]').selectOption('direct');
    await compose.locator('select[name="participant_ids[]"]').selectOption(employeeId);

    const createResponsePromise = page.waitForResponse(response =>
      new URL(response.url()).pathname === '/messenger/conversations' &&
      response.request().method() === 'POST'
    );
    await compose.getByRole('button', { name: 'ایجاد گفت‌وگو' }).click();
    const createResponse = await createResponsePromise;
    expect(createResponse.status()).toBe(302);
    await expect(page).toHaveURL(/\/messenger\/conversations\/\d+$/);
    const conversationUrl = page.url();

    const composer = page.locator('#fm-composer');
    await composer.locator('textarea[name="body"]').fill(firstMessage);
    const firstSendPromise = page.waitForResponse(response =>
      new URL(response.url()).pathname.endsWith('/messages') &&
      response.request().method() === 'POST'
    );
    await composer.getByRole('button', { name: 'ارسال پیام' }).click();
    const firstSend = await firstSendPromise;
    expect(firstSend.status()).toBe(201);
    await expect(page.locator('#fm-messages')).toContainText(firstMessage);

    const employeeContext = await page.context().browser().newContext();
    const employeePage = await employeeContext.newPage();
    try {
      await signInAsSeededRole(employeePage);
      const conversationResponse = await employeePage.goto(conversationUrl);
      expect(conversationResponse?.status()).toBe(200);
      await expect(employeePage.locator('#fm-messages')).toContainText(firstMessage);

      const employeeComposer = employeePage.locator('#fm-composer');
      await employeeComposer.locator('textarea[name="body"]').fill(reply);
      const replyPromise = employeePage.waitForResponse(response =>
        new URL(response.url()).pathname.endsWith('/messages') &&
        response.request().method() === 'POST'
      );
      await employeeComposer.getByRole('button', { name: 'ارسال پیام' }).click();
      const replyResponse = await replyPromise;
      expect(replyResponse.status()).toBe(201);
      await expect(employeePage.locator('#fm-messages')).toContainText(reply);

      // The admin page remains open; its authenticated polling loop must receive the employee's message.
      await expect(page.locator('#fm-messages')).toContainText(reply, { timeout: 12_000 });
    } finally {
      await employeeContext.close();
    }
  });

  test('mobile product intake fits the viewport and its primary controls are keyboard reachable', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });

    await page.goto('/admin/store/create');
    await expect(page).toHaveURL(/\/login/);

    await signInAsSeededAdmin(page);
    const dimensions = await page.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
    }));
    expect(dimensions.document).toBeLessThanOrEqual(dimensions.viewport + 1);

    const fileType = page.locator('[data-intake-type][value="digital_file"]');
    await fileType.focus();
    await expect(fileType).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.locator('[data-intake-start]')).toBeFocused();
  });
});
