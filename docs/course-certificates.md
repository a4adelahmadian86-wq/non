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
- Certificate snapshots cannot be edited or deleted. An issued certificate can be revoked only through a transactional state transition that records the manager, timestamp, and required reason; revoked certificates cannot be reissued for the same enrollment or restored to valid status.

## Authorization boundary

- Learner requests and public verification are implemented.
- Instructor approval is available in the assigned instructor workspace through the course-scoped `courses.certificates.approve` permission and active assignment to the exact course.
- Store managers retain the existing management path. Certificate revocation is deliberately restricted to the existing store-manager/admin authority; instructor approval permission does not imply revocation authority. An instructor assignment alone is not sufficient if the instructor's role or effective permission is inactive.
- The approval operation records the approving user and timestamp and issues the public verification identifiers only after approval.

## Known boundary

The current certificate workflow does not establish external accreditation or issue certificates on behalf of third-party organizations. FARAST is the issuer. Revocation uses the existing certificate record and public verification code; a revoked certificate is shown as invalid on the public verification page. No parallel certificate record system is introduced.
