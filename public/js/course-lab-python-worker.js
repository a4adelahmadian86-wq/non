import { loadPyodide } from '/vendor/course-lab-runtime/pyodide/pyodide.mjs';

const runtimeBase = new URL('/vendor/course-lab-runtime/pyodide/', self.location.origin).href;
const nativeFetch = self.fetch.bind(self);
const MAX_OUTPUT_CHARACTERS = 32000;
let pyodidePromise = null;
let outputState = { text: '', truncated: false };

self.fetch = (input, init = {}) => {
  const rawUrl = typeof input === 'string' ? input : input.url;
  const url = new URL(rawUrl, self.location.href);
  if (url.origin === self.location.origin && url.href.startsWith(runtimeBase)) {
    return nativeFetch(input, { ...init, credentials: 'omit' });
  }
  return Promise.reject(new TypeError('Network access is disabled in this practice environment.'));
};

const appendOutput = chunk => {
  const text = String(chunk);
  const remaining = Math.max(0, MAX_OUTPUT_CHARACTERS - outputState.text.length);
  if (remaining > 0) outputState.text += text.slice(0, remaining);
  if (text.length > remaining) outputState.truncated = true;
};

const loadRuntime = () => {
  if (!pyodidePromise) {
    pyodidePromise = loadPyodide({ indexURL: runtimeBase });
  }
  return pyodidePromise;
};

const disableNetworkAndBrowserStorage = () => {
  const deny = () => Promise.reject(new TypeError('Network access is disabled in this practice environment.'));
  self.fetch = deny;
  self.XMLHttpRequest = undefined;
  self.WebSocket = undefined;
  self.EventSource = undefined;
  self.Worker = undefined;
  self.SharedWorker = undefined;
  self.BroadcastChannel = undefined;
  self.indexedDB = undefined;
  self.caches = undefined;
};

self.onmessage = async event => {
  const data = event.data || {};
  if (data.type !== 'run') return;

  const id = data.id;
  self.postMessage({ type: 'loading', id });

  try {
    const pyodide = await loadRuntime();
    outputState = { text: '', truncated: false };
    pyodide.setStdout({ batched: appendOutput });
    pyodide.setStderr({ batched: appendOutput });
    disableNetworkAndBrowserStorage();

    self.postMessage({ type: 'ready', id });
    const result = await pyodide.runPythonAsync(String(data.code || ''));
    if (result !== undefined && result !== null) {
      try {
        const rendered = String(result);
        if (rendered && rendered !== 'None') appendOutput(rendered + '\n');
      } finally {
        if (typeof result.destroy === 'function') result.destroy();
      }
    }

    self.postMessage({
      type: 'result',
      id,
      output: outputState.text,
      truncated: outputState.truncated,
    });
  } catch (error) {
    self.postMessage({
      type: 'error',
      id,
      error: String(error && error.message ? error.message : error),
      output: outputState.text,
      truncated: outputState.truncated,
    });
  }
};
