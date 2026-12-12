# Course live sessions and attendance

This phase adds live-session scheduling and a durable manual attendance ledger to the existing course, lesson, and enrollment domain.

## Supported now
- Schedule sessions for a course, optionally linking a session to a curriculum lesson.
- Store start/end timestamps, explicit IANA timezone, optional capacity, meeting URL, and replay URL.
- Update a session's scheduled/cancelled/completed state.
- Show eligible upcoming sessions and join/replay links in the enrolled learner's existing course dashboard; linked lessons remain subject to publication and drip-access rules.
- Record one attendance state per enrollment and session: present, late, absent, or excused.
- Preserve attendance and session history with restrictive foreign keys; deleting a course lesson/session with history is not silently cascaded.
- Audit session creation and updates through the existing audit event service.

## Explicit boundary
The application stores meeting and replay links; it does not host audio/video, record meetings, create breakout rooms, or automatically observe join/leave events. Those require a separately evaluated free/self-hosted conferencing integration. Attendance in this phase is manually marked by authorized store administrators and must not be represented as automatically verified presence.

## Integration
The implementation reuses the existing course, lesson, enrollment, admin/store authorization, and audit event domains. It does not create a parallel user, payment, or enrollment system.
