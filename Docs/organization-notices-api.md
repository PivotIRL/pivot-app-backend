# Organization Notices API (dashboard)

Organization notices are short messages an organization posts to its own members. Members read them in the mobile Organization Hub and, read-only, in the Organization Dashboard.

Organization notices are **not** Global Announcements. Global Announcements are Pivot-wide, managed elsewhere, and are not affected by anything on this page.

All paths below are under `/api/v1/organizations/{organization}`, need a dashboard token, and pass the organization tenant check.

## Endpoints

| Method | Path | Policy | Who |
| --- | --- | --- | --- |
| `GET` | `/notices` | `readNotices` | Everyone who can read notices (see below) |
| `GET` | `/notices/{notice}` | `readNotices` | Everyone who can read notices |
| `POST` | `/notices` | `manageNotices` | Owner, Admin, Pivot Super Admin |
| `PUT` / `PATCH` | `/notices/{notice}` | `manageNotices` | Owner, Admin, Pivot Super Admin |
| `DELETE` | `/notices/{notice}` | `manageNotices` | Owner, Admin, Pivot Super Admin |

`GET /notices/{notice}` is new. It returns `{"data": {…}}` with the same fields as one item of the list. The notice must belong to the organization in the path; otherwise it answers `404`.

The two `GET` routes use the tenant check in `member` mode (`organization.tenant:member`). The write routes keep the normal tenant check.

## Permissions

| Permission | Allows |
| --- | --- |
| `notices.view` | List and show notices |
| `notices.manage` | Create, edit and delete notices |

- `readNotices` allows `organization.view` **or** `notices.view`. This keeps the Analyst's existing access, which comes through `organization.view`.
- `manageNotices` allows `notices.manage`. Every role that could write notices before (through `organization.settings.update`) holds `notices.manage`, and no other role does.

| Role | View | Create, edit, delete |
| --- | --- | --- |
| Pivot Super Admin | yes, all notices | yes |
| Pivot Support | yes, all notices | no |
| Organization Owner | yes, all notices | yes |
| Organization Admin | yes, all notices | yes |
| Organization Analyst | yes, all notices (through `organization.view`) | no |
| Organization Member | published and unexpired only | no |

## Member (read-only) access

A member is a user with an **active** membership who holds no Owner, Admin or Analyst role in that organization and is not Pivot staff. `ORG_MEMBER` grants `events.view`, `workshops.view` and `notices.view`.

- **What members see.** Exactly what the mobile Hub shows them: notices that are published (no `published_at`, or one that has passed) and not expired (no `expires_at`, or one still ahead). The dashboard and the Hub share one query scope, `OrganizationNotice::publishedAndUnexpired()`, so the two cannot drift apart.
- **Hidden notices.** A scheduled or expired notice answers `404` "Resource not found.", exactly like a notice that does not exist.
- **No writing.** `POST`, `PUT`, `PATCH` and `DELETE` keep the normal tenant check. A member gets `403` "You do not have access to this organization." before any policy or validation runs, and the attempt is recorded in the audit log as `tenant_access_denied`.
- **Losing access.** A suspended membership, or a suspended organization, ends access (`403` "You do not have access to the Organization Dashboard."). A member of another organization gets `404` "Organization not found."
- **Analyst who is also a member.** Keeps exactly the Analyst permissions (`organization.view`, `reports.view`) and still sees every notice.

Administrators (Owner, Admin, Analyst, Pivot staff) still see every notice, including scheduled and expired ones.

## Errors

| Status | Message | When |
| --- | --- | --- |
| `403` | You do not have permission to view this organization. | No `organization.view` and no `notices.view` |
| `403` | You do not have permission to update this organization's settings. | A write without `notices.manage`. This text is unchanged from before `notices.manage` existed, for backward compatibility |
| `403` | You do not have access to this organization. | A member calling a write route |
| `404` | Resource not found. | The notice does not exist, belongs to another organization, or (for a member) is scheduled or expired |

## Mobile Hub

`GET /api/v1/organization/hub` is unchanged: same conditions, pinned first, then newest, at most 50. It now uses the shared `publishedAndUnexpired()` scope instead of its own copy of the same conditions.
