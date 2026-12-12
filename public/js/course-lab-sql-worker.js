let SQL = null;
let database = null;
let initialized = false;

async function initialize(setupSql) {
    if (!SQL) {
        self.postMessage({ type: 'loading', message: 'در حال بارگذاری موتور SQLite...' });
        importScripts('https://cdnjs.cloudflare.com/ajax/libs/sql.js/1.10.3/sql-wasm.js');
        SQL = await initSqlJs({
            locateFile: (file) => 'https://cdnjs.cloudflare.com/ajax/libs/sql.js/1.10.3/' + file
        });
    }
    if (!database) {
        database = new SQL.Database();
        if (setupSql) database.run(String(setupSql));
        initialized = true;
    }
}

self.onmessage = async (event) => {
    const data = event.data || {};
    if (data.type !== 'run') return;
    try {
        await initialize(data.setupSql || '');
        self.postMessage({ type: 'loading', message: 'در حال اجرای SQL...' });
        const results = database.exec(String(data.code || ''));
        self.postMessage({ type: 'result', output: JSON.stringify(results, null, 2) });
    } catch (error) {
        self.postMessage({ type: 'error', message: String(error && error.message ? error.message : error) });
    }
};
