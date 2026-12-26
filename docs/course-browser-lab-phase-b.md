# Browser Lab — Phase B (SQLite and Python)

## Status and scope

This phase extends the original HTML/CSS/JavaScript browser lab with two local execution runtimes. It remains part of the existing NON/FARAST course and lesson system: it does not create another LMS, identity, enrollment, payment, progress, assessment, or certificate system.

The activity runtime is versioned with the immutable activity definition. Existing records default to `web`; changing a runtime creates a new activity version and does not rewrite previous versions or learner submissions. After the first course enrollment, creating or changing learner-facing activity definitions is blocked until per-enrollment course-version assignment exists; unchanged saves remain compatible.

Supported runtime identifiers and entrypoints:

| Runtime | Engine | Required entrypoint | Execution boundary |
|---|---|---|---|
| `web` | HTML/CSS/JavaScript preview | `index.html` | Sandboxed iframe |
| `sql` | sql.js 1.17.0 / SQLite | `main.sql` | Dedicated classic Web Worker |
| `python` | Pyodide 314.0.8 / Python 3.14 | `main.py` | Dedicated module Web Worker |

## Shared workspace contract

- Up to 20 flat files.
- Each file is limited to 50 KB; all files together are limited to 200 KB.
- Allowed extensions: HTML, CSS, JS, JSON, TXT, SQL, PY and CSV.
- Filenames are case-insensitively unique and cannot contain path separators or directory traversal.
- The active runtime's entrypoint is case-sensitive and mandatory.
- The JSON request envelope is capped at 1.25 MB to account for JSON escaping; the server-side byte limits remain authoritative.
- Learner drafts remain scoped to user, activity, activity version and runtime. Existing pre-Phase-B web drafts are still recognized.
- The server stores the complete source-file snapshot and the active entrypoint in the legacy source column for backward compatibility. Submissions remain immutable and are checked against the activity version under the existing enrollment and authorization rules.

## SQL runtime

- SQL executes in sql.js 1.17.0, a SQLite WebAssembly build, inside a dedicated Worker.
- The database is in memory and persists between runs only while that Worker remains alive. Reset, timeout, page close or Worker termination discards the database.
- A flat CSV file with a header row is imported as a table named after the filename without its `.csv` suffix. For example, `learners.csv` becomes table `learners`. CSV headers become column names; duplicate/blank headers are normalized to unique names. Integer and decimal fields with unambiguous numeric syntax are imported as SQLite numeric values; values with leading zeroes (for example postal codes) remain text.
- CSV files are synchronized between runs: an unchanged file does not overwrite learner edits to its table; changed or removed files cause their owned tables to be rebuilt or removed. A new CSV file that would collide with a learner-created table is rejected rather than dropping that table.
- Result display is bounded to 200 rows total, 10 result sets, 10 columns and 24 KB of cell/header text. BLOB values are represented by a short byte-count label.
- SQLite is intended for SQL fundamentals and small local datasets. It is not MySQL, PostgreSQL, a remote database, a shared database, or evidence of production database performance.
- The execution watchdog is 10 seconds after the Worker reports ready; SQL runtime loading has a separate 15-second bound.

## Python runtime

- Python executes through Pyodide 314.0.8 (Python 3.14) in a dedicated module Worker.
- The bundled Python standard library is available. Arbitrary package installation and package-index access are not offered.
- Supporting workspace files are written to the virtual `/course` directory before each run. Python can read them with normal file APIs and import flat local `.py` modules.
- The virtual workspace files are refreshed from the submitted file map on every run. Python variables and imported standard-library state persist while the Worker remains alive; local modules are invalidated/reloaded between runs.
- The Worker blocks fetch/network access after loading its own same-origin runtime assets and disables selected browser storage/communication APIs. No application credentials or parent-page DOM are exposed.
- Standard output and standard error are capped at 32 KB combined and are rendered as text. Oversized output is truncated.
- The execution watchdog is 10 seconds after the Worker reports ready. Initial runtime loading has a separate 60-second bound. Reset, timeout or page close terminates the Worker and discards interpreter state.
- This is not a general desktop/server Python environment. It does not promise native sockets, arbitrary packages, multiprocessing, GPU access, or a hard memory quota.

## Runtime asset build and deployment

The runtime is self-hosted; the learner browser does not load executable runtime code or package indexes from a third-party CDN.

1. The release Build Runner must have Node.js 22 and npm.
2. Run `bash scripts/prepare-course-lab-runtime-assets.sh`.
3. The script downloads the exact pinned npm package versions, verifies their SHA-512 integrity values, extracts only the required runtime assets, includes the MIT/MPL-2.0 license texts, and emits `VERSION`, `NPM_INTEGRITY` and `SHA256SUMS`.
4. Include the complete generated `public/vendor/course-lab-runtime/` directory in the release artifact. The generated directory is ignored by Git and must be produced for every release.
5. The post-deploy health check verifies the runtime versions, npm integrity manifest, and SHA-256 checksums of the required assets.

No paid runtime service, cloud IDE, hosted database, or external execution API is introduced.

## Security and trust boundary

- SQL and Python code are never executed on the Laravel server.
- SQL statements execute only against the Worker-local SQLite database.
- Python runs in a Worker without DOM access. Fetch/network access is denied after runtime initialization; package installation is not enabled.
- Worker termination provides a practical time-based stop control, but browsers do not provide a portable hard memory quota for this workload. A memory-exhausting program may still affect browser stability before the watchdog fires.
- The web runtime remains a sandboxed iframe preview. A synchronous infinite loop in learner JavaScript is not covered by the SQL/Python Worker kill switch.
- Browser output and client execution are untrusted learner feedback. They are not authoritative proof of skill, identity, assessment success, lesson completion, or certificate eligibility.
- The lab's feedback-only review remains append-only and does not itself award a grade. When a practical assessment question is explicitly linked to a lab activity, the learner submits the existing lab snapshot as an assessment answer and the canonical assessment workflow handles instructor grading, score/pass calculation, attempt history and certificate eligibility. The assessment stores a reference to the immutable lab submission rather than duplicating source files.

## Verification coverage

The implementation and CI cover:
- Runtime-specific entrypoint validation and immutable version changes.
- SQL and Python submission snapshots using the correct entrypoint.
- CSV import, quoted CSV fields, in-memory database persistence and bounded SQL results.
- Python local file reads, local module imports, interpreter state across runs, network denial and bounded output.
- Pinned package integrity, generated asset checksums, and post-deploy runtime asset availability.
- Existing enrollment ownership, lesson availability, submission immutability and instructor-review authorization.
