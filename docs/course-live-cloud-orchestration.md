# Free multi-provider cloud orchestration for live courses

**Status:** Proposed implementation architecture; provider accounts and credentials are not yet configured.
**Scope:** Live education sessions only. This does not replace canonical course, enrollment, attendance, payment, notification, or audit systems.

## Product guarantees

FARAST must not incur an automatic charge for live classes. A provider's free allowance is a hard admission budget, not permission to fall through to a billable tier. The orchestrator must stop admitting new sessions before a free allowance can be exceeded. It must never silently upgrade, enable paid overage, create a paid resource, or retry against a paid plan.

No free multi-provider design can promise unlimited participants, hours, recording, or an SLA. The product must show available capacity and degrade honestly rather than promise quality that free infrastructure cannot deliver.

## Provider evidence reviewed 2026-12-26

| Provider / mode | Published free allowance or limitation | Proposed role |
| --- | --- | --- |
| LiveKit Cloud Build | 5,000 WebRTC participant minutes and 100 concurrent connections; free-plan metered resources are hard-capped and new requests fail after allowance is exceeded. | First managed provider to implement because the published free plan has hard caps. |
| Cloudflare Realtime SFU + TURN | First 1,000 GB monthly egress free, shared by SFU and TURN; further egress is billed at $0.05/GB. | Conditional second provider, disabled until billing protection and conservative usage reconciliation are verified. |
| Cloudflare RealtimeKit | 10,000 audio/video participant minutes monthly; 100 export minutes monthly. Overage is billable. | Optional future adapter for prebuilt meeting UI; not an unlimited recording solution. |
| Jitsi public service | meet.jit.si currently documents a 95-minute meeting limit; its terms limit no-cost usage to 25 monthly active endpoints in aggregate. | Emergency/manual fallback only; not a dependable automatic production pool. |
| Peer-to-peer WebRTC | No SFU egress charge, but each participant uploads media to other participants. Mesh cost and quality deteriorate rapidly as room size grows. | Small-room fallback only, with strict participant cap and network-quality admission checks. |

Important billing caveat: Cloudflare's published Realtime SFU/TURN allowance is not described as a hard cap. Its TURN GraphQL analytics expose TURN traffic, but the published docs do not establish that this is a complete, authoritative billing meter for combined SFU+TURN egress; Cloudflare also says adapter bytesProcessed is not authoritative billed usage. Therefore Cloudflare Realtime must not be enabled for a strict zero-spend deployment until a reliable account-level hard stop or billing-safe control is verified. Cloudflare Realtime SFU is also currently in beta and its limits documentation warns that service updates can interrupt active calls. LiveKit Build is the safer first managed candidate because its free-plan metered resources are documented as hard-capped. RealtimeKit and Jitsi remain optional/manual only, not automatic zero-cost fallbacks.

Provider limits and pricing can change. Revalidate official terms and API capabilities before enabling a provider in production. Never multiply quotas by creating accounts to evade provider terms.

## Current repository baseline

The existing live-course implementation owns session scheduling, enrollment validation, manual attendance, replay URL fields, status transitions, and append-only audit events. StoreCourseLiveSessionService is the canonical attendance mutation path and writes audit evidence atomically. The current session record has a meeting_url field, but the inspected application code does not yet provision or manage a real conferencing room through a provider adapter.

The existing Render free services in render.yaml are not suitable as a media SFU: they are stateless, low-memory web services with no persistent disk and must not relay or record live media.

## Target architecture

### 1. Laravel remains the control plane

Add a provider-neutral live meeting control plane inside the existing Laravel application:

- LiveMeetingOrchestrator selects a provider using room type, expected participants, region/latency probe, provider health, and remaining free budget.
- LiveMeetingProvider contract: health, capacity, createRoom, issueParticipantToken, closeRoom, usageSnapshot, and provider webhook verification.
- Provider adapters: CloudflareRealtimeSfuProvider, LiveKitCloudProvider, and a tightly capped PeerToPeerProvider. A Jitsi adapter is disabled by default and must not be treated as a guaranteed fallback.
- LiveMeetingBudgetService tracks observed and reserved usage per provider and billing period. Reservations are atomic and idempotent. Unknown usage is treated as unavailable capacity, never as zero usage.
- LiveMeetingHealthService records provider health, regional probe latency, packet-loss/jitter observations where available, webhook freshness, and circuit-breaker state.
- Provider credentials stay in the server secret manager. Browser clients receive only short-lived, room-scoped, participant-scoped tokens. Never expose provider master API keys.

Do not create a second course-session or attendance system. A provider room is attached to the existing StoreCourseLiveSession record. Course enrollment remains the authorization source.

### 2. Provider selection and free-budget guard

For each scheduled session:

1. Estimate expected participant minutes and egress from configured capacity, duration, media profile, and safety margin.
2. Check the provider's latest verified free allowance, local reservations, current connections, and circuit breaker.
3. Probe health and latency from the application region and, where possible, the learner's client.
4. Select the healthiest eligible provider that remains inside its free budget.
5. Reserve the budget transactionally before creating the provider room.
6. If room creation fails, release the reservation only after verifying no room was created; otherwise reconcile it asynchronously.
7. If no provider can safely host the session for free, do not create a billable room. Tell the instructor before the session and offer a lower-bandwidth mode or rescheduling.

Never use provider account rotation to multiply free quotas. Never assume a free plan has a quota API. Use official usage APIs/webhooks where available, and maintain conservative local reservations for capacity planning. Local metering is not a substitute for provider-enforced billing caps: if the provider cannot guarantee that usage beyond the free allowance is rejected without charge, it is ineligible for a strict zero-spend deployment. When usage cannot be verified, disable new admissions.

### 3. Adaptive quality controller

Start with conservative defaults and adapt based on real measurements:

- Audio is prioritized over video.
- Begin with one active speaker/presenter video; learners join with cameras off by default.
- Use simulcast / scalable layers where supported; subscribe to low-resolution layers for small tiles and high-resolution only for the active speaker.
- Reduce frame rate and resolution when uplink, packet loss, jitter, or CPU pressure degrades.
- Provide audio-only mode and reconnect with exponential backoff and jitter.
- Avoid renegotiating every participant simultaneously; stagger layer changes.
- Provide client-side diagnostics and provider-side metrics; never infer network quality from server health alone.
- Provide captions/transcription only when a free and privacy-approved path is available; these are optional.

Suggested initial guardrails, to be validated by browser tests and pilot sessions rather than advertised as guaranteed QoS: mesh P2P is limited to 3 total participants; managed SFU rooms are admitted only within verified free capacity; audio remains available when video is disabled.

### 4. Failover semantics

An established WebRTC session cannot be transparently moved between unrelated SFU providers without reconnecting and republishing media. Therefore:

- Before class starts, the orchestrator can choose a different provider if health or capacity changes.
- During class, the orchestrator can trigger a controlled reconnect to another provider only when the current provider is unhealthy and the alternate has confirmed free capacity.
- The UI must explain the short interruption and preserve canonical Laravel session identity, enrollment authorization, chat/attendance state, and audit trail.
- If no free alternate is available, degrade to audio-only or instructor-only broadcast where supported; otherwise stop admitting new participants and show a clear incident state.
- Never silently switch to a paid provider.

### 5. Recording and replay

Cloud recording is not assumed to be free or unlimited. RealtimeKit currently includes only 100 export minutes per month; LiveKit exports also have resource/time limits. Recording must be separately budgeted and disabled by default until the storage destination and export quota are verified. If recording is unavailable, the instructor must be told before class and the session must not show a false replay promise. Replays continue to use existing course access-control and private-file delivery.

### 6. Security, privacy, and integrity

- Authorize every room join against the existing user, course enrollment, enrollment validity, and session status.
- Issue short-lived signed participant tokens with role, room, and expiry claims.
- Verify provider webhook signatures, timestamps, replay protection, and idempotency before changing session state.
- Never trust client-supplied attendance duration or presence as authoritative. Provider events are evidence; reconcile joins/leaves and retain manual correction with audit history.
- Do not record by default. Display recording consent and retention terms before enabling recording.
- Keep provider IDs and usage metadata, not media content, in the audit ledger.
- Apply rate limits to room creation, token issuance, reconnects, and webhooks.

## Rollout plan

1. Foundation: provider contract, configuration, migrations for provider room/usage reservations, budget ledger, webhook inbox, health probes, and tests. No provider enabled by default.
2. First provider: implement LiveKit Cloud Build. Enforce the published 5,000 participant-minute and 100-connection limits locally as conservative admission guards, while relying on the provider's documented hard caps as the final protection. Never assume a local estimate can prevent provider billing.
3. Conditional second provider: implement Cloudflare Realtime SFU only after an account-level hard stop or equivalent billing-safe control is verified. Until then, keep the adapter disabled and exclude it from automatic selection. A local egress estimate alone is not sufficient proof of zero spend.
4. Small-room fallback: add bounded P2P mode with no more than three total participants and measured quality thresholds.
5. Adaptive client: speaker layout, audio-first behavior, simulcast/layer selection, diagnostics, reconnection, and accessible Persian RTL controls.
6. Operational verification: test provider outage, exhausted quota, stale usage snapshot, webhook replay, invalid enrollment, concurrent room provisioning, participant over-capacity, and mid-session reconnect.
7. Pilot: enable for a small number of instructor-led classes, review actual participant minutes/egress/quality, then gradually raise admission only within free limits.

## Acceptance criteria

- No code path can incur provider overage or auto-upgrade.
- Every provider admission has an atomic free-budget reservation and traceable provider/session mapping.
- Stale or unknown provider usage blocks new admissions rather than risking charges.
- Course enrollment and session status are checked before issuing a participant token.
- Room creation is idempotent under concurrent requests.
- Provider webhooks are authenticated, idempotent, and auditable.
- Health and capacity failures select another eligible free provider before class start.
- Mid-session failover reconnects clients explicitly and preserves canonical Laravel session.
- P2P is capped at three participants and never used for large classes.
- Recording is off unless a verified free export allowance and private storage budget are available.
- Persian RTL UI communicates provider choice, audio/video degradation, quota exhaustion, and reconnect state.
- Automated tests prove that exhausting all free quotas never triggers a paid request.

## Sources

- Cloudflare Realtime SFU pricing: https://developers.cloudflare.com/realtime/sfu/platform/pricing/
- Cloudflare Realtime SFU API and backend trust boundary: https://developers.cloudflare.com/realtime/sfu/api/
- Cloudflare Realtime TURN analytics (not a complete SFU billing meter): https://developers.cloudflare.com/realtime/turn/analytics/
- Cloudflare Realtime SFU beta limits and service interruptions: https://developers.cloudflare.com/realtime/sfu/platform/limits/
- Cloudflare Realtime architecture and product selection: https://developers.cloudflare.com/realtime/
- Cloudflare RealtimeKit pricing: https://developers.cloudflare.com/realtime/realtimekit/platform/pricing/
- LiveKit pricing: https://livekit.com/pricing
- LiveKit quotas and limits: https://docs.livekit.io/deploy/admin/quotas-and-limits/
- Jitsi public service terms: https://jitsi.org/meet-jit-si-terms-of-service/
- Jitsi current service update: https://jitsi.org/
