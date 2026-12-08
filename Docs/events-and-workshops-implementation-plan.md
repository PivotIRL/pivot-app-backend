# Events and Workshops: implementation plan

Plan, and record of what was built, for [events-and-workshops-api.md](events-and-workshops-api.md) inside the existing `app/Organization` module. The API spec describes the endpoints; this document describes how they are built and how the work went.

## Progress

Steps 1 to 6 are implemented, tested and committed. Step 7 (documentation) is written, verified against the code, tested and committed. All seven steps are pushed to GitHub.

| Step | What | Status | Commit | Full suite after |
| --- | --- | --- | --- | --- |
| 1 | Permissions | Done, tested, committed | `ee8d3d9` | 542 passed |
| 2 | Data: tables, models, factories | Done, tested, committed | `ee8d3d9` | 550 passed |
| 3 | Events: list and show | Done, tested, committed | `ee8d3d9` | 571 passed |
| 4 | Events: create, edit, delete | Done, tested, committed | `ee8d3d9` | 617 passed |
| 5 | Events: image upload, replace, delete | Done, tested, committed | `546203b` | 650 passed |
| 6 | Workshops | Done, tested, committed | `2a53d7a` | 691 passed |
| 7 | Documentation and final checks | Done, verified, tested, committed and pushed | `b2ecbe9` | 691 passed |

Steps 1 to 4 share one commit because they were committed together after review.

All test runs were against a throwaway PostgreSQL server (port 55432, database `pivot_scratch`), never against a real local, staging or production database. All commits (`ee8d3d9`, `546203b`, `2a53d7a`, `b2ecbe9`) have been pushed to `feature/organization-dashboard-improvements` on GitHub.

**Step 7**

- Done: the API spec was checked against the code and rewritten to match (numeric IDs, required timezone, UTC storage, shared list behaviour, permissions by role, status table, image handling, error table, what is not built). This plan was brought up to date.
- Done: the route table was checked against the application. All 12 routes are registered with the sign-in, dashboard and tenant middleware.
- Done: the order of checks was verified in the framework and application code, and observed on a real run of the API (about 40 requests across the roles, organizations and states). Validation does run before the permission check. The observed results are in the spec's "Order of checks" section.
- Done: that run found two errors in the first draft of the spec, now corrected: an admin of only a suspended or expired organization gets "You do not have access to the Organization Dashboard." rather than "This organization is suspended."; and a missing token returns "Unauthenticated." The suspended and expired messages appear only for an admin who can still use another active organization.
- Done: final full-suite run after the documents were written, 691 passed with 3812 assertions. No code or tests changed in Step 7, so this matches the result after Step 6.
- Done: the documents were committed as `b2ecbe9` and pushed to GitHub.

## Scope

**In scope:** the 12 dashboard endpoints (list, create, show, edit, delete and image upload, for events and for workshops), list filters, four permissions, audit logging and tests.

**Not in scope:**

- Member registration, member-facing endpoints and member notifications. The spec defines no way for a member to see or join a record (see [Deferred](#deferred)).
- The existing app-wide `events` table, its API (`GET events`) and its admin panel. These stay unchanged, and no file of that feature was touched.

## Requirements

1. Dates and times are stored in UTC and displayed in the organization's timezone.
2. A storage or database failure during image replacement or deletion must not leave a record pointing at a missing file.
3. Member registration, capacity enforcement and notifications can be added later without major architectural changes.
4. The existing app-wide events feature stays completely unchanged.
5. The code follows the existing Organization module architecture and conventions.

## Confirmed decisions

| # | Question | Decision |
| --- | --- | --- |
| 1 | The spec said `id` is a UUID, but organization IDs and routes are numeric. | Use numeric IDs. The spec is corrected. |
| 2 | Reuse the existing `events` table? | No. Add `organization_events` and `organization_workshops`. |
| 3 | Can a cancelled record go back to `draft`? | No. `cancelled` is final, otherwise draft is a way back to published. |
| 4 | Can a published record go back to `draft`? | No. Cancel or delete it instead. |
| 5 | Can a record be created as `cancelled`? | No. Create accepts `draft` or `published`. |
| 6 | Can a draft whose `starts_at` has passed be published? | No. Return `422`. |
| 7 | "Every record needs an image", but the image is uploaded after create. Must publishing require one? | No. The API does not enforce it. |
| 8 | Can the image of an ended record be replaced? | No. Return `409`, the same as edit. |
| 9 | Can an ended record be deleted? | Yes. |
| 10 | Which roles get the new permissions? | Owner and Admin get all four. Pivot Super Admin gets all. Pivot Support gets the two view permissions. Analyst and Member get none. **Changed 2026-12-07:** Member gets the two view permissions (read only, published records, no creator); Analyst is unchanged. See "Member (read-only) access" in events-and-workshops-api.md. **Extended 2026-12-08 to Organization Notices:** new `notices.view` (Owner, Admin, Super Admin, Support, Member) and `notices.manage` (Owner, Admin, Super Admin). Members read only published, unexpired notices, the same as the mobile Hub; Analyst still reads notices through `organization.view`. See organization-notices-api.md. |
| 11 | Must dates include a timezone? | Yes. `Z` or an offset is required, and values without one are rejected. Dates are converted to UTC. |
| 12 | Can an admin end a running record early? | Yes, by moving `ends_at` to a past time that is still after `starts_at`. The record is then ended and locked (`409` on edits). |
| 13 | Single records inside `data`? | Yes, as the spec says. The app turns wrapping off globally, so events and workshops turn it back on for their own resources. |

## Design

### Data

Two tables with the same shared columns:

- `organization_events` already exists. The Organization Hub migration `2026_11_29_000001_create_organization_hub_tables` creates it (with its RSVP table). The migration `2026_12_01_000001_extend_organization_events_table` only adds the five missing columns to it: `category`, `format`, `capacity`, `image_path` and `status`. Every other event column below comes from the Hub migration.
- `organization_workshops` is new, created by `2026_12_01_000002_create_organization_workshops_table`.

Where the two differ, the table says so.

| Column | Type | Notes |
| --- | --- | --- |
| `id` | bigint | |
| `organization_id` | foreign key | cascades on delete |
| `title` | events: string(180). Workshops: string(120) | |
| `description` | text | |
| `format` | string(20) | enum cast |
| `location` | string, nullable | |
| `meeting_url` | events: string(500), nullable. Workshops: string(2048), nullable | |
| `starts_at`, `ends_at` | timestamp | stored in UTC, to the second |
| `capacity` | unsigned integer | nullable for events, required for workshops |
| `image_path` | string, nullable | `image_url` is built from this |
| `status` | string(20) | enum cast |
| `created_by` | foreign key to users, nullable | set to null if the user is deleted |
| `created_at`, `updated_at` | timestamp | |

- Events add `category`. Workshops add `facilitator_name`.
- Indexes: the extend migration adds no index to `organization_events`, which keeps only the Hub's `(organization_id, is_active, starts_at)` index. The workshops table has its own indexes on `(organization_id, status, starts_at)` and `(organization_id, ends_at)`.
- The database has no check constraints. The allowed values of `format`, `status` and `category` and the capacity limits are enforced by the application.
- `registered_count` is **not** a column. The resource returns `0` from one model method, `registeredCount()`, which a registrations table can back later.

### Dates and timezones

- The application timezone is `UTC`.
- Input must be ISO 8601 with a timezone (`Z` or an offset), with optional fractional seconds. It is converted to UTC before it is checked against the current time and before it is saved, and fractions are dropped.
- Responses return UTC, for example `2027-01-15T10:00:00.000000Z`. The dashboard converts them using the organization's `timezone`, which `GET /organizations/{organization}` already returns.
- Any text the server writes for people in future, such as notifications, should format dates in the organization's `timezone`.

### Code layout

All paths are under `app/Organization`. Shared code is written once and used by both types.

| Layer | Shared | Events | Workshops |
| --- | --- | --- | --- |
| Migrations | | one table | one table |
| Enums | `ActivityFormat`, `ActivityStatus`, `ActivityTimeframe` | `EventCategory` | |
| Models | `Concerns/IsOrganizationActivity` (casts, relations, scopes, `registeredCount()`) | `OrganizationEvent` | `OrganizationWorkshop` |
| Factories | `Database/Factories/Concerns/HasActivityStates` | `OrganizationEventFactory` | `OrganizationWorkshopFactory` |
| Repositories | `OrganizationActivityRepository` and its interface (list, create, lock, save, delete, image path) | `OrganizationEventRepository` and interface | `OrganizationWorkshopRepository` and interface |
| Services | `OrganizationActivityService` (list, show, create, edit, delete, replace image), `OrganizationActivityRules` (cross-field rules and date handling), `OrganizationActivityImageStorage` | `OrganizationEventService` | `OrganizationWorkshopService` |
| Requests | `ListOrganizationActivitiesRequest`, `StoreOrganizationActivityRequest`, `UploadOrganizationActivityImageRequest`, `Concerns/IsPartialActivityUpdate` | `StoreOrganizationEventRequest`, `UpdateOrganizationEventRequest` | `StoreOrganizationWorkshopRequest`, `UpdateOrganizationWorkshopRequest` |
| Resources | `OrganizationActivityResource` | `OrganizationEventResource` | `OrganizationWorkshopResource` |
| Controllers | | `OrganizationEventController` | `OrganizationWorkshopController` |

Existing files that were changed:

- `Routes/api.php`: the routes inside the `organizations/{organization}` group, and `event` and `workshop` in its numeric `where` list.
- `Models/Organization.php`: `events()` and `workshops()`. These names let `scopeBindings()` return `404` for another organization's record.
- `Enums/OrganizationPermission.php`: four cases, with group, label, description and denied message.
- `Enums/OrganizationPermissionGroup.php`: `EVENTS` and `WORKSHOPS`.
- `Enums/OrganizationRole.php`, `Enums/PivotRole.php`: the grants (decision 10).
- `Policies/OrganizationPolicy.php`: `viewEvents`, `manageEvents`, `viewWorkshops`, `manageWorkshops`.
- `Enums/AuditAction.php`: the eight actions.
- `OrganizationServiceProvider.php`: repository bindings and morph map entries (`organization_event`, `organization_workshop`).
- `Exceptions/OrganizationActionException.php`: ended record, invalid status change, image not saved.
- `Exceptions/OrganizationApiExceptionRenderer.php`: "Event not found." and "Workshop not found."
- `Http/Requests/Concerns/HasOrganizationValidationMessages.php`: readable names and messages for the new fields.
- `Docs/B2_Roles_Tenant_Isolation_and_Audit.md`: the permission matrix and policy list.

### Rules that need care

**Validation.** Field rules (type, length, enum, `https`, date format) are in the requests. Rules that depend on several fields live in one place, `OrganizationActivityRules`, which create uses on the submitted values and edit uses on the record as it will be after the change, while the row is locked.

| Rule | Behaviour |
| --- | --- |
| `format` is `online` | `location` is saved as null |
| `format` is `in_person` | `meeting_url` is saved as null |
| `meeting_url` | `https` only |
| `starts_at` | must be in the future on create, and on edit only when it changes |
| `ends_at` | after the resulting `starts_at`. May be moved into the past on edit (decision 12) |
| Dates | timezone required, converted to UTC |
| `capacity` | 1 to 10000, never below `registered_count`. Required for workshops |
| Read-only fields in the body | ignored |

**Status changes**

| From | To `draft` | To `published` | To `cancelled` |
| --- | --- | --- | --- |
| `draft` | allowed | allowed if `starts_at` is in the future (`422`) | allowed |
| `published` | `409` | allowed (no change) | allowed |
| `cancelled` | `409` | `409` | allowed (no change) |

A cancelled record can still have its other fields edited until it ends.

**Ended records.** If `ends_at` is now or earlier, edit and image upload return `409`. The check is repeated under the row lock, so a record that ends during the request is also refused.

**Lists.** One request class and one query serve both types.

- Filters: `status`, `when`, `search`, `page`, `per_page` (default 25, max 100).
- `when=upcoming` means `ends_at` is after now, sorted by `starts_at` ascending. Otherwise, including `when=past`, the sort is `starts_at` descending. `id` is the second sort key in the same direction.
- `search` matches `title` ignoring case, with `%` and `_` treated as plain text.
- The creator is loaded with the list, to avoid one query per row.

**Images**

- `image`: required, JPG, JPEG, PNG or WebP, up to 5 MB, judged by file contents.
- Stored on the `public` disk under `organizations/{organization}/events` or `/workshops`, with a generated file name.

Files cannot be part of a database transaction, so the order is chosen so that the worst outcome is an unused file, never a broken image.

| Step that fails | Replace | Delete |
| --- | --- | --- |
| Saving the new file | `500`. Record and old image unchanged. | Not applicable |
| Database change or audit entry | Transaction rolls back and the new file is removed. Old image unchanged. | Transaction rolls back. Record and image unchanged. |
| Removing the old file afterwards | Request succeeds. The failure is logged. | Request succeeds. The failure is logged. |

- The `public` disk is set not to throw, so the result of every store and delete call is checked.
- The row is locked while replacing or deleting, so two uploads cannot lose track of a file.
- Old files are removed only after the transaction has committed.
- If the record cannot be checked after a failed commit (for example the connection dropped), the new file is kept rather than risk a missing file.
- Only paths under `organizations/` can be deleted.
- An unused file can remain if a removal fails or the process stops midway. There is no cleanup job in this phase.

**Delete.** With no registrations yet, every delete is immediate and returns `204`. The "cancel and notify first" path is added with registration.

**Audit**

- Each entry is written in the same transaction as the change, with `title` in the metadata.
- An edit also records the `changed` field names. An edit that changes nothing writes nothing.
- A change to `cancelled` writes `.cancelled` instead of `.updated`.
- An image upload writes `.updated` with `changed` set to `["image_path"]`.

### Room for the next phase

Nothing for registration or notifications is built now. These choices keep it additive:

- All changes go through the service, so cancel, reschedule and delete each have one place to send notifications from, after commit.
- `registered_count` comes from one model method, which a registrations table can back later.
- The capacity rule already compares against `registered_count`. Registration will check capacity while holding the same row lock.
- Separate tables with numeric IDs let registration tables reference them directly.
- Delete has one service method, where "cancel and notify first" can be added.

### Existing app-wide events

No changes to the `events` table, `App\Models\Event`, its controllers, service, repository, resource, requests, views or routes. New classes, tables and storage folders are all prefixed or scoped to organizations. Every commit was checked to confirm none of those files appears in it. This was a file check only: that feature has no automated tests, and its endpoint was not called.

## Build steps

Each step ended with its tests passing.

1. **Permissions.** Enum cases, groups, role grants, policy methods. Permission matrix and catalog tests updated.
2. **Data.** Enums, migrations, models, factories, organization relations.
3. **Events: read.** Repository, resource, list request, `index` and `show`, routes.
4. **Events: write.** Store and update requests, service rules, create, edit, delete, audit actions.
5. **Events: image.** Upload, replace and delete-with-record.
6. **Workshops.** Steps 3 to 5 repeated on the shared base, adding `facilitator_name` and required `capacity`.
7. **Finish.** Update the API spec and this plan; check the route list; run a final full suite. The documents, route check, final suite run and commit (`b2ecbe9`) are done and pushed.

## Tests

New feature tests are in `tests/Feature/Organization`, using a faked `public` disk and fixed time where it matters.

| File | Covers |
| --- | --- |
| `OrganizationActivityDataTest` | Casts, relations, upcoming and past scopes, status rules |
| `OrganizationEventReadTest` | Access, tenant isolation, response fields, filters, sort, search, pagination |
| `OrganizationEventWriteTest` | Create, edit, delete, validation, status changes, ended and early-ended records, audit entries, dates with an offset stored as UTC |
| `OrganizationEventImageTest` | Upload types and limits, hostile names, replacement, ended records, storage and database failures, deletion with the record |
| `OrganizationWorkshopTest` | What is specific to workshops: routes, permissions, required capacity and facilitator, audit names, the workshops image folder, plus the shared behaviour end to end |

Existing tests were updated for the new permissions (`PermissionMatrixTest`, `RolePermissionCatalogTest`) and for the two extra tables with a foreign key to organizations (`OrganizationIdConversionTest`).

Not covered by an automated test: the final dashboard integration, behaviour against the real storage disk, and two requests changing the same record at the same moment (the row lock is in place but only exercised by single requests).

## Reconciliation with the Organization Hub (staging)

`origin/staging` gained an Organization Hub (`bf53239`) with its own `OrganizationEvent` model, `organization_events` table, controller, routes and member RSVPs. Merging this work meant keeping one model and one table. The decisions:

| Topic | Decision |
| --- | --- |
| Table | Keep the Hub's `2026_11_29` create migration untouched. This work's own create-table migration became `2026_12_01_000001_extend_organization_events_table`, which adds the five columns (and fills `format` for existing rows) without changing any existing column or value. Workshops keep their own new table. |
| `is_active` | Kept. It is still the Hub's visibility switch. Members see an event while `is_active` and `status = published`. |
| Existing rows | Become `published`, category `other`, format guessed from location and link. Their other values are not changed: an event with no `ends_at` keeps none, which the code treats as an event that has not ended. New events created without an `ends_at` default to one hour after the start. RSVPs are untouched. |
| API contract | Events keep the Hub contract (permissions, string IDs, unpaginated list, `200` delete, minimal create body with defaults). Newer fields, a show route and an image route are additions. Workshops are unchanged. |
| Hub payload | `toApiArray()` is unchanged, so the mobile Hub response is exactly as before. The dashboard uses `toDashboardArray()` (Hub fields first, then the new ones). |
| `registered_count` | The RSVP count, through the existing `registeredCount()` method. Capacity is not enforced when members RSVP yet. |
| Ended events | Edits to the Hub's fields stay allowed. `status`, `format`, `category`, `capacity` and the image are locked after the end. |
| Permissions | `events.view` and `events.manage` still exist in the catalog but the event endpoints do not use them. |

Changed for this: the event model, controller, service (`OrganizationEventService` overrides edit and lists), `OrganizationEventInput` (validation and defaults), the Hub controller (two `status` checks), `Organization` model, routes, and the event tests. Added: `OrganizationEventHubCompatibilityTest`. Removed: the event resource and the two event request classes.

## Release

- Confirm which database is connected and get approval before running tests or migrations.
- The two migrations have so far only been run against throwaway test databases. Take a backup, then run them. They only add tables.
- Check that `php artisan storage:link` has been run on the server and that `APP_URL` is the public address, or `image_url` will not load.
- Check that PHP `upload_max_filesize` and `post_max_size`, and the web server body limit, allow more than 5 MB.
- Rebuild the route cache if the server uses one.
- Tell the dashboard team that dates must include a timezone and that single records are inside `data`.

## Deferred

These need the spec's open questions answered first.

- Member endpoints to list, view and join published records.
- A registrations table, a real `registered_count`, and capacity enforcement when members join.
- Notifications on date, place or link changes, on cancel, and before deleting a record with registrations.
- Waitlists, repeating sessions and reporting.

**Dashboard impact:** until this is built, `registered_count` is always `0` and no one is notified of changes or cancellations.
