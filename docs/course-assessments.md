# Course assessments

This module extends the existing course catalog and enrollment model. It does not create a separate learning identity, payment, or enrollment system.

## Current implementation

- Assessments belong to an existing `store_courses` record and can optionally reference a lesson.
- Managers create assessments and objective single-choice, multiple-choice, or written-response questions from the course product editor.
- Assessments remain drafts until a manager explicitly publishes them.
- Learners can access published assessments only while they have an active enrollment for the same course.
- Attempt creation is serialized under database locks and enforces the configured attempt limit.
- Objective answers are scored server-side; written answers enter a manual-review queue. Correct-answer data is hidden from normal question serialization.
- Submitted attempts preserve their answers, score, and pass result as immutable history. Attempts awaiting manual review allow exactly one controlled transition to a final graded state.
- Time-limited attempts that are submitted after expiry are finalized as failed rather than left permanently active.
- Assessment routes are loaded as an extension route file and reuse the existing authentication, product, course, and enrollment records.

## Current scope boundary

The current assessment slice supports auto-graded single-choice and multiple-choice questions plus manually graded written answers. Manual review is currently exposed through the existing protected store-admin area; instructor-specific delegated review permissions are not yet wired. Attendance scoring, live-class attendance records, certificate issuance, question banks, randomization, and proctoring remain follow-up work and must not be represented as completed.

## Routes

- Admin assessment setup: `/admin/store/{product}/course/assessments`
- Admin written-answer review: `/admin/store/{product}/course/assessments/review`
- Learner: `/my-courses/{product}/assessments/{assessment}`

The admin link is also available from the existing store product editor for course products.

## Data

- `store_course_assessments`
- `store_course_assessment_questions`
- `store_course_assessment_attempts`

Assessment attempts are bound to the existing `store_course_enrollments` and users. They do not create or alter payments or entitlements.
