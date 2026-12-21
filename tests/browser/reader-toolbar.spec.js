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
const readerJavaScript = fs.readFileSync(
  path.join(__dirname, '../../public/js/farast-reader.js'),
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


test('zoom presets are native, accessible, and synchronized with the existing zoom state', async ({ page }) => {
  expect(readerView).toContain('id="reader-zoom-presets"');
  expect(readerView).toContain('aria-label="درصد بزرگ‌نمایی"');
  for (const percent of ['60', '75', '90', '100', '110', '125', '150', '175', '200', '250']) {
    expect(readerView).toMatch(new RegExp('<option value="' + percent + '"'));
  }
  expect(readerJavaScript).toContain("const zoomPresetSelect=root.querySelector('#reader-zoom-presets');");
  expect(readerJavaScript).toContain('zoomPresetSelect.value=[...zoomPresetSelect.options].some');
  expect(readerJavaScript).toContain("zoomPresetSelect?.addEventListener('change'");
  expect(readerJavaScript).toContain('setZoom(percent/100).catch(showPdfError)');
  expect(readerStyles).toContain('.farast-reader .reader-zoom-presets:focus-visible');

  await page.setContent('<style>' + readerStyles + '</style><section class="farast-reader"><select class="reader-zoom-presets" aria-label="درصد بزرگ‌نمایی"><option value="100">۱۰۰٪</option><option value="125">۱۲۵٪</option></select></section>');
  const preset = page.getByRole('combobox', { name: 'درصد بزرگ‌نمایی' });
  await expect(preset).toBeVisible();
  await preset.selectOption('125');
  await expect(preset).toHaveValue('125');
  await page.keyboard.press('Tab');
});
