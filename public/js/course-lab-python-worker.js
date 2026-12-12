let pyodidePromise = null;

self.onmessage = async (event) => {
    const data = event.data || {};
    if (data.type !== 'run') return;

    try {
        self.postMessage({ type: 'loading', message: 'در حال بارگذاری موتور Python...' });
        if (!pyodidePromise) {
            importScripts('https://cdn.jsdelivr.net/pyodide/v0.27.7/full/pyodide.js');
            pyodidePromise = loadPyodide({ indexURL: 'https://cdn.jsdelivr.net/pyodide/v0.27.7/full/' });
        }
        const pyodide = await pyodidePromise;
        const stdout = [];
        const stderr = [];
        pyodide.setStdout({ batched: (value) => stdout.push(value) });
        pyodide.setStderr({ batched: (value) => stderr.push(value) });
        self.postMessage({ type: 'loading', message: 'در حال اجرای Python...' });
        const result = await pyodide.runPythonAsync(String(data.code || ''));
        const resultText = result === undefined || result === null ? '' : String(result);
        self.postMessage({
            type: 'result',
            output: [stdout.join(''), stderr.join(''), resultText].filter(Boolean).join('\n')
        });
    } catch (error) {
        self.postMessage({ type: 'error', message: String(error && error.message ? error.message : error) });
    }
};
