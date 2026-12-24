let runtimePort = null;
const postWorkerMessage = message => {
  if (runtimePort) runtimePort.postMessage(message);
};
const runtimeBase = new URL('../vendor/course-lab-runtime/pyodide/', self.location.href).href;
const nativeFetch = self.fetch.bind(self);
const MAX_OUTPUT_CHARACTERS = 32000;
const MAX_FILES = 20;
const MAX_FILE_BYTES = 50000;
const MAX_TOTAL_BYTES = 200000;
let pyodidePromise = null;
let runtimeLoading = true;
let outputState = { text: '', truncated: false };

self.fetch = (input, init = {}) => {
  const rawUrl = typeof input === 'string'
    ? input
    : (input instanceof URL ? input.href : input?.url);
  if (typeof rawUrl !== 'string' || rawUrl === '') {
    return Promise.reject(new TypeError('Only runtime asset URLs are allowed during Python startup.'));
  }
  const url = new URL(rawUrl, self.location.href);
  if (runtimeLoading && url.origin === self.location.origin && url.href.startsWith(runtimeBase)) {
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
    // Install the restricted fetch wrapper before importing Pyodide so its
    // internal loader captures the same-origin-only fetch implementation.
    pyodidePromise = import('../vendor/course-lab-runtime/pyodide/pyodide.mjs')
      .then(({ loadPyodide }) => loadPyodide({ indexURL: runtimeBase }));
  }
  return pyodidePromise;
};

const disableNetworkAndBrowserStorage = () => {
  runtimeLoading = false;
  self.fetch = () => Promise.reject(new TypeError('Network access is disabled in this practice environment.'));
  for (const name of ['XMLHttpRequest', 'WebSocket', 'WebSocketStream', 'EventSource', 'WebTransport', 'RTCPeerConnection', 'Worker', 'SharedWorker', 'BroadcastChannel', 'importScripts', 'indexedDB', 'caches']) {
    try {
      Object.defineProperty(self, name, { value: undefined, configurable: false, writable: false });
    } catch (error) {
      try { self[name] = undefined; } catch (ignored) { /* A non-configurable browser global cannot be shadowed. */ }
    }
  }
};

const removePath = (filesystem, path) => {
  const stat = filesystem.lstat(path);
  if (filesystem.isDir(stat.mode)) {
    for (const child of filesystem.readdir(path)) {
      if (child === '.' || child === '..') continue;
      removePath(filesystem, path + '/' + child);
    }
    filesystem.rmdir(path);
  } else {
    filesystem.unlink(path);
  }
};

const prepareWorkingDirectory = async (pyodide, files) => {
  const entries = Object.entries(files && typeof files === 'object' && !Array.isArray(files) ? files : {});
  if (entries.length > MAX_FILES) throw new Error('A practice workspace may contain at most 20 files.');

  let totalBytes = 0;
  for (const [name, contents] of entries) {
    if (!/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\.(html|css|js|json|txt|sql|py|csv)$/i.test(name) || typeof contents !== 'string') {
      throw new Error('The workspace contains an invalid filename or file value.');
    }
    const bytes = new TextEncoder().encode(contents).length;
    if (bytes > MAX_FILE_BYTES) throw new Error('A workspace file exceeds 50 KB.');
    totalBytes += bytes;
    if (totalBytes > MAX_TOTAL_BYTES) throw new Error('The workspace exceeds 200 KB in total.');
  }

  const filesystem = pyodide.FS;
  const directory = '/course';
  try { filesystem.mkdir(directory); } catch (error) { /* The directory already exists. */ }
  for (const child of filesystem.readdir(directory)) {
    if (child === '.' || child === '..') continue;
    removePath(filesystem, directory + '/' + child);
  }
  for (const [name, contents] of entries) {
    filesystem.writeFile(directory + '/' + name, contents);
  }

  const moduleNames = entries
    .map(([name]) => name)
    .filter(name => name.toLowerCase().endsWith('.py'))
    .map(name => name.slice(0, -3))
    .filter(name => /^[A-Za-z_][A-Za-z0-9_]*$/.test(name));
  const prelude = "import importlib, os, sys\n"
    + "os.chdir('/course')\n"
    + "if '/course' not in sys.path: sys.path.insert(0, '/course')\n"
    + "importlib.invalidate_caches()\n"
    + "for _course_lab_module in " + JSON.stringify(moduleNames) + ":\n"
    + "    sys.modules.pop(_course_lab_module, None)\n";
  const preludeResult = await pyodide.runPythonAsync(prelude);
  if (preludeResult && typeof preludeResult.destroy === 'function') preludeResult.destroy();
};

const handleRun = async event => {
  const data = event.data || {};
  if (data.type !== 'run') return;

  const id = data.id;
  const token = typeof data.token === 'string' && /^[a-f0-9]{32}$/.test(data.token) ? data.token : null;
  if (!token) return;
  const respond = message => postWorkerMessage({ ...message, id, token });
  respond({ type: 'loading' });

  try {
    const pyodide = await loadRuntime();
    outputState = { text: '', truncated: false };
    pyodide.setStdout({ batched: appendOutput });
    pyodide.setStderr({ batched: appendOutput });
    disableNetworkAndBrowserStorage();
    await prepareWorkingDirectory(pyodide, data.files || {});

    respond({ type: 'ready' });
    const result = await pyodide.runPythonAsync(String(data.code || ''));
    if (result !== undefined && result !== null) {
      try {
        const rendered = String(result);
        if (rendered && rendered !== 'None') appendOutput(rendered + '\n');
      } finally {
        if (typeof result.destroy === 'function') result.destroy();
      }
    }

    respond({
      type: 'result',
      output: outputState.text,
      truncated: outputState.truncated,
    });
  } catch (error) {
    const errorText = String(error && error.message ? error.message : error);
    const remaining = Math.max(0, MAX_OUTPUT_CHARACTERS - outputState.text.length);
    if (errorText.length > remaining) outputState.truncated = true;
    respond({
      type: 'error',
      error: errorText.slice(0, remaining),
      output: outputState.text,
      truncated: outputState.truncated,
    });
  }
};

self.addEventListener('message', event => {
  if (!event.isTrusted || runtimePort) return;
  const data = event.data || {};
  if (data.type !== 'course-lab-init' || !event.ports || !event.ports[0]) return;
  runtimePort = event.ports[0];
  runtimePort.addEventListener('message', handleRun);
  runtimePort.start();
});
