const { test, expect } = require('@playwright/test');

test.describe('Course lab browser execution runtimes', () => {
  test('SQLite worker executes SQL and preserves its in-memory database between runs', async ({ page }) => {
    await page.goto('/');

    const result = await page.evaluate(async () => {
      const worker = new Worker('/js/course-lab-sql-worker.js');
      const run = (id, code) => new Promise((resolve, reject) => {
        const onMessage = event => {
          const message = event.data || {};
          if (message.id !== id) return;
          if (message.type === 'result') {
            worker.removeEventListener('message', onMessage);
            resolve(message);
          } else if (message.type === 'error') {
            worker.removeEventListener('message', onMessage);
            reject(new Error(message.error || 'SQLite worker failed'));
          }
        };
        worker.addEventListener('message', onMessage);
        worker.postMessage({ type: 'run', id, code });
      });

      try {
        const first = await run(1, "CREATE TABLE learners (name TEXT); INSERT INTO learners VALUES ('Ada'); SELECT name FROM learners;");
        const second = await run(2, 'SELECT name FROM learners;');
        return { first: first.results, second: second.results };
      } finally {
        worker.terminate();
      }
    });

    expect(result.first).toHaveLength(1);
    expect(result.first[0].columns).toEqual(['name']);
    expect(result.first[0].values).toEqual([['Ada']]);
    expect(result.second[0].values).toEqual([['Ada']]);
  });

  test('Python worker runs standard-library code, preserves state, and blocks network access', async ({ page }) => {
    test.setTimeout(120000);
    await page.goto('/');

    const result = await page.evaluate(async () => {
      const worker = new Worker('/js/course-lab-python-worker.js', { type: 'module' });
      const run = (id, code) => new Promise((resolve, reject) => {
        const onMessage = event => {
          const message = event.data || {};
          if (message.id !== id) return;
          if (message.type === 'result') {
            worker.removeEventListener('message', onMessage);
            resolve(message);
          } else if (message.type === 'error') {
            worker.removeEventListener('message', onMessage);
            reject(new Error(message.error || 'Python worker failed'));
          }
        };
        worker.addEventListener('message', onMessage);
        worker.postMessage({ type: 'run', id, code });
      });

      try {
        const first = await run(1, 'answer = 40\nprint(2 + 1)');
        const second = await run(2, 'print(answer + 2)');
        let networkError = '';
        try {
          await run(3, 'import js\nawait js.fetch("https://example.com")');
        } catch (error) {
          networkError = error.message || String(error);
        }
        return { first: first.output, second: second.output, networkError };
      } finally {
        worker.terminate();
      }
    });

    expect(result.first).toContain('3');
    expect(result.second).toContain('42');
    expect(result.networkError).toContain('Network access is disabled');
  });
});
