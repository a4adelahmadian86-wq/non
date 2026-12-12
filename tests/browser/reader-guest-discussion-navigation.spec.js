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
        root.dispatchEvent(new CustomEvent('farast:reader-page-loaded', {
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
        if (section === 1) window.setTimeout(() => {
          root.dispatchEvent(new CustomEvent('farast:reader-page-change', { detail: { page: 1 } }));
          root.dispatchEvent(new CustomEvent('farast:reader-page-loaded', { detail: { page: 1 } }));
        }, 0);
      });
    });
  });

  await page.addScriptTag({ path: require.resolve('../../public/js/farast-reader-discussions.js') });

  await expect(page.locator('#reader-discussion-form')).toHaveCount(0);
  const jump = page.locator('[data-reader-jump]');
  await jump.click();

  await expect(page.locator('#reader-page-number')).toHaveValue('2');
  await expect(page.locator('[data-reader-root]')).toHaveAttribute('data-page-change-events', '2');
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


test('guest readers wait for PDF rendering before requesting an anchored destination page', async ({ page }) => {
  await page.goto('/');
  await page.setContent(`
    <section data-reader-root>
      <input id="reader-page-number" value="1">
      <button type="button" class="farast-reader-thumb" data-goto="0">بخش متنی</button>
      <button type="button" class="farast-reader-thumb" data-goto="1">سند PDF</button>
      <article class="farast-reader-page-item is-active" data-index="0">
        <div class="farast-reader-page-content">متن آغازین</div>
      </article>
      <article class="farast-reader-page-item is-pdf" data-index="1">
        <div class="farast-pdf-document"><canvas class="farast-pdf-canvas"></canvas></div>
        <div aria-hidden="true" style="height: 1400px"></div>
        <div class="farast-pdf-text-layer"><span>متن صفحه دوم شامل عبارت هدف در PDF</span></div>
      </article>
      <button type="button" data-reader-jump data-section="1" data-page="2" data-start="" data-quote="عبارت هدف در PDF">رفتن به محل دیدگاه</button>
    </section>
  `);

  await page.evaluate(() => {
    const root = document.querySelector('[data-reader-root]');
    const pageInput = root.querySelector('#reader-page-number');
    const canvas = root.querySelector('.farast-pdf-canvas');
    root.dataset.pdfReady = '0';
    root.dataset.earlyPageRequests = '0';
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
        if (section === 1) {
          window.setTimeout(() => {
            root.dataset.pdfReady = '1';
            canvas.width = 600;
            canvas.height = 800;
            pageInput.value = '1';
            root.dispatchEvent(new CustomEvent('farast:reader-page-change', { detail: { page: 1 } }));
            root.dispatchEvent(new CustomEvent('farast:reader-page-loaded', { detail: { page: 1 } }));
          }, 40);
        }
      });
    });
    pageInput.addEventListener('change', () => {
      if (root.dataset.pdfReady !== '1') {
        root.dataset.earlyPageRequests = String(Number(root.dataset.earlyPageRequests || 0) + 1);
        return;
      }
      window.setTimeout(() => {
        root.dispatchEvent(new CustomEvent('farast:reader-page-change', {
          detail: { page: Number(pageInput.value) }
        }));
        root.dispatchEvent(new CustomEvent('farast:reader-page-loaded', {
          detail: { page: Number(pageInput.value) }
        }));
      }, 10);
    });
  });

  await page.addScriptTag({ path: require.resolve('../../public/js/farast-reader-discussions.js') });
  const jump = page.locator('[data-reader-jump]');
  await jump.click();

  await expect(page.locator('#reader-page-number')).toHaveValue('2');
  await expect(page.locator('[data-reader-root]')).toHaveAttribute('data-pdf-ready', '1');
  await expect(page.locator('[data-reader-root]')).toHaveAttribute('data-early-page-requests', '0');
  await expect(page.locator('[data-reader-root]')).toHaveAttribute('data-page-change-events', '2');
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


test('authenticated readers retain discussion quote capture and form validation', async ({ page }) => {
  await page.goto('/');
  await page.setContent(`
    <section data-reader-root>
      <input id="reader-page-number" value="3">
      <article class="farast-reader-page-item is-active" data-index="4">
        <div class="farast-reader-page-content"><p>متن آغازین برای نقل‌قول احراز هویت‌شده و آزمون اعتبارسنجی دیدگاه</p></div>
      </article>
      <form id="reader-discussion-form">
        <input id="reader-discussion-quote">
        <input id="reader-discussion-page">
        <input id="reader-discussion-section">
        <input id="reader-discussion-start">
        <input id="reader-discussion-end">
        <input id="reader-discussion-context">
        <textarea id="reader-discussion-body">دیدگاه معتبر آزمایشی</textarea>
      </form>
      <div id="reader-discussion-selection"></div>
    </section>
  `);

  await page.addScriptTag({ path: require.resolve('../../public/js/farast-reader-discussions.js') });

  const selectedQuote = 'نقل‌قول احراز هویت‌شده';
  const expectedStart = await page.evaluate(quote => {
    const text = document.querySelector('.farast-reader-page-content p').firstChild;
    const start = text.textContent.indexOf(quote);
    const range = document.createRange();
    range.setStart(text, start);
    range.setEnd(text, start + quote.length);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    return start;
  }, selectedQuote);

  await expect(page.locator('#reader-discussion-quote')).toHaveValue(selectedQuote);
  await expect(page.locator('#reader-discussion-page')).toHaveValue('3');
  await expect(page.locator('#reader-discussion-section')).toHaveValue('4');
  await expect(page.locator('#reader-discussion-start')).toHaveValue(String(expectedStart));
  await expect(page.locator('#reader-discussion-end')).toHaveValue(String(expectedStart + selectedQuote.length));
  await expect(page.locator('#reader-discussion-context')).toHaveValue(/.*نقل‌قول احراز هویت‌شده.*/);

  await page.locator('#reader-discussion-quote').fill('');
  const missingQuotePrevented = await page.locator('#reader-discussion-form').evaluate(form => {
    const event = new Event('submit', { bubbles: true, cancelable: true });
    form.dispatchEvent(event);
    return event.defaultPrevented;
  });
  expect(missingQuotePrevented).toBe(true);
  await expect(page.locator('#reader-discussion-selection')).toContainText('ابتدا بخشی از متن');

  await page.locator('#reader-discussion-quote').fill(selectedQuote);
  await page.locator('#reader-discussion-body').fill('');
  const missingBodyPrevented = await page.locator('#reader-discussion-form').evaluate(form => {
    const event = new Event('submit', { bubbles: true, cancelable: true });
    form.dispatchEvent(event);
    return event.defaultPrevented;
  });
  expect(missingBodyPrevented).toBe(true);
  await expect(page.locator('#reader-discussion-body')).toBeFocused();
});


test('guest readers wait for the requested continuous PDF page to render after switching sections', async ({ page }) => {
  await page.goto('/');
  await page.setContent(`
    <section data-reader-root>
      <input id="reader-page-number" value="1">
      <button class="farast-reader-thumb" data-goto="0">متن</button>
      <button class="farast-reader-thumb" data-goto="1">PDF</button>
      <article class="farast-reader-page-item is-active" data-index="0">
        <div class="farast-reader-page-content">بخش متنی قبلی</div>
      </article>
      <article class="farast-reader-page-item is-pdf" data-index="1">
        <section class="farast-pdf-cont-page" data-pdf-cont-page="1" data-rendered="0">
          <div class="farast-pdf-cont-text"></div>
        </section>
        <section class="farast-pdf-cont-page" data-pdf-cont-page="2" data-rendered="0">
          <div aria-hidden="true" style="height: 1400px"></div>
          <div class="farast-pdf-cont-text"></div>
        </section>
      </article>
      <button type="button" data-reader-jump data-section="1" data-page="2" data-start="" data-quote="عبارت هدف در PDF پیوسته">رفتن به محل دیدگاه</button>
    </section>
  `);

  await page.evaluate(() => {
    const root = document.querySelector('[data-reader-root]');
    const pageInput = root.querySelector('#reader-page-number');
    const firstPage = root.querySelector('.farast-pdf-cont-page[data-pdf-cont-page="1"]');
    const firstText = firstPage.querySelector('.farast-pdf-cont-text');
    const targetPage = root.querySelector('.farast-pdf-cont-page[data-pdf-cont-page="2"]');
    const targetText = targetPage.querySelector('.farast-pdf-cont-text');

    root.querySelectorAll('.farast-reader-thumb[data-goto]').forEach((thumb) => {
      thumb.addEventListener('click', () => {
        const section = Number(thumb.dataset.goto);
        root.querySelectorAll('.farast-reader-page-item').forEach((item) => {
          item.classList.toggle('is-active', Number(item.dataset.index) === section);
        });
        root.dispatchEvent(new CustomEvent('farast:reader-section-change', { detail: { section } }));
        if (section === 1) {
          window.setTimeout(() => {
            pageInput.value = '1';
            firstPage.dataset.rendered = '1';
            const firstSpan = document.createElement('span');
            firstSpan.textContent = 'متن صفحه نخست PDF';
            firstText.replaceChildren(firstSpan);
            root.dispatchEvent(new CustomEvent('farast:reader-page-loaded', { detail: { page: 1 } }));
          }, 40);
        }
      });
    });

    pageInput.addEventListener('change', () => {
      root.dispatchEvent(new CustomEvent('farast:reader-page-change', {
        detail: { page: Number(pageInput.value) }
      }));
      window.setTimeout(() => {
        targetPage.dataset.rendered = '1';
        const quote = document.createElement('span');
        quote.textContent = 'متن صفحه دوم شامل عبارت هدف در PDF پیوسته';
        targetText.replaceChildren(quote);
        root.dispatchEvent(new CustomEvent('farast:reader-page-loaded', { detail: { page: 2 } }));
      }, 40);
    });
  });

  await page.addScriptTag({ path: require.resolve('../../public/js/farast-reader-discussions.js') });
  const jump = page.locator('[data-reader-jump]');
  await jump.click();

  await expect(pageInputLocator(page)).toHaveValue('2');
  await expect(page.locator('.farast-pdf-cont-page[data-pdf-cont-page="2"]')).toHaveAttribute('data-rendered', '1');
  await expect.poll(() => page.evaluate(() => {
    const quote = document.querySelector('.farast-pdf-cont-page[data-pdf-cont-page="2"] .farast-pdf-cont-text span');
    if (!quote) return false;
    const rect = quote.getBoundingClientRect();
    return rect.top >= 0 && rect.bottom <= window.innerHeight;
  })).toBe(true);
  await expect(page.locator('.farast-pdf-cont-page[data-pdf-cont-page="1"] .farast-pdf-cont-text')).not.toContainText('عبارت هدف در PDF پیوسته');
  await expect(page.locator('#reader-discussion-form')).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => window.getSelection()?.toString() || '')).toBe('');
  await expect(jump).toBeEnabled();
});

test('authenticated readers capture selections from the active continuous PDF page', async ({ page }) => {
  await page.goto('/');
  await page.setContent(`
    <section data-reader-root>
      <input id="reader-page-number" value="2">
      <article class="farast-reader-page-item is-active is-pdf" data-index="4">
        <section class="farast-pdf-cont-page" data-pdf-cont-page="1" data-rendered="1">
          <div class="farast-pdf-cont-text"><span>متن صفحه نخست</span></div>
        </section>
        <section class="farast-pdf-cont-page" data-pdf-cont-page="2" data-rendered="1">
          <div class="farast-pdf-cont-text"><span>متن صفحه دوم شامل نقل‌قول احراز هویت</span></div>
        </section>
      </article>
      <form id="reader-discussion-form">
        <input id="reader-discussion-quote">
        <input id="reader-discussion-page">
        <input id="reader-discussion-section">
        <input id="reader-discussion-start">
        <input id="reader-discussion-end">
        <input id="reader-discussion-context">
        <textarea id="reader-discussion-body">دیدگاه معتبر</textarea>
      </form>
      <div id="reader-discussion-selection"></div>
    </section>
  `);

  await page.addScriptTag({ path: require.resolve('../../public/js/farast-reader-discussions.js') });

  const selectedQuote = 'نقل‌قول احراز هویت';
  const expectedStart = await page.evaluate((quote) => {
    const text = document.querySelector('.farast-pdf-cont-page[data-pdf-cont-page="2"] .farast-pdf-cont-text span').firstChild;
    const start = text.textContent.indexOf(quote);
    const range = document.createRange();
    range.setStart(text, start);
    range.setEnd(text, start + quote.length);
    const selection = window.getSelection();
    selection.removeAllRanges();
    selection.addRange(range);
    document.dispatchEvent(new Event('selectionchange'));
    return start;
  }, selectedQuote);

  await expect(page.locator('#reader-discussion-quote')).toHaveValue(selectedQuote);
  await expect(page.locator('#reader-discussion-page')).toHaveValue('2');
  await expect(page.locator('#reader-discussion-section')).toHaveValue('4');
  await expect(page.locator('#reader-discussion-start')).toHaveValue(String(expectedStart));
  await expect(page.locator('#reader-discussion-end')).toHaveValue(String(expectedStart + selectedQuote.length));
  await expect(page.locator('#reader-discussion-context')).toContainText('متن صفحه دوم');
});
function pageInputLocator(page) {
  return page.locator('#reader-page-number');
}
