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
- Existing resource rows receive `legacy` from the migration, preserving their previous behavior until reviewed. A missing course-level setting resolves to `stream_only` for future media uploads/attachments; it is stored only when the owner saves course settings. Course-level default is merged into the existing `settings` JSON instead of replacing unrelated settings.

## Explicit limitations

- No browser can guarantee prevention of screen recording, developer-tools extraction, or every form of copying. `controlsList` is a user-interface hint, not an access-control boundary.
- The watermark is applied to uploaded video playback in the NON/FARAST lesson page. External video URLs open in their provider's player and cannot receive this watermark from FARAST.
- The watermark on audio is a visible attribution label, not an audio signal embedded in the recording.
- Generic lesson attachments (such as PDF, Office documents, and archives) do not yet have personalized rendering/watermarking.
- FARAST already has a shared account-security layer that tracks authenticated devices/sessions and lets the account owner revoke or block a device. This course-content slice does not yet correlate individual resource playback with those existing session records, flag concurrent content use, or provide a course-specific violation-review workflow. No automatic account blocking or device limit is inferred.
- The current policy controls cover uploaded audio/video resources only. Generic document/office/archive resources continue their existing attachment behavior; document streaming and personalized rendering are not implemented.
- This slice does not add a paid DRM, transcoding, CDN, or video-hosting dependency.

## Required next work

1. Extend policy-aware delivery to supported document formats only after a secure browser rendering path is implemented; do not serve arbitrary active content inline.
2. Add auditable content-access signals and a review surface for suspicious concurrent use. Do not automatically block learners until an owner-approved threshold and appeal process exist.
3. Evaluate browser-native and self-hosted options for document rendering/watermarking under the absolute-zero-cost constraint.
4. Keep external-provider limitations visible to course owners so they do not mistake an external link for a FARAST-protected stream.

These remaining items are separate from the current video-watermark implementation and must not be represented as complete.
