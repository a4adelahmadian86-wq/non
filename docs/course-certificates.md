# Course certificates

## Eligibility
A certificate request is evaluated against the existing course enrollment and progress records:
- Course certificate issuance must be enabled.
- Learner progress must meet the course's minimum completion percentage.
- Every published assessment marked as required for certification must have a latest submitted, passed attempt. Pending manual review is not a pass.
- If the course defines a live-session attendance threshold, the learner must meet it across completed sessions that occurred during the enrollment validity window. Present and late count as attended; absent and excused do not.
- If instructor approval is enabled, an eligible request is stored as pending approval and no public verification code is issued until instructor approval is integrated and completed.

## Issuance and verification
- Certificates snapshot the learner name, course title, completion, attendance, and required assessment results.
- Each enrollment can have one certificate record.
- Automatic issuance uses FARAST as issuer and generates a unique certificate number and unguessable verification code.
- The public verification page exposes only the certificate snapshot and current validity status.
- Certificate records are immutable and cannot be deleted. Revocation is a state transition, not deletion.

## Authorization boundary
Learner requests and public verification are implemented. Instructor approval is deliberately not exposed through the current store-admin route: the canonical instructor identity and authorization must first be integrated with the in-flight account/responsibility work. Requests for courses requiring instructor approval therefore remain pending rather than being incorrectly approved by an administrator or a parallel role model.
