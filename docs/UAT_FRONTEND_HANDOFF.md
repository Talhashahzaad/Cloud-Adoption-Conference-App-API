# CAS Conference App UAT frontend handoff

Use the configured API base URL ending in `/api`. For JSON requests send `Accept: application/json` and `Content-Type: application/json`. Authenticated requests also require `Authorization: Bearer <access_token>`. Use the token for the selected role. The examples use synthetic values.

## Profile and profile photo · TC-29

- `GET /api/me` returns the current account. For attendees, `data.photo_url` is an absolute URL when a photo exists and `null` otherwise.
- `PUT /api/profile` continues to accept JSON for text edits. Required fields are `name`, `phone`, `company_name`, `designation`, `city`, and `state`. Optional fields are `area_of_interest`, `linkedin_url`, and `remarks`. Omit an optional field to keep its value, or send null to clear it. Account email, role, and status are not editable through this endpoint.
- Upload a photo through the same update route by sending a multipart `POST /api/profile` with `_method=PUT`, the six required text fields, and an optional `photo` file part. Let the HTTP client set the multipart boundary. Photos are attendee-only. The file must decode as a JPEG, PNG, or static WebP, be at most 2 MiB (2,097,152 bytes), and be at most 4096 pixels wide and 4096 pixels high. Laravel checks the file MIME type, dimensions, and decodability. Unsupported, oversized, invalid, and corrupted files rejected by Laravel return `422` under `errors.photo`, with the previous photo and profile intact.
- `GET /api/profile/photo` returns the caller's photo as image bytes. Send the same bearer token on the image request. The endpoint takes no user ID. It returns `404` when there is no photo and uses private, no-store caching.
- `GET /api/attendees/{registration}/photo` serves the same private image for a viewer who has attendee-detail access. Use the **registration ID**, not a user ID. An attendee can view approved attendees in their accessible conference. Admin and Super Admin use their existing attendee-detail access across conferences. Send the bearer token with the image request, including for bookmark thumbnails. Guests receive `401`. Missing photos, deleted accounts, and inaccessible registrations return `404`.
- Read `user.photo_url` in attendee list rows, attendee detail, and administrative attendee or registration responses. Read `attendee.photo_url` in bookmark rows. Use a placeholder for `null`. These fields contain HTTP URLs without tokens; pass the token in the image request header.
- A successful upload replaces the private file at `storage/app/private/profile-photos/{userId}.image` on the configured `local` disk. Omission or `photo: null` leaves the photo in place. Successful `DELETE /api/me` removes it. To remove only the photo use the DELETE route below.

React Native owns camera capture, gallery selection, HEIC/HEIF conversion to a supported format, orientation correction, resizing, and compression. Send the actual generated filename and MIME type. Laravel does not convert or resize images.

React Native upload example:

```javascript
const body = new FormData();
body.append('_method', 'PUT');
for (const field of ['name', 'phone', 'company_name', 'designation', 'city', 'state']) {
  body.append(field, profile[field]);
}
body.append('photo', { uri: asset.uri, name: asset.fileName, type: asset.mimeType });

const result = await fetch(apiBase + '/profile', {
  method: 'POST',
  headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
  body,
});
```

Supply a filename and MIME type for the actual selected format. On success, update local profile state from `data` and reload the image with its bearer header. The photo URL remains the same on replacement, so refresh the image component or its request rather than comparing URLs. Example response excerpt:

```json
{
  "success": true,
  "message": "Profile updated successfully.",
  "data": {
    "id": 42,
    "photo_url": "https://api.example.test/api/profile/photo"
  }
}
```

Replace the app's “Profile update service is not configured” path with the existing profile request.

### Remove the current attendee photo

Send `DELETE /api/profile/photo` with a persisted Sanctum bearer token and `Accept: application/json`. Send no body or query parameters. Requires a verified, approved User. The server derives ownership from the token and serializes removal with uploads and account deletion. Deleting an absent photo succeeds. No profile fields, registrations or account credentials change.

HTTP 200 returns `{"success":true,"data":{"photo_url":null}}`. Clear the local preview, set photo_url to null, invalidate avatar caches and refresh affected directory and bookmark rows. GET /api/me and accessible attendee resources now return null photo_url. Both private photo routes return 404 until a new upload.

- 401 for missing or invalid bearer authentication, 403 for staff or ineligible accounts, 422 for supplied parameters.
- 500 returns `{"success":false,"message":"Unable to remove profile photo."}` on storage failure. Keep the displayed state until confirmed. After failures or uncertain delivery, reload /api/me before retrying. Filesystem changes cannot be rolled back by a DB transaction.

### Password reset request

POST /api/forgot-password with JSON email. Every syntactically valid address within the request limit receives HTTP 200 and `{"success":true,"message":"If the account is eligible, a password reset link will be sent."}`. Do not infer account existence or mail delivery. Only approved, non-deleted accounts are sent links. Missing or invalid email returns 422. Six requests per minute per IP on this route, then 429. Respect Retry-After. The broker's per-account cooldown does not alter the public response. Delivery remains synchronous and timing can vary.

## Attendee account deletion · TC-31

`DELETE /api/me` requires an attendee Sanctum bearer token and the attendee's current password. It takes no target account ID. Admin and Super Admin tokens get `403`. A missing or incorrect password returns `422` with `errors.current_password`. A guest or revoked token gets `401`. Accounts with unexpected staff-owned records get `409` and should be referred to support.

```http
DELETE /api/me
Authorization: Bearer <access_token>
Accept: application/json
Content-Type: application/json

{"current_password":"<entered password>"}
```

```json
{"success":true,"message":"Account deleted successfully."}
```

```json
{
  "message": "Current password is incorrect.",
  "errors": {"current_password": ["Current password is incorrect."]}
}
```

Show an irreversible-action confirmation and password prompt. On `200`, clear all locally stored authentication, profile, photo, and conference data and reset navigation to login. On `422`, keep the session and show the field error. If the connection drops before confirmation, use `GET /api/me` with the current token to reconcile state before offering another attempt.

Deletion closes access immediately. It soft-deletes the user, removes the private photo, revokes Sanctum tokens and reset credentials, and removes their device tokens and bookmarks in both directions. Closed accounts cannot log in or reset their passwords. Attendee screens and notifications omit closed accounts. Authorized administrative registration history remains readable by registration ID, with null profile fields for closed accounts; hide approval actions for those rows. Consumed tickets remain used, with their original reference, timestamp, and historical user association.

The unique constraint on `users.email` still includes soft-deleted rows. Re-registering with that address returns `422` for a duplicate email, according to the database collation. The app has no restore endpoint. Do not describe the current transition as completed personal-data erasure while the retention decision below is open.

## Remaining UAT integration

| UAT | Existing contract | React Native action |
|---|---|---|
| TC-08, TC-20, TC-23 | `POST /api/login` with email and password, `GET /api/me`, `POST /api/logout` | Restore the token from secure storage on restart if session persistence is the agreed behavior. Handle `email_not_verified`, `pending_approval`, and `registration_rejected`. Logout revokes the current token. |
| TC-13–15 | Staff `GET /api/admin/tickets/template` and multipart `POST /api/admin/tickets/import` with text `conference_id` and file `file` | Trace the unresolved TestFlight `Unsupported FormDataPart implementation` error. Supply a native file part and let the client generate the boundary. Display row errors from the `422` response. |
| TC-16–19 | Public `POST /api/register` with `ticket_reference`, `name`, `phone`, `company_name`, `designation`, `city`, `state`, `email`, `password`, and `password_confirmation`. Optional `area_of_interest`, `linkedin_url`, and `remarks`. Public `POST /api/resend-verification` with `email`. | Use attendee self-registration after ticket import. The ticket determines the conference. Open the full signed email link in a browser. Public resend returns a generic response and may return `429`. Verification does not approve the account. |
| TC-21–22 | Staff `GET /api/admin/registrations?status=pending`, `GET /api/admin/registrations/{registration}`, `PATCH /api/admin/registrations/{registration}/approval` with `approval_status` (`approved` or `rejected`) and optional `approval_remarks` | Filter Watchlist to pending, refresh after changes, and use the existing registration ID. |
| TC-27–28 | Bearer `GET /api/my-conference/attendees` and `GET /api/my-conference/attendees/{registration}` expose `user.linkedin_url`. Bookmark responses use `attendee.linkedin_url`. | Open nonempty HTTP(S) links without requiring the user to bookmark first. |
| TC-30 | Bearer `PUT /api/change-password` with `current_password`, `password`, and `password_confirmation` | Add the missing Settings action and surface validation errors. |
| TC-11–12, TC-32 | Staff `POST /api/admin/conferences` and `PUT /api/admin/conferences/{conference}`. Super Admin only `POST /api/admin/admins`. | Enable conference controls for both staff roles, Admin creation only for Super Admin. Conference fields are `title`, `conference_date`, `venue_name`, `venue_address`, `venue_city`, `venue_state`, `active_start_date`, `active_end_date`, `google_map_url`, and `status`. Admin creation requires `name`, `email`, `phone`, `company_name`, `designation`, `city`, `state`, `area_of_interest`, `password`, and `password_confirmation`; `linkedin_url` and `remarks` are optional. |

The TC-26 tab highlight and TC-37 accessibility checks remain app work. Build native date pickers in React Native and send date-only calendar fields as `YYYY-MM-DD` without shifting the chosen date through a device timezone conversion. Confirm which screen needs the picker and any multi-event enrollment requirement separately.

## Production deployment prerequisites and commands

Run only after the release blockers below are resolved. From the approved release checkout, verify the configured database target, back it up, and keep the new code out of traffic until `users.deleted_at` is present. In a multi-instance release, run the migration once on the designated deployment instance.

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
php artisan config:cache
php artisan migrate:status
php artisan migrate --force
php artisan route:cache
php artisan queue:restart
```

Use the existing deploy process for switching traffic and restarting PHP workers as needed. The only new schema prerequisite in this handoff is the existing additive `2026_12_11_000000_add_deleted_at_to_users_table` migration. There is no new migration for photo validation. For PHP-FPM, verify Fileinfo and GD are enabled and GD supports JPEG, PNG, and WebP. Verify the memory budget for decoding a 4096 × 4096 raster, and set proxy and PHP body/upload limits to accommodate both photo multipart overhead and the existing 10 MiB ticket import. Requests rejected by the proxy or PHP body-size guard can return `413` before Laravel's field validation runs. Confirm writable private storage and the configured public HTTPS application host for absolute photo and verification URLs.

## Release blockers and deployment checks

- **A04, concurrent ticket consumption.** Registration now locks and rechecks the ticket inside the transaction before creating the account. A competing claim returns 422. Refresh availability and do not automatically resubmit. Disposable MySQL 8.4 tests covered default and case-sensitive email uniqueness. Confirm transactional storage and deployed schema parity before release. No new migration.
- **Deployment database compatibility.** Verify deployed column definitions, case handling and concurrent imports. Apply the additive `users.deleted_at` migration before running the new application code. Check deployment support for the soft-delete scope, unchanged unique email constraint, and existing foreign keys. The migration refuses to drop `deleted_at` while deleted accounts exist. The test suite verified the migration on SQLite. Check configured reset-token and session tables if deployment overrides them.
- **Private profile storage.** Verify that the configured local disk is private, writable, persistent, and shared by all serving instances if there is more than one. Confirm proxy and PHP limits accept the multipart upload. File removal errors roll back deletion. The app keeps the photo bytes in memory to compensate if the database commit fails after file removal. Process loss at that point still requires operational recovery.
- **Email and mobile integration.** Verify real delivery and signed links on the deployed host and mobile email client, and retest the TestFlight multipart upload. The local harness used in-memory mail or fakes.
- **Personal-data retention and App Store release.** Soft deletion leaves the original user row in place. Decide which profile fields must be erased or anonymized: name, email, phone, employer, designation, city/state, interests, LinkedIn URL, remarks, password hash, and verification timestamp. Also review imported `ticket_holder_name` and `ticket_holder_email` and any personal data in registration or approval notes. Keep only justified administrative history such as conference, ticket reference, use status and time, and approval history, subject to whether each value itself identifies a person. Agree on approved exceptions, access, and user-facing disclosure before release. If email is anonymized, explicitly decide whether the old address can be used with a different unused ticket. No retention period or automatic anonymization was added. [Apple App Review account deletion guidance](https://developer.apple.com/help/app-review/guideline-reference/5-1-1-account-deletion) calls for removal of the account and associated personal data except where retention is legally required.
