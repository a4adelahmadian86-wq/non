const { test, expect } = require('@playwright/test');

test('Reader uses the bundled Persian font and keeps toolbar scrolling inside tool groups', async ({ page }) => {
  await page.goto('/');
  await page.setContent(\`
    <!doctype html>
    <html lang="fa" dir="rtl">
      <head><meta charset="utf-8"><title>FARAST Reader responsive toolbar</title></head>
      <body>
        <section class="farast-reader" data-reader-root>
          <nav class="farast-reader-toolbar" aria-label="ابزارهای مطالعه">
            <div class="farast-reader-toolgroup" aria-label="پیمایش صفحه">
              <button class="reader-tool" type="button" aria-label="صفحه قبل"><i class="fa-solid fa-chevron-right"></i></button>
              <label class="reader-page-input"><span>صفحه</span><input value="1" type="number"><span>/ 120</span></label>
              <button class="reader-tool" type="button" aria-label="صفحه بعد"><i class="fa-solid fa-chevron-left"></i></button>
            </div>
            <div class="farast-reader-toolgroup" aria-label="نشانک‌ها">
              <button class="reader-tool reader-tool-wide" type="button" aria-label="ثبت نشانک"><i class="fa-regular fa-bookmark"></i><span class="reader-tool-label">نشانک</span></button>
              <button class="reader-tool reader-tool-wide" type="button" aria-label="نمایش نشانک‌ها"><i class="fa-solid fa-book-bookmark"></i><span class="reader-tool-label">نشانک‌ها</span></button>
            </div>
            <div class="farast-reader-toolgroup" aria-label="نمایش صفحه">
              <button class="reader-tool" type="button" aria-label="کوچک‌نمایی"><i class="fa-solid fa-minus"></i></button>
              <output class="reader-zoom-label">۱۰۰٪</output>
              <button class="reader-tool" type="button" aria-label="بزرگ‌نمایی"><i class="fa-solid fa-plus"></i></button>
              <button class="reader-tool reader-tool-wide" type="button" aria-label="تناسب عرض"><i class="fa-solid fa-arrows-left-right-to-line"></i><span class="reader-tool-label">تناسب عرض</span></button>
              <button class="reader-tool reader-tool-wide" type="button" aria-label="تناسب صفحه"><i class="fa-solid fa-expand"></i><span class="reader-tool-label">تناسب صفحه</span></button>
              <button class="reader-tool" type="button" aria-label="چرخش صفحه"><i class="fa-solid fa-rotate"></i></button>
              <button class="reader-tool reader-tool-wide" type="button" aria-label="پیمایش پیوسته"><i class="fa-solid fa-scroll"></i><span class="reader-tool-label">پیوسته</span></button>
            </div>
            <div class="farast-reader-toolgroup reader-search-group" aria-label="جست‌وجو">
              <input type="search" placeholder="جست‌وجو در سند…">
              <button class="reader-tool" type="button" aria-label="جست‌وجو"><i class="fa-solid fa-magnifying-glass"></i></button>
              <button class="reader-tool" type="button" aria-label="نتیجه قبلی"><i class="fa-solid fa-chevron-right"></i></button>
              <button class="reader-tool" type="button" aria-label="نتیجه بعدی"><i class="fa-solid fa-chevron-left"></i></button>
            </div>
            <div class="farast-reader-toolgroup" aria-label="پنل‌ها">
              <button class="reader-tool reader-tool-wide" type="button" aria-label="تصاویر صفحات"><i class="fa-solid fa-table-cells"></i><span class="reader-tool-label">تصاویر صفحات</span></button>
              <button class="reader-tool" type="button" aria-label="تغییر پوسته"><i class="fa-solid fa-sun"></i></button>
              <button class="reader-tool" type="button" aria-label="تمام‌صفحه"><i class="fa-solid fa-expand"></i></button>
            </div>
          </nav>
        </section>
      </body>
    </html>
  \`);
  await page.addStyleTag({ url: '/css/farast-reader.css?v=20261214readerfontmobile1' });
  await page.evaluate(async () => {
    await document.fonts.load('400 16px "Vazirmatn"');
  });

  const fontState = await page.locator('.farast-reader').evaluate(element => ({
    fontFamily: getComputedStyle(element).fontFamily,
    fontLoaded: document.fonts.check('400 16px "Vazirmatn"'),
  }));
  expect(fontState.fontFamily).toContain('Vazirmatn');
  expect(fontState.fontLoaded).toBe(true);

  for (const width of [360, 390, 768, 920, 1024, 1280]) {
    await page.setViewportSize({ width, height: 850 });
    const layout = await page.evaluate(() => {
      const toolbar = document.querySelector('.farast-reader-toolbar');
      const groups = [...toolbar.querySelectorAll(':scope > .farast-reader-toolgroup')];
      return {
        viewport: window.innerWidth,
        documentWidth: document.documentElement.scrollWidth,
        bodyWidth: document.body.scrollWidth,
        toolbarWidth: toolbar.getBoundingClientRect().width,
        groups: groups.map(group => ({
          clientWidth: group.clientWidth,
          scrollWidth: group.scrollWidth,
          overflowX: getComputedStyle(group).overflowX,
        })),
      };
    });

    expect(layout.documentWidth, \`document overflow at \${width}px\`).toBeLessThanOrEqual(width);
    expect(layout.bodyWidth, \`body overflow at \${width}px\`).toBeLessThanOrEqual(width);
    expect(layout.toolbarWidth).toBeLessThanOrEqual(width);
    for (const group of layout.groups) {
      expect(group.clientWidth).toBeGreaterThan(0);
      if (width <= 920) expect(group.overflowX).toBe('auto');
    }

    if (width === 360) {
      expect(layout.groups.some(group => group.scrollWidth > group.clientWidth)).toBe(true);
    }
  }

  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.locator('.reader-tool-wide .reader-tool-label').first()).toBeVisible();
});
