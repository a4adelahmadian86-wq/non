# LiveKit join-token control plane

This is the first provider-specific slice for live course sessions. It is intentionally opt-in and does not replace the canonical Laravel course, enrollment, session, attendance, or audit models.

## Runtime configuration

Set these values in the deployment secret manager, not in Git:

- `FARAST_LIVEKIT_ENABLED=true`
- `FARAST_LIVEKIT_URL=wss://<your-livekit-host>`
- `FARAST_LIVEKIT_API_KEY`
- `FARAST_LIVEKIT_API_SECRET`

The example environment keeps the feature disabled and secrets empty. Tokens are HS256 JWTs signed server-side, scoped to one deterministic room per live-session record, and expire after a bounded TTL (60–900 seconds). The API secret is never returned to the browser.

## Learner join flow

Authenticated learner clients call:

`POST /store/{product}/course/live-sessions/{session}/join`

Laravel verifies that:
1. the route product is a course and owns the requested live session;
2. the user has an active enrollment resolved through `StoreCourseEnrollmentService`;
3. the session is scheduled and the current time is inside the configured join window.

The response is private/no-store and contains the LiveKit URL, room name, short-lived token, and expiry. LiveKit creates the room when the first participant joins.

## Deliberate safety boundaries

- Disabled by default; missing configuration fails closed with HTTP 503.
- No API secret in source control, browser responses, or logs.
- No paid fallback, auto-upgrade, or billing activation.
- No recording by default.
- This slice does **not** yet enforce room capacity or atomic participant reservations, process provider webhooks/attendance, evaluate provider health, perform failover, or provide the browser media UI.
- The current learner token allows publishing and subscribing. Before production rollout, implement explicit instructor/learner track permissions from the canonical instructor-course assignment model.
- Provider free quotas are not unlimited. A local estimate must not be described as a billing hard stop. Keep the provider disabled until the account's free-tier limits and billing protections are confirmed.

## Required next implementation gates

1. Add role-aware room grants and tests for instructor assignment scope.
2. Add provider-side room creation with max-participant enforcement and idempotency, plus local atomic reservations.
3. Add authenticated, replay-protected webhook ingestion and reconcile presence/attendance through the existing live-session service.
4. Add browser media UI with reconnect, network adaptation, and audio-first behavior.
5. Add quota and provider-health controls that fail closed before any paid usage.
6. Run full CI and browser E2E; configure secrets only after review.
