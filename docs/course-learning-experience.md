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

## Prerequisite-based release

- A lesson may require completion of another lesson in the same course.
- The prerequisite must be published and completed in the learner's enrollment before the dependent lesson becomes available.
- Prerequisites are enforced by the shared server-side lesson availability service, so direct lesson, assessment, and annotation routes cannot bypass them.
- Admins configure prerequisites in the course product editor's prerequisite manager.
- Self-dependencies and dependency cycles are rejected.

## Preservation when removing curriculum content

- A lesson or section with enrollments, progress, learner notes/bookmarks, assessments, dependent lessons, or attached resources is unpublished/archived rather than hard-deleted.
- Empty curriculum records without dependent history or resources may still be deleted.
- This prevents course editing from cascading away learner history or silently releasing dependent lessons.
