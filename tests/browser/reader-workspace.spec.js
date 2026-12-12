const { test, expect } = require('@playwright/test');

test.use({ serviceWorkers: 'block' });

test('reader exposes one workspace navigation and lazy-loads advanced modules on demand', async ({ page }) => {
  const requested = [];
  await page.route('**/reader-audio-poll', route => route.fulfill({ status: 202, headers: { 'Retry-After': '60' } }));
  page.on('request', request => {
    if (request.url().includes('/js/farast-reader-')) requested.push(new URL(request.url()).pathname);
  });

  await page.goto('/');
  await page.setContent(`
    <section class="farast-reader" data-reader-root data-theme="dark" data-product-id="workspace-test" data-reader-mode="sample" data-reader-audio-status="pending" data-reader-audio-poll-url="/reader-audio-poll">
      <div class="farast-reader-audio-pending" data-reader-audio-pending hidden></div>
      <nav class="farast-reader-toolbar" aria-label="ابزارهای مطالعه">
        <div class="farast-reader-toolgroup">
          <button id="reader-prev" type="button">قبلی</button>
          <input id="reader-page-number" value="1">
          <button id="reader-next" type="button">بعدی</button>
        </div>
        <div class="farast-reader-toolgroup"><button id="reader-bookmark-toggle" type="button">نشانک</button></div>
        <div class="farast-reader-toolgroup"><button id="reader-zoom-in" type="button">بزرگ‌نمایی</button><button id="reader-zoom-out" type="button">کوچک‌نمایی</button></div>
        <div class="farast-reader-toolgroup reader-search-group"><input id="reader-search-input"><button id="reader-search" type="button">جست‌وجو</button></div>
        <div class="farast-reader-toolgroup"><button id="reader-thumbs-toggle" type="button">صفحات</button><button id="reader-theme" type="button">پوسته</button></div>
      </nav>
      <div class="farast-reader-workspace"><main id="reader-stage"><div id="reader-pages">
        <article class="farast-reader-page-item is-active" data-index="0" data-audio-url="/reader-fixture.wav" data-audio-timing='[{"text":"نمونه صوتی","start":0,"end":1,"page":1}]'><div class="farast-reader-page-content"><div class="farast-pdf-document"><div class="farast-pdf-text-layer"></div></div></div></article>
      </div></main></div>
    </section>
  `);

  await page.addStyleTag({ url: new URL('/css/farast-reader-workspace.css', page.url()).href });
  await page.addScriptTag({ url: new URL('/js/farast-reader-storage.js', page.url()).href });
  await page.addScriptTag({ url: new URL('/js/farast-reader-workspace.js', page.url()).href });

  const hub = page.locator('.farast-reader-hub');
  await expect(hub).toBeVisible();
  await expect(hub.locator('[data-reader-hub-tab]')).toHaveCount(5);
  await expect(hub.locator('[data-reader-hub-tab="study"]')).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('[data-reader-audio-pending]')).toBeVisible();
  await expect(page.locator('[data-reader-audio-pending]')).toContainText('در حال آماده‌سازی');
  await expect.poll(() => requested.includes('/js/farast-reader-document-audio.js')).toBe(true);
  await expect(hub.locator('[data-reader-hub-tab="annotate"]')).toHaveAttribute('aria-selected', 'false');
  expect(requested).not.toContain('/js/farast-reader-annotations.js');
  expect(requested).not.toContain('/js/farast-reader-personal-tools.js');
  expect(requested).not.toContain('/js/farast-reader-audio.js');

  await hub.locator('[data-reader-hub-tab="study"]').focus();
  await page.keyboard.press('ArrowLeft');
  await expect(hub.locator('[data-reader-hub-tab="annotate"]')).toHaveAttribute('aria-selected', 'true');
  await hub.locator('[data-reader-hub-tab="study"]').click();
  await expect(page.locator('.farast-reader-toolbar > .farast-reader-toolgroup')).toHaveCount(3);
  await expect(hub.locator('.farast-reader-display-controls')).toBeAttached();
  await expect(hub.locator('.farast-reader-display-controls')).toContainText('تنظیمات نمایش صفحه');

  await hub.locator('[data-reader-hub-tab="annotate"]').click();
  await expect.poll(() => requested.includes('/js/farast-reader-annotations.js')).toBe(true);
  await expect.poll(() => requested.includes('/js/farast-reader-studio.js')).toBe(true);
  await expect(hub.locator('[data-reader-hub-panel="annotate"] .farast-reader-annotation-panel')).toBeVisible();
  await expect(hub.locator('[data-reader-hub-tab="annotate"]')).toHaveAttribute('aria-selected', 'true');

  await page.evaluate(() => {
    const layer = document.querySelector('.farast-pdf-text-layer');
    const node = document.createTextNode('متن قابل هایلایت و یادداشت');
    layer.replaceChildren(node);
    const range = document.createRange();
    range.setStart(node, 0);
    range.setEnd(node, 14);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
  });
  const selectionActions = page.locator('.farast-reader-selection-actions');
  await expect(selectionActions).toBeVisible();
  await selectionActions.locator('[data-reader-selection-action="highlight"]').click();
  await expect.poll(() => requested.includes('/js/farast-reader-personal-tools.js')).toBe(true);
  await expect(page.locator('.farast-reader-local-highlight')).toBeVisible();

  await page.evaluate(() => {
    window.prompt = () => { throw new Error('The Reader must not use browser prompt dialogs.'); };
    const mark = document.querySelector('.farast-reader-local-highlight');
    const node = mark?.firstChild;
    const range = document.createRange();
    range.setStart(node, 0);
    range.setEnd(node, Math.min(8, node.length));
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
  });
  await expect(selectionActions).toBeVisible();
  await selectionActions.locator('[data-reader-selection-action="note"]').click();
  await expect(page.locator('.farast-reader-text-dialog')).toBeVisible();
  await page.locator('.farast-reader-text-dialog textarea').fill('یادداشت آزمایشی');
  await page.locator('.farast-reader-text-dialog button[type="submit"]').click();
  await hub.locator('[data-reader-hub-tab="preferences"]').click();
  await expect(page.locator('.farast-reader-local-notes')).toContainText('یادداشت آزمایشی');
  await expect.poll(() => requested.includes('/js/farast-reader-personal-tools.js')).toBe(true);
  await expect(hub.locator('[data-reader-hub-panel="preferences"] .farast-reader-preferences-panel')).toBeVisible();
  await expect(hub.locator('[data-reader-hub-panel="annotate"]')).toBeHidden();
  await hub.locator('.farast-reader-help-launch').click();
  await expect.poll(() => requested.includes('/js/farast-reader-help.js')).toBe(true);
  await expect(page.locator('#reader-shortcuts-dialog')).toBeVisible();
  await page.locator('.farast-reader-shortcuts-done').click();

  await hub.locator('[data-reader-hub-tab="audio"]').click();
  await expect.poll(() => requested.includes('/js/farast-reader-audio.js')).toBe(true);
  await expect(hub.locator('[data-reader-hub-panel="audio"] .farast-audio-dock')).toBeVisible();
  await page.evaluate(() => {
    const root = document.querySelector('[data-reader-root]');
    const dock = root.querySelector('.farast-audio-dock');
    dock.classList.add('is-playing');
    root.dispatchEvent(new CustomEvent('farast:reader-audio-state', { detail: { playing: true, dock } }));
  });
  await expect.poll(() => page.evaluate(() => document.querySelector('.farast-audio-dock')?.parentElement?.matches('[data-reader-root]'))).toBe(true);
  await page.evaluate(() => {
    const root = document.querySelector('[data-reader-root]');
    const dock = root.querySelector('.farast-audio-dock');
    dock.classList.remove('is-playing');
    root.dispatchEvent(new CustomEvent('farast:reader-audio-state', { detail: { playing: false, dock } }));
  });
  await expect.poll(() => page.evaluate(() => document.querySelector('.farast-audio-dock')?.parentElement?.dataset.readerHubPanel)).toBe('audio');

  await hub.locator('[data-reader-hub-tab="discussion"]').click();
  await expect(page.locator('[data-reader-audio-pending]')).toBeVisible();
  await expect.poll(() => requested.includes('/js/farast-reader-discussions.js')).toBe(true);
  await expect(hub.locator('[data-reader-hub-panel="discussion"]')).toContainText('گفت‌وگو');
});
