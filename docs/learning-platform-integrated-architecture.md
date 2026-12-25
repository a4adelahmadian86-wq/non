# NON/FARAST Learning Platform — Integrated Product and Domain Architecture

**Status:** Architecture baseline proposal derived from the approved learning requirements. It is not a new product-owner decision about vendor/runtime selection.  
**Purpose:** Prevent the learning system from degenerating into disconnected screens, CRUD pages, or parallel subsystems.  
**Boundary:** One integrated learning capability inside NON/FARAST, reusing existing identity, responsibilities, store, orders, wallet, pricing, discounts, notifications, support, audit, and file/storage foundations.

## 1. Definition of a real learning platform

The platform is complete only when real user journeys work end to end across role boundaries and connected domains. A page is merely a user interface to a domain operation; it is not the operation itself.

The platform must provide:
- One coherent learning workspace for learners, instructors, department managers, and authorized administrators.
- One canonical course and curriculum model shared by authoring, review, publication, delivery, assessment, reporting, and certificates.
- One canonical enrollment/access decision derived from existing order/payment/refund rules and course access policy.
- One durable learning record connecting lesson activity, attendance, assessments, practical submissions, feedback, and certification.
- One permission model based on existing NON/FARAST account and responsibility foundations; no shadow instructor/learner/admin role system.
- One operational workflow with state transitions, auditability, retries, failure handling, and reporting—not disconnected forms.
- Consistent desktop, tablet, and mobile experiences with activity-specific capability requirements.

## 2. Architectural shape

Use a **modular monolith within the existing NON application** unless repository evidence demonstrates a justified need for a separately deployed service. The goal is strong domain boundaries and contracts, not microservices by default.

### Presentation/workspaces
- Learner workspace: discover/enroll, continue learning, complete activities, communicate, review progress, access certificates.
- Instructor workspace: manage assigned courses, author curriculum, submit for review, manage learners, run sessions, review assessments/submissions, respond to questions, inspect course analytics.
- Department/organization workspace: manage cohorts, assign learning paths, monitor progress, export scoped reports, coordinate contracts and payment through existing commercial capabilities.
- Platform operations workspace: review/publish courses, manage policies, investigate abuse/support issues, audit sensitive operations, monitor system health.

These are role-specific workspaces over shared domain operations, not separate products or duplicate data stores.

### Domain modules and ownership

| Domain module | Owns | Must reuse / must not duplicate |
|---|---|---|
| Course catalog and curriculum | Course metadata, sections, lessons, content versions, publication lifecycle | Existing store product/catalog identity; no second product catalog |
| Course governance | Ownership, instructor assignment, review, approval, publication, change history | Canonical account/responsibility authorization; no parallel teacher roles |
| Enrollment and access | Enrollment lifecycle, access grants, expiry, drip/prerequisite decisions | Existing orders, payments, refunds, discounts and access policies; no second checkout |
| Learning experience | Lesson delivery, resume state, progress, notes, bookmarks, learner activity history | Existing user identity and course enrollment |
| Practical lab | Activity definitions, runtime adapters, workspace snapshots, submissions | Existing lesson, enrollment, assessment and file/storage domains; no separate LMS |
| Assessment | Assessment versions, attempts, answers, grading, feedback, rubric and appeal/review lifecycle | Existing learning records and canonical instructor permissions |
| Live learning | Sessions, attendance, recording/replay references, interaction metadata | Existing course, enrollment, notification and storage foundations; media hosting remains a separately validated capability |
| Learner communication | Course Q&A, instructor responses, cohort discussions, moderation | Existing messenger/notifications/support where fit; no parallel inbox or notification engine |
| Certification | Eligibility policies, certificate issuance, immutable snapshots, verification and revocation | Existing progress, assessment, attendance and course enrollment |
| Organization learning | Organizations/cohorts, group enrollment, learning paths, scoped reporting | Existing accounts, departments, responsibilities, orders and commercial rules |
| Learning commerce | Course offers, instructor revenue rules, refunds and settlement references | Existing central pricing/order/wallet/discount/campaign/affiliate/gift-credit engines |
| Analytics and operations | Operational and learning indicators, audit trail, failure queues, reconciliation | Existing audit/logging/reporting foundations where available |

Each module should expose application services and explicit domain contracts. Controllers and views must not contain authoritative business rules.

## 3. Canonical end-to-end workflows

### A. Course creation to publication
1. An authorized site manager or approved instructor creates a draft course linked to the existing store product.
2. The course owner assigns responsible instructors using canonical responsibility/permission data.
3. The author builds a versioned curriculum containing lessons, assets, assessments, practical activities, and live sessions.
4. Validation checks required metadata, asset safety, prerequisite graph integrity, access policy, assessment policy, and commercial configuration.
5. The assigned instructor submits a ready draft through the instructor workspace; the submission is recorded in the existing publication workflow and queued for the existing supervisor review job. Submission never grants publication authority.
6. The existing supervisor reviews the submitted product/course snapshot; changed inputs make the result stale and require a fresh review.
7. An authorized manager approves, rejects with actionable feedback, or requests changes. Automated review alone never grants publication authority to an instructor.
8. Only the approved version is published; publication is auditable and the learner catalog exposes that version.
9. Material edits after approval create a reviewable revision; they must not silently mutate the historical learning definition used by existing attempts.

**Current implementation boundary:** enrollment-bound, immutable course-version snapshots are not yet implemented. Until that capability exists, the application now applies a conservative safeguard: course settings, curriculum/lesson/resource mutations, assessment creation/publication, and learner-affecting access/certificate policies are blocked after the first enrollment; edits made before enrollment invalidate publication and require a fresh review. This is a protection against silent historical mutation, not a claim that existing enrollments already read from independent course-version snapshots.

### B. Discovery, purchase, enrollment and access
1. A learner discovers a course in the existing store/catalog.
2. The existing pricing engine calculates the offer and the existing checkout/payment/wallet flow completes the commercial transaction.
3. A verified payment/order event or valid free-enrollment operation triggers the enrollment workflow idempotently.
4. Enrollment records its source, policy snapshot, start/end conditions, and current lifecycle state.
5. Access decisions are evaluated server-side for every protected lesson/activity using enrollment status, validity, publication, drip schedule, prerequisites, and any suspension/refund state.
6. Refund, chargeback, cancellation, expiry, or administrative suspension updates access through explicit domain events and reconciliation; an old browser tab cannot preserve revoked access.

### C. Learning and progress
1. The learner opens an enrolled course and receives the canonical course outline and current access state.
2. The platform resumes the last valid learning position and displays activities available now, upcoming, blocked, or completed.
3. Lesson interactions, attendance, assessment attempts, practical submissions, and instructor-reviewed work create durable learning records.
4. Progress is computed from activity-specific completion policies, not merely page views.
5. Repeated requests and retries are idempotent where they represent the same operation; history is retained where attempts or evidence must be immutable.
6. Learner dashboard, instructor roster, and reports read from the same authoritative records.

### D. Assessment and practical work
1. An instructor authors a versioned assessment/activity and defines instructions, allowed attempts, time limits, rubric, and evaluation mode.
2. A learner can start only when enrollment and lesson availability rules permit.
3. An attempt/submission is bound to the authenticated learner, enrollment, activity version, and server-generated lifecycle state.
4. Objective questions can be auto-graded by trusted server-side rules. Essays/projects/practical work can enter a scoped instructor review queue.
5. Instructor feedback, grading, revisions, appeals (if configured), and finalization are recorded with actor, timestamp, and audit history.
6. Client-side execution output may assist practice but is never authoritative evidence by itself.
7. Certificate eligibility consumes finalized trusted outcomes only.

### E. Live learning
1. Instructor schedules a session linked to a course and optionally to a lesson.
2. Enrolled learners see the correct session and permitted joining information.
3. Attendance is recorded through authorized and auditable actions; automated attendance must not be claimed until a real supported media/join integration exists.
4. Session completion, attendance, recording availability, and replay access update the same learning record.
5. Notifications use the existing notification infrastructure and respect user preferences.

### F. Certificate lifecycle
1. Eligibility is calculated from the approved course policy and authoritative progress, assessment, and attendance records.
2. The platform creates one idempotent certificate request/issuance record per eligible enrollment under the policy.
3. Where instructor approval is required, the request remains pending until an authorized assigned instructor acts.
4. Issued certificates preserve immutable identity/course/achievement snapshots and a unique public verification identifier.
5. Revocation is a controlled, auditable state transition; public verification immediately reflects current validity.

### G. Organization learning
1. An authorized organization manager creates or manages an organization cohort within their scope.
2. The organization receives an approved course/learning-path allocation and enrolls learners individually or in groups.
3. Each learner retains an individual enrollment and learning record; organization membership grants no unrelated personal data access.
4. Scoped dashboards aggregate progress, attendance, completion, assessment and certificate outcomes.
5. Contracts, invoices, discounts, payments and refunds remain tied to existing commercial engines and auditable references.

## 4. Shared invariants and integration contracts

These are cross-domain rules; each must be enforced in application services and persistence constraints where applicable.

1. One user identity across NON/FARAST. No duplicate educational accounts.
2. One canonical authorization/responsibility model. A display label or instructor name is not proof of permission.
3. One course product/catalog identity. Educational course metadata extends the existing product rather than creating a parallel catalog.
4. Purchase, payment, enrollment, and access grant are distinct states with explicit transitions.
5. Every protected operation rechecks authorization and access on the server.
6. Every learner-owned record is scoped to the authenticated user and the correct enrollment/course.
7. Every important transition records actor, source, timestamp, and relevant before/after state in the existing audit convention.
8. Critical operations are transactional and idempotent: enrollment creation, payment-to-enrollment handoff, attempt submission, grading finalization, certificate issuance, refunds and access revocation.
9. Course/assessment/activity versions used by a learner remain addressable for historical evidence.
10. No deletion of learning history merely because a course, lesson, instructor, or user is archived; preserve snapshots and apply explicit retention policy.
11. Notifications are emitted from committed domain events and delivered through the existing notification infrastructure.
12. Cross-module reporting must not reconstruct business truth from loosely related UI fields or browser state.
13. No new paid service, hosted IDE, video platform, or external runtime is introduced without explicit approval.
14. Where a capability cannot be delivered under the absolute cost constraint, record the limitation and a feasible alternative; do not silently weaken the requirement.
15. Any authenticated site member may ask a question about a course, including a published lesson, without purchasing or enrolling in that course; questions remain subject to the existing moderation and notification workflow.
16. A course rating/review may be created or edited only while the author has a valid, active enrollment in that same course. Enforce this on the server using the canonical library entitlement and enrollment lifecycle; do not alter review eligibility for non-course digital products without a separate product decision.

## 5. Runtime and infrastructure strategy

Start with a modular monolith and the current application's infrastructure. Add a separate worker or process only when an existing free/self-hostable capacity and operational ownership are demonstrated.

- Synchronous application operations: authorization, access checks, course lifecycle, enrollment, assessment state transitions, and certificate eligibility.
- Existing queue/background processing: asset inspection, media/document processing, notification delivery, and report generation where supported by the current infrastructure.
- Browser-local execution: appropriate for web-native, SQL and selected Python practice; isolated from the parent application.
- Live media: scheduling and attendance records do not constitute a real conferencing/recording service. A real media capability requires a validated no-cost hosting and capacity design.
- Storage: reuse existing private storage and managed-file lifecycle; no uncontrolled public uploads or duplicate file store.
- Observability: reuse current logs, audit, metrics and health checks; define operational alerts for queue failures, processing backlogs, enrollment reconciliation, and media/runtime failures.

## 6. Reliability, security and scale

- Enforce authorization at route and domain-service levels; UI visibility is not access control.
- Use database constraints and transactions for uniqueness, ownership, state transitions and concurrency-sensitive flows.
- Protect file uploads with the existing security scanning/storage lifecycle.
- Apply rate limits, payload limits, timeouts, quotas, and abuse controls to submissions and learner communications.
- Treat learner-supplied code, files, URLs, test results, and browser storage as untrusted.
- Prevent cross-tenant access in organization workspaces and scoped instructor access across courses.
- Use bounded pagination and aggregate queries for large rosters and reporting.
- Make background jobs retry-safe and observable; provide reconciliation for missed/duplicated events.
- Preserve historical evidence and provide safe archive/retention workflows.
- Test authorization, concurrency, retries, rollback, migrations, data compatibility, and cross-domain state consistency.

## 7. Delivery strategy: vertical slices, not page-by-page development

A vertical slice is complete only when the data model, domain rules, authorization, UI, events, audit, tests, and operational behavior work together.

### Slice 1 — governed course lifecycle
Draft → curriculum authoring → validation → review → approval → publication → catalog visibility.

### Slice 2 — commercial enrollment and access
Catalog → central pricing/checkout → payment or free enrollment → enrollment → access policy → refund/expiry/suspension reconciliation.

### Slice 3 — full learner journey
Course dashboard → lesson delivery → resume/progress → notes/bookmarks → activity history.

### Slice 4 — assessment and practical work
Activity authoring → learner attempt/submission → auto/manual grading → feedback → trusted progress.

### Slice 5 — live learning
Scheduling → learner availability/join information → attendance → replay/recording reference → progress and notifications. Actual audio/video must be validated separately.

### Slice 6 — certification
Eligibility → optional instructor approval → issuance → public verification → controlled revocation.

### Slice 7 — instructor and department operations
Scoped instructor workspace → learner management → review queues → course analytics → department/organization reporting.

### Slice 8 — organizational learning and scale
Cohorts → group enrollment → learning paths → scoped reporting → commercial reconciliation.

Do not declare a slice complete because its screens exist. Its acceptance test must execute the full journey with at least the relevant learner, instructor, reviewer/manager and system actors.

## 8. Required evidence before implementation changes

For each capability already in the repository, classify its state as:
- Implemented and covered by tests.
- Implemented but incompletely tested.
- Present but operational status unknown.
- Missing.
- Conflicting/duplicated.
- Deprecated candidate (only after consumer, data, and rollback review).

Before modifying or replacing an existing flow, inspect routes, controllers, models, migrations, policies, jobs, events/listeners, views, tests, and actual consumers. Keep known concurrent work intact. Never infer that a merged PR means the feature is operational in production.

## 9. Definition of done for the learning platform

The platform is not complete until:
- The end-to-end journeys in section 3 are executable.
- All roles can complete their permitted work and are blocked from unauthorized work.
- Course, enrollment, access, learning progress, assessment, attendance, certificates and organization reports agree on the same authoritative records.
- Existing NON commerce and identity infrastructure is reused without duplicate engines.
- Critical workflows are safe under retries, concurrent requests, partial failure, and refund/access changes.
- Historical learner evidence survives content changes and archival.
- The system has meaningful automated feature, authorization, integration, concurrency and regression tests.
- Device support and practical runtime capabilities are honestly declared.
- No unapproved paid infrastructure is required.
- The deployed behavior, not merely the code or UI, satisfies the approved acceptance criteria.

## 10. Explicit non-goals

- A separate LMS product or second user/account system.
- A collection of independent CRUD pages presented as a complete platform.
- A second checkout, wallet, pricing, discount, notification, messaging, or support engine.
- A claim that a meeting URL and attendance table provide real conferencing.
- A claim that browser-based WebAssembly can replace arbitrary desktop operating systems or server environments.
- Trusting client-side scores, browser storage, or learner-supplied test results as authoritative evidence.
- Introducing paid SaaS or external infrastructure without the user's approval.
