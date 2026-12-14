const { test, expect } = require('@playwright/test');
test('studio exposes favorites immediately, applies saved styles and supports shortcuts',async({page})=>{
  await page.goto('/');
  await page.setContent('<section class="farast-reader" data-reader-root data-product-id="studio-test"><nav class="farast-reader-toolbar"></nav><section class="farast-annotation-toolbar"><div class="farast-annotation-tools" role="toolbar"><button data-tool="select" aria-pressed="true">Select</button><button data-tool="pen" aria-pressed="false">Pen</button><button data-tool="highlight" aria-pressed="false">Highlight</button><button data-tool="underline" aria-pressed="false">Underline</button><button data-tool="strike" aria-pressed="false">Strike</button><button data-tool="note" aria-pressed="false">Note</button><button data-tool="comment" aria-pressed="false">Comment</button><button data-tool="eraser" aria-pressed="false">Eraser</button><label>Color <input data-color type="color" value="#202020"></label><label>Width <input data-width type="range" value="3"></label></div></section><main id="reader-stage" style="height:300px;overflow:auto"><div style="height:1000px;width:1000px"></div></main></section>');
  await page.addScriptTag({path:require('path').join(__dirname,'../../public/js/farast-reader-studio.js')});
  await expect(page.locator('.farast-reader-studio-dock')).toBeVisible();
  await expect(page.locator('.farast-reader-studio-rail')).toBeVisible();
  await page.locator('[data-rail-tool="pen"]').click();
  await expect(page.locator('[data-tool="pen"]')).toHaveAttribute('aria-pressed','true');
  await expect(page.locator('.farast-studio-favorite')).toHaveCount(15);
  await page.locator('[data-favorite-id="pen-blue"]').click();
  await expect(page.locator('[data-tool="pen"]')).toHaveAttribute('aria-pressed','true');
  await expect(page.locator('[data-color]')).toHaveValue('#2563eb');
  await expect(page.locator('[data-width]')).toHaveValue('2');
  await page.keyboard.press('h');
  await expect(page.locator('[data-tool="highlight"]')).toHaveAttribute('aria-pressed','true');
  await page.locator('[aria-label="جابجایی صفحه"]').click();
  await expect(page.locator('[aria-label="جابجایی صفحه"]')).toHaveAttribute('aria-pressed','true');
  await page.locator('[aria-label="تعویض سریع ابزار"]').click();
  await expect(page.locator('[aria-label="جابجایی صفحه"]')).toHaveAttribute('aria-pressed','false');
  await page.locator('[aria-label="نمایش دوصفحه‌ای"]').click();
  await expect(page.locator('[aria-label="نمایش دوصفحه‌ای"]')).toHaveAttribute('aria-pressed','true');
  await expect(page.locator('[data-reader-root]')).toHaveClass(/farast-reader-two-page/);
  await page.locator('[aria-label="افزودن ابزار به محبوب‌ها"]').click();
  await expect(page.locator('.farast-reader-text-dialog')).toBeVisible();
  await page.locator('.farast-reader-text-dialog input').fill('هایلایت سفارشی');
  await page.locator('.farast-reader-text-dialog button[type="submit"]').click();
  await expect(page.locator('.farast-studio-favorite')).toHaveCount(16);
  await expect.poll(()=>page.evaluate(()=>JSON.parse(localStorage.getItem('farast-reader:studio-favorites:v1:studio-test')||'[]').length)).toBe(16);
  await page.reload();
});

test('quick favorites stay visible outside the collapsed annotation panel and remain accessible on mobile', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto('/');
  await page.setContent(
    '<section class="farast-reader" data-reader-root data-product-id="studio-mobile-test">' +
      '<nav class="farast-reader-toolbar"></nav>' +
      '<details class="farast-reader-advanced-panel farast-reader-annotation-panel">' +
        '<summary>حاشیه‌نویسی و ابزارهای پیشرفته</summary>' +
        '<section class="farast-annotation-toolbar">' +
          '<div class="farast-annotation-tools" role="toolbar">' +
            '<button data-tool="select" aria-pressed="true">Select</button>' +
            '<button data-tool="pen" aria-pressed="false">Pen</button>' +
            '<button data-tool="highlight" aria-pressed="false">Highlight</button>' +
            '<button data-tool="underline" aria-pressed="false">Underline</button>' +
            '<button data-tool="strike" aria-pressed="false">Strike</button>' +
            '<button data-tool="note" aria-pressed="false">Note</button>' +
            '<button data-tool="comment" aria-pressed="false">Comment</button>' +
            '<button data-tool="eraser" aria-pressed="false">Eraser</button>' +
            '<label>Color <input data-color type="color" value="#202020"></label>' +
            '<label>Width <input data-width type="range" value="3"></label>' +
          '</div>' +
        '</section>' +
      '</details>' +
      '<main id="reader-stage" style="height:300px;overflow:auto"></main>' +
    '</section>'
  );
  await page.addScriptTag({ path: require('path').join(__dirname, '../../public/js/farast-reader-studio.js') });

  const panel = page.locator('.farast-reader-annotation-panel');
  const dock = page.locator('.farast-reader-studio-dock');
  await expect(panel).not.toHaveAttribute('open', '');
  await expect(dock).toBeVisible();
  expect(await dock.evaluate(element => Boolean(element.closest('details')))).toBe(false);
  await expect(page.locator('.farast-reader-studio-rail')).toBeHidden();
  await expect(page.locator('.farast-studio-favorite')).toHaveCount(15);

  const favorites = page.locator('.farast-studio-favorite');
  for (let index = 0; index < await favorites.count(); index += 1) {
    const favorite = favorites.nth(index);
    await expect(favorite).toHaveAttribute('aria-label', /.+/);
    await expect(favorite.locator('.farast-studio-name')).toBeHidden();
  }

  const widths = await page.evaluate(() => ({
    document: document.documentElement.scrollWidth,
    body: document.body.scrollWidth,
    viewport: window.innerWidth,
  }));
  expect(widths.document).toBeLessThanOrEqual(widths.viewport);
  expect(widths.body).toBeLessThanOrEqual(widths.viewport);

  await page.locator('[data-favorite-id="pen-blue"]').click();
  await expect(page.locator('[data-tool="pen"]')).toHaveAttribute('aria-pressed', 'true');
  await expect(page.locator('[data-color]')).toHaveValue('#2563eb');
  await expect(page.locator('[data-width]')).toHaveValue('2');
  await expect(panel).not.toHaveAttribute('open', '');
});
