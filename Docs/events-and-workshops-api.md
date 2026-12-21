# Events and Workshops API

Endpoints an organization admin uses to create, edit and delete events and workshops from the dashboard. They are implemented for the admin side only. Members cannot see or join events and workshops yet (see [Not built yet](#not-built-yet)).

Both resources follow the same conventions as the other organization endpoints such as `/organizations/{organization}/members` and `/organizations/{organization}/redemption-codes`, with the differences listed under [Notes for dashboard developers](#notes-for-dashboard-developers).

- Base path: `/api/v1`.
- Authentication: the Organization Dashboard bearer token in the `Authorization` header. A mobile app token is rejected with `401`.
- IDs are numeric (bigint) integers, for example `{ "id": 42 }` and `/organizations/12/events/42`. A non-numeric ID in a path returns `404`.
- Lists are paginated with `page` and `per_page` (default 25, max 100) and return `{ data: [], links: {...}, meta: {...} }`. `meta` includes `current_page`, `last_page`, `per_page` and `total`, plus the other keys Laravel adds (`from`, `to`, `path`, `links`).
- Single records return `{ data: { ... } }`.
- Validation errors return `422` with `{ "message": "Invalid data provided.", "errors": { "field": ["..."] } }`.
- Dates are ISO 8601 strings in UTC. Show them in the organization's timezone (see [Dates and timezones](#dates-and-timezones)).

## Events keep the Organization Hub contract

Events share one table, one model and the RSVP table with the member Hub (`GET /organization/hub`, `POST /organization/events/{event}/rsvp`). To keep the Hub and its dashboard callers working, the **event** endpoints keep the Hub's original contract. Workshops use the contract described in the rest of this document. Where they differ, this section wins for events.

| | Events | Workshops |
| --- | --- | --- |
| Permissions | `readEvents` to list and show: `organization.view` as before, or `events.view` (members). `updateSettings` to create, edit, delete and upload an image; `events.manage` is not used | `workshops.view` and `workshops.manage` |
| `id` | string, for example `"42"` | integer |
| List | `{ data: [...] }`, every event, soonest first. No `links` or `meta`. `status`, `when` and `search` are optional filters | paginated, newest first |
| Show | `{ data: {...} }` | same |
| Edit | `PATCH` or `PUT` | `PATCH` |
| Delete | `200` with `{ "message": "Event deleted." }` | `204` |
| Order of checks | permission, then validation | validation, then permission |

**Event fields.** The Hub's fields come first and are unchanged: `id`, `organization_id`, `title`, `description`, `location`, `meeting_url`, `starts_at`, `ends_at`, `is_active`, `created_at`, `rsvp_count`. The newer fields follow: `category`, `format`, `capacity`, `image_url`, `status`, `registered_count`, `created_by`, `updated_at`. `registered_count` and `rsvp_count` are the same number: the RSVPs.

**Create.** The Hub's minimal body still works: `title` and `starts_at` are the only required fields. Fields that are sent are always checked strictly. Fields that are not sent get defaults:

| Field | Default |
| --- | --- |
| `description`, `location`, `meeting_url` | `null` |
| `ends_at` | one hour after `starts_at` |
| `is_active` | `true` |
| `format` | `hybrid` with a location and a link, `online` with only a link, otherwise `in_person` |
| `category` | `other` |
| `status` | `published` |
| `capacity` | `null` |

- `title` is up to 180 characters, `meeting_url` is any valid URL up to 500 characters (the Hub's column length), and `starts_at` and `ends_at` are any date the server can read (without a timezone they are read as UTC). Dates are stored in UTC.
- `ends_at` cannot be before `starts_at`.
- Sending `status` (`draft` or `published`) opts in to the stricter rule that the start must be in the future. Sending `format` opts in to its place rules: a location for `in_person` and `hybrid`, a link for `online` and `hybrid`.
- A start in the past is accepted when no `status` is sent, as the Hub always allowed.

**Edit.** Any subset of fields. On the Hub's fields nothing changed, and they stay editable after the event has ended. `ends_at` can still be `null`, meaning no end, as before. The newer fields follow the rules in this document: `status`, `format`, `category` and `capacity` cannot change once the event has ended (`409`), status changes follow the table below, the end must stay after the start, and `capacity` cannot go below the RSVPs.

**Visibility.** Members see an event in the Hub only while `is_active` is `true` **and** `status` is `published`, and can RSVP only to those. A draft or cancelled event is hidden whatever `is_active` says.

**Existing events.** The migration keeps every existing row, its `is_active` value and its RSVPs. Existing rows become `published` (so they stay visible exactly as before), `category` `other`, and `format` from their location and link. Their `ends_at` is not changed: an event with no end keeps none.

## What is the difference

| | Event | Workshop |
| --- | --- | --- |
| Purpose | Org-wide happening: talk, webinar, social, wellbeing day | Hands-on learning session run by a facilitator |
| Size | Usually large, capacity optional | Small group, capacity required |
| Extra details | Category | Facilitator name |

Events and workshops are separate: they have their own tables, IDs and URLs. An event's ID is not a valid workshop ID, and the other way round.

## Shared fields

Both events and workshops have these fields.

| Field | Type | Required | Rules |
| --- | --- | --- | --- |
| `id` | integer | read only | numeric ID |
| `title` | string | yes | 3 to 120 characters |
| `description` | string | yes | up to 5000 characters |
| `format` | enum | yes | `in_person`, `online`, `hybrid` |
| `location` | string or null | when `format` is `in_person` or `hybrid` | up to 255 characters. Saved as `null` when `format` is `online` |
| `meeting_url` | string or null | when `format` is `online` or `hybrid` | valid `https` URL, up to 2048 characters. Saved as `null` when `format` is `in_person` |
| `starts_at` | datetime | yes | ISO 8601 with a timezone, in the future on create (see [Dates and timezones](#dates-and-timezones)) |
| `ends_at` | datetime | yes | ISO 8601 with a timezone, after `starts_at` |
| `capacity` | integer or null | events: no, workshops: yes | 1 to 10000. Workshops can never be `null`. Cannot go below `registered_count` on edit |
| `image_url` | string or null | read only | public URL of the uploaded image, `null` until one is uploaded. Set by the image endpoint below |
| `status` | enum | yes | `draft`, `published`, `cancelled`. Create accepts only `draft` or `published` (see [Status changes](#status-changes)) |
| `registered_count` | integer | read only | number of members who signed up. Always `0` until member registration is built |
| `created_by` | `{ id, name }` or null | read only | admin who created it. `null` if that user has since been deleted |
| `created_at` | datetime | read only | UTC |
| `updated_at` | datetime | read only | UTC |

Read only fields are ignored if they are sent. Fields that are not listed here are ignored too.

## Event only fields

| Field | Type | Required | Rules |
| --- | --- | --- | --- |
| `category` | enum | yes | `wellbeing`, `social`, `learning`, `town_hall`, `other` |

## Workshop only fields

| Field | Type | Required | Rules |
| --- | --- | --- | --- |
| `facilitator_name` | string | yes | up to 120 characters |

## Event endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/organizations/{organization}/events` | List events |
| `POST` | `/organizations/{organization}/events` | Create an event |
| `GET` | `/organizations/{organization}/events/{event}` | Show one event |
| `PATCH` | `/organizations/{organization}/events/{event}` | Edit an event |
| `DELETE` | `/organizations/{organization}/events/{event}` | Delete an event |
| `POST` | `/organizations/{organization}/events/{event}/image` | Upload or replace the event image |

## Workshop endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/organizations/{organization}/workshops` | List workshops |
| `POST` | `/organizations/{organization}/workshops` | Create a workshop |
| `GET` | `/organizations/{organization}/workshops/{workshop}` | Show one workshop |
| `PATCH` | `/organizations/{organization}/workshops/{workshop}` | Edit a workshop |
| `DELETE` | `/organizations/{organization}/workshops/{workshop}` | Delete a workshop |
| `POST` | `/organizations/{organization}/workshops/{workshop}/image` | Upload or replace the workshop image |

Both sets of endpoints work the same way. Everything below applies to events and to workshops unless it says otherwise. There is no separate endpoint to remove an image: it is replaced by uploading another, and it is deleted with its event or workshop.

## Dates and timezones

- Send `starts_at` and `ends_at` as ISO 8601 date and time **with a timezone**: either `Z` or an offset such as `+11:00`. Fractional seconds are accepted. Examples: `2027-01-15T10:00:00Z`, `2027-01-15T21:00:00+11:00`, `2027-01-15T10:00:00.000Z`.
- A date and time without a timezone (`2027-01-15T10:00:00`), a date only, or text such as `tomorrow` is rejected with `422`. The error reads: "The start date must be an ISO 8601 date and time with a timezone, for example 2027-01-15T10:00:00Z."
- Every date is converted to **UTC** before it is checked and saved, and is stored to the second (fractions are dropped). Sending `2027-01-15T21:00:00+11:00` and `2027-01-15T10:00:00Z` saves the same moment.
- Responses always return UTC with fractional seconds, for example `2027-01-15T10:00:00.000000Z`.
- The dashboard shows dates in the organization's own timezone, which is the `timezone` field (an IANA name such as `Australia/Sydney`) of `GET /organizations/{organization}`. The API does not convert dates for display.
- "In the future" means later than the server's time at the moment of the request.

## Image upload

Create and edit stay JSON, and the image goes to its own endpoint so it can be sent as a file.

- Request: `multipart/form-data` with one field, `image`.
- Rules: required, a file of type JPG, JPEG, PNG or WebP, up to 5 MB (5120 KB, inclusive). The type is read from the file's contents, so renaming a file does not change it. GIF, SVG, PDF and other files are rejected with `422`.
- Response: `200` with the full record, `{ data: Event }` or `{ data: Workshop }`, with the new `image_url`.
- Storage: the public disk, in `organizations/{organization id}/events/` or `organizations/{organization id}/workshops/`. The file name is generated, never taken from the upload. `image_url` is that file's public address, built from the application's `APP_URL`.
- Uploading again replaces the old image, and the old file is deleted from storage once the new one is saved.
- Deleting the event or workshop also deletes its image file.
- An image can be added or replaced on a draft, published, cancelled or running record, but not on one that has ended (`409`).
- Changing an image is written to the audit log as an `.updated` entry whose `changed` list is `["image_path"]`.
- An image is optional: the API does not require one before publishing. The dashboard creates the record first, then uploads the image straight away. On edit it uploads only when the admin picks a new image.

If something fails, the record never points at a missing file:

| What fails | Result |
| --- | --- |
| Saving the new file | `500` with "The image could not be saved. Please try again." Nothing else changes. |
| The database change or audit entry | `500`. The new file is removed and the old image stays. |
| Removing the old file afterwards | The request still succeeds. The failure is logged and an unused file may remain. |
| Deleting the record | The record and its image both remain. If only the file removal fails afterwards, the record is deleted and the failure is logged. |

### List filters

Both list endpoints accept these query parameters, and use the same validation:

| Parameter | Values |
| --- | --- |
| `status` | `draft`, `published`, `cancelled` |
| `when` | `upcoming` (ends in the future, so it includes sessions running now) or `past` (has ended) |
| `search` | up to 120 characters. Matches anywhere in `title`, ignoring case. `%` and `_` are matched as ordinary characters |
| `page` | whole number, 1 or more |
| `per_page` | whole number, 1 to 100. Default 25 |

Order: with `when=upcoming`, by `starts_at` ascending. Otherwise, including `when=past` and no `when`, by `starts_at` descending. Records with the same start are ordered by ID in the same direction. Empty values are ignored. An invalid value returns `422`, for example "The status must be one of: draft, published, cancelled."

Each item in `data` has the same fields as a single record.

### Create

`POST` takes every writable field from the tables above and returns `201` with `{ data: Event }` or `{ data: Workshop }`.

The dates in the examples must be in the future when you try them.

Example event request:

```json
{
    "title": "Mental health awareness talk",
    "description": "A 45 minute talk with time for questions.",
    "category": "wellbeing",
    "format": "hybrid",
    "location": "Main office, room 3",
    "meeting_url": "https://meet.example.com/abc",
    "starts_at": "2027-01-15T21:00:00+11:00",
    "ends_at": "2027-01-15T21:45:00+11:00",
    "capacity": null,
    "status": "published"
}
```

Example event response (`201`):

```json
{
    "data": {
        "id": 42,
        "title": "Mental health awareness talk",
        "description": "A 45 minute talk with time for questions.",
        "category": "wellbeing",
        "format": "hybrid",
        "location": "Main office, room 3",
        "meeting_url": "https://meet.example.com/abc",
        "starts_at": "2027-01-15T10:00:00.000000Z",
        "ends_at": "2027-01-15T10:45:00.000000Z",
        "capacity": null,
        "image_url": null,
        "status": "published",
        "registered_count": 0,
        "created_by": { "id": 7, "name": "Aoife Byrne" },
        "created_at": "2026-12-01T09:00:00.000000Z",
        "updated_at": "2026-12-01T09:00:00.000000Z"
    }
}
```

Example workshop request:

```json
{
    "title": "Managing stress at work",
    "description": "Practical tools for spotting and handling stress.",
    "facilitator_name": "Aoife Byrne",
    "format": "in_person",
    "location": "Training room",
    "meeting_url": null,
    "starts_at": "2027-02-03T14:00:00Z",
    "ends_at": "2027-02-03T16:00:00Z",
    "capacity": 20,
    "status": "draft"
}
```

The workshop response has the same fields, with `facilitator_name` after `description` instead of `category`.

Example validation error (`422`):

```json
{
    "message": "Invalid data provided.",
    "errors": {
        "location": ["A location is required for in person and hybrid sessions."],
        "starts_at": ["The start date must be in the future."]
    }
}
```

### Edit

`PATCH` takes any subset of the writable fields and returns `200` with the updated record. An empty body, or one that changes nothing, returns `200` and is not written to the audit log. Fields that are not sent keep their values.

The same rules apply as on create, checked against the record **as it will be after the change**. For example, changing `format` to `hybrid` fails if the record has no `meeting_url`. Differences from create:

- `starts_at` is only checked against the current time when it is being changed. A running event can keep its past start.
- `status` accepts all three values, subject to [Status changes](#status-changes).
- Required fields cannot be sent as `null` or empty. This includes a workshop's `capacity` and `facilitator_name` and an event's `category`. Only `location`, `meeting_url` and an event's `capacity` may be `null`.
- A record whose `ends_at` has passed cannot be edited. This returns `409`.
- An admin can end a running record early by moving `ends_at` to a time in the past, as long as it stays after `starts_at`. The record then counts as ended, so any further edit returns `409`.
- A cancelled record can still be edited until it ends.
- Edits happen while the row is locked, so two admins changing the same record cannot overwrite each other's status.

### Status changes

| From | To `draft` | To `published` | To `cancelled` |
| --- | --- | --- | --- |
| `draft` | allowed | allowed if `starts_at` is in the future (otherwise `422` on `status`) | allowed |
| `published` | `409` | no change | allowed |
| `cancelled` | `409` | `409` | no change |

Cancelled is final. A change that is not allowed returns `409` with a message such as "A cancelled event cannot be changed to published." Setting `status` to `cancelled` is written to the audit log as a `.cancelled` entry, not `.updated`.

Members are not notified of changes or cancellations yet (see [Not built yet](#not-built-yet)).

### Delete

`DELETE` returns `204` with no body.

- A record is deleted straight away, whatever its status, including one that has ended.
- Its image file is deleted too, after the record has been removed.
- Because member registration is not built, there are no registrations to cancel or notify.

## Permissions

| Permission | Allows |
| --- | --- |
| `events.view` | List and show events |
| `events.manage` | Create, edit and delete events, and upload their image |
| `workshops.view` | List and show workshops |
| `workshops.manage` | Create, edit and delete workshops, and upload their image |

Who can do what. Events are read with `organization.view` or `events.view` and changed with `organization.settings.update` (see [Events keep the Organization Hub contract](#events-keep-the-organization-hub-contract)):

| Role | Events: view | Events: change | Workshops: view | Workshops: change |
| --- | --- | --- | --- | --- |
| Pivot Super Admin | yes | yes | yes | yes |
| Pivot Support | yes | no | yes | no |
| Organization Owner | yes | yes | yes | yes |
| Organization Admin | yes | yes | yes | yes |
| Organization Analyst | yes (through `organization.view`) | no | published only | no |
| Organization Member | published only | no | published only | no |

A caller without the permission gets `403`, for example "You do not have permission to manage this organization's events." The same applies to workshops. See [Order of checks](#order-of-checks): a caller without the permission who also sends invalid data gets `422`, not `403`.

Organization roles only apply inside their own organization. Pivot staff are not blocked by the organization's status. For a suspended organization or one whose contract has expired:

- An admin who has no other usable organization gets `403` "You do not have access to the Organization Dashboard." because the dashboard is closed to them.
- An admin who also administers another active organization can still sign in. For the suspended or expired one they get `403` "This organization is suspended." or "This organization's contract has expired."

## Member (read-only) access

A member is a user with an **active** membership who holds no Owner, Admin or Analyst role in that organization and is not Pivot staff. `ORG_MEMBER` grants only `events.view`, `workshops.view` and `notices.view` (notices: see [Organization Notices API](organization-notices-api.md)). The membership itself makes someone a member; no `ORG_MEMBER` role assignment is needed.

- **Routes.** Members may call only `GET …/events`, `GET …/events/{event}`, `GET …/workshops` and `GET …/workshops/{workshop}`, plus the two notice `GET` routes. These routes use the tenant check in `member` mode (`organization.tenant:member`). Every other organization route, including every create, edit, delete and image route, keeps the normal tenant check, so a member gets `403` "You do not have access to this organization." before any policy or validation runs.
- **What members see.** No drafts. For events, also nothing hidden from the member Hub (`is_active` false). `published` and `cancelled` records are listed. `?status=draft` returns an empty list. A hidden record answers `404` "Event not found." or "Workshop not found.", exactly like a missing one.
- **No creator.** The `created_by` field is left out of every record a member receives.
- **Everyone else is unchanged.** Owners, Admins, Analysts and Pivot staff see drafts and `created_by` as before. An Analyst now also reads the workshop list and a workshop, but only **published** ones and without `created_by` (like a member); an Analyst still sees events as before. An Analyst who is also an active member keeps exactly the Analyst permissions.
- **Signing in.** Members are never sent a password. A member uses forgot-password: `POST /organization/auth/forgot-password` creates their dashboard account (without a password) if they have none, and emails a 6-digit code; `POST /organization/auth/reset-password` with that code sets the first password. Accounts with a dashboard role that are still pending setup keep receiving the setup link.
- **Losing access.** A suspended, deactivated or expired membership, or a suspended, expired or removed organization, ends dashboard access at the next request (`403` "You do not have access to the Organization Dashboard.").

## Order of checks

Each request passes these checks in order, and the first one that fails decides the response:

1. **Token.** Missing, invalid or non-dashboard token: `401`.
2. **Dashboard access.** The user cannot use the dashboard at all: `403`.
3. **Record lookup.** A non-numeric ID, an unknown organization, or an event or workshop that does not exist in this organization: `404`.
4. **Organization access.** A user with no link to the organization gets `404` "Organization not found." A suspended or expired organization is refused with `403` as described above.
5. **Request validation.** Types, lengths, allowed values and date formats, and for create also the rules between fields (such as a location being required): `422`. This happens **before** the permission check.
6. **Permission.** The role lacks `events.view`, `events.manage`, `workshops.view` or `workshops.manage`: `403`.
7. **Record rules, checked on the saved record while it is locked.** The record has ended: `409`. The status change is not allowed: `409`. On an edit, the rules between fields applied to the resulting record, and publishing a draft that has already started: `422`.

What this means in practice:

- A caller without permission who sends invalid data sees `422`. With valid data they see `403`. This is the same as the other organization endpoints.
- A request to an ended record with an invalid value (for example a title that is too short, or an image that is not allowed) gets `422`. With valid values it gets `409`. An edit to an ended record that only breaks a rule between fields, such as changing `format` to `hybrid` without a link, gets `409`.
- `DELETE` has no body, so it goes straight from the permission check to the delete.

## Errors

| Status | When | Message |
| --- | --- | --- |
| `401` | Missing, invalid or non-dashboard token | "Unauthenticated." |
| `403` | The user has no dashboard access, including admins of only a suspended or expired organization | "You do not have access to the Organization Dashboard." |
| `403` | The role lacks the permission | "You do not have permission to view this organization's events." or "...to manage this organization's events." (the same for workshops) |
| `403` | The organization is suspended or expired, and the admin can still use another organization | "This organization is suspended." or "This organization's contract has expired." |
| `404` | The user has no link to the organization | "Organization not found." |
| `404` | The record does not exist, or belongs to another organization | "Event not found." or "Workshop not found." |
| `404` | The ID in the path is not a number | "Requested endpoint was not found." |
| `409` | The record has ended and an edit or image upload is attempted | "This event has ended and can no longer be edited." (or workshop) |
| `409` | The status change is not allowed | "A cancelled event cannot be changed to published." |
| `422` | Invalid input | "Invalid data provided." with `errors` per field |
| `500` | The image could not be saved | "The image could not be saved. Please try again." |
| `500` | Any other server failure | "Unexpected server error. Please try again later." |

The other `422` messages for the cross-field rules are:

- "A location is required for in person and hybrid sessions."
- "A meeting link is required for online and hybrid sessions."
- "The start date must be in the future."
- "The end date must be after the start date."
- "A draft whose start date has passed cannot be published."
- "The capacity cannot be lower than the number of registered members."

## Audit log

Every change writes an entry, in the same transaction as the change, with `title` in the metadata. Read them with the existing `GET /organizations/{organization}/audit-logs` endpoint, which accepts these actions as a filter.

- `organization_event.created`, `organization_event.updated`, `organization_event.cancelled`, `organization_event.deleted`
- `organization_workshop.created`, `organization_workshop.updated`, `organization_workshop.cancelled`, `organization_workshop.deleted`

The target type is `organization_event` or `organization_workshop`, and the target ID is the record's ID. An `.updated` entry also has a `changed` list in its metadata with the names of the fields that changed, for example `{ "title": "Managing stress", "changed": ["facilitator_name", "capacity"] }`. A failed request writes nothing.

## Notes for dashboard developers

- **Single records are wrapped in `data`**, as this document says. Several other organization endpoints, for example `GET /organizations/{organization}`, return a single record without `data`. Events and workshops are deliberately different.
- **Dates need a timezone.** Always send `Z` or an offset, and convert the displayed value with the organization's `timezone`.
- **No registrations yet.** `registered_count` is `0`, and nothing is sent to members when a record changes.
- **Members.** Show the Events and Workshops pages when `GET /organization/me` lists `events.view` or `workshops.view` for the organization, and show create, edit, delete and image controls only with `organization.settings.update` (events) or `workshops.manage` (workshops). A member's `/me` has `roles: ["ORG_MEMBER"]` and only those two permissions; hide every other section. Member records have no `created_by`. A member who has never signed in has no password: point them to forgot-password.
- **Image URLs** depend on `APP_URL` and the public storage link on the server. The web server and PHP must allow uploads larger than 5 MB.

## Not built yet

These are part of the original plan but are not implemented, and need the open questions below answered first:

- Member joining. Members can now list and view events and workshops in the dashboard (see [Member (read-only) access](#member-read-only-access)), but cannot register for them there. Cancelled records are shown to every member, not only registered ones, because there are no registrations yet.
- Member registration, a real `registered_count`, and capacity checks when members join.
- Notifications to registered members when the start, end, format, location or meeting link of a published record changes, when it is cancelled, and before a published record with registrations is deleted.
- When that is built, deleting a published record that has registrations should cancel it first and notify the registered members, and a draft or a record with no registrations is still deleted straight away.

## Open questions

- Should members register in the mobile app, and does the dashboard need to see the list of registered members?
- Should workshops support a waitlist when they are full?
- Should events and workshops support repeating sessions, for example a weekly workshop series?
- Should published records count towards the organization's reports?
