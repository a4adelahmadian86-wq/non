'use strict';

importScripts('/vendor/course-lab-runtime/sqljs/sql-wasm.js');

const MAX_DISPLAY_ROWS = 200;
const MAX_RESULT_SETS = 20;
const MAX_RESULT_COLUMNS = 50;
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
    const results = [];
    let rowsRemaining = MAX_DISPLAY_ROWS;
    for (const result of resultSets.slice(0, MAX_RESULT_SETS)) {
      const rows = result.values.slice(0, rowsRemaining);
      rowsRemaining -= rows.length;
      results.push({
        columns: result.columns.slice(0, MAX_RESULT_COLUMNS),
        values: rows.map(row => row.slice(0, MAX_RESULT_COLUMNS).map(safeCell)),
        truncated: rows.length < result.values.length || result.columns.length > MAX_RESULT_COLUMNS,
      });
      if (rowsRemaining <= 0) break;
    }
    if (resultSets.length > results.length && results.length > 0) results[results.length - 1].truncated = true;

    self.postMessage({ type: 'result', id, results });
  } catch (error) {
    self.postMessage({
      type: 'error',
      id,
      error: String(error && error.message ? error.message : error),
    });
  }
};
