# Browser-based practical learning environment — architecture proposal

**Status:** Engineering proposal; not a product-owner technology decision.  
**Scope:** A browser-first practical environment integrated into the existing NON/FARAST course, lesson, enrollment, assessment, and learner-history domains.  
**Non-negotiable constraints:** No new paid service or paid runtime dependency; learners must be able to complete compatible practical activities without owning a personal computer; device support is activity-specific rather than identical on every device.

## Current implementation status

After the first course enrollment, creating or changing learner-facing lab activities is blocked until per-enrollment course-version assignment exists; unchanged authoring submissions remain safe. The current implementation supports three immutable activity runtimes on existing course lessons: `web` (HTML/CSS/JavaScript with `index.html`), `sql` (SQLite with `main.sql`), and `python` (Python 3.14 with `main.py`). The shared flat-file workspace accepts up to 20 files, 50 KB per file and 200 KB total, with HTML/CSS/JS/JSON/TXT/SQL/PY/CSV extensions. It includes authoring by store managers and assigned instructors with effective course-scoped permission, immutable runtime/activity versions, a sandboxed web preview, SQL.js and Pyodide Web Workers, active-enrollment/access checks, and immutable submission revisions. It also applies the existing viewport-width compatibility gate for tablet/desktop-required activities, restores bounded per-user/per-activity/version drafts from browser localStorage, tests cross-user/cross-course enrollment isolation, and refuses migration rollback when non-web runtime versions or lab history would be lost.

The viewport gate is a learner-experience compatibility control, not a security boundary or proof of physical device type; clients can alter viewport dimensions or bypass client-side checks. The web preview remains best-effort: resetting the iframe is not a guaranteed kill switch for non-yielding JavaScript. SQL and Python execute in dedicated Workers with a 10-second execution watchdog after runtime initialization; the parent terminates the Worker on timeout or reset. Worker termination is a practical stop control, not a hard memory quota or a hardened hostile-code service. Learners are warned about these limits.

SQL uses sql.js 1.17.0 and an in-memory SQLite database. Flat `.csv` files with a header row are imported as tables named after their filename stem; the database persists only while its Worker remains alive. Python uses Pyodide 314.0.8 (Python 3.14) and its bundled standard library only; workspace files are written to the virtual `/course` directory for file reads and local module imports. Runtime assets are pinned, integrity-checked at build time, served from the application's own origin, and do not require a CDN or paid execution service. Python network access and browser storage APIs are disabled in the Worker; arbitrary package installation is not offered. Output is bounded (32 KB for Python; 200 rows, 10 result sets, 10 columns and 24 KB of cell/header text for SQL). A hard memory limit is not available. Automated grading and a trusted output bridge remain unimplemented; browser output is untrusted. Practical assessment questions can reference a lab activity and hand an immutable submission reference to the existing assessment engine for instructor grading; the assessment engine owns points, pass thresholds, attempt history and certificate eligibility, and it revalidates enrollment/submission ownership and activity version. The dedicated instructor review/return queue is implemented: assigned instructors with the existing course-scoped `courses.assess` permission and authorized store administrators can review submissions, record an immutable accept/request-changes decision, and provide learner-visible feedback. Review does not automatically grade, complete a lesson, or issue a certificate.

## 1. Product contract

The browser lab is not a separate LMS, account system, course catalog, payment system, or enrollment system. A lab belongs to an existing course lesson and uses the learner's existing authenticated account and active course enrollment.

A practical activity must:
- Declare its supported/minimum device profile so a learner without a personal computer can distinguish mobile-suitable work from tasks that need a larger device.
- Open from the existing lesson/learning experience.
- State its supported device/input requirements before the learner starts.
- Run activities that are technically suitable for the current browser/device without requiring local software installation.
- Preserve the learner's working files/draft locally during the session where feasible.
- Let the learner submit a versioned snapshot to the existing learning record.
- Expose submission state and history to the learner.
- Never treat browser-reported test results as authoritative evidence of skill or identity.

## 2. Runtime strategy: capability-based, not one universal IDE

Use a central allowlisted runtime contract. Each activity declares a runtime identifier and required entrypoint; the application maps it to a bundled preview or Worker and never loads arbitrary URLs or packages supplied by a lesson or learner. The current allowlist is intentionally a small fixed contract, not a general plugin registry; adding a runtime requires explicit implementation, security review and tests.

| Activity family | Runtime / implementation | Execution location | Fit and limits |
|---|---|---|---|
| HTML/CSS/JavaScript, DOM and web UI exercises | Sandboxed iframe preview | Browser | Best first vertical slice; works without a remote execution service. No server-side execution. |
| SQL and relational-query exercises | sql.js 1.17.0 (SQLite compiled to WebAssembly) in a Web Worker | Browser | Implemented; in-memory database, CSV-to-table import, bounded result display; not MySQL/PostgreSQL or a shared database. |
| Python fundamentals and data exercises | Pyodide 314.0.8 (Python 3.14) in a module Web Worker | Browser | Implemented with the bundled standard library and local workspace files; no package installation or network access; not a general desktop/server Python environment. |
| OS administration, Windows desktop applications, GPU workloads, raw networking, multi-process services, or resource-heavy workloads | No browser-only promise | Requires separate feasibility decision | Do not pretend that WebAssembly or an iframe can reproduce an arbitrary desktop or server environment. Any remote compute proposal must prove an existing no-additional-cost capacity before it can be adopted. |

The runtime registry should permit additional adapters later without coupling course lessons to a specific vendor or runtime.

## 3. Recommended delivery order

### Phase A — browser-native web exercises
- Deliver HTML, CSS and JavaScript editing with a live preview.
- Execute learner code only in a dedicated iframe with sandbox allow-scripts; do not grant allow-same-origin, top navigation, popups, downloads, or form submission.
- Apply a restrictive Content Security Policy to the preview document. The default policy blocks fetch/XHR/WebSocket and external resource loads; the iframe sandbox blocks top-level navigation, popups and forms. Request navigation blocking where supported, but do not claim complete network isolation for arbitrary hostile code.
- Keep the preview bridge limited to non-sensitive display events such as console output and runtime errors. Never expose application credentials, CSRF tokens, parent DOM access, or privileged application APIs to learner code.
- Enforce input-size and output-size limits; provide a stop/reset action and rebuild the iframe for each run.
- Treat preview output as untrusted display content and render it as text, never as trusted HTML in the parent application.

### Phase B — SQL and Python runtimes (implemented)
- Build-time asset preparation uses pinned npm packages: sql.js 1.17.0 and Pyodide 314.0.8. The build script verifies npm SHA-512 integrity, emits a SHA-256 manifest, preserves MIT/MPL-2.0 license texts, and places assets under `public/vendor/course-lab-runtime`. Learner execution uses same-origin assets only; no runtime CDN or paid service is introduced.
- SQL runs in a dedicated classic Web Worker. CSV files with a header row are imported as in-memory SQLite tables named from the file stem. The database is preserved across runs in that Worker; resetting or terminating it discards the database.
- Python runs in a dedicated module Web Worker. Pyodide's bundled standard library is available; supporting workspace files are refreshed in the virtual `/course` directory before each run, and Python variables persist while the Worker remains alive. External package installation is not enabled.
- Python fetch/network APIs and selected browser storage/communication APIs are disabled after runtime initialization. Output is bounded and rendered as text. A 10-second execution watchdog terminates the Worker; Python cold-start has a separate 60-second loading bound and SQL a 15-second loading bound.
- The browser does not expose a hard memory quota. This is a practice environment for bounded course tasks, not a hostile-code execution service, shared database, or server Python environment.
- Keep submission snapshots, enrollment identity, review state, and certificate eligibility in the existing server-side learning records. For notebook-style Python, JupyterLite remains a future presentation option, not the underlying learning-record system.

### Phase C — advanced environments
- Evaluate each requested activity against browser APIs, device memory/CPU, storage, network requirements, and existing hosting capacity.
- A remote environment is out of scope until an existing free/self-hosted capacity is demonstrated, secured, monitored, and approved. Do not introduce a paid hosted IDE, cloud shell, or per-seat compute service.

## 4. Learning records and trust boundaries

The application server remains the source of truth for identity, enrollment, lesson availability, submission ownership, timestamps, and review state.

A submission record should be associated with:
- The existing course, lesson/lab definition, enrollment, and authenticated learner.
- An immutable version of the activity definition used for the attempt.
- A bounded source-file snapshot and its content hashes.
- Submission time and a lifecycle state. Immutable submission revisions and a separate immutable instructor review record are implemented; review decisions remain instructional feedback and do not award grades or complete lessons.
- Optional client execution metadata, explicitly labeled untrusted.

Do not store secrets, authentication tokens, or arbitrary runtime environment state in a submission. Do not execute submitted code on the Laravel server. Do not mark an assessment or certificate requirement as passed solely because client-side JavaScript reports success. The lab-review action uses the existing canonical instructor assignment and course-scoped `courses.assess` authorization model rather than introducing a parallel teacher role.

The server must validate enrollment, lesson ownership, publication and drip/prerequisite availability on every read and write. Enforce request throttling, payload limits, per-enrollment ownership, and append-only submission history where educational evidence must be preserved.

## 5. Device and accessibility contract

Device compatibility is declared per activity:
- **Mobile suitable:** short code edits, guided simulations, simple HTML/CSS changes, and small SQL/Python tasks where keyboard and memory needs permit.
- **Tablet suitable:** activities that need a larger editing surface or external keyboard; must still have responsive controls and accessible focus order.
- **Laptop/desktop recommended:** multi-file projects, long code, advanced debugging, or large datasets.
- **Unsupported on current device:** explain the reason and preserve the learner's progress; do not silently fail or label the learner unsuccessful.

Use Persian RTL interface text around the code editor, but preserve code direction and language-specific syntax direction. All essential controls need keyboard access, visible focus, screen-reader labels, and responsive layouts.

## 6. Security and operational requirements

- The parent NON/FARAST origin must never share DOM access with learner code.
- Do not use allow-same-origin on the untrusted preview iframe.
- No arbitrary remote scripts, package URLs, or external network access from the preview.
- Avoid eval or new Function in the trusted parent application. Learner code belongs only inside the isolated runtime boundary.
- A browser sandbox is defense-in-depth, not a guarantee against browser vulnerabilities, every hostile script, browser-specific navigation behavior, or device compromise.
- Client-side execution and browser storage are user-controlled and can be cleared or modified. They are useful for practice and draft continuity, not authoritative grading.
- Store only bounded, necessary learner artifacts. Define retention and deletion behavior before enabling large project uploads.
- Log security-relevant submission events using existing audit conventions without logging full source code or sensitive content.
- Measure asset download size, cold-start time, memory use, and mobile performance before enabling a runtime for all learners.
- Runtime assets are generated by the release build script and must be included in the deployed release; the post-deploy health check verifies their versions and hashes. No third-party execution service is activated.

## 7. Integration points in the current repository

The current learning implementation provides:
- StoreCourse, StoreCourseSection, StoreCourseLesson, and StoreCourseEnrollment.
- Server-side lesson availability through StoreCourseProgressService, including prerequisite and drip rules.
- Existing learner lesson routes and views in StoreCourseLearningController and resources/views/store/course-lesson.blade.php.
- Existing assessment attempts and certificate eligibility/verification.
- Canonical instructor assignment and scoped authorization for course/lab authoring and browser-lab submission review.

The lab should extend these existing records and flows. It must not create another learner identity, course enrollment, payment path, progress engine, or certificate engine. The runtime selector is stored on the immutable activity version; existing rows are backfilled to `web`, and runtime changes create a new version rather than rewriting history.

## 8. Acceptance criteria

1. A learner with an active enrollment can open a published lab only when its lesson is available under existing prerequisite/drip rules.
2. A compatible activity can run in the browser without local software installation or a new paid service.
3. A learner without a personal computer can complete the subset explicitly marked mobile/tablet suitable.
4. An incompatible device receives a clear explanation and does not lose saved work.
5. The web preview cannot read the parent application DOM or credentials; Python's Worker blocks network APIs after loading, while the SQL Worker exposes only SQLite statements and no user-controlled JavaScript or network extension. These are defense-in-depth boundaries, not hard memory isolation.
6. Learner code is never executed on the Laravel application server.
7. Submission snapshots are linked to the existing enrollment and learner and can be reopened from learning history.
8. Browser-reported output or tests are never represented as trusted proof of skill.
9. Existing lesson, assessment, course progress, enrollment, and certificate behavior remains compatible.
10. Automated tests cover access control, ownership, size limits, immutable runtime/submission history, SQL CSV import and result caps, Python workspace files/network denial/output caps, and browser runtime loading.

## 9. References checked

- JupyterLite documentation: https://jupyterlite.readthedocs.io/en/stable/ — browser-based JupyterLab distribution; Pyodide kernels can run in Web Workers; static hosting and embedding are supported; not all JupyterLab features are available.
- Pyodide usage documentation: https://pyodide.org/en/stable/usage/index.html — browser integration and Web Worker execution.
- Pyodide WebAssembly constraints: https://pyodide.org/en/stable/usage/wasm-constraints.html — browser network/CORS limits and unavailable or non-functional modules such as sockets, threading and multiprocessing.
- sql.js documentation: https://sql.js.org/ — SQLite compiled to WebAssembly and executed in the browser; its database is in memory unless the application explicitly exports and persists it.

These references establish technical capabilities and limitations; they do not approve a particular technology or remove the requirement to validate performance and licenses in the repository's build pipeline.
