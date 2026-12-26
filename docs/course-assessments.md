# Course assessments

This module extends the existing course catalog and enrollment model. It does not create a separate learning identity, payment, or enrollment system.

## Current implementation

- Assessments belong to an existing `store_courses` record and can optionally reference a lesson.
- Managers and assigned instructors with the required course-scoped permission can create assessments and objective single-choice, multiple-choice, or written-response questions from the course workspace.
- Assessments remain drafts until an authorized manager or assigned instructor explicitly publishes them.
- Learners can access published assessments only while they have an active enrollment for the same course and any linked lesson is available under the shared prerequisite/drip rules.
- Attempt creation is serialized under database locks and enforces the configured attempt limit.
- Objective answers are scored server-side; written answers enter a manual-review queue. Correct-answer data is hidden from normal question serialization.
- Practical project questions can reference one active browser-lab activity in the same course (and, when the assessment is lesson-bound, the same lesson). A learner must submit that activity through the existing lab submission flow before handing in the assessment; the attempt stores only the immutable submission reference, enrollment, activity and activity-version identifiers, not a second copy of the source files.
- Practical submissions enter the same assessment manual-review queue as written answers. Assigned instructors or authorized store managers inspect the original bounded file snapshot and grade it using the assessment question's existing point allocation. The existing score, pass-threshold, attempt-history and certificate-eligibility pipeline remains authoritative; browser output is never auto-trusted.
- Learners must complete and submit all linked practical activities before starting a timed assessment. The pre-start screen identifies each required lab and links directly to its lesson; the assessment timer does not run while the learner is completing the lab.
- The assessment service validates submission ownership, enrollment, activity identity, and immutable activity version on submission and again during grading. Cross-learner or stale-version submissions are rejected.
- Publishing a practical assessment re-locks and verifies every referenced lab activity, requiring it to remain active, versioned, and in the same lesson when the assessment is lesson-bound. This prevents publishing a question set that already points to an unusable lab.
- Submitted attempts preserve their answers, score and pass result as history. Attempts awaiting manual review allow exactly one controlled transition to a final graded state.
- Once any learner attempt exists, the assessment's question set is frozen even if the assessment is later unpublished. Question creation, edits, deletion, or reassignment are rejected so manual grading and certificate snapshots cannot silently change against a different question set. Material changes require creating a new assessment.
- Time-limited attempts that are submitted after expiry are finalized as failed rather than left permanently active.
- Assessment routes reuse the existing authentication, product, course, enrollment, and canonical authorization records.
- Manual written-answer review is available to store managers and to assigned instructors through the instructor workspace. Instructor access is scoped to the exact assigned course and the relevant active permission; it does not grant global store management.

## Current scope boundary

The current assessment slice supports server-side auto-grading for single-choice and multiple-choice questions plus manually graded written answers. It does not currently provide question banks, randomized question selection, proctoring, appeals, or a general rubric/portfolio assessment engine. Attendance and certificate eligibility are handled by their connected learning domains; they are not separate assessment engines.

## Routes

- Admin assessment setup: `/admin/store/{product}/course/assessments`
- Admin written-answer review: `/admin/store/{product}/course/assessments/review`
- Assigned instructor assessment setup/review: `/instructor/courses/{product}/course/assessments`
- Assigned instructor written-answer review: `/instructor/courses/{product}/course/assessments/review`
- Learner: `/my-courses/{product}/assessments/{assessment}`

## Data

- `store_course_assessments`
- `store_course_assessment_questions`
- `store_course_assessment_attempts`

Assessment attempts are bound to the existing `store_course_enrollments` and users. They do not create or alter payments or entitlements.
