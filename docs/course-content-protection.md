# Course content protection — current implementation and remaining scope

## Implemented in this slice

- Uploaded lesson video resources are delivered through the authenticated course-resource route. Every request revalidates the learner's active enrollment, course/lesson/resource relationship, publication and scan state, private-storage existence, and stored SHA-256 checksum.
- The existing stream response uses `Content-Disposition: inline`, private no-store caching, and `X-Content-Type-Options: nosniff` for video/audio resources.
- Inline video playback now carries a moving, low-opacity personalized watermark containing the learner's display name, the FARAST brand, and a stable 12-hex enrollment-specific HMAC reference.
- The reference is derived from the authenticated user and enrollment using the application key. It does not expose the learner's mobile number or raw database identifiers. A mismatched user/enrollment pair is rejected.
- The video player hides download/fullscreen/remote-playback controls where the browser supports `controlsList`; a custom fullscreen action keeps the overlay inside the fullscreen wrapper where the browser supports the Fullscreen API.
- Audio playback shows the same learner-specific attribution label beside the player.
- The watermark respects `prefers-reduced-motion` and is a deterrence/attribution measure, not DRM.
- Course owners can set a default media-delivery policy for new lesson uploads and override it per uploaded audio/video resource: `legacy`, `stream_only`, or `downloadable`. When a course has no explicit setting, newly uploaded or newly attached lesson audio/video defaults to `stream_only`; `downloadable` is an explicit exception.
- The learner resource endpoint enforces `downloadable` with an attachment response. `stream_only` is delivered inline through the authenticated, checksum-verified, no-store route; it is not represented as DRM.
- Successful requests for internally stored lesson resources create a separate course-access event with enrollment/course/lesson/resource references, access type, delivery-policy snapshot, byte size, timestamp, and hashed session/browser-profile identifiers. Learner identity is resolved through the enrollment when aggregate counts are needed; it is not duplicated on each event. Raw session IDs, IP addresses, and user-agent strings are not copied into this event table.
- The instructor report shows the last 30 days of successful resource requests and a non-punitive signal when more than one known browser/device-profile identifier appears for an enrollment in a rolling 15-minute window. This is a review hint, not proof of account sharing; no automatic warning, access restriction, or account blocking is performed.
- The access-event retention period is intentionally not hard-coded or automatically pruned until the product owner defines the retention policy. The report's 30-day display window does not delete older records.
- Access events are append-only at the application-model layer. Product and lesson deletion is restricted while referenced access history exists; deleting a resource detaches its resource reference, and deleting an enrollment/account follows the existing enrollment/account deletion path. Migration rollback refuses to drop the event table while records exist.
- Existing resource rows receive `legacy` from the migration, preserving their previous behavior until reviewed. A missing course-level setting resolves to `stream_only` for future media uploads/attachments; it is stored only when the owner saves course settings. Course-level default is merged into the existing `settings` JSON instead of replacing unrelated settings.

## Explicit limitations

- No browser can guarantee prevention of screen recording, developer-tools extraction, or every form of copying. `controlsList` is a user-interface hint, not an access-control boundary.
- The watermark is applied to uploaded video playback in the NON/FARAST lesson page. External video URLs open in their provider's player and cannot receive this watermark from FARAST.
- The watermark on audio is a visible attribution label, not an audio signal embedded in the recording.
- Generic lesson attachments (such as PDF, Office documents, and archives) do not yet have personalized rendering/watermarking.
- FARAST already has a shared account-security layer that tracks authenticated sessions and lets the account owner revoke or block a browser/device profile. This course-content slice correlates successful internal resource requests with the existing session records and surfaces an informational multi-browser/profile signal. It does not provide a formal violation case or appeal workflow. No automatic account blocking or device limit is inferred.
- The current policy controls cover uploaded audio/video resources only. Generic document/office/archive resources continue their existing attachment behavior; document streaming and personalized rendering are not implemented.
- Content-access records currently have no automatic expiry. A retention duration and any formal review/appeal workflow still require an explicit product-owner decision.
- This slice does not add a paid DRM, transcoding, CDN, or video-hosting dependency.

## Required next work

1. Extend policy-aware delivery to supported document formats only after a secure browser rendering path is implemented; do not serve arbitrary active content inline.
2. Define the approved retention duration and review/appeal workflow for content-access signals. Keep multi-browser/profile indicators informational and do not automatically block learners without an owner-approved threshold and appeal process.
3. Evaluate browser-native and self-hosted options for document rendering/watermarking under the absolute-zero-cost constraint.
4. Keep external-provider limitations visible to course owners so they do not mistake an external link for a FARAST-protected stream.

These remaining items are separate from the current video-watermark implementation and must not be represented as complete.
