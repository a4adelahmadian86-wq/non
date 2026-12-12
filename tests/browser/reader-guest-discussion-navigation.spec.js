const { test, expect } = require('@playwright/test');

test('guest readers can navigate discussion anchors across text sections without a compose form or page-change event', async ({ page }) => {
  await page.goto('/');
  await page.setContent(`
    <section data-reader-root>
      <input id="reader-page-number" value="1">
      <button type="button" class="farast-reader-thumb" data-goto="0">بخش اول</button>
      <button type="button" class="farast-reader-thumb" data-goto="1">بخش دوم</button>
      <article class="farast-reader-page-item is-active" data-index="0">
        <div class="farast-pdf-text-layer"><span>متن نمونه بخش اول</span></div>
      </article>
      <article class="farast-reader-page-item" data-index="1">
        <div aria-hidden="true" style="height: 1400px"></div>
        <div class="farast-pdf-text-layer"><span>متن بخش دوم با عبارت مهم دوم</span></div>
      </article>
      <button type="button" data-reader-jump data-section="1" data-page="1" data-start="" data-quote="عبارت مهم دوم">رفتن به محل دیدگاه</button>
    </section>
  `);

  await page.evaluate(() => {
    const root = document.querySelector('[data-reader-root]');
    root.dataset.pageChangeEvents = '0';
    root.addEventListener('farast:reader-page-change', () => {
      root.dataset.pageChangeEvents = String(Number(root.dataset.pageChangeEvents || 0) + 1);
    });
    root.querySelectorAll('.farast-reader-thumb[data-goto]').forEach(thumb => {
      thumb.addEventListener('click', () => {
        const section = Number(thumb.dataset.goto);
        root.querySelectorAll('.farast-reader-page-item').forEach(item => {
          item.classList.toggle('is-active', Number(item.dataset.index) === section);
        });
        root.dispatchEvent(new CustomEvent('farast:reader-section-change', { detail: { section } }));
      });
    });
  });

  await page.addScriptTag({ path: require.resolve('../../public/js/farast-reader-discussions.js') });

  await expect(page.locator('#reader-discussion-form')).toHaveCount(0);
  const guestTextLayerStyles = await page.locator('.farast-pdf-text-layer').first().evaluate(element => ({
    pointerEvents: element.style.pointerEvents,
    userSelect: element.querySelector('span')?.style.userSelect || '',
    webkitUserSelect: element.querySelector('span')?.style.webkitUserSelect || ''
  }));
  expect(guestTextLayerStyles).toEqual({ pointerEvents: '', userSelect: '', webkitUserSelect: '' });

  const jump = page.locator('[data-reader-jump]');
  await jump.click();

  await expect.poll(() => page.evaluate(() => {
    return document.querySelector('.farast-reader-page-item.is-active')?.dataset.index;
  })).toBe('1');
  await expect.poll(() => page.evaluate(() => window.getSelection()?.toString() || '')).toBe('');
  await expect(page.locator('[data-reader-root]')).toHaveAttribute('data-page-change-events', '0');
  await expect.poll(() => page.evaluate(() => {
    const quote = document.querySelector('.farast-reader-page-item.is-active .farast-pdf-text-layer span');
    if (!quote) return false;
    const rect = quote.getBoundingClientRect();
    return rect.top >= 0 && rect.bottom <= window.innerHeight;
  })).toBe(true);
  await expect(jump).toBeEnabled();
  await expect(jump).not.toHaveAttribute('aria-busy', 'true');
});


test('guest readers still wait for the requested PDF page before resolving its discussion anchor', async ({ page }) => {
  await page.goto('/');
  await page.setContent(`
    <section data-reader-root>
      <input id="reader-page-number" value="1">
      <button type="button" class="farast-reader-thumb" data-goto="0">بخش PDF اول</button>
      <button type="button" class="farast-reader-thumb" data-goto="1">بخش PDF دوم</button>
      <article class="farast-reader-page-item is-active is-pdf" data-index="0">
        <div class="farast-pdf-text-layer"><span>متن صفحه نخست PDF</span></div>
      </article>
      <article class="farast-reader-page-item is-pdf" data-index="1">
        <div class="farast-pdf-text-layer"><span>متن صفحه دوم با عبارت هدف PDF</span></div>
      </article>
      <button type="button" data-reader-jump data-section="1" data-page="2" data-start="" data-quote="عبارت هدف PDF">رفتن به صفحه دوم PDF</button>
    </section>
  `);

  await page.evaluate(() => {
    const root = document.querySelector('[data-reader-root]');
    const pageInput = root.querySelector('#reader-page-number');
    root.dataset.pageChangeEvents = '0';
    root.addEventListener('farast:reader-page-change', () => {
      root.dataset.pageChangeEvents = String(Number(root.dataset.pageChangeEvents || 0) + 1);
    });
    pageInput.addEventListener('change', () => {
      window.setTimeout(() => {
        root.dispatchEvent(new CustomEvent('farast:reader-page-change', {
          detail: { page: Number(pageInput.value) }
        }));
      }, 0);
    });
    root.querySelectorAll('.farast-reader-thumb[data-goto]').forEach(thumb => {
      thumb.addEventListener('click', () => {
        const section = Number(thumb.dataset.goto);
        root.querySelectorAll('.farast-reader-page-item').forEach(item => {
          item.classList.toggle('is-active', Number(item.dataset.index) === section);
        });
        root.dispatchEvent(new CustomEvent('farast:reader-section-change', { detail: { section } }));
      });
    });
  });

  await page.addScriptTag({ path: require.resolve('../../public/js/farast-reader-discussions.js') });

  await expect(page.locator('#reader-discussion-form')).toHaveCount(0);
  const jump = page.locator('[data-reader-jump]');
  await jump.click();

  await expect(page.locator('#reader-page-number')).toHaveValue('2');
  await expect(page.locator('[data-reader-root]')).toHaveAttribute('data-page-change-events', '1');
  await expect.poll(() => page.evaluate(() => window.getSelection()?.toString() || '')).toBe('');
  await expect.poll(() => page.evaluate(() => {
    const quote = document.querySelector('.farast-reader-page-item.is-active .farast-pdf-text-layer span');
    if (!quote) return false;
    const rect = quote.getBoundingClientRect();
    return rect.top >= 0 && rect.bottom <= window.innerHeight;
  })).toBe(true);
  await expect(jump).toBeEnabled();
  await expect(jump).not.toHaveAttribute('aria-busy', 'true');
});
