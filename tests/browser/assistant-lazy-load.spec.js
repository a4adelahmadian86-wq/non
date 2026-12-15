const { test, expect } = require('@playwright/test');

test('global voice assistant assets load only after the user opens the assistant', async ({ page }) => {
  const assistantRequests = [];
  page.on('request', request => {
    const pathname = new URL(request.url()).pathname;
    if (pathname === '/js/farast-assistant.js' || pathname === '/css/farast-assistant.css') {
      assistantRequests.push(pathname);
    }
  });

  await page.goto('/');
  const lazyLauncher = page.locator('#farast-assistant-lazy-launcher');
  await expect(lazyLauncher).toBeVisible();
  expect(assistantRequests).toEqual([]);

  await lazyLauncher.click();
  await expect(page.locator('#farast-global-assistant')).toBeAttached();
  await expect(page.locator('#farast-assistant-panel')).toBeVisible();

  expect(assistantRequests).toContain('/js/farast-assistant.js');
  expect(assistantRequests).toContain('/css/farast-assistant.css');
  await expect(page.locator('#farast-assistant-launcher')).toBeVisible();
});
