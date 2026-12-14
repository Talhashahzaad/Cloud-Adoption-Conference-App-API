# CAS API targeted remediation · 14 December 2026

Local baseline f9bdf96508c563bdb2f775faed28d9278bbf6f14. The changes are ready for controlled frontend integration. No production inspection, deployment, credential rotation, push or production migration was performed. The baseline is the comparison point, not a new release ID.

## Findings and implementation

1. GD on PHP 8.3.16 with gd.jpeg_ignore_warning enabled returned a decoded image from a JPEG missing its final 100 bytes. The original disposable fixture had been cleaned up. I recreated the same 256 × 256 red Pillow JPEG and cut 100 bytes from the end. The regression fixture is tests/Fixtures/truncated-100.jpg. The update request still enforces 2 MiB, 4096 px per axis, MIME and dimensions before decoding. PhotoIntegrity checks JPEG end marker and requests strict GD warning handling with restoration, PNG chunk bounds, CRCs and final IEND, and WebP RIFF length, padded chunks and one static image payload. All require GD decoding without a reported warning. Validation precedes profile changes and creates no temporary files. Replacement retains the existing same-directory rename and finally cleanup.

   This detects incomplete containers and decoder-reported damage. JPEG and WebP lack general payload checksums. A mutation that still forms a decodable image can pass. PHP settings may restrict warning control. Strict JPEG termination excludes files with trailers after EOI. Verify GD codec support and memory limits on the target host. A full-size truecolor decode needs roughly 64 MiB plus decoder and application overhead. The suite's peak is not a full-size production benchmark.
2. ForgotPasswordRequest used a database existence rule, and the controller returned broker status text. The previous local 200 versus 422 distinction is gone. Valid email submissions get one response even for unknown addresses, inactive or closed accounts, broker cooldown or transport exceptions. The broker looks up approved accounts under the normal soft-delete scope. Eligibility follows the approved account state. No reset can restore a deleted user. Invalid email still gets 422. A dedicated six-per-minute IP throttle returns 429 independently of account lookup. The normal broker token cooldown is 60 seconds. A generic warning omits addresses, tokens, transport text and secrets. Synchronous mail can affect elapsed time. No constant-time guarantee. Verify trusted proxy configuration, persistent cache and mail delivery before release.
3. Previously profile updates only replaced supplied files. DELETE /api/profile/photo now uses the persisted bearer identity, verified and approved User role, and the same user row lock as upload and account deletion. It rejects supplied parameters. Success is idempotent and returns {"success":true,"data":{"photo_url":null}}. Account data and other photos stay intact. The existing private routes return 404 and resource links become null. Failure returns sanitized 500. A storage change and a DB commit are not one atomic operation. Re-fetch after ambiguous failure. See UAT_FRONTEND_HANDOFF.md for all statuses.
4. Registration checked availability before the transaction and wrote the ticket unconditionally. Unique users.email and unique tickets.ticket_reference did not enforce a single registration. The transaction now reads the ticket by primary key FOR UPDATE, checks status, reference, conference and holder email again, and uses the locked row. Stale claims return 422 before any account write. The lock lasts to commit or rollback. Verification notification remains after commit. No registration history was rewritten. This protects the registration path. It cannot protect independent writers bypassing that path.
5. XLSX is the evidenced client workflow. The UAT workbook refers to the template, the download and regression tests use XLSX, and ImportTicketRequest also advertises XLS and CSV. No exclusive XLSX approval or separate CSV approval was located. The observed CSV 422 remains a MIME compatibility discrepancy against the broader validator. CSV support and the template are unchanged. Use XLSX for controlled tests.
6. Super Admin creation of an Admin already passed locally. Existing tests again cover permitted creation and denial for regular Admin. No Admin controller changes. Production behavior remains unverified.

## Verification

An isolated git archive with copied vendor dependencies ran without the local backend environment file. The test process used a transient test-only key, in-memory SQLite, isolated storage, array mail, fake notifications and no live delivery. No existing application key was edited.

- php vendor/bin/phpunit — 139 tests, 1,150 assertions, zero failures, 60.573 seconds. Includes authentication and role restrictions, registration and rollback, verification and approval, watchlist, imports, profile changes, private images, password change, reset, account deletion, staff creation and conference management.
- Six new tests cover stale ticket reads, damaged replacements and file cleanup, removal and authorization, storage failure, public reset equivalence and delivery, and reset transport failure. Updated the deleted-user expectation. Existing tests cover valid JPEG, PNG, WebP, MIME, size, dimensions, failed replacement, token revocation and staff denial.
- php -l on all eight changed PHP files passed. Composer validate --no-check-publish and check-platform-reqs --lock passed with plugins disabled. No dependency changes. These are compatibility checks, not a vulnerability audit.

### Isolated concurrency evidence

MySQL Community 8.4.3, REPEATABLE READ, loopback-only fresh data directory, disposable migrated schemas. Two separate PHP processes submitted synthetic POST /api/register requests through the Laravel HTTP kernel. A test-only query listener synchronized both processes immediately after their pre-transaction registration existence reads. Both reached the barrier in each pair. Notifications were faked. Counts were queried after both requests finished.

| Schema and input | Baseline | Patched |
| --- | --- | --- |
| Default utf8mb4_unicode_ci, same email | 201 + 500, one registration | 201 + 422, one registration |
| users.email utf8mb4_bin, same email with case variation | 201 + 201, two registrations | 201 + 422, one registration |
| Case-sensitive column, identical email | No separate baseline | 201 + 422, one registration |

The corrected tickets were used once. The rollback test deliberately fails between registration creation and ticket update and verifies previous state. The deterministic stale-read regression is part of PHPUnit. The synchronized two-process experiment was separate. SQLite alone cannot prove MySQL locking. Production engine, indexes, isolation, collation and concurrent imports remain unverified. The temporary MySQL server was stopped.

## Production file manifest and gates

Deploy these six runtime files together through the approved release process only.

- app/Http/Controllers/Api/AuthController.php
- app/Http/Controllers/Api/AttendeeAccountController.php
- app/Http/Requests/ForgotPasswordRequest.php
- app/Http/Requests/UpdateProfileRequest.php
- app/Services/PhotoIntegrity.php (new)
- routes/api.php

No new migrations, package installation, configuration secrets or APP_KEY changes are required. Confirm the baseline soft-delete migration, transactional tables, private storage permissions, PHP Fileinfo/GD, upload limits and rate-limit cache. Refresh the API's route cache and PHP workers through the existing scoped deployment process. Roll back as a unit if necessary. Never deploy test storage, local databases, credentials or archives.

Additional repository files are tests/Feature/AttendeeAccountTest.php, tests/Feature/Api02RegistrationBaselineTest.php, tests/Fixtures/truncated-100.jpg (new), docs/UAT_FRONTEND_HANDOFF.md, docs/TARGETED_REMEDIATION.md (new) and docs/CREDENTIAL_ROTATION_PLAN.md (new).

Before production, obtain release approval, resolve the reported credential exposure with the owner, verify target compatibility and authorized delivery, complete retention sign-off and authenticated smoke tests including Super Admin creation. Connect the new removal action in the frontend against an authorized isolated API and verify camera, library, refresh, cache invalidation and removal on iPhone. This backend change does not add a mobile button.
