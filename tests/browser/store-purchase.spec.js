const { test, expect: baseExpect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs/promises');
const path = require('node:path');

const expect = baseExpect.configure({ timeout: 15000 });

async function checkLayout(page) {
  expect(await page.locator('html').getAttribute('dir')).toBe('rtl');
  await page.evaluate(() => document.fonts.ready);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(overflow, 'Horizontal overflow at ' + page.url()).toBeLessThanOrEqual(1);
}

for (const width of [360, 1280]) {
  test('guest cart to signed wallet download at ' + width + 'px', async ({ page, baseURL }) => {
    test.skip(!['localhost', '127.0.0.1'].includes(new URL(baseURL).hostname), 'Uses a local SQLite fixture.');
    test.setTimeout(240000);
    const buyer = JSON.parse(execFileSync('php', [path.join(__dirname, 'fixtures/store-purchase.php')], {
      cwd: path.join(__dirname, '../..'), encoding: 'utf8',
    }));
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({ width, height: 840 });
    await page.goto('/store/product/' + buyer.slug);
    await checkLayout(page);
    await page.locator('.add-to-cart').click();
    await expect(page.locator('#farastCartCount')).toHaveText('1');
    await page.locator('#farastCartButton').click();
    const drawer = page.locator('#farastCartDrawer');
    await expect(drawer).toHaveAttribute('aria-hidden', 'false');
    await expect(drawer.locator('.farast-cart-item a')).toHaveText('راهنمای مطالعه <نمونه> و تمرین');
    await page.keyboard.press('Escape');
    await expect(page.locator('#farastCartButton')).toBeFocused();
    await page.locator('#farastCartButton').click();
    await page.locator('#farastCartCheckout').click();
    await expect(page).toHaveURL(/\/cart$/);
    await checkLayout(page);

    const checkout = page.locator('.store-checkout-form');
    await checkout.getByRole('checkbox').check();
    await page.locator('[data-cart-action="plus"]').click();
    await expect(page.locator('.store-qty b')).toHaveText('2');
    await expect(checkout.getByRole('checkbox')).not.toBeChecked();
    await page.locator('.store-coupon input[name=code]').fill(buyer.code);
    await page.locator('.store-coupon button').click();
    await expect(page.locator('[data-cart-tax]')).toContainText('900 تومان');
    await expect(page.locator('[data-cart-total]')).toContainText('9,900 تومان');
    await checkout.getByRole('checkbox').check();
    await checkout.getByRole('button').click();

    await expect(page).toHaveURL(/\/login(?:\?|$)/);
    await page.locator('input[name="mobile"]').fill(buyer.mobile);
    await page.getByRole('button', { name: /ادامه با شماره موبایل/ }).click();
    await page.locator('input[name="password"]').fill(buyer.password);
    await page.getByRole('button', { name: 'ورود به حساب' }).click();
    await expect(page).toHaveURL(/\/cart$/);
    await expect(page.locator('.store-qty b')).toHaveText('2');
    await expect(page.locator('[data-cart-total]')).toContainText('9,900 تومان');
    await checkout.getByRole('checkbox').check();
    await checkout.getByRole('button').click();
    await expect(page).toHaveURL(/\/checkout\/\d+$/);
    await checkLayout(page);

    const wallet = page.locator('form[action$="/wallet"]');
    await expect(wallet.getByRole('button')).toContainText('9,900 تومان');
    await wallet.getByRole('checkbox').check();
    await wallet.getByRole('button').click();
    await expect(page).toHaveURL(/\/store$/);
    await page.locator('.store-page a[href$="/library"]').first().click();
    await expect(page).toHaveURL(/\/library$/);
    await checkLayout(page);
    const [download] = await Promise.all([
      page.waitForEvent('download', { timeout: 30000 }),
      page.locator('[data-library-download]').click(),
    ]);
    expect(download.suggestedFilename()).toBe('راهنمای مطالعه.txt');
    expect(await fs.readFile(await download.path(), 'utf8')).toBe(buyer.contents);
    expect(errors).toEqual([]);
  });
}
