# Learner lesson notes and bookmarks

The learner experience reuses the existing course enrollment and lesson records.

## Behavior

- Each learner can save one private note per lesson and enrollment.
- Each lesson can be bookmarked independently for later review.
- Notes and bookmarks are scoped to the learner's active enrollment and are never exposed to other learners.
- Notes are editable; clearing the note and bookmark removes the personal annotation.
- Only lessons belonging to the enrolled course that are published and currently released can be annotated.
- Writes are serialized by locking the enrollment row and backed by a unique enrollment/lesson constraint.

## Data

`store_course_lesson_annotations` stores the enrollment, lesson, note, bookmark flag, and timestamps. It does not duplicate course progress or create a separate learner identity.
