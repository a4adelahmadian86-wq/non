# Browser Lab — Phase A (HTML/CSS/JavaScript)

> This document records the original web-preview slice. The current SQL/Python runtime extension is documented in [Phase B](course-browser-lab-phase-b.md).

## Scope
This slice adds a browser-native practice activity to an existing published course lesson. It reuses the canonical course, lesson, enrollment, learner identity, access window, lesson-release policy, instructor assignment, and audit event service. It does not create a separate LMS, account, grading engine, runtime service, or paid dependency.

## Authoring and versioning
- A user with the existing store-management authority or an assigned instructor with the required course-scoped permission configures one activity per lesson from the existing course workspace.
- Instructor access is enforced by the canonical active role/permission and assignment to the exact course; no parallel instructor role is introduced.
- Before the first course enrollment, every content, device-compatibility, or activation change creates an immutable activity version. After the first enrollment, changed activity definitions and first-time activity creation are blocked until per-enrollment course-version assignment exists; unchanged saves remain compatible.
- The author declares the minimum device profile (any compatible browser, tablet-or-larger, desktop recommended, or desktop required); the learner sees it before starting.
- Existing versions and learner submissions are retained; lessons with activities are archived rather than physically deleted.

## Learner execution
- The learner edits a bounded multi-file HTML/CSS/JavaScript project in the existing lesson experience. Up to 20 flat files are accepted, each up to 50 KB and 200 KB total; supported text extensions are HTML, CSS, JS, JSON and TXT. `index.html` is the required, case-sensitive entrypoint. Nested paths and duplicate names (case-insensitive) are rejected.
- The JSON request envelope allows up to 1.25 MB to account for escaping overhead; server-side per-file and aggregate byte limits remain authoritative, and learner draft restoration uses the same envelope bound.
- Preview executes locally in a sandboxed iframe with allow-scripts only; it does not receive allow-same-origin, top navigation, forms, popups, downloads, or parent DOM access.
- The generated document applies a restrictive CSP that blocks fetch/XHR/WebSocket and external resource loads, and requests navigation blocking where supported. The iframe sandbox blocks top-level navigation, popups, forms, and parent-origin access. Inline HTML/CSS/JS and data/blob images are allowed for the practice task.
- Browser sandboxing is defense in depth, not a proof against every hostile script or every browser-specific navigation behavior. A synchronous infinite loop or resource-exhausting script may freeze the browser renderer; the reset control is best-effort and is not a hard execution timeout. Only approved course-author content should be published; do not treat this runtime as a hostile-code execution service or a high-stakes exam authority.
- Learner drafts are stored in browser localStorage under a key scoped to the authenticated user, activity, and activity version. A successful server-side submission clears that exact draft; private browsing, browser-data deletion, or storage restrictions may still remove/prevent local drafts. Sensitive credentials must never be entered into the editor.
- This is appropriate for browser-compatible front-end activities, not arbitrary desktop software, operating systems, GPU workloads, raw networking, or multi-process environments.
- No submitted code is executed on the Laravel server.

## Submission record and current boundary
- Each save creates a new immutable revision linked to the activity version, enrollment, and authenticated learner.
- Client-side output and code are untrusted learner submissions, not proof of identity or high-stakes assessment.
- The Phase A submission is a durable learner snapshot containing the complete bounded file set. The instructor-review slice adds a course-scoped queue, immutable review records, accept/request-changes decisions, and learner-visible feedback. Trusted output bridges and automated grading remain unimplemented. SQL/Python browser runtimes are implemented in the follow-up Phase B slice; see [course-browser-lab-phase-b.md](course-browser-lab-phase-b.md).
- Assessment, grading, and certificates continue to use their existing server-side workflows; neither submission nor review automatically awards a grade, completes a lesson, or issues a certificate.

## Instructor review workflow
- Assigned instructors with the existing course-scoped `courses.assess` permission, and authorized store administrators, can open the course's pending browser-lab review queue.
- Each submission can receive one immutable review record: `accepted` or `changes_requested`. Requesting changes requires non-empty feedback.
- The review record stores reviewer identity and review time separately; the learner's original submission snapshot is never edited. A later learner resubmission creates another submission revision and enters the queue independently.
- The learner sees the review decision and feedback beside the corresponding submission in the lesson history.
- Review decisions are instructional feedback only. They do not alter assessment attempts, lesson completion, certificate eligibility, or course progress.

## Cost and operations
- Runtime is the learner's own browser; there is no new runtime service or paid infrastructure.
- Large or advanced environments require a separate feasibility decision and a verified no-cost capacity plan.
