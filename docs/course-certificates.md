# Course certificates

## Eligibility

A certificate request is evaluated against the existing course enrollment and progress records:
- Course certificate issuance must be enabled.
- Learner progress must meet the course's minimum completion percentage. Certificate eligibility counts all published lessons, including lessons not yet released by drip scheduling; learner dashboard progress over currently released lessons is a separate display calculation.
- Every published assessment marked as required for certification must have a latest submitted, passed attempt. Pending manual review is not a pass.
- If the course defines a live-session attendance threshold, the learner must meet it across completed sessions that occurred during the enrollment validity window. Present and late count as attended; absent and excused do not.
- If instructor approval is enabled, an eligible request is stored as pending approval and no public verification code is issued until an authorized assigned instructor approves it.

## Issuance and verification

- Certificates snapshot the learner name, course title, completion, attendance, and required assessment results.
- Each enrollment can have one certificate record.
- Automatic issuance uses FARAST as issuer and generates a unique certificate number and unguessable verification code.
- The public verification page exposes only the certificate snapshot and current validity status.
- Certificate records are immutable and cannot be deleted. Revocation, where an authorized revocation operation is provided, must be a state transition rather than deletion.

## Authorization boundary

- Learner requests and public verification are implemented.
- Instructor approval is available in the assigned instructor workspace through the course-scoped `courses.certificates.approve` permission and active assignment to the exact course.
- Store managers retain the existing management path. An instructor assignment alone is not sufficient if the instructor's role or effective permission is inactive.
- The approval operation records the approving user and timestamp and issues the public verification identifiers only after approval.

## Known boundary

The current certificate workflow does not establish external accreditation or issue certificates on behalf of third-party organizations. FARAST is the issuer. Any additional certificate policy, appeal, or revocation workflow must be added to the existing certificate lifecycle rather than creating a parallel certificate record system.
