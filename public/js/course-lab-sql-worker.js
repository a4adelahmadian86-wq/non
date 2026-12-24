'use strict';

let runtimePort = null;
let postWorkerMessage = null;

importScripts(new URL('../vendor/course-lab-runtime/sqljs/sql-wasm.js', self.location.href).href);

const MAX_DISPLAY_ROWS = 200;
const MAX_RESULT_SETS = 10;
const MAX_RESULT_COLUMNS = 10;
const MAX_OUTPUT_CHARACTERS = 24000;
const sqlRuntimeReady = initSqlJs({
  locateFile: filename => new URL('../vendor/course-lab-runtime/sqljs/' + filename, self.location.href).href,
});
let database = null;
const loadedCsvFiles = new Map();

let outputCharactersRemaining = MAX_OUTPUT_CHARACTERS;
let outputTruncated = false;

const safeText = value => {
  const text = String(value === null ? 'NULL' : value);
  const visible = text.slice(0, outputCharactersRemaining);
  outputCharactersRemaining -= visible.length;
  if (visible.length < text.length) outputTruncated = true;
  return visible;
};

const safeCell = value => {
  if (value instanceof Uint8Array) return safeText('[BLOB ' + value.byteLength + ' bytes]');
  if (typeof value === 'number' && Number.isFinite(value)) {
    const rendered = String(value);
    const visible = safeText(rendered);
    return visible.length === rendered.length ? value : visible;
  }
  return safeText(value);
};

const quoteIdentifier = value => '"' + String(value).replace(/"/g, '""') + '"';

const parseCsv = input => {
  const text = String(input).replace(/^\uFEFF/, '');
  const rows = [];
  let row = [];
  let field = '';
  let quoted = false;

  for (let index = 0; index < text.length; index += 1) {
    const character = text[index];
    if (quoted) {
      if (character === '"' && text[index + 1] === '"') {
        field += '"';
        index += 1;
      } else if (character === '"') {
        quoted = false;
      } else {
        field += character;
      }
    } else if (character === '"' && field.length === 0) {
      quoted = true;
    } else if (character === ',') {
      row.push(field);
      field = '';
    } else if (character === '\n' || character === '\r') {
      if (character === '\r' && text[index + 1] === '\n') index += 1;
      row.push(field);
      field = '';
      if (row.some(value => value !== '')) rows.push(row);
      row = [];
    } else {
      field += character;
    }
  }

  if (field.length > 0 || row.length > 0) {
    row.push(field);
    if (row.some(value => value !== '')) rows.push(row);
  }
  return rows;
};

const uniqueHeaders = headers => {
  const used = new Set();
  return headers.map((header, index) => {
    const base = String(header).trim() || 'column_' + (index + 1);
    let candidate = base;
    let suffix = 2;
    while (used.has(candidate.toLowerCase())) {
      candidate = base + '_' + suffix;
      suffix += 1;
    }
    used.add(candidate.toLowerCase());
    return candidate;
  });
};

const tableExists = (db, tableName) => {
  const statement = db.prepare('SELECT 1 FROM sqlite_master WHERE type = ? AND name = ?');
  try {
    statement.bind(['table', tableName]);
    return statement.step();
  } finally {
    statement.free();
  }
};

const inferColumnAffinity = (rows, index) => {
  const values = rows
    .map(row => String(row[index] ?? '').trim())
    .filter(value => value !== '');
  if (values.length === 0) return 'TEXT';

  const numericPattern = /^-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?$/;
  const allNumeric = values.every(value => {
    if (!numericPattern.test(value)) return false;
    const parsed = Number(value);
    if (!Number.isFinite(parsed)) return false;
    return /[.eE]/.test(value) || Number.isSafeInteger(parsed);
  });

  return allNumeric ? 'NUMERIC' : 'TEXT';
};

const importCsvFile = (db, filename, contents, replaceOwnedTable) => {
  const tableName = filename.replace(/\.csv$/i, '');
  const rows = parseCsv(contents);
  if (rows.length === 0 || rows[0].length === 0) {
    throw new Error('CSV file ' + filename + ' must contain a header row.');
  }

  const headers = uniqueHeaders(rows[0]);
  const table = quoteIdentifier(tableName);
  if (!replaceOwnedTable && tableExists(db, tableName)) {
    throw new Error('CSV file ' + filename + ' conflicts with an existing SQL table. Rename the CSV file or the table.');
  }
  const columns = headers.map((header, index) => quoteIdentifier(header) + ' ' + inferColumnAffinity(rows.slice(1), index)).join(', ');
  const placeholders = headers.map(() => '?').join(', ');
  let statement = null;

  db.run('SAVEPOINT farast_csv_import');
  try {
    if (replaceOwnedTable) db.run('DROP TABLE IF EXISTS ' + table);
    db.run('CREATE TABLE ' + table + ' (' + columns + ')');
    statement = db.prepare('INSERT INTO ' + table + ' VALUES (' + placeholders + ')');
    for (const sourceRow of rows.slice(1)) {
      const row = headers.map((_, index) => sourceRow[index] ?? '');
      statement.run(row);
    }
    statement.free();
    statement = null;
    db.run('RELEASE SAVEPOINT farast_csv_import');
  } catch (error) {
    if (statement) statement.free();
    db.run('ROLLBACK TO SAVEPOINT farast_csv_import');
    db.run('RELEASE SAVEPOINT farast_csv_import');
    throw error;
  }

  loadedCsvFiles.set(filename, contents);
};

const syncCsvFiles = (db, files) => {
  const csvEntries = Object.entries(files).filter(([name, value]) => /\.csv$/i.test(name) && typeof value === 'string');
  const currentNames = new Set(csvEntries.map(([name]) => name));

  for (const [name] of loadedCsvFiles) {
    if (!currentNames.has(name)) {
      db.run('DROP TABLE IF EXISTS ' + quoteIdentifier(name.replace(/\.csv$/i, '')));
      loadedCsvFiles.delete(name);
    }
  }

  for (const [name, contents] of csvEntries) {
    const tableName = name.replace(/\.csv$/i, '');
    const isOwnedCsvTable = loadedCsvFiles.has(name);
    if (isOwnedCsvTable && loadedCsvFiles.get(name) === contents && tableExists(db, tableName)) continue;
    importCsvFile(db, name, contents, isOwnedCsvTable);
  }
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
    const SQL = await sqlRuntimeReady;
    if (!database) database = new SQL.Database();

    respond({ type: 'ready' });
    const files = data.files && typeof data.files === 'object' && !Array.isArray(data.files) ? data.files : {};
    syncCsvFiles(database, files);

    const resultSets = database.exec(String(data.code || ''));
    outputCharactersRemaining = MAX_OUTPUT_CHARACTERS;
    outputTruncated = false;
    const results = [];
    let rowsRemaining = MAX_DISPLAY_ROWS;
    for (const result of resultSets.slice(0, MAX_RESULT_SETS)) {
      const rows = result.values.slice(0, rowsRemaining);
      rowsRemaining -= rows.length;
      results.push({
        columns: result.columns.slice(0, MAX_RESULT_COLUMNS).map(safeText),
        values: rows.map(row => row.slice(0, MAX_RESULT_COLUMNS).map(safeCell)),
        truncated: rows.length < result.values.length || result.columns.length > MAX_RESULT_COLUMNS || outputTruncated,
      });
      if (rowsRemaining <= 0) break;
    }
    if ((resultSets.length > results.length || outputTruncated) && results.length > 0) results[results.length - 1].truncated = true;

    respond({ type: 'result', results });
  } catch (error) {
    respond({
      type: 'error',
      error: String(error && error.message ? error.message : error),
    });
  }
};

self.addEventListener('message', event => {
  if (!event.isTrusted || runtimePort) return;
  const data = event.data || {};
  if (data.type !== 'course-lab-init' || !event.ports || !event.ports[0]) return;
  runtimePort = event.ports[0];
  postWorkerMessage = runtimePort.postMessage.bind(runtimePort);
  runtimePort.addEventListener('message', handleRun);
  runtimePort.start();
});
