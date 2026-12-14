const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');

const readerView = fs.readFileSync(
  path.join(__dirname, '../../resources/views/store/reader.blade.php'),
  'utf8'
);
const readerStyles = fs.readFileSync(
  path.join(__dirname, '../../public/css/farast-reader.css'),
  'utf8'
);

test('reader styles are served from a local cacheable asset without remote dependencies', async () => {
  expect(readerView).toMatch(/\/css\/farast-reader\.css\?v=[A-Za-z0-9_-]+/);
  expect(readerView).not.toMatch(/<style>/i);
  expect(readerStyles).not.toMatch(/@import\s+[^;]*https?:|url\(\s*['"]?https?:/i);
});

test('wide reader toolbar actions stay visibly labeled without remote icon fonts', async ({ page }) => {
  await page.setContent(
    '<style>' + readerStyles + '</style>' +
    '<section class="farast-reader" dir="rtl">' +
      '<nav class="farast-reader-toolbar" aria-label="ابزارهای مطالعه">' +
        '<button type="button" class="reader-tool reader-tool-wide" aria-label="ثبت نشانک">' +
          '<i class="fa-solid fa-bookmark" aria-hidden="true"></i>' +
          '<span class="reader-tool-label">نشانک</span>' +
        '</button>' +
      '</nav>' +
    '</section>'
  );

  const action = page.locator('.reader-tool-wide[aria-label="ثبت نشانک"]');
  const label = action.locator('.reader-tool-label');
  await expect(action).toBeVisible();
  await expect(label).toHaveText('نشانک');

  for (const width of [390, 1280]) {
    await page.setViewportSize({ width, height: 850 });
    const labelState = await label.evaluate(element => ({
      display: getComputedStyle(element).display,
      position: getComputedStyle(element).position,
      text: element.textContent.trim(),
    }));
    const generatedLabel = await action.evaluate(element => getComputedStyle(element, '::after').content);
    const buttonWidth = await action.evaluate(element => element.getBoundingClientRect().width);
    expect(labelState.display).not.toBe('none');
    expect(labelState.position).toBe('static');
    expect(labelState.text).toBe('نشانک');
    expect(generatedLabel).toBe('none');
    expect(buttonWidth).toBeGreaterThan(38);
  }
});

test('zoom presets remain visible and fit within the grouped toolbar on mobile and desktop', async ({ page }) => {
  await page.setContent(
    '<style>' + readerStyles + '</style>' +
    '<section class="farast-reader" dir="rtl">' +
      '<nav class="farast-reader-toolbar">' +
        '<div class="farast-reader-toolgroup" role="group" aria-label="اندازه و نمایش صفحه">' +
          '<button class="reader-tool" type="button" aria-label="کوچک‌نمایی">−</button>' +
          '<output id="zoom-status" class="reader-zoom-label sr-only" aria-live="polite">۱۰۰٪</output>' +
          '<button class="reader-tool" type="button" aria-label="بزرگ‌نمایی">+</button>' +
          '<select class="reader-zoom-presets" aria-label="درصد بزرگ‌نمایی">' +
            '<option value="60">۶۰٪</option><option value="75">۷۵٪</option><option value="90">۹۰٪</option>' +
            '<option value="100" selected>۱۰۰٪</option><option value="125">۱۲۵٪</option>' +
            '<option value="150">۱۵۰٪</option><option value="200">۲۰۰٪</option><option value="250">۲۵۰٪</option>' +
          '</select>' +
          '<button class="reader-tool reader-tool-wide" type="button"><span class="reader-tool-label">تناسب عرض</span></button>' +
          '<button class="reader-tool reader-tool-wide" type="button"><span class="reader-tool-label">تناسب صفحه</span></button>' +
        '</div>' +
      '</nav>' +
    '</section>'
  );

  const select = page.getByRole('combobox', { name: 'درصد بزرگ‌نمایی' });
  const group = page.getByRole('group', { name: 'اندازه و نمایش صفحه' });
  await expect(select).toBeVisible();
  const zoomStatus = page.locator('#zoom-status');
  await expect(zoomStatus).toHaveClass(/sr-only/);
  const zoomStatusStyle = await zoomStatus.evaluate(element => {
    const style = getComputedStyle(element);
    return { position: style.position, clip: style.clip, width: style.width, height: style.height };
  });
  expect(zoomStatusStyle).toEqual({
    position: 'absolute',
    clip: 'rect(0px, 0px, 0px, 0px)',
    width: '1px',
    height: '1px',
  });

  for (const width of [360, 390, 768, 1280]) {
    await page.setViewportSize({ width, height: 850 });
    const state = await group.evaluate(element => ({
      viewport: window.innerWidth,
      clientWidth: element.clientWidth,
      scrollWidth: element.scrollWidth,
      overflowX: getComputedStyle(element).overflowX,
      selectorWidth: element.querySelector('select').getBoundingClientRect().width,
      selectorHeight: element.querySelector('select').getBoundingClientRect().height,
      bodyWidth: document.documentElement.scrollWidth,
    }));
    expect(state.selectorWidth).toBeGreaterThanOrEqual(68);
    expect(state.selectorHeight).toBeGreaterThanOrEqual(32);
    expect(state.bodyWidth).toBeLessThanOrEqual(width);
    if (width <= 920) expect(state.overflowX).toBe('auto');
    if (width > 920) expect(state.clientWidth).toBeGreaterThan(0);
  }

  await select.selectOption('125');
  await expect(select).toHaveValue('125');
});
