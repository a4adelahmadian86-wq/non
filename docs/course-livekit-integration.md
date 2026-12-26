# LiveKit join-token control plane

This is the first provider-specific slice for live course sessions. It is intentionally opt-in and does not replace the canonical Laravel course, enrollment, session, attendance, or audit models.

## Runtime configuration

Set these values in the deployment secret manager, not in Git:

- `FARAST_LIVEKIT_ENABLED=true`
- `FARAST_LIVEKIT_URL=wss://<your-livekit-host>`
- `FARAST_LIVEKIT_API_KEY`
- `FARAST_LIVEKIT_API_SECRET`

The example environment keeps the feature disabled and secrets empty. Tokens are HS256 JWTs signed server-side, scoped to one deterministic room per live-session record, and expire after a bounded TTL (60–900 seconds). The API secret is never returned to the browser.

## Authenticated join flow

Authenticated learner clients call:

`POST /store/{product}/course/live-sessions/{session}/join`

Laravel verifies that:
1. the route product is a course and owns the requested live session;
2. an instructor has an active assignment in `store_course_instructors` and the canonical `courses.live.manage` authorization, or a learner has an active enrollment resolved through `StoreCourseEnrollmentService`;
3. the session is scheduled and the current time is inside the configured join window.

The signed token carries an opaque HMAC-derived participant identity and a non-PII role label. Assigned instructors receive room moderation and screen-sharing grants. Learners can publish camera/microphone and data, but cannot moderate the room or publish screen shares. Both roles can subscribe. Participants cannot modify their own role metadata.

The response is private/no-store and contains the LiveKit URL, room name, short-lived token, and expiry. LiveKit creates the room when the first participant joins.

## Deliberate safety boundaries

- Disabled by default; missing configuration fails closed with HTTP 503.
- No API secret in source control, browser responses, or logs.
- No paid fallback, auto-upgrade, or billing activation.
- No recording by default.
- This slice does **not** yet enforce room capacity or atomic participant reservations, process provider webhooks/attendance, evaluate provider health, perform failover, or provide the browser media UI.
- Role-specific grants are derived from the canonical active instructor assignment and `courses.live.manage` permission; learner access still requires the canonical active enrollment. Instructor grants include room moderation and screen sharing; learner grants are limited to camera/microphone publishing and data.
- Provider free quotas are not unlimited. A local estimate must not be described as a billing hard stop. Keep the provider disabled until the account's free-tier limits and billing protections are confirmed.

## Required next implementation gates

1. Add provider-side room creation with max-participant enforcement and idempotency, plus local atomic reservations.
2. Add authenticated, replay-protected webhook ingestion and reconcile presence/attendance through the existing live-session service.
3. Add browser media UI with reconnect, network adaptation, and audio-first behavior.
4. Add quota and provider-health controls that fail closed before any paid usage.
5. Run full CI and browser E2E; configure secrets only after review.
