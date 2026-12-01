# Events and Workshops: implementation plan

Plan for building [events-and-workshops-api.md](events-and-workshops-api.md) inside the existing `app/Organization` module. Progress: steps 1 (permissions) and 2 (data) are done and the full suite passed (550 tests). Step 3 (listing and showing events) is done (571 tests passed). Step 4 (creating, editing and deleting events) is done and tested (617 tests passed). Step 5 (event images) is done and tested (650 tests passed). Step 6 (workshops) is done and tested (691 tests passed).

## Scope

**In scope:** the 12 dashboard endpoints (list, create, show, edit, delete and image upload, for events and for workshops), list filters, four permissions, audit logging and tests.

**Not in scope:**

- Member registration, member-facing endpoints and member notifications. The spec defines no way for a member to see or join a record (see [Deferred](#deferred)).
- The existing app-wide `events` table, its API (`GET events`) and its admin panel. These stay unchanged.

## Requirements

1. Dates and times are stored in UTC and displayed in the organization's timezone.
2. A storage or database failure during image replacement or deletion must not leave a record pointing at a missing file.
3. Member registration, capacity enforcement and notifications can be added later without major architectural changes.
4. The existing app-wide events feature stays completely unchanged.
5. The code follows the existing Organization module architecture and conventions.

## Confirmed decisions

All ten recommendations are accepted.

| # | Question | Decision |
| --- | --- | --- |
| 1 | The spec says `id` is a UUID, but organization IDs and routes are numeric. | Use numeric IDs and correct the spec. |
| 2 | Reuse the existing `events` table? | No. Add `organization_events` and `organization_workshops`. |
| 3 | Can a cancelled record go back to `draft`? The spec only forbids `published`. | No. `cancelled` is final, otherwise draft is a way back to published. |
| 4 | Can a published record go back to `draft`? | No. Cancel or delete it instead. |
| 5 | Can a record be created as `cancelled`? | No. Create accepts `draft` or `published`. |
| 6 | Can a draft whose `starts_at` has passed be published? | No. Return `422`. |
| 7 | "Every record needs an image", but the image is uploaded after create. Must publishing require one? | No. The API does not enforce it. |
| 8 | Can the image of an ended record be replaced? | No. Return `409`, the same as edit. |
| 9 | Can an ended record be deleted? | Yes. |
| 10 | Which roles get the new permissions? | Owner and Admin get all four. Pivot Support gets the two view permissions. Analyst and Member get none. |

## Design

### Data

Two tables with the same shared columns.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | bigint | |
| `organization_id` | foreign key | indexed |
| `title` | string(120) | |
| `description` | text | |
| `format` | string | enum cast |
| `location` | string, nullable | |
| `meeting_url` | string(2048), nullable | |
| `starts_at`, `ends_at` | datetime | stored in UTC |
| `capacity` | unsigned integer, nullable | not null for workshops |
| `image_path` | string, nullable | `image_url` is built from this |
| `status` | string | enum cast |
| `created_by` | foreign key to users, nullable | set null if the user is deleted |
| `created_at`, `updated_at` | datetime | |

- Events add `category`. Workshops add `facilitator_name`.
- Index `(organization_id, status, starts_at)` and `(organization_id, ends_at)`.
- `registered_count` is **not** a column yet. The resource returns `0` from one model method, which registration can replace later.

### Dates and timezones

- The application timezone is already `UTC`. Input with an offset is converted to UTC before validation against `now` and before saving.
- Responses return ISO 8601 UTC strings. The dashboard converts them using the organization's `timezone`, which the organization endpoint already returns.
- Any text the server writes for people, such as future notifications, formats dates in the organization's `timezone`.
- Tests use an organization with a non-UTC timezone and input with an offset.

### Code layout

All paths are under `app/Organization`.

| Layer | New files |
| --- | --- |
| Migrations | one per table |
| Enums | `ActivityFormat`, `ActivityStatus`, `EventCategory` |
| Models | `OrganizationEvent`, `OrganizationWorkshop`, with shared casts and scopes in `Concerns` |
| Factories | one per model |
| Repositories | one per model, plus interfaces bound in `OrganizationServiceProvider` |
| Services | `OrganizationEventService`, `OrganizationWorkshopService`, with the shared rules in one base class |
| Requests | list, store and update for each, plus one shared image request |
| Resources | `OrganizationEventResource`, `OrganizationWorkshopResource` |
| Controllers | `OrganizationEventController`, `OrganizationWorkshopController` |

Files to change:

- `Routes/api.php`: add the routes inside the existing `organizations/{organization}` group, and add `event` and `workshop` to its numeric `where` list.
- `Models/Organization.php`: add `events()` and `workshops()`. These names let `scopeBindings()` return `404` for another organization's record.
- `Enums/OrganizationPermission.php`: four cases, with group, label, description and denied message.
- `Enums/OrganizationPermissionGroup.php`: add `EVENTS` and `WORKSHOPS`.
- `Enums/OrganizationRole.php`, `Enums/PivotRole.php`: grant the permissions (decision 10).
- `Policies/OrganizationPolicy.php`: `viewEvents`, `manageEvents`, `viewWorkshops`, `manageWorkshops`.
- `Enums/AuditAction.php`: the eight actions in the spec.
- `OrganizationServiceProvider.php`: repository bindings and morph map entries (`organization_event`, `organization_workshop`).
- `Exceptions/OrganizationActionException.php`: ended record and invalid status change.
- `Exceptions/OrganizationApiExceptionRenderer.php`: "Event not found." and "Workshop not found."
- `Http/Requests/Concerns/HasOrganizationValidationMessages.php`: readable names and messages for the new fields.

### Rules that need care

**Validation on `PATCH`.** Check the record as it will be after the change, not only the fields sent. For example, changing `format` to `hybrid` must fail if the record has no `meeting_url`.

| Rule | Behaviour |
| --- | --- |
| `format` is `online` | store `location` as null |
| `format` is `in_person` | store `meeting_url` as null |
| `meeting_url` | `https` only |
| `starts_at` | must be in the future on create, and on edit only when it changes |
| `ends_at` | after the resulting `starts_at` |
| Dates with an offset | convert to UTC before saving |
| `capacity` | 1 to 10000, never below `registered_count` |
| Read-only fields in the body | ignored |

**Status changes**

| From | To `draft` | To `published` | To `cancelled` |
| --- | --- | --- | --- |
| `draft` | allowed | allowed if `starts_at` is in the future | allowed |
| `published` | `409` | allowed (no change) | allowed |
| `cancelled` | `409` | `409` | allowed (no change) |

A cancelled record can still have its other fields edited until it ends.

**Ended records.** If `ends_at` is now or earlier, edit and image upload return `409`.

**Lists**

- Filters: `status`, `when`, `search`, `page`, `per_page` (default 25, max 100).
- `when=upcoming` means `ends_at` is after now, sorted by `starts_at` ascending.
- `when=past` is the rest, sorted by `starts_at` descending.
- Without `when`, sort by `starts_at` descending.
- `search` matches `title`, ignoring case, with `%` and `_` treated as plain text.
- Add `id` as a second sort key so pages stay stable.
- Load `created_by` with the list to avoid one query per row.

**Images**

- `image`: required, JPG, PNG or WebP, up to 5 MB.
- Store on the `public` disk under `organizations/{organization}/events` or `/workshops`, with a generated file name.

Files cannot be part of a database transaction, so the order is chosen so that the worst outcome is an unused file, never a broken image.

| Step that fails | Replace | Delete |
| --- | --- | --- |
| Saving the new file | Return `500`. Record and old image unchanged. | Not applicable |
| Database change or audit entry | Transaction rolls back and the new file is removed. Old image unchanged. | Transaction rolls back. Record and image unchanged. |
| Removing the old file afterwards | Request succeeds. The failure is logged. | Request succeeds. The failure is logged. |

- The `public` disk is set not to throw, so check the return value of every store and delete call.
- Lock the row (`lockForUpdate`) while replacing or deleting, so two uploads cannot lose track of a file.
- Remove old files only after the transaction has committed.
- An unused file can remain if the removal fails or the process stops midway. There is no cleanup job in this phase.

**Delete.** With no registrations yet, every delete is immediate and returns `204`. The "cancel and notify first" path is added with registration.

**Audit**

- Write each entry in the same transaction as the change, with `title` in the metadata.
- A change to `cancelled` writes `.cancelled` instead of `.updated`.
- An image upload writes `.updated`.

### Room for the next phase

Nothing for registration or notifications is built now. These choices keep it additive:

- All changes go through the service, so cancel, reschedule and delete each have one place to send notifications from, after commit.
- `registered_count` comes from one model method, which a registrations table can back later.
- The capacity rule already compares against `registered_count`. Registration will check capacity while holding the same row lock.
- Separate tables with numeric IDs let registration tables reference them directly.
- Delete has one service method, where "cancel and notify first" can be added.

### Existing app-wide events

No changes to the `events` table, `App\Models\Event`, its controllers, service, repository, resource, requests, views or routes. New classes, tables and storage folders are all prefixed or scoped to organizations. Before release, check that `git diff` shows none of those files and that `GET /api/v1/events` behaves as before.

## Build steps

Each step ends with its tests passing.

1. **Permissions.** Enum cases, groups, role grants, policy methods. Update the permission matrix and catalog tests.
2. **Data.** Enums, migrations, models, factories, organization relations.
3. **Events: read.** Repository, resource, list request, `index` and `show`, routes.
4. **Events: write.** Store and update requests, service rules, create, edit, delete, audit actions.
5. **Events: image.** Upload, replace and delete-with-record.
6. **Workshops.** Repeat steps 3 to 5 on the shared base, adding `facilitator_name` and required `capacity`.
7. **Finish.** Full test suite, route list check, update the API spec with the confirmed decisions.

## Tests

New feature tests in `tests/Feature/Organization`, one file for events and one for workshops, with `Storage::fake('public')` and frozen time.

- **Access:** `401` without a token; `403` for each role lacking the permission; `404` for another organization's record; suspended organization and expired contract are blocked.
- **Validation:** every field rule, each `format` combination on create and on `PATCH`, non-`https` URL, date order.
- **Rules:** every cell of the status table, `409` on ended records, unchanged past `starts_at` accepted.
- **Lists:** each filter, sort order, pagination `meta`, `per_page` above 100 rejected.
- **Images:** wrong type, over 5 MB, replacing deletes the old file, deleting the record deletes the file, and each failure row in the images table.
- **Dates:** offset input is stored as UTC.
- **Audit:** one correct entry per change, none when a request fails.

## Release

- Confirm which database is connected and get approval before running tests or migrations.
- Take a backup, then run the two migrations. They only add tables.
- Check that `php artisan storage:link` has been run on the server and that `APP_URL` is the public address, or `image_url` will not load.
- Check that PHP `upload_max_filesize` and `post_max_size`, and the web server body limit, allow more than 5 MB.
- Rebuild the route cache if the server uses one.

## Deferred

These need the spec's open questions answered first.

- Member endpoints to list, view and join published records.
- A registrations table, a real `registered_count`, and capacity enforcement when members join.
- Notifications on date, place or link changes, on cancel, and before deleting a record with registrations.
- Waitlists, repeating sessions and reporting.

**Dashboard impact:** until this is built, `registered_count` is always `0` and no one is notified of changes or cancellations.
