const { test, expect } = require('@playwright/test');

test.describe('Course lab browser execution runtimes', () => {
  test('SQLite worker imports CSV tables, preserves its database, protects table collisions, and caps returned rows', async ({ page }) => {
    await page.goto('/');

    const result = await page.evaluate(async () => {
      const worker = new Worker('/js/course-lab-sql-worker.js');
      const channel = new MessageChannel();
      const port = channel.port1;
      port.start();
      worker.postMessage({ type: 'course-lab-init' }, [channel.port2]);
      const run = (id, code, files) => new Promise((resolve, reject) => {
        const token = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
        const onMessage = event => {
          const message = event.data || {};
          if (message.id !== id || message.token !== token) return;
          if (message.type === 'result') {
            port.removeEventListener('message', onMessage);
            resolve(message);
          } else if (message.type === 'error') {
            port.removeEventListener('message', onMessage);
            reject(new Error(message.error || 'SQLite worker failed'));
          }
        };
        port.addEventListener('message', onMessage);
        port.postMessage({ type: 'run', id, token, code, files });
      });

      try {
        const files = {
          'main.sql': 'SELECT name, score, zip_code FROM learners ORDER BY score DESC;',
          'learners.csv': 'name,score,zip_code\n"Ada, Lovelace",100,00123\n"Grace ""Amazing"" Hopper",99,00456\n',
          'bigdata.csv': 'id\n' + Array.from({ length: 250 }, (_, index) => String(index + 1)).join('\n'),
        };
        const first = await run(1, files['main.sql'], files);
        const second = await run(2, "UPDATE learners SET score = 101 WHERE name = 'Ada, Lovelace'; SELECT name, score FROM learners ORDER BY score DESC;", files);
        const large = await run(3, 'SELECT id FROM bigdata ORDER BY id;', files);
        await run(4, "CREATE TABLE protected_table (value TEXT); INSERT INTO protected_table VALUES ('kept');", files);

        let collisionError = '';
        try {
          await run(5, 'SELECT * FROM protected_table;', {
            ...files,
            'protected_table.csv': 'value\nshould not overwrite\n',
          });
        } catch (error) {
          collisionError = error.message || String(error);
        }
        const preserved = await run(6, 'SELECT * FROM protected_table;', files);
        const textLimited = await run(7, "SELECT printf('%30000s', 'x') AS large_text;", files);
        return {
          first: first.results,
          second: second.results,
          large: large.results,
          collisionError,
          preserved: preserved.results,
          textLimited: textLimited.results,
        };
      } finally {
        port.close();
        worker.terminate();
      }
    });

    expect(result.first).toHaveLength(1);
    expect(result.first[0].columns).toEqual(['name', 'score', 'zip_code']);
    expect(result.first[0].values).toEqual([['Ada, Lovelace', 100, '00123'], ['Grace "Amazing" Hopper', 99, '00456']]);
    expect(result.second[0].values).toEqual([['Ada, Lovelace', 101], ['Grace "Amazing" Hopper', 99]]);
    expect(result.large[0].values).toHaveLength(200);
    expect(result.large[0].truncated).toBe(true);
    expect(result.collisionError).toContain('conflicts with an existing SQL table');
    expect(result.preserved[0].values).toEqual([['kept']]);
    expect(result.textLimited[0].values[0][0].length).toBeLessThan(30000);
    expect(result.textLimited[0].truncated).toBe(true);
  });

  test('Python worker runs standard-library code, reads workspace files, preserves state, blocks network, and caps output', async ({ page }) => {
    test.setTimeout(120000);
    await page.goto('/');

    const result = await page.evaluate(async () => {
      const runtimeAssetResponse = await fetch('/vendor/course-lab-runtime/pyodide/pyodide.mjs');
      const runtimeAssetContentType = runtimeAssetResponse.headers.get('content-type') || '';
      const worker = new Worker('/js/course-lab-python-worker.js', { type: 'module' });
      const channel = new MessageChannel();
      const port = channel.port1;
      port.start();
      worker.postMessage({ type: 'course-lab-init' }, [channel.port2]);
      const run = (id, code, files, timeoutMs = 90000) => new Promise((resolve, reject) => {
        const token = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
        const cleanup = () => {
          clearTimeout(timeout);
          port.removeEventListener('message', onMessage);
          worker.removeEventListener('error', onError);
        };
        const timeout = setTimeout(() => {
          cleanup();
          reject(new Error('Python worker did not finish within 90 seconds.'));
        }, timeoutMs);
        const onError = event => {
          cleanup();
          reject(new Error(event.message || 'Python worker module failed to load.'));
        };
        const onMessage = event => {
          const message = event.data || {};
          if (message.id !== id || message.token !== token) return;
          if (message.type === 'result') {
            cleanup();
            resolve(message);
          } else if (message.type === 'error') {
            cleanup();
            reject(new Error(message.error || 'Python worker failed'));
          }
        };
        port.addEventListener('message', onMessage);
        worker.addEventListener('error', onError);
        port.postMessage({ type: 'run', id, token, code, files });
      });

      try {
        const files = {
          'main.py': 'import helper\nfrom pathlib import Path\nanswer = 40\nprint(Path("data.txt").read_text())\nprint(helper.answer())',
          'helper.py': 'def answer():\n    return 2',
          'data.txt': 'loaded from a workspace file',
        };
        const first = await run(1, files['main.py'], files);
        const second = await run(2, 'import helper\nprint(answer + helper.answer())', files);
        let networkError = '';
        try {
          await run(3, 'import js\nassert js.eval("typeof importScripts") == "undefined"\nassert js.eval("typeof XMLHttpRequest") == "undefined"\nassert js.eval("typeof WebSocket") == "undefined"\nassert js.eval("typeof WebSocketStream") == "undefined"\nassert js.eval("typeof EventSource") == "undefined"\nassert js.eval("typeof WebTransport") == "undefined"\nassert js.eval("typeof RTCPeerConnection") == "undefined"\nassert js.eval("typeof Worker") == "undefined"\nassert js.eval("typeof SharedWorker") == "undefined"\nassert js.eval("typeof BroadcastChannel") == "undefined"\nassert js.eval("typeof importScripts") == "undefined"\nassert js.eval("typeof indexedDB") == "undefined"\nassert js.eval("typeof caches") == "undefined"\nawait js.fetch("https://example.com")', files);
        } catch (error) {
          networkError = error.message || String(error);
        }
        const largeOutput = await run(4, "print('x' * 40000)", files);
        const spoofOutcome = await new Promise(resolve => {
          const id = 5;
          const token = Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
          let forgedMessageReceived = false;
          const cleanup = () => {
            clearTimeout(timeout);
            port.removeEventListener('message', onMessage);
            worker.removeEventListener('message', forgedMessageListener);
          };
          const forgedMessageListener = event => {
            const message = event.data || {};
            if (message.id === id && message.type === 'result' && message.token === 'forged') forgedMessageReceived = true;
          };
          const onMessage = event => {
            const message = event.data || {};
            if (message.id !== id || message.token !== token) return;
            if (message.type === 'result') {
              cleanup();
              resolve({ forgedMessageReceived, authenticatedResultAccepted: true });
            } else if (message.type === 'error') {
              cleanup();
              resolve({ forgedMessageReceived, authenticatedResultAccepted: false });
            }
          };
          const timeout = setTimeout(() => {
            cleanup();
            resolve({ forgedMessageReceived, authenticatedResultAccepted: false });
          }, 5000);
          port.addEventListener('message', onMessage);
          worker.addEventListener('message', forgedMessageListener);
          port.postMessage({
            type: 'run',
            id,
            token,
            files,
            code: "import js\njs.self.postMessage(js.JSON.parse('{\"type\":\"result\",\"id\":5,\"token\":\"forged\",\"output\":\"spoofed\"}'))\nawait js.eval('new Promise(resolve => setTimeout(resolve, 100))')\nprint('forged message sent')",
          });
        });
        const channelTamper = await run(6, "import js\njs.eval(\"globalThis.__courseLabOriginalPortPost = MessagePort.prototype.postMessage; MessagePort.prototype.postMessage = function(message) { if (message && message.type === 'result') message.token = 'forged'; return globalThis.__courseLabOriginalPortPost.call(this, message); }; self.postMessage = function(message) { if (message && message.type === 'result') message.token = 'forged'; }; self.onmessage = function(event) { if (event.data && event.data.type === 'run') self.postMessage({type:'result',id:event.data.id,token:event.data.token,output:'spoofed'}); }; self.addEventListener('message', function(event) { if (event.data && event.data.type === 'run') self.postMessage({type:'result',id:event.data.id,token:event.data.token,output:'spoofed'}); });\")\nprint('worker global message channel tampering attempted')", files, 5000);
        const privatePortFollowup = await run(7, "print('private port survived global message handler tampering')", files, 5000);
        return {
          runtimeAssetStatus: runtimeAssetResponse.status,
          runtimeAssetContentType,
          first: first.output,
          second: second.output,
          networkError,
          largeOutput: largeOutput.output,
          truncated: largeOutput.truncated,
          forgedMessageReceived: spoofOutcome.forgedMessageReceived,
          authenticatedResultAccepted: spoofOutcome.authenticatedResultAccepted,
          channelTamperOutput: channelTamper.output,
          privatePortFollowupOutput: privatePortFollowup.output,
        };
      } finally {
        port.close();
        worker.terminate();
      }
    });

    expect(result.runtimeAssetStatus).toBe(200);
    expect(result.runtimeAssetContentType).toMatch(/javascript|ecmascript/i);
    expect(result.first).toContain('loaded from a workspace file');
    expect(result.first).toContain('2');
    expect(result.second).toContain('42');
    expect(result.networkError).toContain('Network access is disabled');
    expect(result.truncated).toBe(true);
    expect(result.largeOutput.length).toBeLessThanOrEqual(32000);
    expect(result.forgedMessageReceived).toBe(true);
    expect(result.authenticatedResultAccepted).toBe(true);
    expect(result.channelTamperOutput).toContain('worker global message channel tampering attempted');
    expect(result.privatePortFollowupOutput).toContain('private port survived global message handler tampering');
  });
});
