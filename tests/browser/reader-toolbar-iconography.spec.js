const { test, expect } = require('@playwright/test');

test('renders bundled Reader icons, visible toolbar labels and complete page thumbnails', async ({ page }) => {
  await page.goto('/');
  await page.setContent(`
    <!doctype html>
    <html lang="fa" dir="rtl">
      <head><meta charset="utf-8"><title>Reader toolbar fixture</title></head>
      <body>
        <section class="farast-reader" data-reader-root>
          <nav class="farast-reader-toolbar" aria-label="ابزارهای مطالعه">
            <div class="farast-reader-toolgroup">
              <button id="compact-bookmark" class="reader-tool" type="button" title="نشانک" aria-label="نشانک">
                <i class="fa-regular fa-bookmark" aria-hidden="true"></i>
              </button>
              <button id="wide-fit" class="reader-tool reader-tool-wide" type="button" aria-label="تناسب عرض">
                <i class="fa-solid fa-arrows-left-right-to-line" aria-hidden="true"></i>
                <span class="reader-tool-label">تناسب عرض</span>
              </button>
            </div>
          </nav>
          <aside class="farast-reader-sidebar">
            <div class="farast-reader-thumbs">
              <button class="farast-reader-thumb" type="button">
                <span class="farast-reader-thumb-preview">
                  <img alt="" src="data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs="><canvas width="64" height="86"></canvas>
                </span>
                <span>صفحه ۱</span>
              </button>
            </div>
          </aside>
        </section>
      </body>
    </html>
  `);
  await page.addStyleTag({ url: '/css/farast-reader.css?v=20261214readerfontmobile1' });
  await page.evaluate(async () => {
    await document.fonts.load('900 16px "Font Awesome 6 Free"');
    await document.fonts.load('400 16px "Font Awesome 6 Free"');
  });

  const iconState = await page.locator('#compact-bookmark i').evaluate(icon => ({
    display: getComputedStyle(icon).display,
    fontFamily: getComputedStyle(icon).fontFamily,
    glyph: getComputedStyle(icon, '::before').content,
  }));
  expect(iconState.display).not.toBe('none');
  expect(iconState.fontFamily).toContain('Font Awesome 6 Free');
  expect(iconState.glyph).not.toBe('none');
  expect(await page.evaluate(() => document.fonts.check('900 16px "Font Awesome 6 Free"'))).toBe(true);

  await expect(page.locator('#wide-fit .reader-tool-label')).toBeVisible();
  const wideAfter = await page.locator('#wide-fit').evaluate(button => getComputedStyle(button, '::after').content);
  expect(wideAfter).toBe('none');

  const thumbnailState = await page.locator('.farast-reader-thumb-preview').evaluate(element => ({
    aspectRatio: getComputedStyle(element).aspectRatio,
    objectFit: getComputedStyle(element.querySelector('img')).objectFit,
    canvasWidth: element.querySelector('canvas').width,
    canvasHeight: element.querySelector('canvas').height,
  }));
  expect(thumbnailState.aspectRatio.replace(/\s/g, '')).toBe('3/4');
  expect(thumbnailState.objectFit).toBe('contain');
  expect(thumbnailState.canvasWidth).toBe(64);
  expect(thumbnailState.canvasHeight).toBe(86);

  await page.setViewportSize({ width: 390, height: 844 });
  await expect(page.locator('#wide-fit .reader-tool-label')).toBeVisible();
});
