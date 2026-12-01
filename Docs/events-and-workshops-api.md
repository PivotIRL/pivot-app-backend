# Events and Workshops API

Endpoints the Pivot API needs so an organization admin can create, edit and delete events and workshops from the dashboard.

Both resources follow the same conventions as the existing organization endpoints such as `/organizations/{organization}/members` and `/organizations/{organization}/redemption-codes`:

- Bearer token in the `Authorization` header.
- Lists are paginated with `page` and `per_page` (max 100) and return `{ data: [], meta: { current_page, last_page, per_page, total } }`.
- Single records return `{ data: { ... } }`.
- Validation errors return `422` with `{ message, errors: { field: ["..."] } }`.
- Dates are ISO 8601 strings in UTC. Show them in the organization timezone.

## What is the difference

| | Event | Workshop |
| --- | --- | --- |
| Purpose | Org-wide happening: talk, webinar, social, wellbeing day | Hands-on learning session run by a facilitator |
| Size | Usually large, capacity optional | Small group, capacity required |
| Extra details | Category | Facilitator name |

## Shared fields

Both events and workshops have these fields.

| Field | Type | Required | Rules |
| --- | --- | --- | --- |
| `id` | string (uuid) | read only | |
| `title` | string | yes | 3 to 120 characters |
| `description` | string | yes | up to 5000 characters |
| `format` | enum | yes | `in_person`, `online`, `hybrid` |
| `location` | string or null | when `format` is `in_person` or `hybrid` | up to 255 characters |
| `meeting_url` | string or null | when `format` is `online` or `hybrid` | valid `https` URL |
| `starts_at` | datetime | yes | must be in the future on create |
| `ends_at` | datetime | yes | after `starts_at` |
| `capacity` | integer or null | events: no, workshops: yes | 1 to 10000, cannot go below `registered_count` on edit |
| `image_url` | string or null | read only | public URL of the uploaded image, set by the image endpoint below |
| `status` | enum | yes | `draft`, `published`, `cancelled` |
| `registered_count` | integer | read only | number of members who signed up |
| `created_by` | `{ id, name }` | read only | admin who created it |
| `created_at` | datetime | read only | |
| `updated_at` | datetime | read only | |

Every member of the organization can see and join a published record. Members only see records with status `published`. A `draft` is visible to admins only. A `cancelled` record stays visible to registered members with a cancelled label.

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

### Image upload

Every event and workshop needs an image. Create and edit stay JSON, and the image goes to its own endpoint so it can be sent as a file.

- Request: `multipart/form-data` with one field, `image`.
- Rules: required, JPG, PNG or WebP, up to 5 MB.
- Response: `200` with the full record, `{ data: Event }` or `{ data: Workshop }`, with the new `image_url`.
- Uploading again replaces the old image, and the old file is deleted from storage.
- Deleting the event or workshop also deletes its image file.

The dashboard creates the record first, then uploads the image straight away. On edit it uploads only when the admin picks a new image.

### List filters

Both list endpoints accept these query parameters:

| Parameter | Values |
| --- | --- |
| `status` | `draft`, `published`, `cancelled` |
| `when` | `upcoming` (ends in the future) or `past` |
| `search` | matches `title` |
| `page`, `per_page` | pagination |

Upcoming records are sorted by `starts_at` ascending, past records by `starts_at` descending.

### Create

`POST` takes every writable field from the tables above and returns `201` with `{ data: Event }` or `{ data: Workshop }`.

Example event request:

```json
{
    "title": "Mental health awareness talk",
    "description": "A 45 minute talk with time for questions.",
    "category": "wellbeing",
    "format": "hybrid",
    "location": "Main office, room 3",
    "meeting_url": "https://meet.example.com/abc",
    "starts_at": "2027-01-15T10:00:00Z",
    "ends_at": "2027-01-15T10:45:00Z",
    "capacity": null,
    "status": "published"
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

### Edit

`PATCH` takes any subset of the writable fields and returns `200` with the updated record. The same rules apply as on create, except `starts_at` may stay in the past when it is not changed.

- A record whose `ends_at` has passed cannot be edited. Return `409`.
- Changing `starts_at`, `ends_at`, `format`, `location` or `meeting_url` of a published record notifies registered members.
- Setting `status` to `cancelled` notifies registered members. A cancelled record cannot go back to `published`.

### Delete

`DELETE` returns `204`.

- A `draft` record, or a record with no registrations, is deleted straight away.
- A `published` record that has registrations is cancelled first and the registered members are notified, then it is deleted.

## Permissions

New permissions for the admin roles:

| Permission | Allows |
| --- | --- |
| `events.view` | List and show events |
| `events.manage` | Create, edit and delete events |
| `workshops.view` | List and show workshops |
| `workshops.manage` | Create, edit and delete workshops |

Return `403` when the admin does not have the permission.

## Audit log

Write an audit log entry for every change, with `title` in the metadata:

- `organization_event.created`, `organization_event.updated`, `organization_event.cancelled`, `organization_event.deleted`
- `organization_workshop.created`, `organization_workshop.updated`, `organization_workshop.cancelled`, `organization_workshop.deleted`

## Open questions

- Should members register in the mobile app, and does the dashboard need to see the list of registered members?
- Should workshops support a waitlist when they are full?
- Should events and workshops support repeating sessions, for example a weekly workshop series?
- Should published records count towards the organization's reports?
