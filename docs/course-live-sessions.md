# Course live sessions and attendance

This phase adds live-session scheduling and a durable manual attendance ledger to the existing course, lesson, and enrollment domain.

## Supported now

- Schedule sessions for a course, optionally linking a session to a curriculum lesson.
- Store start/end timestamps, explicit IANA timezone, optional capacity, HTTPS meeting URL, and HTTPS replay URL.
- Update a session's scheduled/cancelled/completed state.
- Show eligible upcoming sessions and join/replay links in the enrolled learner's existing course dashboard; linked lessons remain subject to publication and drip-access rules.
- Record one attendance state per enrollment and session: present, late, absent, or excused.
- Preserve attendance and session history with restrictive foreign keys; deleting a course lesson/session with history is not silently cascaded.
- Once any attendance record exists, freeze the session's identity, lesson, title, meeting link, capacity, timezone, and scheduled start/end times. Only attaching/updating the replay URL and the one-way `scheduled` → `completed` transition remain available; a completed/cancelled session cannot be retroactively reclassified. The controller serializes edits against attendance writes, and the model enforces the same rule for direct Eloquent updates.
- Audit session creation and updates through the existing audit event service.
- Allow assigned instructors to manage sessions and mark attendance through the instructor workspace when they have the effective `courses.live.manage` permission for the exact course.

## Authorization boundary

- Store managers retain the existing store-management path.
- Instructor-scoped management is integrated with the canonical instructor assignment and authorization model. Assignment to a course is not sufficient when the instructor's role or effective permission is inactive.
- Attendance records remain linked to the canonical enrollment and session records; no separate learner roster or identity is created.

## Explicit boundary

The application stores meeting and replay links; it does not host audio/video, record meetings, create breakout rooms, or automatically observe join/leave events. Attendance is manually marked by an authorized manager or assigned instructor and must not be represented as automatically verified presence. A real conferencing/recording capability requires a separately evaluated no-cost hosting and capacity design; no paid provider or service has been selected or approved.

## Integration

The implementation reuses the existing course, lesson, enrollment, canonical instructor assignment, admin/store authorization, and audit event domains. It does not create a parallel user, payment, enrollment, conferencing, or notification system.
