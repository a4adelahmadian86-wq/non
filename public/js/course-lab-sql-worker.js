'use strict';

importScripts('/vendor/course-lab-runtime/sqljs/sql-wasm.js');

const MAX_DISPLAY_ROWS = 200;
const sqlRuntimeReady = initSqlJs({
  locateFile: filename => new URL('/vendor/course-lab-runtime/sqljs/' + filename, self.location.origin).href,
});
let database = null;

const safeCell = value => {
  if (value instanceof Uint8Array) return '[BLOB ' + value.byteLength + ' bytes]';
  if (typeof value === 'bigint') return value.toString();
  return value;
};

self.onmessage = async event => {
  const data = event.data || {};
  if (data.type !== 'run') return;

  const id = data.id;
  self.postMessage({ type: 'loading', id });

  try {
    const SQL = await sqlRuntimeReady;
    if (!database) database = new SQL.Database();

    self.postMessage({ type: 'ready', id });
    const resultSets = database.exec(String(data.code || ''));
    const results = resultSets.map(result => ({
      columns: result.columns,
      values: result.values.slice(0, MAX_DISPLAY_ROWS).map(row => row.map(safeCell)),
      truncated: result.values.length > MAX_DISPLAY_ROWS,
    }));

    self.postMessage({ type: 'result', id, results });
  } catch (error) {
    self.postMessage({
      type: 'error',
      id,
      error: String(error && error.message ? error.message : error),
    });
  }
};
