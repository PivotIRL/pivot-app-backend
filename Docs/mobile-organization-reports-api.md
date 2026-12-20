# Mobile Organization Reports API: iOS and Android implementation guide

Audience: the iOS and Android developers building organization-wide reports in the Pivot mobile
apps.

**Read this first.** The six mobile Organization Reports endpoints are **implemented in this change and
covered by feature tests that passed on a scratch database**
(`tests/Feature/Organization/MobileOrganizationReportsTest.php`, 21 tests). They are **not
deployed and not on Staging**, and they have not been called against a running server. Until
they are released the apps cannot call them. Section 11 separates what is verified from what is
still open. Decisions B1 to B8 were approved and are implemented as described in section 11.5.
The JSON examples in section 4 are still **illustrative**; replace them with real responses after the
first deploy (section 12).

Sources checked against the code in this repository on 2026-12-20:

- `Docs/Pivot_Reports_and_APIs_Specification.pdf`
- `Docs/reports-and-usage-api.md` (the existing dashboard report reference; this guide reuses its
  response shapes and does not repeat every field description)
- The routes, controllers, services, policies, middleware and configuration listed in section 11.3

**Code baseline.** The statements below describe commit `170fb37` (the commit last deployed to
Staging) **plus the mobile-only changes of this change**: the new controller and resolver, the
Hub and Team Focus refactor, the routes, the rate limiter, `can_view_reports`, the tests and the
documentation. The report routes, `OrganizationReportController`, `OrganizationReportService` and
`OrganizationReportRules` are the ones in `170fb37` and are not changed by this work. The mobile
tests were run against exactly that state (a clean checkout of `170fb37` with only the mobile
changes applied). Work on other topics in the same repository is not described here; the apps
must ignore response keys they do not know. Re-check this baseline when the endpoints are deployed.

**How to read the labels in this guide**

| Label | Meaning |
|---|---|
| **Verified** | The statement (a route, a key name, a rule, a message, a status code) was read in the named code, or is covered by a named test. The class or method is named next to the label. |
| **Illustrative** | An example value. Every number, date and count in the JSON examples was written for this document to be internally consistent. **None was captured from a running server**, and none comes from real organization data. Only the structure and key names are checked (see the per-section "Verification" lines in section 4). |
| **Unconfirmed** | A statement taken from another document, or inferred, that has not been checked against code or a running API. Backend implementation verification is needed before relying on it. |
| **PROPOSED** | A recommended design. It is not implemented and is not a contract. No statement in this guide carries it any more. |
| **Tested** | Implemented and asserted by `MobileOrganizationReportsTest` (scratch database). Not yet seen on a deployed server. |

---

## 1. Overview and scope

### 1.1 What organization-wide reports are

Aggregate numbers for a whole organization (focus time, blocked app opens, active members, challenge
participation, mood and so on), computed from the stored daily and weekly metrics. They are meant for
organization Owners, Admins and Analysts. They are **not** about one person.

| | Organization-wide reports (this guide) | Personal usage report |
|---|---|---|
| Who sees it | An Owner, Admin or Analyst of the organization | The signed-in user, about themself |
| Endpoint | Dashboard: `/api/v1/organizations/{organization}/reports/*`. Mobile: `/api/v1/organization/reports/*` (**Tested**, not deployed) | `GET /api/v1/user/usage-report` (built) |
| Data | Aggregated across members, suppressed under 20 people | One person's own logs |
| Per-app figures | **Never** | Yes (top blocked apps) |
| Range values | `7d`, `30d`, `90d`, `12m` | `7d`, `30d` only (decision D1) |
| Response envelope | `{ "data": { ... } }` | `{ "success": true, "data": { ... } }` |

**Do not use `/user/usage-report` for organization numbers**, and do not put organization numbers
in a personal screen. They are different features with different privacy rules.

### 1.2 Scope of this guide

In scope: the six read-only report sections: **Summary, Engagement, Productivity, Challenges,
Wellbeing, Baseline**.

Out of scope for mobile (they stay dashboard-only, and this guide proposes nothing for them):

- `GET reports/export` (CSV download).
- `POST reports/baseline` and `POST reports/baseline/{baseline}/lock` (writing baselines; Owner or
  Pivot Super Admin only).
- Member detail, member lists, invitations and every other administration endpoint.

### 1.3 Time and format conventions (Verified)

| Item | Value |
|---|---|
| Base path | `/api/v1` |
| Content type | `application/json` |
| Time zone | Every window, date and week is **UTC**. |
| Week start | Monday. `week_start` is the Monday of the ISO week, as `YYYY-MM-DD`. |
| Today | The window ends today (UTC), but today normally has **no daily row**. The nightly job (`AggregateOrganizationDailyMetrics`) aggregates only complete past days, and at `170fb37` it aggregates yesterday only, so the newest row is yesterday. A `7d` window therefore holds at most 6 daily rows. Do not treat the missing today row as an error. |
| Organization IDs | Integers (bigint). Dashboard route IDs must match `[0-9]{1,19}`. |

---

## 2. Authentication

### 2.1 The two token types (Verified)

The backend has two separate Sanctum guards. Their tokens are not interchangeable.

| | Mobile token | Dashboard token |
|---|---|---|
| Guard | `sanctum` (`config/auth.php`: provider `mobile_api_tokens`, "accepts only tokens owned by a MobileApiTokenable model") | `organization-dashboard` (provider `organization_dashboard_accounts`, "accepts only tokens owned by a dashboard account") |
| Token owner | `App\Models\User` | `OrganizationDashboardAccount` |
| Issued by | `POST /api/v1/auth/login` (also register, Google, Apple); `createToken('mobile')` | `POST /api/v1/organization/auth/login` |
| Expiry | None configured (`config/sanctum.php`: `expiration => null`). A mobile token ends when it is revoked (logout) | `organization.dashboard.token_ttl_minutes` |
| Header | `Authorization: Bearer <token>` | `Authorization: Bearer <token>` |

Rules for mobile developers:

1. **Always send the user's mobile token.** Never ask the user to sign in to the dashboard from the
   app, and never store or send a dashboard token. A dashboard token sent to a mobile-guard route
   (and the reverse) is rejected with `401`. Verified by tests in
   `tests/Feature/Organization/OrganizationDashboardAuthTest.php`:
   `test_mobile_tokens_from_every_owner_model_are_rejected_by_dashboard_endpoints`,
   `test_pivot_staff_mobile_tokens_are_rejected_by_dashboard_endpoints` and
   `test_dashboard_tokens_are_rejected_by_mobile_endpoints`. Those tests exercise other dashboard
   routes (`/organization/me`, `/organizations`, members) and mobile routes (`/user/current-user`,
   `/auth/logout`, `/organization/join/*`, `/organization/invitations/accept`); the
   mobile report routes are covered separately by
   `MobileOrganizationReportsTest::test_real_mobile_token_works_and_dashboard_token_is_rejected`
   and `test_missing_and_invalid_tokens_get_401`, which use real tokens.
2. The existing dashboard report routes use the `organization-dashboard` guard, so a **mobile token
   gets `401` on them** (the same guard behaviour as the tested dashboard routes above). The app
   cannot reach those routes at all, which is why new mobile routes are needed (section 11).
3. Mobile sign-in is the normal app sign-in. Verified response of `POST /api/v1/auth/login`:

```json
{ "token": "<plain text token>", "user": { "…": "UserResource fields" } }
```

Request headers for every call:

```http
Authorization: Bearer <mobile token>
Accept: application/json
```

Send `Accept: application/json` so errors are JSON (the API returns JSON for `api/*` paths in any
case).

### 2.2 How the organization is identified (Tested)

The mobile organization routes never take an organization ID from the client. They resolve
it on the server from the signed-in user's **active membership**. The lookup used to be copy-pasted
in `OrganizationHubController` and `MobileOrganizationTeamFocusController`; it now lives in one
class, `App\Organization\Services\ActiveOrganizationResolver::forUser()`, used by the Hub, Team
Focus and `MobileOrganizationReportController`. The rules are unchanged:

- the user's membership has `status = active` and is not past `expires_at`;
- the organization is not deleted, has `status = ACTIVE`, and its `contract_end_at` is not in the
  past;
- the newest `activated_at` wins.

A user can have **only one active membership** (database unique index
`organization_memberships_one_active_per_user`), so this lookup is unambiguous.

**Tested (decision B1):** the mobile report endpoints use the same lookup. The client sends no
organization ID, and `organization_id` or `organization` in the query string is ignored (a test
sends another organization's ID and gets the user's own data). That is the strongest protection
against reading another organization's data: there is no ID to tamper with. If the lookup finds no
organization, the endpoint answers `403` `"An active organization membership is required."` (the
same message the Team Focus mobile controller uses). A user whose role exists but who has no active
membership is refused too (tested).

### 2.3 Rules the mobile app must follow

- Never build an organization report URL with an ID the user typed or that came from another source.
- Never cache one user's report responses and show them to another account on the same device. Clear
  report caches on logout and on account switch.
- Treat the server as the authority on who may see reports. Hiding the Reports screen for members is
  a courtesy; the server returns `403` regardless.

---

## 3. Roles and permissions

### 3.1 Role matrix (Verified)

Report access is the permission `reports.view`, checked by the policy ability `viewReports`
(`OrganizationPolicy::viewReports`, via `OrganizationAccessService::hasPermission`).

| Role | `reports.view` | Reads the six report sections | Notes |
|---|---|---|---|
| `ORG_OWNER` | yes | yes | Also holds `organization.reporting_settings.manage` (baseline writes, dashboard only). |
| `ORG_ADMIN` | yes | yes | |
| `ORG_ANALYST` | yes | yes | Reports only (`organization.view`, `reports.view`). |
| `ORG_MEMBER` | **no** | **no** | Permissions: events, workshops, notices, teams and focus sessions, read only. A request gets `403`. |
| `PIVOT_SUPER_ADMIN`, `PIVOT_SUPPORT` | yes | yes | Pivot staff roles. See note below. |

Details that matter for the app (all Verified in `OrganizationAccessService`):

- An **administrative** role (Owner, Admin, Analyst) wins over ORG_MEMBER. A person who is both an
  active member and an Analyst gets exactly the Analyst permissions.
- A role only counts while the user's membership in that organization is not suspended. If the
  membership exists and is not `active`, the roles are ignored until it is restored. A role with no
  membership row at all stays usable (the first-owner flow works that way).
- Delegated administration works only while the organization is `ACTIVE` or `PENDING` and not
  deleted. For a suspended or expired organization the policy denies everyone but Pivot staff.
  This describes the **dashboard**, where the policy runs on an organization named in the URL. On
  the mobile routes a suspended or expired organization is rejected earlier by the active-organization
  lookup (section 2.2), so the policy is not reached and the `403` message is
  `An active organization membership is required.`, for staff and everyone else.
- An `ORG_MEMBER` with an active membership is refused on report routes. On the dashboard the refusal
  comes from the tenant middleware (`403` `"You do not have access to this organization."`). On the
  mobile routes it comes from the policy (`403`
  `"You do not have permission to view this organization's reports."`, **Tested**).

**Pivot staff note (decision B6):** the lookup is by membership, so a staff account without an
active membership gets `403` on mobile (**Tested**). Mobile report access for staff is out of scope;
staff use the dashboard. A staff user who also holds an active membership would pass the policy
for that one organization only. That last point is **By code reading**: it has **not been
directly tested**.

### 3.2 Decide in the app from `can_view_reports`, but never rely on it (decision B2, Tested)

`GET /api/v1/organization/hub` now returns a boolean `data.can_view_reports`. It is computed with the
same `viewReports` policy the report endpoints use, so it is `true` for Owner, Admin and Analyst,
and `false` for a plain member, for a user with no active organization and for a suspended
organization. It reveals **no role names**. Show the Reports entry only when it is `true`. It is a
UI hint: the report endpoints enforce access themselves and still return `403`.

---

## 4. API endpoint reference

### 4.1 Status of each endpoint

| Section | Dashboard endpoint (exists, **Verified**) | Mobile endpoint (**Tested**, not deployed) |
|---|---|---|
| Summary | `GET /api/v1/organizations/{organization}/reports/summary` | `GET /api/v1/organization/reports/summary` |
| Engagement | `…/reports/engagement` | `GET /api/v1/organization/reports/engagement` |
| Productivity | `…/reports/productivity` | `GET /api/v1/organization/reports/productivity` |
| Challenges | `…/reports/challenges` | `GET /api/v1/organization/reports/challenges` |
| Wellbeing | `…/reports/wellbeing` (Premium) | `GET /api/v1/organization/reports/wellbeing` |
| Baseline | `…/reports/baseline` (Premium) | `GET /api/v1/organization/reports/baseline` |

The mobile path `/api/v1/organization/reports/{section}` (decision B3) sits next to the existing
mobile organization routes (`/api/v1/organization/hub`, `/organization/teams`,
`/organization/workshops` …), which use middleware `organization.auth:sanctum` and
`organization.user`. The six routes also use `throttle:organization-reports` (decision B5, section
8.1).

**Same payloads (decision B4, Tested):** each mobile endpoint returns **exactly the same JSON** as its
dashboard twin, because it calls the same `OrganizationReportService` method. A feature test calls
both endpoints for every section and every range and requires the two JSON bodies to be equal. The
shapes below are therefore the mobile contract too. If the backend changes a shape, this document
and the mobile apps change with it.

**What was checked for the response shapes in 4.4 to 4.9.** For each section, the key names, nesting
and null/suppression behaviour were compared with the service method named in that section's
"Verification" line (all in `app/Organization/Services/OrganizationReportService.php`), and the
envelope with `app/Organization/Data/OrganizationReportResponse.php`. The **values are
illustrative** (section "How to read the labels"). No response was captured from a running server,
and the mobile endpoints have not been called on a deployed server. After the first deploy the
backend developer must re-check every example here against real responses (checklist, section 12).

### 4.2 Common request details

| Item | Value |
|---|---|
| Method | `GET` only |
| Headers | `Authorization: Bearer <mobile token>`, `Accept: application/json` |
| Body | None |
| Query | `range` (optional) |

`range` (Verified, `OrganizationReportRules`):

| `range` | Days in the window | Default |
|---|---|---|
| `7d` | 7 | |
| `30d` | 30 | yes (when omitted) |
| `90d` | 90 | |
| `12m` | 365 | |

The window is `start = start of the day (days − 1) before today` to `end = end of today`, UTC.
Anything else (`14d`, empty string, wrong case) returns `422`:

```json
{
  "message": "Invalid data provided.",
  "errors": {
    "range": ["The selected report range is invalid. Supported values are 7d, 30d, 90d, and 12m."]
  }
}
```

Request examples:

```http
GET /api/v1/organization/reports/summary?range=7d HTTP/1.1
Authorization: Bearer 12|abcDEF…
Accept: application/json
```

```http
GET /api/v1/organization/reports/engagement HTTP/1.1
```

(the second one uses the default `30d`).

### 4.3 Response envelopes (Verified: `OrganizationReportResponse::make()`, `OrganizationReportService::summary()`)

Two shapes are used by the six report sections. The mobile models must handle both.

**A. Shared envelope: `engagement`, `productivity`, `challenges`, `wellbeing`, `baseline`.**
Note the **nested `data.data`**:

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-14", "end": "2026-12-20" },
    "min_group_size": 20,
    "features": {
      "baseline_reports": true,
      "mood_trends": false,
      "wellbeing_reports": true,
      "work_challenges": true
    },
    "data": { "…": "endpoint-specific payload" },
    "suppression_reasons": { "…": "metric key → reason sentence" }
  }
}
```

**B. Summary envelope: `summary` only.** There is no `data.data` and no top-level
`suppression_reasons`; reasons live in `summary.suppression_reasons` and in each `days[]` and
`weekly` item. Keys: `range`, `period`, `min_group_size`, `retention_months`, `features`, `summary`,
`days`, `weekly`, `baseline`.

`features` fields:

| Field | Type | Meaning |
|---|---|---|
| `baseline_reports` | boolean | The organization's package includes the baseline report (Premium or Custom). |
| `wellbeing_reports` | boolean | Wellbeing report available (Premium or Custom). |
| `work_challenges` | boolean | Package allows work challenges. **No work-challenge data is returned on any package** (decision D4 open). |
| `mood_trends` | boolean | **Always `false`.** Not a package gate. Ignore it. |

### 4.4 `GET summary`

Overview KPIs, a daily series and a weekly series. Any package.

Complete example (Premium organization, 7d, well populated). Every field is always present; a
withheld value is `null`:

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-14", "end": "2026-12-20" },
    "min_group_size": 20,
    "retention_months": 24,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "summary": {
      "average_active": 22,
      "focus_per_member": 60,
      "reclaimed_hours": 8,
      "monotasking_blocks": 26,
      "blocked_opens": 140,
      "blocked_per_member": 6.4,
      "context_switches_prevented": 95,
      "challenges_accepted": 30,
      "challenges_completed": 19,
      "challenge_participants": 20,
      "blocking_members": 20,
      "goals_total": 44,
      "goals_completed": 27,
      "screen_time_minutes": 3600,
      "group_sessions": 6,
      "group_participants": 20,
      "articles_assigned": 25,
      "articles_saved": 12,
      "goal_completion_rate": 61.4,
      "work_challenges": null,
      "streak_rate": 81.8,
      "mood_responses": 24,
      "mood_average": 3.75,
      "mood_distribution": { "calm": 8, "happy": 10, "tired": 6 },
      "wellbeing_locked": false,
      "wellbeing_lock_reason": null,
      "seat_limit": 50,
      "seats_used": 42,
      "seats_available": 8,
      "pending_invitations": 3,
      "suppression_reasons": {
        "work_challenges": "Work challenge categories are not defined in the available activity data."
      }
    },
    "days": [
      {
        "date": "2026-12-19",
        "eligible_members": 25,
        "active_members": 22,
        "focus_minutes": 1320,
        "reclaimed_minutes": 480,
        "monotasking_blocks": 26,
        "blocked_opens": 140,
        "context_switches_prevented": 95,
        "challenges_accepted": 30,
        "challenges_completed": 19,
        "challenge_participants": 20,
        "blocking_members": 21,
        "goals_total": 44,
        "goals_completed": 27,
        "goal_completion_rate": 61.4,
        "screen_time_minutes": 3600,
        "group_sessions": 6,
        "group_participants": 20,
        "articles_assigned": 25,
        "articles_saved": 12,
        "work_challenges": null,
        "streak_users": 18,
        "onboarding_completed": 21,
        "mood_responses": 24,
        "mood_average": 3.75,
        "mood_distribution": { "calm": 8, "happy": 10, "tired": 6 },
        "suppression_reasons": {
          "work_challenges": "Work challenge categories are not defined in the available activity data."
        }
      }
    ],
    "weekly": {
      "active_members": [
        { "week_start": "2026-12-14", "active_members": 26, "distinct_participants": 24, "suppression_reasons": [] }
      ]
    },
    "baseline": null
  }
}
```

**Verification:** key names, nesting and null behaviour of the example above were compared with
`OrganizationReportService::summary()` (every `summary` key and every `days[]` key in the service is
in the example). Values are **illustrative**.

Field notes:

| Field | Type | Meaning |
|---|---|---|
| `summary.average_active` | integer or null | Mean active members per recorded day. |
| `summary.focus_per_member` | number or null | Total focus minutes ÷ total active member-days. |
| `summary.reclaimed_hours` | number or null | Reclaimed minutes ÷ 60. |
| `summary.blocked_opens`, `blocked_per_member` | number or null | Blocked app-open attempts, total and per active member-day. |
| `summary.streak_rate` | number or null | Percent. |
| `summary.mood_*` | mixed or null | Premium only, and only with 20 distinct responders. `mood_average` is on the stored 1–5 scale. `mood_distribution` is an object of emotion name → count; the keys vary, decode it as a map. |
| `summary.wellbeing_locked` | boolean | `true` when the mood block is withheld. |
| `summary.wellbeing_lock_reason` | string or null | `"premium_required"`, `"distinct_responder_counts_unavailable"` or `null`. |
| `summary.seat_limit`, `seats_used`, `seats_available`, `pending_invitations` | integer | **Never suppressed.** Administrative facts. |
| `days[]` | array | One row per recorded UTC date, oldest first. Normally never includes today (see section 1.3). Each has its own `suppression_reasons`. |
| `days[].streak_users`, `onboarding_completed` | integer or null | Daily counts. |
| `weekly.active_members[]` | array | `week_start`, `active_members`, `distinct_participants`, `suppression_reasons`. |
| `baseline` | object or null | Latest locked baseline summary. `null` on Standard (the feature is off) or when none is locked. **Its shape differs from the Baseline report** (section 4.9). Keys in the service: `id`, `period` (a **string**, `"YYYY-MM-DD to YYYY-MM-DD"`), `baseline_start`, `baseline_end`, `locked_on` (ISO 8601 UTC), `active_users`, `focus_minutes_per_member`, `blocked_opens_per_member`, `reclaimed_minutes_per_member` and `mood_average` (these four are **always `null`** in this object, with reasons in its own `suppression_reasons`). No example is shown because the existing dashboard reference (`Docs/reports-and-usage-api.md`) only shows `null`; the key list above was read from the service, but the populated shape as a whole is **Unconfirmed** until a real response is captured. For baseline numbers use the Baseline report. |
| `retention_months` | integer | 12 to 24; how long daily rows are kept. |

An **empty range** (no daily rows) is still `200`: every `summary` metric is `null`, `days` and
`weekly.active_members` are `[]`, seat fields are populated, and `summary.suppression_reasons` has a
sentence per metric.

### 4.5 `GET engagement`

Seat use, daily and weekly active members, the activation funnel, blocking adoption. Envelope A. Any
package.

Complete example:

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-14", "end": "2026-12-20" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "seat_usage": { "seat_limit": 50, "seats_used": 42, "seats_available": 8, "pending_invitations": 3 },
      "daily_active_members": [ { "date": "2026-12-19", "active_members": 22, "suppression_reason": null } ],
      "weekly_active_members": [ { "week_start": "2026-12-14", "active_members": 26, "suppression_reason": null } ],
      "funnel": { "scope": "selected_range_distinct_stage_counts", "invited": 0, "joined": null, "active": 20, "onboarded": null },
      "blocking_adoption": [ { "date": "2026-12-19", "rate_percent": 84, "suppression_reason": null } ],
      "streak_rate": null
    },
    "suppression_reasons": {
      "funnel.joined": "Fewer than 20 distinct members contributed to funnel_joined in the selected range.",
      "funnel.onboarded": "Onboarding completion has no timestamp, so it cannot be reliably assigned to the selected date range.",
      "streak_rate": "Historical streak rate is unavailable because streak_logs stores current streak state, not reliable per-day history."
    }
  }
}
```

**Verification:** structure compared with `OrganizationReportService::engagement()` at `170fb37`.
Values are **illustrative**.

Notes:

- `seat_usage` and `funnel.invited` are never suppressed.
- `funnel.onboarded` and `streak_rate` are **always `null`** with a fixed reason. Do not build UI
  that expects values.
- `blocking_adoption` has one entry per stored daily row, so a day without a row (today, for
  example) is simply absent. A stored row whose blocking data is unavailable is returned with
  `rate_percent: null` and a `suppression_reason`. Show an "unavailable" state.
- There is no department or year-group breakdown (decision D3).
- `suppression_reasons` keys can be dotted (`funnel.joined`,
  `daily_active_members.2026-12-19`, `blocking_adoption.2026-12-19`).

### 4.6 `GET productivity`

Reclaimed hours, focus time, uninterrupted focus blocks, distractions stopped, estimated value,
total screen time. Envelope A. Any package.

Complete example:

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-14", "end": "2026-12-20" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "focus_time_won_back": {
        "period_reclaimed_hours": 8,
        "weekly_reclaimed_hours": [ { "week_start": "2026-12-14", "reclaimed_hours": 8, "suppression_reason": null } ]
      },
      "average_focus_time": {
        "period_minutes_per_active_member_per_day": 60,
        "daily": [ { "date": "2026-12-19", "minutes_per_active_member": 60, "suppression_reason": null } ]
      },
      "uninterrupted_focus_blocks": {
        "period_total": 26,
        "weekly": [ { "week_start": "2026-12-14", "monotasking_blocks": 26, "suppression_reason": null } ]
      },
      "distractions_stopped": {
        "blocked_app_attempts": 140,
        "context_switches_prevented": 95,
        "daily": [ { "date": "2026-12-19", "blocked_app_attempts": 140, "context_switches_prevented": 95, "suppression_reasons": [] } ],
        "weekly_blocked_app_attempts": [ { "week_start": "2026-12-14", "blocked_app_attempts": 140, "suppression_reason": null } ],
        "weekly_context_switches_prevented": [ { "week_start": "2026-12-14", "context_switches_prevented": 95, "suppression_reason": null } ]
      },
      "estimated_productive_capacity_value": 520,
      "aggregate_screen_time": {
        "period_minutes": 3600,
        "period_hours": 60,
        "daily": [ { "date": "2026-12-19", "minutes": 3600, "hours": 60, "suppression_reason": null } ],
        "weekly": [ { "week_start": "2026-12-14", "screen_time": 3600, "suppression_reason": null } ]
      }
    },
    "suppression_reasons": []
  }
}
```

**Verification:** structure compared with `OrganizationReportService::productivity()`, including the
returned `data` keys, the weekly value keys produced by `groupRowsByWeek()`, and the
`estimated_productive_capacity_value` rule. Values are **illustrative**.

Notes:

- Screen time is a **total only. There is no per-app breakdown** in any organization report.
- `estimated_productive_capacity_value` is `null` unless the organization's
  `reporting_config.blended_hourly_rate` is set (decision D6). Hide the card when `null`.
- Inside `distractions_stopped.daily[]` the reasons key is the **plural** `suppression_reasons`; in
  every other series item it is the singular `suppression_reason`.
- Weekly items name their value key after the metric (`reclaimed_hours`, `monotasking_blocks`,
  `blocked_app_attempts`, `context_switches_prevented`, `screen_time`).

### 4.7 `GET challenges`

Participation, accepted against completed, goal achievement, group challenges, articles. Envelope A.
Any package.

Complete example:

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-14", "end": "2026-12-20" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "challenge_participation": { "took_part": 24, "not_yet": 21, "participation_percentage": 53.3, "denominator": 45 },
      "accepted_vs_completed": {
        "accepted": 30,
        "completed": 19,
        "completion_percentage": 63.3,
        "daily": [ { "date": "2026-12-19", "accepted": 30, "completed": 19 } ],
        "weekly_accepted": [ { "week_start": "2026-12-14", "accepted_challenges": 30, "suppression_reason": null } ],
        "weekly_completed": [ { "week_start": "2026-12-14", "completed_challenges": 19, "suppression_reason": null } ]
      },
      "goal_achievement": {
        "period_percentage": 61.4,
        "total_goals": 44,
        "completed_goals": 27,
        "weekly": [ { "week_start": "2026-12-14", "achievement_percentage": 61.4, "total_goals": 44, "completed_goals": 27, "suppression_reason": null } ]
      },
      "group_challenges": {
        "sessions": 6,
        "distinct_participants": 20,
        "weekly_sessions": [ { "week_start": "2026-12-14", "group_challenge_sessions": 6, "suppression_reason": null } ],
        "weekly_participants": [ { "week_start": "2026-12-14", "group_challenge_participants": 20, "suppression_reason": null } ]
      },
      "articles": {
        "assigned": 25,
        "saved": 12,
        "daily": [ { "date": "2026-12-19", "assigned": 25, "saved": 12 } ],
        "weekly_assigned": [ { "week_start": "2026-12-14", "articles_assigned": 25, "suppression_reason": null } ],
        "weekly_saved": [ { "week_start": "2026-12-14", "articles_saved": 12, "suppression_reason": null } ],
        "reads_reported": false
      },
      "work_category_challenges": {
        "value": null,
        "status": "deferred",
        "reason": "D4: no reliable WORK category challenge definition is available."
      }
    },
    "suppression_reasons": []
  }
}
```

**Verification:** the `data` keys, nesting and the weekly item keys were compared with
`OrganizationReportService::challenges()`, `weeklyGoalAchievement()` and `groupRowsByWeek()`. Values
are **illustrative**. The numbers in `challenge_participation` were chosen to be consistent with the
service rule (`not_yet = denominator − took_part`).

Notes:

- `challenge_participation` has a second privacy rule: the "not yet" group must also reach 20.
  When `not_yet` is under 20, `not_yet`, `denominator` and `participation_percentage` are `null`
  (with a reason under `challenge_participation.not_yet`) while `took_part` is still shown.
  `denominator` is the **largest `eligible_members` of any single day** in the range, not a distinct
  count over the range.
- `goal_achievement.weekly[]` items are the only weekly items here that carry three values
  (`achievement_percentage`, `total_goals`, `completed_goals`); each is suppressed per week.
- **Backend observation, to confirm (see 11.6, item O1):** the service fills
  `group_challenges.distinct_participants` with the **sum of the daily `group_participants` counts**,
  not a distinct count over the range. For a range longer than one day it can therefore be larger
  than the number of different people. Do not label it as a unique-people figure in the UI until the
  backend confirms.
- `accepted_vs_completed.daily[]` has no per-day reason key. Per-day reasons are in the top-level
  `suppression_reasons`, keyed `accepted_challenges.{date}` and `completed_challenges.{date}`.
- `work_category_challenges` is the same fixed "deferred" object on every package. Do not render it
  as data.
- `articles.reads_reported` is always `false`: only assigned and saved articles are counted.

### 4.8 `GET wellbeing` (Premium or Custom only)

Energy index, mood distribution and check-in count. Envelope A. A Standard organization gets `403`
(section 7).

Complete example:

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-14", "end": "2026-12-20" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "organizational_energy_index": {
        "period_value": 68.8,
        "weekly": [ { "week_start": "2026-12-14", "energy_index": 68.8, "suppression_reason": null } ]
      },
      "mood_distribution": { "calm": 8, "happy": 10, "tired": 6 },
      "weekly_mood_distribution": [
        { "week_start": "2026-12-14", "distribution": { "calm": 8, "happy": 10, "tired": 6 }, "suppression_reason": null }
      ],
      "check_in_count": 24
    },
    "suppression_reasons": []
  }
}
```

**Verification:** the `data` keys and nesting were compared with
`OrganizationReportService::wellbeing()`, including the package check that throws the `403`
(the controller itself does not check the package for this section). Values are **illustrative**.
The example `period_value` 68.8 is `((3.75 − 1) × 25)` rounded to one decimal, as in the service.

Notes: the energy index is `(average score − 1) × 25`, rounded to one decimal, so 0–100. The weekly
average is response-weighted. Fewer than 20 distinct responders returns the affected value
(`period_value`, `mood_distribution`, `check_in_count`, or the weekly item) as `null` with a reason
such as
`"Fewer than 20 distinct members contributed to organizational_energy_index in the selected range."`.
Reason keys: `organizational_energy_index`, `mood_distribution`, `check_ins` (note: `check_ins`, not
`check_in_count`), and per week `organizational_energy_index.{week_start}` and
`mood_distribution.{week_start}`. With no daily rows the reason is
`No organization daily metric data is available for the selected range.` for `mood_distribution`
and `check_ins`, and `Wellbeing data is unavailable for the selected range.` for the energy index.
The `1–5` scale is the stored mood score; how emotions map to scores is not documented here
(**Unconfirmed** for mobile; the app should not recompute it). The service returns aggregates only;
there is no per-person field in the returned arrays.

### 4.9 `GET baseline` (Premium or Custom only)

Compares the latest **locked** baseline with the selected period. Envelope A. A Standard
organization gets `403`.

Complete example:

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-14", "end": "2026-12-20" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "baseline": {
        "id": 1,
        "period": { "start": "2026-09-13", "end": "2026-10-12" },
        "locked_at": "2026-12-12T13:17:53.000000Z",
        "source": "admin_import",
        "active_users": 24
      },
      "current_period": { "start": "2026-12-14", "end": "2026-12-20" },
      "metrics": {
        "focus_minutes_per_day":     { "baseline_value": 38.5,  "current_value": 52.8, "percentage_change": 37.1,  "suppression_reason": null },
        "blocked_opens_per_day":     { "baseline_value": 12.25, "current_value": 5.6,  "percentage_change": -54.3, "suppression_reason": null },
        "reclaimed_minutes_per_day": { "baseline_value": 15.75, "current_value": 19.2, "percentage_change": 21.9,  "suppression_reason": null },
        "average_mood":              { "baseline_value": 3.1,   "current_value": 3.75, "percentage_change": 21,    "suppression_reason": null }
      }
    },
    "suppression_reasons": []
  }
}
```

**Verification:** the `data` keys and nesting, the "no locked baseline" shape, the order of the five
suppression checks and their reason sentences were compared with
`OrganizationReportService::baselineReport()`, `baselineComparison()` and
`unavailableBaselineMetric()`. The Standard-package `403` comes from
`OrganizationReportController::baseline()`. Values are **illustrative**; the example percentage
changes were recomputed from the example values, using the service formula, to be consistent.

When there is no locked baseline (an unlocked baseline does not count), `data.baseline` is `null`
and every metric is `{ "baseline_value": null, "current_value": null, "percentage_change": null,
"suppression_reason": "No locked baseline is available for this organization." }`. Baseline
values are per member per day. `percentage_change` is `(current − baseline) ÷ baseline × 100`,
rounded to one decimal.

A metric is withheld (all three numbers `null`) on the first applicable of, in this order: the
baseline's `active_users` under 20; fewer than 20 contributors in the current range; baseline value
missing; current value missing; baseline value exactly `0`. Each has its own reason sentence.

Two points to be aware of (both from `baselineReport()`): `data.baseline.active_users` is `null` when
the stored baseline count is under 20 (the metrics are then all withheld for that reason), and the
current value is the metric total divided by **active member-days**, with `null` when there are none.
How a baseline's own averages were measured (the `source`, for example `admin_import`) is not
checked by the service; the report shows them as given. The app should show the `source` and
`locked_at` so users know the comparison's origin.

---

## 5. Request and response examples

Full payload examples are in section 4. This section adds the two cases every app must handle: the
suppressed response and the error responses.

### 5.1 A suppressed response (organization under 20 members), Summary

The field is **always present** and is `null`. It is never omitted. The reason sits beside it:

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-14", "end": "2026-12-20" },
    "min_group_size": 20,
    "retention_months": 24,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "summary": {
      "average_active": null,
      "focus_per_member": null,
      "reclaimed_hours": null,
      "blocked_opens": null,
      "streak_rate": null,
      "mood_responses": null,
      "mood_average": null,
      "mood_distribution": null,
      "wellbeing_locked": true,
      "wellbeing_lock_reason": "distinct_responder_counts_unavailable",
      "seat_limit": 25,
      "seats_used": 12,
      "seats_available": 13,
      "pending_invitations": 0,
      "suppression_reasons": {
        "average_active": "Fewer than 20 distinct members contributed to average_active in the selected range.",
        "focus_per_member": "Fewer than 20 distinct members contributed to focus_per_member in the selected range.",
        "reclaimed_hours": "Fewer than 20 distinct members contributed to reclaimed_hours in the selected range.",
        "work_challenges": "Work challenge categories are not defined in the available activity data."
      }
    },
    "days": [
      {
        "date": "2026-12-19",
        "eligible_members": null,
        "active_members": null,
        "focus_minutes": null,
        "suppression_reasons": {
          "eligible_members": "Fewer than 20 distinct members were eligible on 2026-12-19.",
          "active_members": "Fewer than 20 distinct members contributed to active_members on 2026-12-19.",
          "focus_minutes": "Fewer than 20 distinct members contributed to focus_minutes on 2026-12-19."
        }
      }
    ],
    "weekly": { "active_members": [] },
    "baseline": null
  }
}
```

(This sample abbreviates the object for length. The real response contains every field listed in
section 4.4, each `null` where withheld.) Seat counts stay visible, because they describe the
account, not behaviour.

### 5.2 Errors

See section 8 for the full table. Every error body is JSON with a `message` string; validation
errors add an `errors` object.

---

## 6. Privacy and suppression rules

### 6.1 Minimum group size: 20 (Verified)

`OrganizationReportRules::MIN_GROUP_SIZE = 20`, a constant, echoed as `min_group_size` in every
payload. A behaviour-based metric is released **only if at least 20 distinct members contributed to
that metric in that period**. The check is made per metric and per slice. The same metric can be
shown for a whole range and hidden for one day inside it, or the other way round. The count is of
distinct members (stored as salted fingerprints), not of rows or events, so one person generating
many events does not unlock a metric.

### 6.2 What a suppressed value looks like

- The value is `null`. The key is still there.
- A sentence explains why, in the nearest `suppression_reason` / `suppression_reasons` field.
- Two sentence templates come from the rules class:

| Kind | Sentence |
|---|---|
| Behaviour metric | `Fewer than 20 distinct members contributed to {metric} {period}.` |
| Population metric (eligible members, baseline `active_users`) | `Fewer than 20 distinct members were eligible {period}.` |

`{period}` is `on 2026-12-19`, `in the selected range`, `for the week starting 2026-12-14` or
`in the baseline period`.

- Other reasons say data is missing, not that a group is small. Examples: `No organization daily
  metric data is available for the selected range.`, `No locked baseline is available for this
  organization.`, `Wellbeing report metrics require a Premium or Custom package.`
- **Where the reason is** depends on the section: `summary.suppression_reasons`, each
  `days[].suppression_reasons`, each series item's `suppression_reason` (singular) or
  `suppression_reasons` (plural, only in `distractions_stopped.daily[]`), the weekly items, and the
  top-level `data.suppression_reasons` for envelope A.
- **An empty reasons map serialises as `[]`, not `{}`** (PHP empty array; this is how PHP encodes an
  empty array, and `OrganizationReportService` builds the maps as plain PHP arrays). Clients must
  accept **an object of strings or an empty array, and nothing else**. A non-empty array, `null` or
  any other type is a contract violation and should fail decoding visibly, not be treated as "no
  reasons" (sections 9.1 and 10.1 show how).

### 6.3 Never suppressed

Seat and invitation counts, because they are account facts:
`summary.seat_limit|seats_used|seats_available|pending_invitations`, `engagement.data.seat_usage.*`
and `engagement.data.funnel.invited`. `seats_used` counts distinct users with an active
membership; `pending_invitations` counts unexpired pending invitations.

### 6.4 What organization reports never contain

- No member name, e-mail, user ID, device or per-person row.
- No individual's usage, mood, app, challenge or goal information.
- No per-app screen time or per-app blocking. Screen time is a total only. (Per-app figures exist
  only in a member's own `/user/usage-report`.)
- No raw logs and no department or year-group split.

If a screen design needs any of those, it is a different feature and needs a privacy review, not a
new field on these endpoints.

### 6.5 UI guidance

- Never replace `null` with `0`. Zero is a real value ("nobody blocked anything"); `null` means
  "withheld or unavailable".
- Show the server's reason text, or a short localized equivalent keyed by the reason's pattern, in a
  tooltip or footnote. Do not hide a card silently.
- Do not try to infer a withheld value by subtracting two shown values; the server already guards the
  combinations it knows about, and attempts to reconstruct hidden values are against the privacy
  intent.
- Do not display small-group fallbacks such as "fewer than 20 members" with an exact member count.

---

## 7. Package restrictions

Verified (`OrganizationReportRules`): packages are `STANDARD`, `PREMIUM`, `CUSTOM`. The three gated
features, `baseline_reports`, `wellbeing_reports` and `work_challenges`, are available on `PREMIUM`
and `CUSTOM` only.

| Section | STANDARD | PREMIUM / CUSTOM |
|---|---|---|
| Summary | `200`. Mood fields are `null` with reason `Wellbeing report metrics require a Premium or Custom package.`; `wellbeing_locked: true`; `wellbeing_lock_reason: "premium_required"`; `baseline` is `null`; `features` all `false` | `200`, mood subject to the 20-member rule |
| Engagement | `200` | `200` |
| Productivity | `200` | `200` |
| Challenges | `200` (same shape; only `features` differs) | `200` |
| Wellbeing | **`403`** `{"message": "The wellbeing report requires a Premium or Custom package."}` | `200` |
| Baseline | **`403`** `{"message": "The baseline report requires a Premium or Custom package."}` | `200` |

How the app should behave:

1. Read `features` from the first report response (Summary). If `wellbeing_reports` is `false`,
   show the Wellbeing section as a locked or upgrade state and **do not call** the Wellbeing
   endpoint. Same for `baseline_reports` and Baseline.
2. Still handle a `403` with those two messages, because the package can change while the screen is
   open.
3. `wellbeing_lock_reason` tells you why mood is hidden in Summary: `premium_required` (package) is
   different from `distinct_responder_counts_unavailable` (not enough responders, or missing data).
   Show different copy.
4. `work_challenges` may be `true`, but the data is always the "deferred" object. Do not show a Work
   challenges card.

---

## 8. Error handling

### 8.1 Error format (Verified)

Errors are JSON: `{ "message": "…" }`. Validation errors also carry `"errors": { "<field>": ["…"] }`.
Registered in `bootstrap/app.php` and `OrganizationApiExceptionRenderer` (for any controller in
`App\Organization\Http\Controllers`). Do not rely on message text for logic; use the status code. The
sentences below are the current messages.

| Status | When | Example body | What the app does |
|---|---|---|---|
| `200` | Success, including an empty range and fully suppressed data | payloads above | Render, handling `null` |
| `401` | No token, invalid or revoked token, wrong token type (for example a dashboard token) | `{"message": "Unauthenticated."}` | Clear the session, send the user to sign in |
| `403` | The user may not see these reports | see below | Hide or disable Reports; do not retry |
| `404` | Unknown route; **dashboard** routes only: unknown or unrelated organization | `{"message": "Organization not found."}` | Treat as unavailable |
| `405` | Wrong HTTP method | `{"message": "HTTP method is not allowed for this endpoint."}` | Programming error |
| `422` | Invalid `range` | section 4.2 | Programming error; use only the four values |
| `429` | Rate limited (only if the backend adds throttling; **none is configured on the existing report routes**) | `{"message": "Too many requests. Please try again later."}` | Back off, retry later |
| `500` | Server error | `{"message": "Unexpected server error. Please try again later."}` | Show a generic error with a retry button |

`403` bodies you can receive:

| Message | Meaning |
|---|---|
| `You do not have permission to view this organization's reports.` | The user is an active member without an administrative role (ORG_MEMBER), or holds no report permission, or, **on the dashboard only**, the organization is suspended/expired (policy denies; on mobile that case returns the next row's message instead) |
| `The wellbeing report requires a Premium or Custom package.` | Standard organization, Wellbeing |
| `The baseline report requires a Premium or Custom package.` | Standard organization, Baseline |
| `An active organization membership is required.` | **Tested** (no membership): the user has no usable active organization. This message is also what the code returns for a suspended organization, a suspended membership and an ended contract, because the lookup finds no organization (decision B7: `403`, no special access). The tests assert the `403` for those cases and the message for the no-membership case. |

Mobile-only status codes (**Tested**):

| Status | Message | Meaning |
|---|---|---|
| `401` | `Unauthenticated.` | Missing, invalid or dashboard token. |
| `422` | `Invalid data provided.` with `errors.range` | Invalid `range`, including `range[]=7d`. |
| `429` | `Too Many Attempts.` | Rate limit: 30 requests per minute per user, shared by the six report endpoints (decision B5). The response carries `Retry-After` and `X-RateLimit-Limit`. The app should wait `Retry-After` seconds and not retry in a loop. |

Because the organization comes from the user's membership and there is no `{organization}` in the
URL, the dashboard's `404 Organization not found` and `403 Cross-organization requests are not
allowed` cases do not occur. A user can never be told that another organization exists.

### 8.2 Handling summary

- `401` is the only status that should sign the user out.
- `403` is permanent for this user and organization until something changes (role, package,
  membership). Do not retry in a loop; hide the Reports entry point and explain.
- `422` should never reach a production user if the app only sends the four ranges.
- Network failures and `5xx`: offer a retry; keep any previously shown data labeled as stale.

---

## 9. iOS integration examples (Swift)

These examples call the mobile endpoints, which are implemented and tested in this change but
**not deployed**. They will not work against Staging or Production until released (section 12). `baseURL` is the app's API base URL ending in `/api/v1`.

### 9.1 Models

All numeric report values can arrive as integers or decimals (`60`, `60.0`, `6.4`), so decode them as
`Double`. Every metric is optional because it can be `null`.

```swift
import Foundation

enum ReportRange: String, CaseIterable {
    case days7 = "7d", days30 = "30d", days90 = "90d", months12 = "12m"
}

/// `suppression_reasons` is a JSON object (key -> sentence) or, when there are none, an EMPTY array `[]`
/// (PHP serialises an empty array that way). Anything else is a contract violation and is rejected,
/// so a backend change is noticed instead of being silently shown as "no reasons":
///   - object of strings      -> the map
///   - `[]`                   -> empty map
///   - non-empty array        -> DecodingError
///   - null, number, string, bool, or an object with non-string values -> DecodingError
struct SuppressionReasons: Decodable {
    let values: [String: String]

    init(from decoder: Decoder) throws {
        // 1. A JSON object whose values are all strings.
        if let single = try? decoder.singleValueContainer(),
           let map = try? single.decode([String: String].self) {
            values = map
            return
        }

        // 2. A JSON array: valid only when it is empty.
        if var array = try? decoder.unkeyedContainer() {
            guard array.isAtEnd else {
                throw DecodingError.dataCorrupted(DecodingError.Context(
                    codingPath: decoder.codingPath,
                    debugDescription: "suppression_reasons must be an object or an empty array; got a non-empty array."))
            }
            values = [:]
            return
        }

        // 3. Anything else.
        throw DecodingError.typeMismatch(SuppressionReasons.self, DecodingError.Context(
            codingPath: decoder.codingPath,
            debugDescription: "suppression_reasons must be an object of strings or an empty array."))
    }

    subscript(key: String) -> String? { values[key] }
}

struct Period: Decodable { let start: String; let end: String }

struct Features: Decodable {
    let baselineReports: Bool
    let wellbeingReports: Bool
    let workChallenges: Bool
    enum CodingKeys: String, CodingKey {
        case baselineReports = "baseline_reports"
        case wellbeingReports = "wellbeing_reports"
        case workChallenges = "work_challenges"
    }
}

/// Shared envelope (engagement, productivity, challenges, wellbeing, baseline): note data.data.
struct ReportEnvelope<Payload: Decodable>: Decodable {
    struct Body: Decodable {
        let range: String
        let period: Period
        let minGroupSize: Int
        let features: Features
        let data: Payload
        let suppressionReasons: SuppressionReasons
        enum CodingKeys: String, CodingKey {
            case range, period, features, data
            case minGroupSize = "min_group_size"
            case suppressionReasons = "suppression_reasons"
        }
    }
    let data: Body
}

struct SummaryReport: Decodable {
    struct Body: Decodable {
        let range: String
        let period: Period
        let features: Features
        let summary: Summary
        let days: [Day]
    }
    struct Summary: Decodable {
        let averageActive: Double?
        let focusPerMember: Double?
        let reclaimedHours: Double?
        let blockedOpens: Double?
        let moodAverage: Double?
        let moodDistribution: [String: Int]?
        let wellbeingLocked: Bool
        let wellbeingLockReason: String?
        let seatLimit: Int
        let seatsUsed: Int
        let seatsAvailable: Int
        let pendingInvitations: Int
        let suppressionReasons: SuppressionReasons
        enum CodingKeys: String, CodingKey {
            case averageActive = "average_active", focusPerMember = "focus_per_member"
            case reclaimedHours = "reclaimed_hours", blockedOpens = "blocked_opens"
            case moodAverage = "mood_average", moodDistribution = "mood_distribution"
            case wellbeingLocked = "wellbeing_locked", wellbeingLockReason = "wellbeing_lock_reason"
            case seatLimit = "seat_limit", seatsUsed = "seats_used"
            case seatsAvailable = "seats_available", pendingInvitations = "pending_invitations"
            case suppressionReasons = "suppression_reasons"
        }
    }
    struct Day: Decodable {
        let date: String
        let eligibleMembers: Double?
        let activeMembers: Double?
        let focusMinutes: Double?
        let suppressionReasons: SuppressionReasons
        enum CodingKeys: String, CodingKey {
            case date
            case eligibleMembers = "eligible_members", activeMembers = "active_members"
            case focusMinutes = "focus_minutes", suppressionReasons = "suppression_reasons"
        }
    }
    let data: Body
}
```

Add the fields your screens need; the full field lists are in section 4.

Decoding of `suppression_reasons` is deliberately **strict**: a malformed value throws a
`DecodingError` for the whole response instead of being shown as "no reasons". Catch it where the
response is decoded, log it for developers (not the user), and show a generic error with a retry
button. The client in 9.2 wraps it as `ReportsError.decoding`.

### 9.2 Client with headers and error mapping

```swift
enum ReportsError: Error {
    case unauthenticated                      // 401: sign the user out
    case notAllowed(message: String)          // 403: hide Reports, no retry
    case packageRequired(message: String)     // 403 with the Premium message
    case invalidRange                         // 422
    case decoding(Error)                      // 200 but the body broke the contract (log it; show a generic error)
    case server(status: Int, message: String?)
    case network(Error)
}

final class OrganizationReportsClient {
    private let baseURL: URL                   // e.g. https://api.example.com/api/v1
    private let tokenProvider: () -> String?   // the MOBILE token only
    private let session: URLSession
    private let decoder = JSONDecoder()

    init(baseURL: URL, session: URLSession = .shared, tokenProvider: @escaping () -> String?) {
        self.baseURL = baseURL; self.session = session; self.tokenProvider = tokenProvider
    }

    func get<T: Decodable>(_ section: String, range: ReportRange, as type: T.Type) async throws -> T {
        guard let token = tokenProvider() else { throw ReportsError.unauthenticated }

        var components = URLComponents(
            url: baseURL.appendingPathComponent("organization/reports/\(section)"),
            resolvingAgainstBaseURL: false)!
        components.queryItems = [URLQueryItem(name: "range", value: range.rawValue)]

        var request = URLRequest(url: components.url!)
        request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
        request.setValue("application/json", forHTTPHeaderField: "Accept")

        let (data, response): (Data, URLResponse)
        do { (data, response) = try await session.data(for: request) }
        catch { throw ReportsError.network(error) }

        let status = (response as? HTTPURLResponse)?.statusCode ?? 0
        switch status {
        case 200:
            do { return try decoder.decode(T.self, from: data) }
            catch { throw ReportsError.decoding(error) }
        case 401:
            throw ReportsError.unauthenticated
        case 403:
            let message = (try? JSONDecoder().decode([String: String].self, from: data))?["message"] ?? ""
            if message.contains("Premium or Custom") { throw ReportsError.packageRequired(message: message) }
            throw ReportsError.notAllowed(message: message)
        case 422:
            throw ReportsError.invalidRange
        default:
            let message = (try? JSONDecoder().decode([String: String].self, from: data))?["message"]
            throw ReportsError.server(status: status, message: message)
        }
    }
}
```

Usage:

```swift
let client = OrganizationReportsClient(baseURL: apiBase, tokenProvider: { Keychain.mobileToken })

do {
    let summary = try await client.get("summary", range: .days7, as: SummaryReport.self)
    let features = summary.data.features

    // Premium-only sections: check the flag first, do not call blindly.
    if features.wellbeingReports {
        struct WellbeingData: Decodable { let checkInCount: Int?
            enum CodingKeys: String, CodingKey { case checkInCount = "check_in_count" } }
        let wellbeing = try await client.get("wellbeing", range: .days7,
                                             as: ReportEnvelope<WellbeingData>.self)
        _ = wellbeing
    }
} catch ReportsError.unauthenticated {
    // 401: clear the session and show sign-in
} catch ReportsError.notAllowed {
    // 403: the user may not see reports; hide the Reports entry
} catch ReportsError.packageRequired {
    // 403: show the "Premium" locked state
}
```

### 9.3 Handling `null` and suppression in the UI

```swift
func focusCardText(_ s: SummaryReport.Summary) -> String {
    guard let value = s.focusPerMember else {
        // null means withheld or unavailable. Never show 0.
        return s.suppressionReasons["focus_per_member"] ?? "Not enough data to show this safely."
    }
    return String(format: "%.0f min per member", value)
}
```

Rules: show `null` as "not available" plus the reason, keep seat counts visible, and render the daily
chart with gaps for `null` days rather than zeros. Dates are `YYYY-MM-DD` UTC strings: parse them with
a UTC calendar and a fixed `en_US_POSIX` locale so the day does not shift in the user's time zone.

---

## 10. Android integration examples (Kotlin)

These examples call the mobile endpoints, which are implemented and tested in this change but
**not deployed**, so they will not work against Staging or Production until released (section 12). They use Retrofit and `kotlinx.serialization`; adapt to the Moshi or Gson
setup the app already uses.

### 10.1 Models

Use `Double?` for numbers (JSON integers decode into `Double`). `suppression_reasons` is an object of
strings or an **empty** array `[]`; the serializer below accepts exactly those two and **rejects
everything else** (a non-empty array, `null`, a number, an object with non-string values), the same
rule as the Swift decoder in section 9.1. The field is required, so a missing key also fails.

```kotlin
import kotlinx.serialization.KSerializer
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.SerializationException
import kotlinx.serialization.descriptors.SerialDescriptor
import kotlinx.serialization.encoding.Decoder
import kotlinx.serialization.encoding.Encoder
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonDecoder
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonEncoder
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.jsonPrimitive

enum class ReportRange(val value: String) { D7("7d"), D30("30d"), D90("90d"), M12("12m") }

@Serializable data class Period(val start: String, val end: String)

@Serializable
data class Features(
    @SerialName("baseline_reports") val baselineReports: Boolean,
    @SerialName("wellbeing_reports") val wellbeingReports: Boolean,
    @SerialName("work_challenges") val workChallenges: Boolean,
)

/**
 * `suppression_reasons`: a JSON object of strings, or an EMPTY array `[]` (how PHP serialises an empty
 * array). Anything else is a contract violation and throws instead of being shown as "no reasons".
 */
@Serializable(with = SuppressionReasonsSerializer::class)
data class SuppressionReasons(val values: Map<String, String>) {
    operator fun get(key: String): String? = values[key]
}

object SuppressionReasonsSerializer : KSerializer<SuppressionReasons> {
    override val descriptor: SerialDescriptor = JsonElement.serializer().descriptor

    override fun deserialize(decoder: Decoder): SuppressionReasons {
        val input = decoder as? JsonDecoder ?: throw SerializationException("JSON input is required")
        return when (val element = input.decodeJsonElement()) {
            is JsonObject -> SuppressionReasons(
                element.mapValues { (key, value) ->
                    (value as? JsonPrimitive)?.takeIf { it.isString }?.content
                        ?: throw SerializationException("suppression_reasons[$key] must be a string")
                },
            )
            is JsonArray ->
                if (element.isEmpty()) SuppressionReasons(emptyMap())
                else throw SerializationException("suppression_reasons must be an object or an empty array; got a non-empty array")
            else -> throw SerializationException("suppression_reasons must be an object or an empty array")
        }
    }

    override fun serialize(encoder: Encoder, value: SuppressionReasons) {
        val output = encoder as? JsonEncoder ?: throw SerializationException("JSON output is required")
        output.encodeJsonElement(JsonObject(value.values.mapValues { JsonPrimitive(it.value) }))
    }
}

@Serializable
data class SummaryResponse(val data: Body) {
    @Serializable
    data class Body(
        val range: String,
        val period: Period,
        val features: Features,
        val summary: Summary,
        val days: List<Day>,
    )

    @Serializable
    data class Summary(
        @SerialName("average_active") val averageActive: Double? = null,
        @SerialName("focus_per_member") val focusPerMember: Double? = null,
        @SerialName("reclaimed_hours") val reclaimedHours: Double? = null,
        @SerialName("blocked_opens") val blockedOpens: Double? = null,
        @SerialName("mood_average") val moodAverage: Double? = null,
        @SerialName("mood_distribution") val moodDistribution: Map<String, Int>? = null,
        @SerialName("wellbeing_locked") val wellbeingLocked: Boolean,
        @SerialName("wellbeing_lock_reason") val wellbeingLockReason: String? = null,
        @SerialName("seat_limit") val seatLimit: Int,
        @SerialName("seats_used") val seatsUsed: Int,
        @SerialName("seats_available") val seatsAvailable: Int,
        @SerialName("pending_invitations") val pendingInvitations: Int,
        @SerialName("suppression_reasons") val suppressionReasons: SuppressionReasons,
    )

    @Serializable
    data class Day(
        val date: String,
        @SerialName("eligible_members") val eligibleMembers: Double? = null,
        @SerialName("active_members") val activeMembers: Double? = null,
        @SerialName("focus_minutes") val focusMinutes: Double? = null,
        @SerialName("suppression_reasons") val suppressionReasons: SuppressionReasons,
    )
}

/** Shared envelope for engagement, productivity, challenges, wellbeing and baseline (note data.data). */
@Serializable
data class ReportEnvelope<T>(val data: Body<T>) {
    @Serializable
    data class Body<T>(
        val range: String,
        val period: Period,
        @SerialName("min_group_size") val minGroupSize: Int,
        val features: Features,
        val data: T,
        @SerialName("suppression_reasons") val suppressionReasons: SuppressionReasons,
    )
}
```

Configure the parser with `ignoreUnknownKeys = true` so a new backend field never crashes the app, and
`coerceInputValues = true` is **not** needed (nulls are explicit). Do not turn on settings that make
decoding more lenient for `suppression_reasons`; a `SerializationException` there means the backend
contract changed. Section 10.2 maps it to a generic failure.

### 10.2 Retrofit service, interceptor and error mapping

```kotlin
import okhttp3.Interceptor
import okhttp3.Response
import retrofit2.http.GET
import retrofit2.http.Query

interface OrganizationReportsApi {
    @GET("organization/reports/summary")
    suspend fun summary(@Query("range") range: String): SummaryResponse

    @GET("organization/reports/engagement")
    suspend fun engagement(@Query("range") range: String): kotlinx.serialization.json.JsonElement
    // Replace JsonElement with typed ReportEnvelope<EngagementData> models once the screens are defined.
    // productivity, challenges, wellbeing and baseline follow the same pattern.
}

/** Adds the MOBILE token. Never add a dashboard token here. */
class AuthInterceptor(private val tokenProvider: () -> String?) : Interceptor {
    override fun intercept(chain: Interceptor.Chain): Response {
        val builder = chain.request().newBuilder().header("Accept", "application/json")
        tokenProvider()?.let { builder.header("Authorization", "Bearer $it") }
        return chain.proceed(builder.build())
    }
}

sealed interface ReportResult<out T> {
    data class Success<T>(val value: T) : ReportResult<T>
    data object Unauthenticated : ReportResult<Nothing>              // 401: sign the user out
    data class NotAllowed(val message: String) : ReportResult<Nothing>      // 403: hide Reports
    data class PackageRequired(val message: String) : ReportResult<Nothing> // 403 Premium message
    data object InvalidRange : ReportResult<Nothing>                 // 422
    data class Failure(val status: Int?, val message: String?) : ReportResult<Nothing>
}

suspend fun <T> reportCall(block: suspend () -> T): ReportResult<T> = try {
    ReportResult.Success(block())
} catch (e: retrofit2.HttpException) {
    val message = runCatching {
        kotlinx.serialization.json.Json.parseToJsonElement(e.response()?.errorBody()?.string().orEmpty())
            .let { (it as? JsonObject)?.get("message")?.jsonPrimitive?.contentOrNull }
    }.getOrNull().orEmpty()
    when (e.code()) {
        401 -> ReportResult.Unauthenticated
        403 -> if ("Premium or Custom" in message) ReportResult.PackageRequired(message)
               else ReportResult.NotAllowed(message)
        422 -> ReportResult.InvalidRange
        else -> ReportResult.Failure(e.code(), message)
    }
} catch (e: kotlinx.serialization.SerializationException) {
    // The response did not match the documented contract (for example a malformed suppression_reasons).
    // Log it for developers; show a generic error. Never treat it as "no reasons".
    ReportResult.Failure(null, "Unexpected response format")
} catch (e: java.io.IOException) {
    ReportResult.Failure(null, e.message)
}
```

Usage in a ViewModel:

```kotlin
viewModelScope.launch {
    when (val result = reportCall { api.summary(ReportRange.D7.value) }) {
        is ReportResult.Success -> {
            val body = result.value.data
            _state.value = ReportsState.Loaded(body)
            // Premium-only sections: check the flag, do not call blindly.
            _showWellbeing.value = body.features.wellbeingReports
            _showBaseline.value = body.features.baselineReports
        }
        ReportResult.Unauthenticated -> sessionManager.signOut()
        is ReportResult.NotAllowed -> _state.value = ReportsState.Hidden   // 403: no retry
        is ReportResult.PackageRequired -> _state.value = ReportsState.LockedPremium
        ReportResult.InvalidRange -> error("Only 7d, 30d, 90d and 12m are valid")
        is ReportResult.Failure -> _state.value = ReportsState.Error(result.message)
    }
}
```

### 10.3 Handling `null` and suppression in the UI

```kotlin
fun focusCardText(s: SummaryResponse.Summary): String {
    val value = s.focusPerMember
        ?: return s.suppressionReasons["focus_per_member"]
            ?: "Not enough data to show this safely."   // null means withheld, never show 0
    return "${value.toInt()} min per member"
}
```

Same rules as iOS: `null` is not zero, keep seat counts visible, leave gaps for `null` days in
charts, and parse `YYYY-MM-DD` dates as UTC (`LocalDate.parse`) so the day never shifts with the
device time zone. Clear any in-memory or on-disk report cache on sign-out.

---

## 11. Implementation status

### 11.1 Already implemented and verified in the repository

| Item | Where | Notes |
|---|---|---|
| Six dashboard report endpoints (`summary`, `engagement`, `productivity`, `challenges`, `wellbeing`, `baseline`) | `app/Organization/Routes/api.php` (the `reports` group), `OrganizationReportController` | `GET /api/v1/organizations/{organization}/reports/…`. Dashboard guard only. |
| CSV export | same, `reports/export` | Dashboard only. Not for mobile. |
| Baseline write endpoints | same, `POST reports/baseline`, `POST reports/baseline/{baseline}/lock` | Owner or Pivot Super Admin, Premium. Dashboard only. |
| Report logic, privacy and package gating | `OrganizationReportService`, `OrganizationReportRules`, `OrganizationReportResponse` | k-anonymity 20, ranges `7d|30d|90d|12m`, Premium gates. |
| Permission `reports.view` and policy `viewReports` | `OrganizationRole`, `OrganizationPolicy` | Owner, Admin, Analyst, and Pivot staff. Not ORG_MEMBER. |
| Tenant isolation for dashboard routes | `EnsureOrganizationTenant` | Not applied to mobile routes (no `{organization}`). |
| Mobile authentication | `POST /api/v1/auth/login` etc.; guard `sanctum` | Mobile token, no expiry. |
| Mobile organization routes | `app/Organization/Routes/api.php` (mobile group) | `organization.auth:sanctum`, `organization.user`. Hub, teams, focus sessions, join. At `170fb37` the group had **no reports**; this change adds them (section 11.3). |
| Personal usage report | `GET /api/v1/user/usage-report` | Personal data only. A different feature. |

### 11.2 APIs that existed and were changed

The dashboard report endpoints were **not** changed. Changes made for mobile reuse in this change:

| Item | Change |
|---|---|
| `activeOrganizationFor()` | Removed from `OrganizationHubController` and `MobileOrganizationTeamFocusController` and replaced by one shared `ActiveOrganizationResolver::forUser()`, also used by the new reports controller. Same rules as before. The Hub, notice, event and Team Focus regression tests were re-run (section 11.7). |
| `GET /api/v1/organization/hub` | Adds `data.can_view_reports` (decision B2). Additive. |
| `OrganizationServiceProvider` | Adds the `organization-reports` rate limiter. |

### 11.3 New mobile Organization Reports APIs (implemented, Tested)

| # | Item | Status |
|---|---|---|
| 1 | `GET /api/v1/organization/reports/summary` | Implemented and tested, not deployed |
| 2 | `GET /api/v1/organization/reports/engagement` | Implemented and tested, not deployed |
| 3 | `GET /api/v1/organization/reports/productivity` | Implemented and tested, not deployed |
| 4 | `GET /api/v1/organization/reports/challenges` | Implemented and tested, not deployed |
| 5 | `GET /api/v1/organization/reports/wellbeing` | Implemented and tested, not deployed |
| 6 | `GET /api/v1/organization/reports/baseline` | Implemented and tested, not deployed |
| 7 | `can_view_reports` on `GET /organization/hub` (B2) | Implemented and tested |
| 8 | `MobileOrganizationReportController` | Implemented |
| 9 | Tests, Postman folder "6. Mobile organization reports", `Docs/reports-and-usage-api.md` section 5.9 | Done |

No export, baseline creation or baseline lock route exists on mobile (a test checks that `POST`
returns `405` and that no export or lock path exists).

Files inspected for this guide:

- `Docs/Pivot_Reports_and_APIs_Specification.pdf` (text extracted; the specification itself lists
  organization reports for the Organization Portal only and calls `/user/usage-report` a separate
  personal endpoint)
- `Docs/reports-and-usage-api.md`
- `app/Organization/Routes/api.php`
- `app/Organization/Http/Controllers/OrganizationReportController.php`
- `app/Organization/Http/Controllers/OrganizationHubController.php`
- `app/Organization/Http/Controllers/MobileOrganizationTeamFocusController.php`
- `app/Organization/Services/OrganizationReportService.php`
- `app/Organization/Services/OrganizationReportRules.php`
- `app/Organization/Data/OrganizationReportResponse.php`
- `app/Organization/Services/OrganizationAccessService.php`
- `app/Organization/Policies/OrganizationPolicy.php`
- `app/Organization/Enums/OrganizationRole.php`, `OrganizationPermission.php`
- `app/Organization/Http/Middleware/EnsureOrganizationTenant.php`,
  `AuthenticateOrganizationRequest.php`, `UseCorporateUserModel.php`
- `app/Organization/Repositories/OrganizationMembershipRepository.php`
- `app/Organization/Services/OrganizationDashboardAuthService.php`
- `app/Organization/Exceptions/OrganizationApiExceptionRenderer.php`
- `app/Organization/OrganizationServiceProvider.php` (middleware aliases)
- `app/Http/Middleware/Authenticate.php`
- `app/Http/Controllers/Auth/AuthController.php`, `app/Services/AuthService.php`
- `app/Organization/Enums/PivotRole.php` (Pivot staff permissions)
- `app/Organization/Jobs/AggregateOrganizationDailyMetrics.php` (which dates are aggregated)
- `tests/Feature/Organization/OrganizationDashboardAuthTest.php` (token isolation tests, read only)
- `config/auth.php`, `config/sanctum.php`, `bootstrap/app.php`, `routes/api.php`

`OrganizationReportService.php` (as in `170fb37`) was read for `summary()`, `engagement()`, `productivity()`, `wellbeing()`, `challenges()`, `baselineReport()`,
`baselineComparison()`, `baselineResponseData()`, `weeklyGoalAchievement()`, `groupRowsByWeek()` and
the participant-count helpers. No endpoint was called, no test was run, and no database was queried
to prepare this guide.

### 11.4 Behaviour of the mobile route (now covered by tests)

- `organization.auth:sanctum` authenticates before any model lookup, so a missing or invalid token
  is `401` first. Tested, with real mobile and dashboard tokens.
- `organization.user` turns a legacy token owner into `App\Models\User` so policies work.
- The controller authorizes with `Gate::forUser($user)->authorize('viewReports', $organization)`,
  the same policy as the dashboard. Tested for Owner, Admin, Analyst (allowed), plain member,
  role-only user, suspended membership, suspended organization, ended contract and Pivot staff
  without a membership (all `403`).
- A mobile route has no `{organization}` parameter, so `EnsureOrganizationTenant` is not used. Its
  extra protections are not needed because the client sends no organization ID and the organization
  comes only from the user's own membership. **Not provided on mobile:** the
  `TENANT_ACCESS_DENIED` audit-log entry that the tenant middleware writes on the dashboard. A
  refused mobile request is not audit-logged.

### 11.5 Design decisions (approved and implemented)

| # | Decision | Implemented as | Evidence |
|---|---|---|---|
| B1 | Role-only users and organization selector | Access only with an **active membership**. No organization ID is accepted from the client; `organization_id` is ignored. | Tests: role without membership, no membership, spoofed `organization_id`. |
| B2 | How the app learns it may show Reports | Read-only `data.can_view_reports` on `GET /organization/hub`. No role names. | Tests: Owner, Admin, Analyst true; member, no organization, suspended organization false. |
| B3 | URL shape | `/api/v1/organization/reports/{section}`. | Route tests. |
| B4 | Payload | Identical to the dashboard payloads, same service methods. | Test compares mobile and dashboard JSON for six sections times four ranges. |
| B5 | Rate limiting | `throttle:organization-reports`, 30 per minute per user, shared by all six endpoints. | Test: 31st request is `429` with `Retry-After`; another user unaffected. |
| B6 | Pivot staff on mobile | Out of scope: no special access. | Test: staff without membership gets `403`. |
| B7 | Suspended organization | `403`, no special access or message. | Tests: suspended organization, suspended membership, ended contract. |
| B8 | Which sections first | All six implemented. Wellbeing and Baseline keep the Premium or Custom restriction. | Tests: Standard gets `403` with the dashboard messages; Premium and Custom get `200`. |

Open product decisions inherited from the reports project and still open (they affect what the apps
can show): D3 (department/year breakdown absent), D4 (work challenges deferred), D5 (reads not
recorded), D6 (hourly rate stored in `reporting_config.blended_hourly_rate`), and D1 (personal report
limited to 7d and 30d). They come from the reports project; their source document is not part of this change.

### 11.7 Test results (scratch database, 2026-12-20)

Run in a clean checkout of `170fb37` with only the mobile changes applied:

- `MobileOrganizationReportsTest`: 21 passed.
- Hub, Notice access, Event hub, Team Focus, Workshop and report-rules suites passed, except tests
  that also fail without the mobile changes:
  - `OrganizationNoticeAccessTest` (member told about notices view) and two tests in
    `OrganizationDashboardAuthTest` (member login, revoked role) expect an `ORG_MEMBER` permission
    list of `events.view`, `workshops.view`, `notices.view`, but the role also returns
    `teams.view` and `focus_sessions.view`. Confirmed failing on `170fb37` without the mobile changes.
  - Nine password-reset and setup-link tests in `OrganizationDashboardAuthTest` fail on
    `170fb37` without the mobile changes (11 failures in that file on `170fb37` alone). They do not touch the
    reports routes.

### 11.6 Backend observations to confirm (found while checking the response shapes)

These are not mobile design decisions and not part of B1 to B8. They are facts read from
`OrganizationReportService` that the backend owner should confirm or fix. The mobile work **changed
no calculation and no contract**: the mobile endpoints return what the dashboard returns, so every
observation below applies to both. All five remain **open**; none was fixed because a fix would
change a dashboard contract and needs an explicit decision, with tests, from the backend owner.

| # | Observation | Where | Effect on the apps |
|---|---|---|---|
| O1 | `challenges.data.group_challenges.distinct_participants` is the **sum of the daily** `group_participants` counts, not a distinct count over the range (the summary's `group_participants` does use a range-level distinct count). | `challenges()`, `$groupParticipants` | For a multi-day range the number can exceed the number of different people. Do not label it "unique people" until confirmed. **Status: open, unchanged.** Changing it would alter a dashboard figure; it needs a decision and a test from the backend owner. |
| O2 | `summary.baseline` and `reports/baseline` return **different shapes** for the baseline (string `period` and `locked_on` in one; object `period` and `locked_at` in the other). | `summary()`, `baselineReport()` | Use the Baseline report for baseline numbers; do not share a model between the two. **Status: open, unchanged.** Unifying the shapes would break the dashboard contract. |
| O3 | In `summary.baseline`, `focus_minutes_per_member`, `blocked_opens_per_member`, `reclaimed_minutes_per_member` and `mood_average` are always `null` in the service. | `summary()` | The summary cannot show baseline numbers; only the Baseline report can. **Status: open, unchanged.** |
| O4 | **Re-scoped.** Today normally has no daily row, so it is absent from the daily series; a stored row whose blocking data is unavailable is returned with `rate_percent: null` and a `suppression_reason` (`blocking_adoption`). At `170fb37` the nightly job aggregates yesterday only. | `engagement()`, `AggregateOrganizationDailyMetrics` | Always render an "unavailable" state and treat the exact nightly run time as unknown. **Status: open, unchanged.** The apps must ignore keys they do not know. |
| O5 | **Re-scoped.** This guide describes `170fb37` plus the mobile-only changes. | git | Re-verify section 4 against whatever is actually deployed before the apps depend on it. **Status: open.** The mobile work did not edit `OrganizationReportService.php`, `AggregateOrganizationDailyMetrics.php` or `config/organization.php`. |

---

## 12. Backend implementation checklist

Done in this change (nothing deployed):

- [x] Decisions B1 to B8 approved (section 11.5).
- [x] One shared `ActiveOrganizationResolver`, used by the Hub, Team Focus and reports controllers.
- [x] `MobileOrganizationReportController` with six read-only methods that delegate to
      `OrganizationReportService`; `viewReports` policy; baseline package check.
- [x] Six `GET` routes under `organization/reports/` in the mobile group, with
      `throttle:organization-reports` (30 per minute per user).
- [x] `organization_id` from the client is ignored.
- [x] No export or baseline write route on mobile.
- [x] `can_view_reports` on `GET /organization/hub`.
- [x] Feature tests (`MobileOrganizationReportsTest`, 21 tests).
- [x] `Docs/reports-and-usage-api.md` section 5.9, the Postman folder "6. Mobile organization
      reports", and this document.

Still to do before the apps rely on it:

- [ ] Review, commit and release the work (not done; needs approval).
- [ ] **Re-verify every JSON example in section 4 and 5.1 against real responses** from the
      deployed mobile endpoints (Premium and Standard, an organization with 20+ members and one
      under 20, empty range, no locked baseline) and replace the illustrative values.
- [ ] Decide O1 to O5 (section 11.6) or document the final behaviour.
- [ ] Add decoder tests in both apps with fixtures for `suppression_reasons`: `{}`-style object,
      `[]`, a non-empty array (must fail), `null` (must fail), and a number (must fail).
- [ ] Give the iOS and Android teams a staging organization with 20 or more members (and one under
      20) to test against.
- [ ] Release checklist: full test suite, review, staging deploy, mobile team smoke test with the
      Owner, Analyst and Member roles.
