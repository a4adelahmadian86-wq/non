# Browser Lab — Phase A (HTML/CSS/JavaScript)

## Scope
This slice adds a browser-native practice activity to an existing published course lesson. It reuses the canonical course, lesson, enrollment, learner identity, access window, lesson-release policy, and audit event service. It does not create a separate LMS, account, grading engine, runtime service, or paid dependency.

## Authoring and versioning
- A store administrator configures one activity per lesson from the existing course editor.
- Every content, device-compatibility, or activation change creates an immutable activity version.
- The author declares the minimum device profile (any compatible browser, tablet-or-larger, desktop recommended, or desktop required); the learner sees it before starting.
- Existing versions and learner submissions are retained; lessons with activities are archived rather than physically deleted.
- Instructor-scoped authoring remains gated until the canonical instructor responsibility and authorization lifecycle is merged and integrated. No parallel instructor role is introduced.

## Learner execution
- The learner edits HTML/CSS/JavaScript in the existing lesson experience.
- Preview executes locally in a sandboxed iframe with allow-scripts only; it does not receive allow-same-origin, top navigation, forms, popups, downloads, or parent DOM access.
- The generated document applies a restrictive CSP that blocks fetch/XHR/WebSocket and external resource loads, and requests navigation blocking where supported. The iframe sandbox blocks top-level navigation, popups, forms, and parent-origin access. Inline HTML/CSS/JS and data/blob images are allowed for the practice task.
- Browser sandboxing is defense in depth, not a proof against every hostile script or every browser-specific navigation behavior. A synchronous infinite loop or resource-exhausting script may freeze the browser renderer; the reset control is best-effort and is not a hard execution timeout. Only approved course-author content should be published; do not treat this runtime as a hostile-code execution service or a high-stakes exam authority.
- Learner drafts are stored in browser localStorage under a key scoped to the authenticated user, activity, and activity version. A successful server-side submission clears that exact draft; private browsing, browser-data deletion, or storage restrictions may still remove/prevent local drafts. Sensitive credentials must never be entered into the editor.
- This is appropriate for browser-compatible front-end activities, not arbitrary desktop software, operating systems, GPU workloads, raw networking, or multi-process environments.
- No submitted code is executed on the Laravel server.

## Submission record
- Each save creates a new immutable revision linked to the activity version, enrollment, and authenticated learner.
- Client-side output and code are untrusted learner submissions, not proof of identity or high-stakes assessment.
- Assessment, grading, and certificates continue to use their existing server-side workflows; this phase does not infer a grade from browser output.

## Cost and operations
- Runtime is the learner's own browser; there is no new runtime service or paid infrastructure.
- Large or advanced environments require a separate feasibility decision and a verified no-cost capacity plan.
