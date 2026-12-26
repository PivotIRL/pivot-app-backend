# Reports and usage API reference

Every new or changed endpoint from the Pivot "Reports and graphs" implementation
(`Docs/reports-implementation-tasks.md`, tasks 1–18), documented from the code on the
`organaization-report` branch.

Source documents: `Docs/Pivot_Reports_and_APIs_Specification.pdf` and
`Docs/reports-implementation-tasks.md`. Where the code and the specification disagree, this
file describes **the code**, and the disagreement is listed under
[Unresolved documentation items](#11-unresolved-documentation-items).

Companion Postman collection: `Docs/postman/Pivot_Reports_API.postman_collection.json`.

- [1. Conventions](#1-conventions)
- [2. Authentication, tenancy and permissions](#2-authentication-tenancy-and-permissions)
- [3. The privacy model](#3-the-privacy-model)
- [4. Package gating](#4-package-gating)
- [5. Organization report endpoints](#5-organization-report-endpoints)
- [6. Member detail endpoint](#6-member-detail-endpoint)
- [7. Personal usage report endpoint](#7-personal-usage-report-endpoint)
- [8. Other changed endpoints](#8-other-changed-endpoints)
- [9. Data pipeline (console)](#9-data-pipeline-console)
- [10. Not implemented: pulse responses (task 19)](#10-not-implemented-pulse-responses-task-19)
- [11. Unresolved documentation items](#11-unresolved-documentation-items)

---

## 1. Conventions

| Item | Value |
|---|---|
| Base path | `/api/v1` |
| Organization report prefix | `/api/v1/organizations/{organization}/reports` |
| Content type | `application/json` (the CSV export returns `text/csv; charset=UTF-8`) |
| Route ID constraint | `{organization}`, `{membership}` and `{baseline}` must match `[0-9]{1,19}`. Anything else never reaches the database and returns `404`. |
| Time zone | Every report window, date key and week key is **UTC**. The personal report states `"timezone": "UTC"` in its payload. |
| Week start | Monday (`week_start` is the Monday of that ISO week, as a date string). |

### 1.1 The `range` parameter

Organization report endpoints take `?range=`. It is optional; the default is `30d`.

| `range` | Days in the window |
|---|---|
| `7d` | 7 |
| `30d` | 30 (default) |
| `90d` | 90 |
| `12m` | 365 |

The window is `end = end of today (UTC)`, `start = start of the day (days − 1) before today`, so
`7d` covers today and the six days before it.

Any other value — including `14d`, an empty string or a non-string — returns `422`:

```json
{
  "message": "Invalid data provided.",
  "errors": {
    "range": ["The selected report range is invalid. Supported values are 7d, 30d, 90d, and 12m."]
  }
}
```

`GET /user/usage-report` is different: it accepts only `7d` and `30d` (decision D1). See
[section 7](#7-personal-usage-report-endpoint).

### 1.2 Response envelopes

Three shapes are in use. They are not interchangeable.

**A. The shared report envelope** — `engagement`, `productivity`, `challenges`, `wellbeing`
and `baseline` (built by `App\Organization\Data\OrganizationReportResponse`):

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-06", "end": "2026-12-12" },
    "min_group_size": 20,
    "features": {
      "baseline_reports": true,
      "mood_trends": false,
      "wellbeing_reports": true,
      "work_challenges": true
    },
    "data": { "…": "endpoint-specific payload" },
    "suppression_reasons": { "…": "metric key → reason" }
  }
}
```

Note the nested `data.data`.

**B. The summary envelope** — `GET reports/summary` only. It predates the shared envelope and
keeps its own keys: `range`, `period`, `min_group_size`, `retention_months`, `features`,
`summary`, `days`, `weekly`, `baseline`. It has **no** top-level `data.data` and **no**
top-level `suppression_reasons`; reasons live in `summary.suppression_reasons` and in each
day's and week's own `suppression_reasons`.

**C. The mobile envelope** — `GET /user/usage-report` and the personal log endpoints:

```json
{ "success": true, "data": { "…": "payload" } }
```

### 1.3 `suppression_reasons` serialisation

`suppression_reasons` is a map of metric key → sentence. **When it is empty it serialises as
`[]`, not `{}`** (PHP's empty array). Clients must tolerate both. The same applies to the
per-day `suppression_reasons` inside `productivity.distractions_stopped.daily[]` and to the
per-week `suppression_reasons` in `summary.weekly.active_members[]`.

Some endpoints use a dotted key to point at one slice of a series, for example
`"daily_active_members.2026-12-11"`, `"organizational_energy_index.2026-12-07"`,
`"blocking_adoption.2026-12-11"`.

---

## 2. Authentication, tenancy and permissions

### 2.1 Guards

| Endpoint group | Guard | Header |
|---|---|---|
| `/organizations/{organization}/reports/*`, `/organizations/{organization}/members/{membership}` | `organization-dashboard` (Sanctum token with the `organization-dashboard` ability) | `Authorization: Bearer <dashboardToken>` |
| `/organization/reports/*` (mobile, section 5.9), `/user/usage-report` and every personal log endpoint | `sanctum` (mobile token) | `Authorization: Bearer <mobileToken>` |
| `/leaderboard`, `/leaderboard/emotion` | none (public) | — |

The two token types are not interchangeable. A mobile token on a dashboard route, or the
reverse, returns `401`.

### 2.2 Middleware order on dashboard report routes

1. `organization.auth:organization-dashboard` — authenticates before route model binding, so a
   missing or invalid token gives `401` before any ID is looked up.
2. `organization.dashboard` (`EnsureOrganizationDashboardAccess`) — re-checks the token
   ability, that the dashboard account is not disabled, and that the user still has dashboard
   access on **every** request. It then swaps in the real `App\Models\User` so the policies run.
3. `organization.tenant` (`EnsureOrganizationTenant`, full mode) — tenant isolation.
4. `scopeBindings()` — `{membership}` and `{baseline}` resolve only inside `{organization}`.
5. The controller's `Gate::authorize(...)` policy check.
6. For some endpoints, a package check (see [section 4](#4-package-gating)).

### 2.3 Permissions

| Endpoint | Ability | Permission |
|---|---|---|
| `GET reports/summary`, `engagement`, `productivity`, `challenges`, `wellbeing`, `baseline`, `export` | `viewReports` | `reports.view` |
| `POST reports/baseline`, `POST reports/baseline/{baseline}/lock` | `manageReportingSettings` | `organization.reporting_settings.manage` |
| `GET members/{membership}` | `viewMembers` | `members.view` |

Who holds them:

| Role | `reports.view` | `members.view` | `organization.reporting_settings.manage` |
|---|---|---|---|
| `PIVOT_SUPER_ADMIN` (Pivot staff) | yes | yes | **yes** |
| `PIVOT_SUPPORT` (Pivot staff) | yes | yes | no |
| `ORG_OWNER` | yes | yes | **yes** |
| `ORG_ADMIN` | yes | yes | no |
| `ORG_ANALYST` | yes | **no** | no |
| `ORG_MEMBER` (no administrative role) | **yes (read only)** | no | no |

Two consequences worth stating plainly:

- **An Analyst can read every report but cannot open the member detail endpoint** (`403`).
- **A plain member reads the six report sections (`summary`, `engagement`, `productivity`, `challenges`, `wellbeing`, `baseline`) and nothing more.** The CSV export, the baseline writes and the member detail endpoint stay closed to members (`403`). Members see the same aggregates as everyone else, suppressed below 20 members, and no individual data.
- **`POST reports/baseline` and the lock endpoint are for the Owner and Pivot Super Admin.**
  `ORG_ADMIN`, `ORG_ANALYST` and `PIVOT_SUPPORT` get `403` with
  `"You do not have permission to manage this organization's reporting settings."`
  See [item U1](#11-unresolved-documentation-items) (resolved).

### 2.4 Tenant restrictions

`EnsureOrganizationTenant` runs in **member** mode on the six read-only report routes and in **full** mode on every other report and member route (export, baseline writes, member detail). In full mode:

- Pivot staff may enter any organization (the policy still decides the action).
- A user with **no relationship at all** to the organization gets `404`
  `{"message": "Organization not found."}` — the same answer as for an organization that does
  not exist, so other tenants' IDs cannot be probed. The attempt is written to the audit log
  as `TENANT_ACCESS_DENIED`, without `organization_id`.
- A user who **is** related but has no usable administrative role — an active `ORG_MEMBER`, for
  example — gets `403` `{"message": "You do not have access to this organization."}`. This
  comes from the middleware, before any policy runs. The read-only member group
  (`organization.tenant:member`) covers events, workshops, notices, teams and the six read-only report
  routes; export and the baseline writes are not in it.
- A request carrying an `organization_id` input that disagrees with the route's
  `{organization}` gets `403` `{"message": "Cross-organization requests are not allowed."}`.
- A suspended organization gives `403` `{"message": "This organization is suspended."}`; an
  organization past its contract end gives `403`
  `{"message": "This organization's contract has expired."}`.

### 2.5 Status codes used by these endpoints

| Code | When |
|---|---|
| `200` | Success. |
| `201` | `POST reports/baseline` created a baseline. |
| `401` | Missing, invalid, expired or wrong-type token. `{"message": "Unauthenticated."}` |
| `403` | Policy refusal, tenant refusal, package refusal, cross-organization input, suspended or expired organization, disabled dashboard account. |
| `404` | Unknown or unrelated organization; a `{membership}` or `{baseline}` outside this organization; an ID that fails the `[0-9]{1,19}` constraint; another user's log record. |
| `422` | Validation failure (`range`, baseline body, `user_id` prohibited). Message is `"Invalid data provided."` with an `errors` map. |
| `429` | Mobile organization reports only: more than 30 requests per minute for one user. `{"message": "Too Many Attempts."}` with `Retry-After`. |
| `500` | Unhandled error. The personal log endpoints catch exceptions and return `{"success": false, "message": "…", "error": "…"}`. |

---

## 3. The privacy model

### 3.1 Minimum group size: 20

`App\Organization\Services\OrganizationReportRules::MIN_GROUP_SIZE` is **20** and is a
compile-time constant. It is echoed in every report payload as `min_group_size`.

A behavioural metric is released only when **at least 20 distinct members contributed to that
metric, in that period**. The contributor count is not the metric's own value: it is a count of
distinct member fingerprints recorded in `organization_report_participants` for that
`(organization, metric_key, metric_date, report_version)`. Fingerprints are salted hashes
(`fingerprint_key_id` + `member_fingerprint`), so the report layer counts people without being
able to name them.

Suppression is applied per metric **and per period slice**. The same metric can be released for
the range total and suppressed for one day inside it, or the reverse.

### 3.2 What a suppressed value looks like

The value becomes `null` and a sentence is added to the matching `suppression_reasons` key. The
field is always present — it is never dropped.

Two sentence templates are generated by the rules class:

| Kind | Template |
|---|---|
| Behavioural metric | `Fewer than 20 distinct members contributed to {metric} {period}.` |
| Population metric (`eligible_members`, baseline `active_users`) | `Fewer than 20 distinct members were eligible {period}.` |

`{period}` is one of `on 2026-12-11`, `in the selected range`,
`for the week starting 2026-12-07`, or `in the baseline period`.

Other reasons describe missing data rather than a small group, for example:

- `Challenges completed data is unavailable for the selected range.`
- `Screen-time data is unavailable for part of the selected range.`
- `No organization daily metric data is available for the selected range.`
- `No locked baseline is available for this organization.`
- `Work challenge categories are not defined in the available activity data.`
- `Onboarding completion has no timestamp, so it cannot be reliably assigned to the selected date range.`
- `Historical streak rate is unavailable because streak_logs stores current streak state, not reliable per-day history.`
- `The estimated productive capacity value is unavailable because reporting_config.blended_hourly_rate is missing or invalid.`
- `Wellbeing report metrics require a Premium or Custom package.`

### 3.3 What is never suppressed

Seat and invitation counts are administrative facts about the account, not behaviour, and are
always returned in full:

- `summary.seat_limit`, `summary.seats_used`, `summary.seats_available`,
  `summary.pending_invitations`
- `engagement.data.seat_usage.*`
- `engagement.data.funnel.invited`

`seats_used` counts distinct `user_id` on memberships with status `active`.
`pending_invitations` counts pending invitations that have not expired (for `engagement` it is
the count of distinct lower-cased e-mail addresses).

### 3.4 Suppression in the CSV export

`GET reports/export` streams the **summary** report as CSV. In it:

- A suppressed or unavailable value is written as an **empty cell**. There is no `null`
  literal, no `0` and no placeholder text in the value columns.
- The reason survives in the row's `suppression_reasons` column, as a **JSON object encoded
  into one CSV field** (`JSON_UNESCAPED_SLASHES`). When a row has no reasons the cell contains
  `[]`.
- `seat_limit`, `seats_used`, `seats_available` and `pending_invitations` are repeated on every
  row and are never blank.
- `mood_distribution` is a JSON object in one cell, or empty when suppressed.
- The last column, `record_type`, says what the row is: `daily`, `weekly`, or `summary`.

A fully suppressed daily row therefore looks like this (headers omitted):

```
2026-12-11,,,,,,,,,,,,,,,,,,,,,,,,,,,50,1,49,0,"{""eligible_members"":""Fewer than 20 distinct members were eligible on 2026-12-11."",""active_members"":""Fewer than 20 distinct members contributed to active_members on 2026-12-11."", …}",daily
```

See [section 5.8](#58-get-reportsexport) for the full column list.

### 3.5 Privacy boundaries carried over from the specification

- No endpoint in this set returns a member's name, e-mail, user ID or any per-person row.
  `GET members/{membership}` returns account and seat status only — the member detail test
  asserts that the member's name and e-mail do not appear anywhere in the response body.
- `productivity` reports total screen time only, never per-app figures. (Per-app figures exist
  only in the member's **own** `/user/usage-report`.)
- `/user/usage-report` never accepts a user ID. `user_id` is a `prohibited` rule, so passing it
  returns `422`.

---

## 4. Package gating

`Organization.package_code` is one of `STANDARD`, `PREMIUM`, `CUSTOM`.
`OrganizationReportRules::featureAvailable()` grants a Premium feature to `PREMIUM` and
`CUSTOM`, and to nothing else. The three gated feature keys are `baseline_reports`,
`wellbeing_reports` and `work_challenges`.

| Endpoint | `STANDARD` | `PREMIUM` / `CUSTOM` |
|---|---|---|
| `GET reports/summary` | `200`, mood fields `null` with reason `Wellbeing report metrics require a Premium or Custom package.`, `wellbeing_locked: true`, `wellbeing_lock_reason: "premium_required"` | `200`, mood fields released subject to the 20-member rule |
| `GET reports/engagement` | `200` | `200` |
| `GET reports/productivity` | `200` | `200` |
| `GET reports/challenges` | `200` | `200` |
| `GET reports/wellbeing` | **`403`** `The wellbeing report requires a Premium or Custom package.` | `200` |
| `GET reports/baseline` | **`403`** `The baseline report requires a Premium or Custom package.` | `200` |
| `POST reports/baseline`, `POST .../lock` | **`403`** (see note) | `201` / `200` for the Owner and Pivot Super Admin |
| `GET reports/export` | `200`, mood columns blank | `200` |
| `GET members/{membership}` | `200` | `200` |

The `features` block in every report payload reports the gate state:

```json
{ "features": { "baseline_reports": false, "mood_trends": false, "wellbeing_reports": false, "work_challenges": false } }
```

- `mood_trends` is **hard-coded `false`** for every package. It is not a package gate.
- `work_challenges` is `true` on Premium and Custom, but no work-challenge data is ever
  returned — `challenges.data.work_category_challenges` is always
  `{"value": null, "status": "deferred", "reason": "D4: no reliable WORK category challenge definition is available."}`,
  and `summary.work_challenges` is always `null`. Decision D4 is still open.

**Note on the baseline write endpoints.** The policy check runs *before* the package check, so
a user without `organization.reporting_settings.manage` sees the permission message, not the
package message. The Owner or a Pivot Super Admin on a `STANDARD` organization sees
`Baseline operations require a Premium or Custom package.`

---

## 5. Organization report endpoints

All of them live under `/api/v1/organizations/{organization}/reports`, behind the
`organization-dashboard` guard, `organization.tenant` (full mode) and `reports.view`, unless a
row below says otherwise.

| Method | Path | Permission | Package |
|---|---|---|---|
| `GET` | `reports/summary` | `reports.view` | any |
| `GET` | `reports/engagement` | `reports.view` | any |
| `GET` | `reports/productivity` | `reports.view` | any |
| `GET` | `reports/challenges` | `reports.view` | any |
| `GET` | `reports/wellbeing` | `reports.view` | Premium / Custom |
| `GET` | `reports/baseline` | `reports.view` | Premium / Custom |
| `POST` | `reports/baseline` | `organization.reporting_settings.manage` | Premium / Custom |
| `POST` | `reports/baseline/{baseline}/lock` | `organization.reporting_settings.manage` | Premium / Custom |
| `GET` | `reports/export` | `reports.view` | any |

### 5.1 `GET reports/summary`

Overview KPIs, a daily series and a weekly series, for `/overview` and `/reports`.

**Query parameters:** `range` (optional, default `30d`).

Uses envelope **B**. Extra top-level key: `retention_months` — the organization's
`reporting_config.retention_months`, clamped to 12–24, default 24.

`summary` fields (all behavioural ones subject to the 20-member rule):

| Field | Meaning |
|---|---|
| `average_active` | Mean `active_members` across the recorded days (rounded to an integer). |
| `focus_per_member` | `Σ focus_minutes ÷ Σ active_members` (1 dp). |
| `reclaimed_hours` | `Σ reclaimed_minutes ÷ 60` (1 dp). `organization_daily_metrics.reclaimed_minutes` counts each blocking event once — see [section 9](#9-data-pipeline-console). |
| `monotasking_blocks` | `Σ monotasking_blocks`. |
| `blocked_opens` | `Σ access_attempts`. |
| `blocked_per_member` | `Σ access_attempts ÷ Σ active_members` (1 dp). |
| `context_switches_prevented` | `Σ context_switches_prevented`. |
| `challenges_accepted` | `Σ challenge_acceptances`. |
| `challenges_completed` | `Σ challenges_completed`. `null` if any day in the range is missing the column. |
| `challenge_participants` | Distinct challenge participants over the whole range. |
| `blocking_members` | Distinct blocking members over the whole range. |
| `goals_total`, `goals_completed` | Sums; `null` if any day is missing. |
| `goal_completion_rate` | `goals_completed ÷ goals_total × 100` (1 dp). `null` with a reason when `goals_total` is 0 or either part is suppressed. |
| `screen_time_minutes` | `Σ screen_time_minutes`. Total only, never per app. |
| `group_sessions` | `Σ group_sessions`. |
| `group_participants` | Distinct group participants over the whole range. |
| `articles_assigned`, `articles_saved` | Sums. There is no "read" figure (decision D5). |
| `work_challenges` | Always `null`; reason always present (D4). |
| `streak_rate` | `Σ active_streak_users ÷ Σ active_members × 100` (1 dp). |
| `mood_responses`, `mood_average`, `mood_distribution` | Premium only, and only when every day in the range has a `mood_responders` count and the range meets 20 distinct responders. `mood_average` is the response-weighted mean on the stored 1–5 scale. |
| `wellbeing_locked` | `true` when the mood block is withheld. |
| `wellbeing_lock_reason` | `"premium_required"`, `"distinct_responder_counts_unavailable"`, or `null`. |
| `seat_limit`, `seats_used`, `seats_available`, `pending_invitations` | Never suppressed. |
| `suppression_reasons` | Map of the above keys to reasons. |

`days[]` carries the same metrics per UTC date, plus `eligible_members`, `streak_users` and
`onboarding_completed`, and its own `suppression_reasons`. `weekly.active_members[]` carries
`week_start`, `active_members`, `distinct_participants` and `suppression_reasons`, read from
`organization_weekly_metrics` (weekly distinct counts cannot be derived from daily rows).
`baseline` is the latest **locked** baseline, or `null`; on Standard it is always `null`
because the feature is off.

**`200` — Premium, well-populated range:**

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-06", "end": "2026-12-12" },
    "min_group_size": 20,
    "retention_months": 18,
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
      "seats_used": 1,
      "seats_available": 49,
      "pending_invitations": 0,
      "suppression_reasons": {
        "work_challenges": "Work challenge categories are not defined in the available activity data."
      }
    },
    "days": [
      {
        "date": "2026-12-11",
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
        { "week_start": "2026-12-07", "active_members": 26, "distinct_participants": 24, "suppression_reasons": [] }
      ]
    },
    "baseline": null
  }
}
```

**`200` — small organization (3 eligible, 2 contributors): everything behavioural suppressed.**
Fields are elided here for length; the real response always returns **every** field, with
`null` where the value is withheld.

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-06", "end": "2026-12-12" },
    "min_group_size": 20,
    "retention_months": 18,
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
      "seat_limit": 50,
      "seats_used": 1,
      "seats_available": 49,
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
        "date": "2026-12-11",
        "eligible_members": null,
        "active_members": null,
        "focus_minutes": null,
        "suppression_reasons": {
          "eligible_members": "Fewer than 20 distinct members were eligible on 2026-12-11.",
          "active_members": "Fewer than 20 distinct members contributed to active_members on 2026-12-11.",
          "focus_minutes": "Fewer than 20 distinct members contributed to focus_minutes on 2026-12-11."
        }
      }
    ],
    "weekly": { "active_members": [] },
    "baseline": null
  }
}
```

**`200` — empty range** (no `organization_daily_metrics` rows): every `summary` value is
`null`, `days` is `[]`, `weekly.active_members` is `[]`, seats are still populated, and
`summary.suppression_reasons` holds one sentence per metric — either
`… data is unavailable for the selected range.` or the "fewer than 20" sentence.

**`200` — Standard package:** identical in shape, except `features` is all `false`,
`mood_responses`, `mood_average` and `mood_distribution` are `null` with the reason
`Wellbeing report metrics require a Premium or Custom package.`, `wellbeing_locked` is `true`
and `wellbeing_lock_reason` is `"premium_required"`.

### 5.2 `GET reports/engagement`

Seat use, daily and weekly active members, the activation funnel, blocking adoption and the
streak rate. Envelope **A**. Any package.

`data` keys:

| Key | Notes |
|---|---|
| `seat_usage` | `seat_limit`, `seats_used`, `seats_available`, `pending_invitations`. Never suppressed. |
| `daily_active_members[]` | `{ date, active_members, suppression_reason }`. |
| `weekly_active_members[]` | `{ week_start, active_members, suppression_reason }`, from `organization_weekly_metrics`. The 20-member rule is applied to the weekly value itself, because it *is* a distinct-member count. |
| `funnel` | `scope` (always `"selected_range_distinct_stage_counts"`), `invited`, `joined`, `active`, `onboarded`. |
| `blocking_adoption[]` | `{ date, rate_percent, suppression_reason }`. `rate_percent` = `blocking_members ÷ eligible_members × 100` (1 dp); suppressed when that day has fewer than 20 eligible members or fewer than 20 contributors. |
| `streak_rate` | **Always `null`**, with a fixed reason: `streak_logs` holds current streak state, not per-day history. |

Funnel detail:

- `invited` — distinct lower-cased invitation e-mails created in the window. **Never suppressed.**
- `joined` — distinct `user_id` with `joined_at` in the window; suppressed below 20.
- `active` — distinct active members in the window (from the participant table); suppressed below 20.
- `onboarded` — **always `null`**, reason:
  `Onboarding completion has no timestamp, so it cannot be reliably assigned to the selected date range.`
- Department / year-group participation is **absent entirely** (decision D3 — memberships have
  no such field).

**`200`:**

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-06", "end": "2026-12-12" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "seat_usage": { "seat_limit": 50, "seats_used": 1, "seats_available": 49, "pending_invitations": 0 },
      "daily_active_members": [ { "date": "2026-12-11", "active_members": 22, "suppression_reason": null } ],
      "weekly_active_members": [ { "week_start": "2026-12-07", "active_members": 26, "suppression_reason": null } ],
      "funnel": { "scope": "selected_range_distinct_stage_counts", "invited": 0, "joined": null, "active": 20, "onboarded": null },
      "blocking_adoption": [ { "date": "2026-12-11", "rate_percent": 84, "suppression_reason": null } ],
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

**`200` — small organization:**

```json
{
  "data": {
    "data": {
      "seat_usage": { "seat_limit": 50, "seats_used": 1, "seats_available": 49, "pending_invitations": 0 },
      "daily_active_members": [
        { "date": "2026-12-11", "active_members": null, "suppression_reason": "Fewer than 20 distinct members contributed to daily_active_members on 2026-12-11." }
      ],
      "weekly_active_members": [],
      "funnel": { "scope": "selected_range_distinct_stage_counts", "invited": 0, "joined": null, "active": null, "onboarded": null },
      "blocking_adoption": [
        { "date": "2026-12-11", "rate_percent": null, "suppression_reason": "Fewer than 20 distinct members were eligible on 2026-12-11." }
      ],
      "streak_rate": null
    },
    "suppression_reasons": {
      "daily_active_members.2026-12-11": "Fewer than 20 distinct members contributed to daily_active_members on 2026-12-11.",
      "funnel.joined": "Fewer than 20 distinct members contributed to funnel_joined in the selected range.",
      "funnel.active": "Fewer than 20 distinct members contributed to funnel_active in the selected range.",
      "funnel.onboarded": "Onboarding completion has no timestamp, so it cannot be reliably assigned to the selected date range.",
      "blocking_adoption.2026-12-11": "Fewer than 20 distinct members were eligible on 2026-12-11.",
      "streak_rate": "Historical streak rate is unavailable because streak_logs stores current streak state, not reliable per-day history."
    }
  }
}
```

### 5.3 `GET reports/productivity`

Reclaimed hours, average focus, monotasking blocks, blocked attempts against prevented
switches, estimated value, and aggregate screen time. Envelope **A**. Any package.

`data` keys:

| Key | Notes |
|---|---|
| `focus_time_won_back.period_reclaimed_hours` | Range total in hours (2 dp). |
| `focus_time_won_back.weekly_reclaimed_hours[]` | `{ week_start, reclaimed_hours, suppression_reason }`. |
| `average_focus_time.period_minutes_per_active_member_per_day` | `Σ focus_minutes ÷ Σ active_members` (2 dp). `null` with its own reason when there are zero active member-days. |
| `average_focus_time.daily[]` | `{ date, minutes_per_active_member, suppression_reason }`. |
| `uninterrupted_focus_blocks.period_total`, `.weekly[]` | Weekly items use the value key `monotasking_blocks`. |
| `distractions_stopped.blocked_app_attempts`, `.context_switches_prevented` | Range totals. |
| `distractions_stopped.daily[]` | `{ date, blocked_app_attempts, context_switches_prevented, suppression_reasons }` — note the **plural** per-day map here. |
| `distractions_stopped.weekly_blocked_app_attempts[]`, `.weekly_context_switches_prevented[]` | Weekly series. |
| `estimated_productive_capacity_value` | `reclaimed_minutes ÷ 60 × reporting_config.blended_hourly_rate` (2 dp). `null` when the rate is missing, non-numeric, negative or non-finite, or when reclaimed time is suppressed. Decision D6: the rate lives in `reporting_config.blended_hourly_rate`; hide the card when the value is `null`. |
| `aggregate_screen_time.period_minutes`, `.period_hours`, `.daily[]`, `.weekly[]` | Totals only, never per app. Weekly items use the value key `screen_time`. |

Each weekly series item carries `week_start`, one value key named after the metric, and
`suppression_reason`.

**`200`:**

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-06", "end": "2026-12-12" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "focus_time_won_back": {
        "period_reclaimed_hours": 8,
        "weekly_reclaimed_hours": [ { "week_start": "2026-12-07", "reclaimed_hours": 8, "suppression_reason": null } ]
      },
      "average_focus_time": {
        "period_minutes_per_active_member_per_day": 60,
        "daily": [ { "date": "2026-12-11", "minutes_per_active_member": 60, "suppression_reason": null } ]
      },
      "uninterrupted_focus_blocks": {
        "period_total": 26,
        "weekly": [ { "week_start": "2026-12-07", "monotasking_blocks": 26, "suppression_reason": null } ]
      },
      "distractions_stopped": {
        "blocked_app_attempts": 140,
        "context_switches_prevented": 95,
        "daily": [ { "date": "2026-12-11", "blocked_app_attempts": 140, "context_switches_prevented": 95, "suppression_reasons": [] } ],
        "weekly_blocked_app_attempts": [ { "week_start": "2026-12-07", "blocked_app_attempts": 140, "suppression_reason": null } ],
        "weekly_context_switches_prevented": [ { "week_start": "2026-12-07", "context_switches_prevented": 95, "suppression_reason": null } ]
      },
      "estimated_productive_capacity_value": 520,
      "aggregate_screen_time": {
        "period_minutes": 3600,
        "period_hours": 60,
        "daily": [ { "date": "2026-12-11", "minutes": 3600, "hours": 60, "suppression_reason": null } ],
        "weekly": [ { "week_start": "2026-12-07", "screen_time": 3600, "suppression_reason": null } ]
      }
    },
    "suppression_reasons": []
  }
}
```

**`200` — empty range:**

```json
{
  "data": {
    "data": {
      "focus_time_won_back": { "period_reclaimed_hours": null, "weekly_reclaimed_hours": [] },
      "average_focus_time": { "period_minutes_per_active_member_per_day": null, "daily": [] },
      "uninterrupted_focus_blocks": { "period_total": null, "weekly": [] },
      "distractions_stopped": {
        "blocked_app_attempts": null,
        "context_switches_prevented": null,
        "daily": [],
        "weekly_blocked_app_attempts": [],
        "weekly_context_switches_prevented": []
      },
      "estimated_productive_capacity_value": null,
      "aggregate_screen_time": { "period_minutes": null, "period_hours": null, "daily": [], "weekly": [] }
    },
    "suppression_reasons": {
      "weekly_reclaimed_hours": "No organization daily metric data is available for the selected range.",
      "average_focus_time": "No organization daily metric data is available for the selected range.",
      "monotasking_blocks": "No organization daily metric data is available for the selected range.",
      "blocked_app_attempts": "No organization daily metric data is available for the selected range.",
      "context_switches_prevented": "No organization daily metric data is available for the selected range.",
      "estimated_productive_capacity_value": "The estimated productive capacity value is unavailable because reclaimed-time data is suppressed.",
      "screen_time": "No organization daily metric data is available for the selected range."
    }
  }
}
```

### 5.4 `GET reports/challenges`

Participation, accepted against completed, goal achievement, group challenges and articles.
Envelope **A**. Any package.

`data` keys:

| Key | Notes |
|---|---|
| `challenge_participation` | `took_part` (distinct participants in the range), `not_yet` (`max(0, eligible − took_part)`), `participation_percentage` (1 dp, capped at 100), `denominator` (the largest `eligible_members` in the range). When `took_part` is suppressed, all four are `null`. **The not-yet group must also have at least 20 members:** when `not_yet` is below 20 (including 0), `not_yet`, `denominator` and `participation_percentage` are `null` and `suppression_reasons["challenge_participation.not_yet"]` explains why, because any of them together with `took_part` would give the small group back. `took_part` is still shown. |
| `accepted_vs_completed` | `accepted`, `completed`, `completion_percentage` (1 dp, `completed ÷ accepted`, **capped at 100**: acceptances count on the day they were made and completions on the day they finished, so a range can include completions of challenges accepted before it), `daily[]` (`{ date, accepted, completed }` — no per-day reason key; reasons go to the top-level map under `accepted_challenges.{date}` and `completed_challenges.{date}`), `weekly_accepted[]`, `weekly_completed[]`. |
| `goal_achievement` | `period_percentage`, `total_goals`, `completed_goals`, `weekly[]` (`{ week_start, achievement_percentage, total_goals, completed_goals, suppression_reason }`). Each week follows the 20-member rule on its own: when fewer than 20 distinct members contributed goal data that week, `achievement_percentage`, `total_goals` and `completed_goals` are all `null` and `suppression_reasons["goal_achievement.{week_start}"]` explains why. |
| `group_challenges` | `sessions`, `distinct_participants`, `weekly_sessions[]`, `weekly_participants[]`. |
| `articles` | `assigned`, `saved`, `daily[]`, `weekly_assigned[]`, `weekly_saved[]`, and `reads_reported: false`. Decision D5: assignments and saves are reported; reads are not recorded anywhere. |
| `work_category_challenges` | Always `{ "value": null, "status": "deferred", "reason": "D4: no reliable WORK category challenge definition is available." }`, on **every** package. |

**`200`:**

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-06", "end": "2026-12-12" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "challenge_participation": { "took_part": 24, "not_yet": 21, "participation_percentage": 53.3, "denominator": 45 },
      "accepted_vs_completed": {
        "accepted": 30,
        "completed": 19,
        "completion_percentage": 63.3,
        "daily": [ { "date": "2026-12-11", "accepted": 30, "completed": 19 } ],
        "weekly_accepted": [ { "week_start": "2026-12-07", "accepted_challenges": 30, "suppression_reason": null } ],
        "weekly_completed": [ { "week_start": "2026-12-07", "completed_challenges": 19, "suppression_reason": null } ]
      },
      "goal_achievement": {
        "period_percentage": 61.4,
        "total_goals": 44,
        "completed_goals": 27,
        "weekly": [ { "week_start": "2026-12-07", "achievement_percentage": 61.4, "total_goals": 44, "completed_goals": 27, "suppression_reason": null } ]
      },
      "group_challenges": {
        "sessions": 6,
        "distinct_participants": 20,
        "weekly_sessions": [ { "week_start": "2026-12-07", "group_challenge_sessions": 6, "suppression_reason": null } ],
        "weekly_participants": [ { "week_start": "2026-12-07", "group_challenge_participants": 20, "suppression_reason": null } ]
      },
      "articles": {
        "assigned": 25,
        "saved": 12,
        "daily": [ { "date": "2026-12-11", "assigned": 25, "saved": 12 } ],
        "weekly_assigned": [ { "week_start": "2026-12-07", "articles_assigned": 25, "suppression_reason": null } ],
        "weekly_saved": [ { "week_start": "2026-12-07", "articles_saved": 12, "suppression_reason": null } ],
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

**`200` — small organization:** `challenge_participation` is
`{ "took_part": null, "not_yet": null, "participation_percentage": null, "denominator": null }`,
`accepted`, `completed` and `completion_percentage` are `null`, `goal_achievement` values are
`null`, `group_challenges` and `articles` totals are `null`, and `suppression_reasons` lists
each metric with the "fewer than 20" sentence. The Standard-package response is the same shape
as Premium; only `features` differs.

### 5.5 `GET reports/wellbeing`

**Premium / Custom only.** Energy index, mood distribution and check-in count. Envelope **A**.

The stored mood score is 1–5. The energy index is `(score − 1) × 25`, rounded to 1 dp, giving
0–100. Weekly figures use a **response-weighted** mean, not a mean of daily means.

`data` keys: `organizational_energy_index` (`period_value`, `weekly[]`), `mood_distribution`
(an object of emotion → count, or `null`), `weekly_mood_distribution[]`
(`{ week_start, distribution, suppression_reason }`), `check_in_count`
(`Σ mood_response_count`).

**`200`:**

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-06", "end": "2026-12-12" },
    "min_group_size": 20,
    "features": { "baseline_reports": true, "mood_trends": false, "wellbeing_reports": true, "work_challenges": true },
    "data": {
      "organizational_energy_index": {
        "period_value": 68.8,
        "weekly": [ { "week_start": "2026-12-07", "energy_index": 68.8, "suppression_reason": null } ]
      },
      "mood_distribution": { "calm": 8, "happy": 10, "tired": 6 },
      "weekly_mood_distribution": [
        { "week_start": "2026-12-07", "distribution": { "calm": 8, "happy": 10, "tired": 6 }, "suppression_reason": null }
      ],
      "check_in_count": 24
    },
    "suppression_reasons": []
  }
}
```

**`200` — fewer than 20 distinct responders:**

```json
{
  "data": {
    "data": {
      "organizational_energy_index": {
        "period_value": null,
        "weekly": [ { "week_start": "2026-12-07", "energy_index": null, "suppression_reason": "Fewer than 20 distinct members contributed to organizational_energy_index for the week starting 2026-12-07." } ]
      },
      "mood_distribution": null,
      "weekly_mood_distribution": [
        { "week_start": "2026-12-07", "distribution": null, "suppression_reason": "Fewer than 20 distinct members contributed to mood_distribution for the week starting 2026-12-07." }
      ],
      "check_in_count": null
    },
    "suppression_reasons": {
      "organizational_energy_index.2026-12-07": "Fewer than 20 distinct members contributed to organizational_energy_index for the week starting 2026-12-07.",
      "mood_distribution.2026-12-07": "Fewer than 20 distinct members contributed to mood_distribution for the week starting 2026-12-07.",
      "organizational_energy_index": "Fewer than 20 distinct members contributed to organizational_energy_index in the selected range.",
      "mood_distribution": "Fewer than 20 distinct members contributed to mood_distribution in the selected range.",
      "check_ins": "Fewer than 20 distinct members contributed to check_ins in the selected range."
    }
  }
}
```

**`403` — Standard package:**

```json
{ "message": "The wellbeing report requires a Premium or Custom package." }
```

### 5.6 `GET reports/baseline`

**Premium / Custom only.** Compares the latest **locked** baseline with the selected current
period. Envelope **A**.

Baseline values (`avg_focus_minutes`, `avg_access_attempts`, `avg_reclaimed_minutes`) are
**per member per day**. Current-period values use the same unit: the metric total divided by
active member-days (`Σ metric ÷ Σ active_members` over the recorded days, 2 dp). A range with no
active member-days has no current value. `average_mood` uses the response-weighted mean.

`data` keys:

- `baseline` — `{ id, period: { start, end }, locked_at (ISO 8601 UTC), source, active_users }`,
  or `null` when there is no locked baseline. `active_users` is `null` when the baseline period
  itself had fewer than 20 active users.
- `current_period` — `{ start, end }`.
- `metrics` — `focus_minutes_per_day`, `blocked_opens_per_day`, `reclaimed_minutes_per_day`,
  `average_mood`, each `{ baseline_value, current_value, percentage_change, suppression_reason }`.

A metric is suppressed, with all three numbers `null`, on the first of these that holds:

1. The baseline's own `active_users` is below 20 —
   `Fewer than 20 distinct members were eligible in the baseline period.`
2. Fewer than 20 distinct members contributed to the metric in the current range —
   `Fewer than 20 distinct members contributed to {metric} in the selected range.`
3. The baseline value is missing — `Baseline {metric} data is unavailable.`
4. The current value is missing — `Current {metric} data is unavailable for the selected range.`
5. The baseline value is exactly `0` —
   `Percentage change is unavailable because the baseline {metric} value is zero.`

`percentage_change` is `(current − baseline) ÷ baseline × 100`, rounded to 1 dp.

**`200`:**

```json
{
  "data": {
    "range": "7d",
    "period": { "start": "2026-12-06", "end": "2026-12-12" },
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
      "current_period": { "start": "2026-12-06", "end": "2026-12-12" },
      "metrics": {
        "focus_minutes_per_day":     { "baseline_value": 38.5,  "current_value": 52.8, "percentage_change": 37.1,  "suppression_reason": null },
        "blocked_opens_per_day":     { "baseline_value": 12.25, "current_value": 5.6,  "percentage_change": -54.3, "suppression_reason": null },
        "reclaimed_minutes_per_day": { "baseline_value": 15.75, "current_value": 19.2, "percentage_change": 21.9,  "suppression_reason": null },
        "average_mood":              { "baseline_value": 3.1,   "current_value": 3.75, "percentage_change": 21,     "suppression_reason": null }
      }
    },
    "suppression_reasons": []
  }
}
```

**`200` — no locked baseline** (an unlocked baseline does not count):

```json
{
  "data": {
    "data": {
      "baseline": null,
      "current_period": { "start": "2026-12-06", "end": "2026-12-12" },
      "metrics": {
        "focus_minutes_per_day":     { "baseline_value": null, "current_value": null, "percentage_change": null, "suppression_reason": "No locked baseline is available for this organization." },
        "blocked_opens_per_day":     { "baseline_value": null, "current_value": null, "percentage_change": null, "suppression_reason": "No locked baseline is available for this organization." },
        "reclaimed_minutes_per_day": { "baseline_value": null, "current_value": null, "percentage_change": null, "suppression_reason": "No locked baseline is available for this organization." },
        "average_mood":              { "baseline_value": null, "current_value": null, "percentage_change": null, "suppression_reason": "No locked baseline is available for this organization." }
      }
    },
    "suppression_reasons": {
      "focus_minutes_per_day": "No locked baseline is available for this organization.",
      "blocked_opens_per_day": "No locked baseline is available for this organization.",
      "reclaimed_minutes_per_day": "No locked baseline is available for this organization.",
      "average_mood": "No locked baseline is available for this organization."
    }
  }
}
```

**`403` — Standard package:**
`{ "message": "The baseline report requires a Premium or Custom package." }`

### 5.7 `POST reports/baseline` and `POST reports/baseline/{baseline}/lock`

**Permission:** `organization.reporting_settings.manage` — held by `ORG_OWNER` and
`PIVOT_SUPER_ADMIN` only. `ORG_ADMIN`, `ORG_ANALYST`, `ORG_MEMBER` and `PIVOT_SUPPORT` are
refused with `403`. **Package:** Premium / Custom.

#### `POST reports/baseline`

Validated inline by the controller (`$request->validate(...)`):

| Field | Rules |
|---|---|
| `baseline_start` | required, date |
| `baseline_end` | required, date, `after_or_equal:baseline_start` |
| `active_users` | required, integer, `min:0` |
| `avg_focus_minutes` | required, numeric, `min:0` |
| `avg_access_attempts` | required, numeric, `min:0` |
| `avg_reclaimed_minutes` | required, numeric, `min:0` |
| `avg_mood_score` | nullable, numeric, `between:1,5` |
| `source` | nullable, string, `max:60` (stored as `admin_import` when omitted) |
| `lock_now` | sometimes, boolean — when true, `locked_at` is set immediately |

**`201`** returns the stored row with its behavioural averages **already suppressed**. The
values you just submitted are not echoed back: the report layer has no distinct-contributor
evidence for an imported baseline, so `avg_focus_minutes`, `avg_access_attempts`,
`avg_reclaimed_minutes` and `avg_mood_score` are always `null` here.

```json
{
  "data": {
    "baseline_start": "2026-09-13T00:00:00.000000Z",
    "baseline_end": "2026-10-12T00:00:00.000000Z",
    "active_users": 24,
    "avg_focus_minutes": null,
    "avg_access_attempts": null,
    "avg_reclaimed_minutes": null,
    "avg_mood_score": null,
    "source": "admin_import",
    "locked_at": null,
    "organization_id": 1,
    "id": 1,
    "suppression_reasons": {
      "avg_focus_minutes": "Baseline behavioral values are hidden because distinct contributor counts are not available.",
      "avg_access_attempts": "Baseline behavioral values are hidden because distinct contributor counts are not available.",
      "avg_reclaimed_minutes": "Baseline behavioral values are hidden because distinct contributor counts are not available.",
      "avg_mood_score": "Baseline behavioral values are hidden because distinct contributor counts are not available."
    }
  }
}
```

`active_users` comes back `null`, with an extra `active_users` reason, when the submitted count
is below 20.

**`422`:**

```json
{
  "message": "Invalid data provided.",
  "errors": {
    "baseline_end": ["The baseline end field must be a date after or equal to baseline start."],
    "active_users": ["The active users field must be at least 0."],
    "avg_focus_minutes": ["The avg focus minutes field is required."],
    "avg_access_attempts": ["The avg access attempts field is required."],
    "avg_reclaimed_minutes": ["The avg reclaimed minutes field is required."],
    "avg_mood_score": ["The avg mood score field must be between 1 and 5."]
  }
}
```

**`403` for an organization administrator:**

```json
{ "message": "You do not have permission to manage this organization's reporting settings." }
```

#### `POST reports/baseline/{baseline}/lock`

No request body. Idempotent: an already-locked baseline keeps its original `locked_at`.
`{baseline}` is scope-bound to `{organization}`, so a baseline belonging to another
organization returns `404` `{"message": "Resource not found."}` —
`OrganizationBaseline` is not in the renderer's model-name map, so it falls back to the
generic name rather than saying "Baseline". **`200`** returns the same suppressed shape as
above, with `locked_at` filled in.

### 5.8 `GET reports/export`

Streams the **summary** report as CSV. Permission `reports.view`; any package.

- `Content-Type: text/csv; charset=UTF-8`
- `Content-Disposition: attachment; filename="pivot-report-{organization-slug}-{range}.csv"`,
  for example `pivot-report-acme-ltd-7d.csv`
- `?range=` behaves exactly as for `summary`, including the `422`.
- `format=csv` appears in the specification but is **ignored**; CSV is the only output.

Columns, in order:

```
date, eligible_members, active_members, focus_minutes, reclaimed_minutes, monotasking_blocks,
blocked_opens, context_switches_prevented, challenges_accepted, streak_users,
onboarding_completed, mood_responses, mood_average, mood_distribution, challenges_completed,
challenge_participants, blocking_members, goals_total, goals_completed, goal_completion_rate,
screen_time_minutes, group_sessions, group_participants, articles_assigned, articles_saved,
weekly_active_members, weekly_distinct_participants, seat_limit, seats_used, seats_available,
pending_invitations, suppression_reasons, record_type
```

Row types (`record_type`):

| `record_type` | When | Which columns are filled |
|---|---|---|
| `daily` | One per day in `summary.days` | `date`, the daily metric columns, the four seat columns, `suppression_reasons`. |
| `weekly` | One per week in `summary.weekly.active_members` | `date` holds the **`week_start`**; plus `weekly_active_members`, `weekly_distinct_participants`, the seat columns and `suppression_reasons`. |
| `summary` | **Only** when the range has no daily rows at all | `date` is blank; only the seat columns and `suppression_reasons` are filled. The reasons carry an extra `report` key: `No daily metric data is available for this range.` |

Worked example — Premium, one populated day and one week:

```
date,eligible_members,active_members,focus_minutes,reclaimed_minutes,monotasking_blocks,blocked_opens,context_switches_prevented,challenges_accepted,streak_users,onboarding_completed,mood_responses,mood_average,mood_distribution,challenges_completed,challenge_participants,blocking_members,goals_total,goals_completed,goal_completion_rate,screen_time_minutes,group_sessions,group_participants,articles_assigned,articles_saved,weekly_active_members,weekly_distinct_participants,seat_limit,seats_used,seats_available,pending_invitations,suppression_reasons,record_type
2026-12-11,25,22,1320,480,26,140,95,30,18,21,24,3.75,"{""calm"":8,""happy"":10,""tired"":6}",19,20,21,44,27,61.4,3600,6,20,25,12,,,50,1,49,0,"{""work_challenges"":""Work challenge categories are not defined in the available activity data.""}",daily
2026-12-07,,,,,,,,,,,,,,,,,,,,,,,,,26,24,50,1,49,0,[],weekly
```

A suppressed day leaves every metric cell empty and carries the reasons in the JSON column —
see [section 3.4](#34-suppression-in-the-csv-export).

---

## 6. Member detail endpoint

### `GET /api/v1/organizations/{organization}/members/{membership}`

The safe single-member view for the Organization Portal (specification part 2A, task 17).

| Item | Value |
|---|---|
| Guard | `organization-dashboard` |
### 5.9 Mobile organization reports (`/api/v1/organization/reports/*`)

Read-only mobile access to the same reports, for Owner, Admin and Analyst users. The behaviour
below is covered by `tests/Feature/Organization/MobileOrganizationReportsTest.php` (21 tests,
scratch database).

| Method | Path | Mirrors dashboard route | Package |
|---|---|---|---|
| `GET` | `/api/v1/organization/reports/summary` | `reports/summary` | any |
| `GET` | `/api/v1/organization/reports/engagement` | `reports/engagement` | any |
| `GET` | `/api/v1/organization/reports/productivity` | `reports/productivity` | any |
| `GET` | `/api/v1/organization/reports/challenges` | `reports/challenges` | any |
| `GET` | `/api/v1/organization/reports/wellbeing` | `reports/wellbeing` | Premium / Custom |
| `GET` | `/api/v1/organization/reports/baseline` | `reports/baseline` | Premium / Custom |

**Authentication.** `sanctum` guard with the mobile token (`Authorization: Bearer <mobileToken>`),
the same as the other `/organization/*` mobile routes. A dashboard token, a missing token or an
invalid token returns `401`.

**Which organization.** The client sends no organization ID. The server uses the authenticated
user's own active organization (`ActiveOrganizationResolver`, shared with `GET /organization/hub`
and the Team Focus mobile routes): an `active` membership that has not expired, in an organization
that is not deleted, is `active` and whose contract has not ended. `organization_id` or
`organization` in the query string is ignored (tested).

**Authorization.** The existing `viewReports` policy (`reports.view`: Owner, Admin, Analyst). Plain
members get `403`. A role without an active membership gets `403`. Pivot staff have no special
mobile access. A staff user without an active membership gets `403` (tested). A staff user who
also holds an active membership would get a response for that one organization only; that is
behaviour **by code reading** and has **not been directly tested**.

**Payloads.** Identical to the dashboard reports (sections 5.1 to 5.6). The tests compare the mobile
JSON with the dashboard JSON for all six sections and all four ranges and require them to be
equal. Suppression (minimum group size 20), `suppression_reasons` and the aggregate-only rule are
unchanged. The tests also scan every response for identity keys (`user_id`, `email`, `name`,
`member_fingerprint`, and so on) and member emails and names.

**Range.** `7d`, `30d`, `90d`, `12m`. Default `30d`. Anything else, including `range[]=7d`,
returns `422`.

**Package restrictions.** Unchanged from the dashboard. A Standard organization gets
`403 "The wellbeing report requires a Premium or Custom package."` and
`403 "The baseline report requires a Premium or Custom package."`.

**Not available on mobile.** Export, baseline creation and baseline locking exist only on the
dashboard API. A `POST` to a mobile report path returns `405`, and no export or lock path exists.

**Rate limit.** `throttle:organization-reports`: 30 requests per minute per signed-in user, shared
by all six endpoints. The 31st request in a minute returns `429` with `Retry-After`, the
`X-RateLimit-*` headers and `{"message": "Too Many Attempts."}`. Other users are not affected
(tested). The limit is defined in `OrganizationServiceProvider::registerRateLimiters()`.

**Errors.**

| Status | Message | When |
|---|---|---|
| `401` | `Unauthenticated.` | Missing, invalid or dashboard token. |
| `403` | `An active organization membership is required.` | No usable active organization, including a suspended membership, a suspended organization and an ended contract. |
| `403` | `You do not have permission to view this organization's reports.` | Role without `reports.view`. |
| `403` | `The wellbeing report requires a Premium or Custom package.` / `The baseline report requires a Premium or Custom package.` | Standard package. |
| `422` | `Invalid data provided.` with `errors.range` | Invalid range. |
| `429` | `Too Many Attempts.` | Rate limit. |

**Hub flag `can_view_reports`.** `GET /api/v1/organization/hub` now returns a boolean
`data.can_view_reports` so the app can decide whether to show a Reports entry. It uses the same
`viewReports` policy and reveals no role. It is `false` when the user has no active organization,
when the organization is suspended, or when the user cannot read reports. A plain member now gets `true`. It is only a UI hint; the report
endpoints enforce access themselves.

| Middleware | `organization.auth`, `organization.dashboard`, `organization.tenant` (full), `scopeBindings()` |
| Permission | `members.view` — Owner, Admin, Pivot Super Admin, Pivot Support. **An Analyst is refused.** |
| Package | none |
| Parameters | none; `{organization}` and `{membership}` must match `[0-9]{1,19}` |

The response contains **exactly these seven fields, in this order**, and nothing else. The
member's name, e-mail and user ID never appear, and neither does any usage, mood, app or
challenge data.

| Field | Type | Source and values |
|---|---|---|
| `status` | string | `organization_memberships.status` — `invited`, `active`, `suspended`, `deactivated`, `expired` |
| `joined_via` | string or `null` | `organization_memberships.joined_via` — `work_email`, `code`, `invitation`; `null` when not recorded |
| `joined_at` | ISO 8601 UTC string or `null` | `organization_memberships.joined_at` |
| `activated_at` | ISO 8601 UTC string or `null` | `organization_memberships.activated_at` |
| `role` | string | The member's highest active role assignment — `ORG_OWNER`, `ORG_ADMIN`, `ORG_ANALYST`, `ORG_MEMBER`. Falls back to `ORG_MEMBER` when no assignment exists. |
| `seat_used` | boolean | `true` only when `status` is `active` |
| `expires_at` | date string (`YYYY-MM-DD`) or `null` | `organization_memberships.expires_at` |

**`200`:**

```json
{
  "data": {
    "status": "active",
    "joined_via": "work_email",
    "joined_at": "2026-12-12T13:17:58.000000Z",
    "activated_at": "2026-12-12T13:17:58.000000Z",
    "role": "ORG_MEMBER",
    "seat_used": true,
    "expires_at": null
  }
}
```

**`200` — an invited member with nothing else recorded:**

```json
{
  "data": {
    "status": "invited",
    "joined_via": null,
    "joined_at": null,
    "activated_at": null,
    "role": "ORG_MEMBER",
    "seat_used": false,
    "expires_at": null
  }
}
```

**Errors**

| Code | Body | When |
|---|---|---|
| `401` | `{"message": "Unauthenticated."}` | No or invalid dashboard token. |
| `403` | `{"message": "You do not have access to this organization."}` | The caller is an active member with no administrative role. |
| `403` | `{"message": "You do not have permission to view this organization's members."}` | An Analyst, who holds `reports.view` but not `members.view`. |
| `404` | `{"message": "Organization not found."}` | The organization does not exist, or the caller has no relationship with it. |
| `404` | `{"message": "Membership not found."}` | A `{membership}` that belongs to a different organization (`scopeBindings()`). |
| `404` | `{"message": "Requested endpoint was not found."}` | An ID that fails the `[0-9]{1,19}` constraint, so no route matches at all. |

---

## 7. Personal usage report endpoint

### `GET /api/v1/user/usage-report`

One aggregated endpoint for every personal graph in the mobile app (task 18). It always reports
on the **signed-in user** and can never be pointed at anyone else.

| Item | Value |
|---|---|
| Guard | `sanctum` (mobile token) |
| Permission | none beyond authentication |
| Package | none |
| Controller | `App\Http\Controllers\UserUsageReportController` (single-action) |

**Request validation** (`App\Http\Requests\UserUsageReportRequest`):

| Parameter | Rules | Notes |
|---|---|---|
| `range` | `sometimes`, `required`, `string`, `in:7d,30d` | Default `7d`. **`90d` is not accepted** — raw logs are purged after 30 days (decision D1). |
| `user_id` | `prohibited` | Supplying it at all returns `422`. |

The window is UTC: `start = start of the day (days − 1) before today`, `end = now`. Every
`daily[]` series is **dense** — it contains one entry for each of the 7 or 30 days, zero-filled
where there is no data — except `mood.daily[]` and `streak.active_days[]`, which contain only
days that have entries.

**Payload structure** (envelope **C**):

| Block | Fields |
|---|---|
| `range`, `period` | `period` is `{ start_date, end_date, timezone: "UTC" }`. |
| `focus` | `total_minutes`, `completed_sessions`, `incomplete_sessions`, `completion_rate_percent` (2 dp, `null` when there are no sessions), `daily[]` of `{ date, minutes, completed_sessions, incomplete_sessions }`. From `focus_session_logs`. |
| `time_reclaimed` | `total_minutes`, `daily[]` of `{ date, minutes }`. From `app_block_logs.time_saved_minutes`, **de-duplicated** per `(blocked_at, event_type, released_at)` event because the ingestion service writes one row per app while repeating the event's minutes. |
| `app_blocking` | `attempts`, `successful_pivots`, `daily[]` of `{ date, attempts, successful_pivots }`, `top_apps[]` — the **top 5** by attempts, `{ app_name, attempts }`, ties broken case-insensitively by name. |
| `screen_time` | `total_minutes`, `total_app_opens`, `daily[]` of `{ date, minutes, app_opens }`, `top_apps[]` of `{ app_name, minutes, app_opens }` sorted by minutes. **Not truncated to 5.** From `app_usage_logs.duration_minutes` and `opened_count`. |
| `challenges` | `accepted`, `completed`, `completion_rate_percent` (2 dp or `null`), `daily[]` of `{ date, accepted, completed }`, `by_hobby[]` of `{ hobby, accepted, completed }`. Accepted statuses are `started`, `completed`, `failed`. |
| `activities` | `completed`, `incomplete`, `daily[]` of `{ date, completed, incomplete }`, `by_hobby[]` of `{ hobby, completed, incomplete }`. From `activity_logs` keyed on `completed_at`. |
| `goals` | `weekly[]` of `{ week_start, target_minutes, achieved_minutes, goals, completed, incomplete }`. Weeks start Monday; only weeks with goals appear. |
| `streak` | `current_streak`, `longest_streak` (both `null` when the user has no `streak_logs` row), and `active_days[]` of `{ date, completion_sources[] }`. `completion_sources` is drawn from `focus_sessions`, `challenges`, `activities`, `goals`, `group_challenges` — this is the calendar heatmap, built from completion dates because only the current and longest streak are stored. |
| `mood` | `total_entries`, `distribution[]` of `{ emotion, count }` (descending by count), `daily[]` of `{ date, entries, distribution[] }`. |
| `group_challenges` | `joined`, `completed`, `daily[]` of `{ date, joined, completed }`. "Joined" counts invite statuses `accepted` and `left` with a `responded_at` in the window. |
| `articles` | `assigned`, `saved`, `read_count` (**always `null`**), `read_count_unavailable_reason` (a fixed sentence), `daily[]` of `{ date, assigned, saved }`. Decision D5. |

**`200`** (a `7d` report, `daily[]` arrays abbreviated):

```json
{
  "success": true,
  "data": {
    "range": "7d",
    "period": { "start_date": "2026-12-06", "end_date": "2026-12-12", "timezone": "UTC" },
    "focus": {
      "total_minutes": 50,
      "completed_sessions": 1,
      "incomplete_sessions": 0,
      "completion_rate_percent": 100,
      "daily": [
        { "date": "2026-12-06", "minutes": 0, "completed_sessions": 0, "incomplete_sessions": 0 },
        { "date": "2026-12-11", "minutes": 50, "completed_sessions": 1, "incomplete_sessions": 0 }
      ]
    },
    "time_reclaimed": {
      "total_minutes": 25,
      "daily": [ { "date": "2026-12-11", "minutes": 25 } ]
    },
    "app_blocking": {
      "attempts": 1,
      "successful_pivots": 1,
      "daily": [ { "date": "2026-12-11", "attempts": 1, "successful_pivots": 1 } ],
      "top_apps": [ { "app_name": "Instagram", "attempts": 1 } ]
    },
    "screen_time": {
      "total_minutes": 35,
      "total_app_opens": 7,
      "daily": [ { "date": "2026-12-11", "minutes": 35, "app_opens": 7 } ],
      "top_apps": [ { "app_name": "Instagram", "minutes": 35, "app_opens": 7 } ]
    },
    "challenges": {
      "accepted": 0,
      "completed": 0,
      "completion_rate_percent": null,
      "daily": [ { "date": "2026-12-11", "accepted": 0, "completed": 0 } ],
      "by_hobby": []
    },
    "activities": {
      "completed": 0,
      "incomplete": 0,
      "daily": [ { "date": "2026-12-11", "completed": 0, "incomplete": 0 } ],
      "by_hobby": []
    },
    "goals": {
      "weekly": [
        { "week_start": "2026-12-07", "target_minutes": 60, "achieved_minutes": 50, "goals": 1, "completed": 0, "incomplete": 1 }
      ]
    },
    "streak": {
      "current_streak": 4,
      "longest_streak": 11,
      "active_days": [ { "date": "2026-12-11", "completion_sources": ["focus_sessions"] } ]
    },
    "mood": {
      "total_entries": 1,
      "distribution": [ { "emotion": "calm", "count": 1 } ],
      "daily": [ { "date": "2026-12-11", "entries": 1, "distribution": [ { "emotion": "calm", "count": 1 } ] } ]
    },
    "group_challenges": {
      "joined": 0,
      "completed": 0,
      "daily": [ { "date": "2026-12-11", "joined": 0, "completed": 0 } ]
    },
    "articles": {
      "assigned": 0,
      "saved": 0,
      "read_count": null,
      "read_count_unavailable_reason": "Article read events are not recorded; only assignments and saved articles are available.",
      "daily": [ { "date": "2026-12-11", "assigned": 0, "saved": 0 } ]
    }
  }
}
```

**Errors**

`422` — unsupported range (`90d`, `12m`, anything else):

```json
{ "message": "Invalid data provided.", "errors": { "range": ["The selected range is invalid."] } }
```

`422` — a user ID was supplied:

```json
{ "message": "Invalid data provided.", "errors": { "user_id": ["The user id field is prohibited."] } }
```

`401` — no mobile token: `{"message": "Unauthenticated."}`

There is **no** privacy suppression on this endpoint. The 20-member rule protects organization
aggregates; this endpoint returns the caller's own data to the caller, which the specification
explicitly allows (part 2B).

---

## 8. Other changed endpoints

All of these are mobile endpoints under `/api/v1` behind the `sanctum` guard and use envelope
**C**. Their failure shape is
`{"success": false, "message": "<summary>", "error": "<exception message>"}` with status `500`.

### 8.1 Ownership checks added (task 3)

| Method | Path | Change |
|---|---|---|
| `GET` | `/app-usage-log/{app_usage_log}` | Now scoped to the signed-in user. Another user's ID returns `404`. |
| `PUT` / `PATCH` | `/app-usage-log/{app_usage_log}` | Ownership is checked in `UpdateAppUsageLogRequest::authorize()`; another user's ID returns `404`. |
| `DELETE` | `/app-usage-log/{app_usage_log}` | Scoped; another user's ID returns `404`. |
| `PUT` / `PATCH` | `/app-block-log/{app_block_log}` | Ownership is checked in `UpdateAppBlockLogRequest::authorize()`; another user's ID returns `404`. |
| `DELETE` | `/app-block-log/{app_block_log}` | Scoped; another user's ID returns `404`. |

The check is `where('user_id', <caller>)->findOrFail(<id>)`, so a record that exists but belongs
to someone else is indistinguishable from one that does not exist — `404`, never `403`. The
`404` body is `{"message": "Requested endpoint was not found."}`. These are not Organization
controllers, so the Organization renderer does not apply; and Laravel's handler rewrites
`ModelNotFoundException` into `NotFoundHttpException` in `prepareException()` *before* the
`render` callbacks run, so the per-model callback in `bootstrap/app.php` never fires and the
generic `NotFoundHttpException` body is returned instead.

### 8.2 `PUT|PATCH /app-usage-log/{app_usage_log}` — new request class (task 4)

Updates now use `App\Http\Requests\UpdateAppUsageLogRequest` instead of the store request.

| Field | Rules |
|---|---|
| `app_name` | `sometimes`, string, `max:255` |
| `package_name` | `sometimes`, nullable, string, `max:255` |
| `ended_at` | `sometimes`, date |
| `duration_minutes` | `sometimes`, integer, `min:0` |

At least one of the four must be present, otherwise `422` with
`{"errors": {"duration_minutes": ["At least one update field must be provided."]}}`.

When `ended_at` is supplied and the record has a `started_at`, `duration_minutes` is
recalculated from the two timestamps and the supplied `duration_minutes` is ignored. The column
is `duration_minutes` — the old `usage_minutes` name is gone from the update path.

### 8.3 `GET /app-usage-log/daily-stats` and `GET /app-usage-log/summary` (task 4)

Both now aggregate `duration_minutes` (previously the non-existent `usage_minutes`, which made
them fail), and both are scoped to the signed-in user. Their routes are now registered
**before** `apiResource('app-usage-log')`, so `daily-stats` and `summary` are no longer
swallowed by the `{app_usage_log}` show route.

`GET /app-usage-log/daily-stats` — `200`:

```json
{ "success": true, "data": [ { "usage_date": "2026-12-11", "total_minutes": 35 } ] }
```

`GET /app-usage-log/summary` — `200`. Note that `avg_minutes` comes back as a **string** from
PostgreSQL's `AVG`:

```json
{
  "success": true,
  "data": [
    { "app_name": "Instagram", "total_sessions": 1, "total_minutes": 35, "avg_minutes": "35.0000000000000000" }
  ]
}
```

### 8.4 Log GET routes resolved (task 5)

`focus-log`, `challenge-log`, `activity-log`, `goal-log` and `streak-log` previously registered
the full `apiResource` while their controllers had only `store`. Each is now
`->only(['index', 'store'])` and each controller has a real user-scoped `index`.

| Method | Path | Returns |
|---|---|---|
| `GET` | `/focus-log` | The caller's `focus_session_logs`, newest `started_at` first. |
| `GET` | `/challenge-log` | The caller's `challenge_logs`, newest `created_at` first. |
| `GET` | `/activity-log` | The caller's `activity_logs`, newest `completed_at` first. |
| `GET` | `/goal-log` | The caller's `goal_logs`, newest `goal_date` then `created_at` first. |
| `GET` | `/streak-log` | The caller's `streak_logs` row(s) — an array, normally with a single element. |

`show`, `update` and `destroy` no longer exist on these five resources. A `PUT`, `PATCH` or
`DELETE` to `/focus-log` and friends now matches no route, so the shared handler answers
`405` `{"message": "HTTP method is not allowed for this endpoint."}`, and
`GET /focus-log/{id}` answers `404` `{"message": "Requested endpoint was not found."}`.

`app-block-log` has had the same treatment. It registered the full `apiResource` while
`AppBlockLogController` has never had an `index` or `show` method in any revision of this
repository, so `GET /app-block-log` and `GET /app-block-log/{app_block_log}` raised a
`BadMethodCallException` and answered `500` for their whole existence. The resource is now
`->only(['store', 'update', 'destroy'])`:

| Method | Path | Behaviour |
|---|---|---|
| `GET` | `/app-block-log` | Not routed. `405` `{"message": "HTTP method is not allowed for this endpoint."}` (was `500`). |
| `GET` | `/app-block-log/{app_block_log}` | Not routed. `405` `{"message": "HTTP method is not allowed for this endpoint."}` (was `500`). |
| `GET` | `/app-block-log/user/logs` | The supported user-scoped read. `200`. |
| `GET` | `/app-block-log/user/statistics` | The supported user-scoped aggregate. `200`. |
| `POST` / `PUT` / `PATCH` / `DELETE` | `/app-block-log`, `/app-block-log/{app_block_log}` | Unchanged. |

`GET /focus-log` — `200`:

```json
{
  "success": true,
  "data": [
    {
      "id": 1,
      "user_id": 8,
      "started_at": "2026-12-11T09:00:00.000000Z",
      "ended_at": "2026-12-11T09:50:00.000000Z",
      "duration_minutes": 50,
      "completed": true,
      "created_at": "2026-12-12T13:17:57.000000Z",
      "updated_at": "2026-12-12T13:17:57.000000Z"
    }
  ]
}
```

`GET /streak-log` — `200`:

```json
{
  "success": true,
  "data": [
    {
      "id": 1,
      "user_id": 8,
      "current_streak": 4,
      "longest_streak": 11,
      "last_completed_date": "2026-12-11",
      "created_at": "2026-12-12T13:17:57.000000Z",
      "updated_at": "2026-12-12T13:17:57.000000Z"
    }
  ]
}
```

`GET /goal-log` — `200`:

```json
{
  "success": true,
  "data": [
    {
      "id": 1,
      "user_id": 8,
      "goal_id": null,
      "target_minutes": 60,
      "achieved_minutes": 50,
      "completed": false,
      "goal_date": "2026-12-11",
      "created_at": "2026-12-12T13:17:57.000000Z",
      "updated_at": "2026-12-12T13:17:57.000000Z"
    }
  ]
}
```

### 8.5 `GET /emotion-log/counts` is now personal (task 6)

The route still answers at the same path but now calls
`EmotionLogsController::personalCounts`, which counts **only the signed-in user's**
`emotion_logs`. It used to return counts across every user in the system.

**`200`** — an object of emotion → count, ordered by count descending:

```json
{ "success": true, "data": { "calm": 1 } }
```

The companion decision: **`GET /leaderboard/emotion` is unchanged and remains public and
global.** It still calls `EmotionLogsController::counts`, which aggregates every user, and it
carries no authentication middleware. It is a leaderboard, so cross-user aggregation is its
purpose; it exposes emotion counts but no user identifiers.

### 8.6 Streak logs are no longer purged (task 1)

`php artisan app:purge-old-usage-logs` (scheduled run temporarily paused, see section 9) and the admin manual purge
(`DELETE admin/app-analyze/purge`, on both the `streak` and `all` tabs) no longer delete from
`streak_logs`. `streak_logs` holds one row per user carrying the longest streak, so deleting it
30 days after creation lost that figure permanently. `app_usage_logs`, `app_block_logs`,
`focus_session_logs`, `activity_logs`, `goal_logs` and `emotion_logs` are still deleted whenever a purge
is run, and the reported total no longer includes a streak count.

---

## 9. Data pipeline (console)

Not HTTP endpoints, but the report endpoints return nothing without them.

| Command / job | Schedule | Purpose |
|---|---|---|
| `AggregateOrganizationDailyMetrics` (job, `reports` queue) | daily at 00:30 | Rolls yesterday's (UTC) raw telemetry into `organization_daily_metrics`, `organization_weekly_metrics` and `organization_report_participants`, for every active organization. |
| `PurgeExpiredOrganizationMetrics` (job, `reports` queue) | daily at 01:00 | Prunes daily aggregates and participant rows past each organization's `reporting_config.retention_months` (clamped to 12–24, default 24). |
| `app:purge-old-usage-logs` | **not scheduled (temporarily paused)** | Deletes raw app logs older than 30 days. Never deletes `streak_logs` (section 8.6). |

**Queue worker required.** Both jobs above go to the `reports` queue. A worker must run with `--queue=reports`,
for example `php artisan queue:work database --queue=reports --tries=1 --timeout=80`; without it neither job is
processed. Do not add `default` to that worker's queue list.

**Raw-log purge temporarily paused.** Nothing yet guarantees that a date was aggregated before its raw logs are
deleted, and deleted raw logs cannot be rebuilt. While paused, raw logs are kept longer than 30 days. Do not run
`app:purge-old-usage-logs` or the admin manual purge (`DELETE admin/app-analyze/purge`): both still delete raw
logs. Restore the schedule only once the purge checks that aggregation succeeded for the dates it would delete.

`reclaimed_minutes` counts each blocking event once. `AppBlockLogService::storeBatch()` writes
one `app_block_logs` row per app in an event but repeats the event-level `time_saved_minutes` on
every one of those rows, so summing the rows would multiply an event's minutes by its app count.
The table carries no event identifier, so the aggregator identifies an event by
`(user_id, blocked_at, event_type, released_at)` and takes the largest `time_saved_minutes` for
each — the same rule the personal report applies in
`UserUsageReportService::timeReclaimedReport()`, so the two surfaces report the same quantity.
Focus minutes are never added to reclaimed minutes (decision D7).

Each organization and date is aggregated in one transaction holding a transaction-scoped
advisory lock on that pair, so two runs for the same date cannot interleave their writes; running
it twice gives the same result.

**Not in this release (task 9, deferred):** there is no backfill command and no re-aggregation
of late uploads. Only yesterday is aggregated each night, so data uploaded more than a day late is
not counted, and the new report columns fill only from the first nightly run after deployment.
The scheduled raw-log purge is temporarily paused (see above).

---

## 10. Not implemented: pulse responses (task 19)

`POST /api/v1/organization/pulse-responses` from the specification (part 3C) is
**not implemented and not routed**. It is blocked on decision **D8**: the pulse questions and
the answer scale are undefined.

Do not treat it as available:

- There is no route, controller, request class or service for it.
- `organization_pulse_metrics` exists as a table but nothing writes to it through the API.
- `features.mood_trends` is hard-coded `false` in every report payload, and the wellbeing
  report reads mood from `emotion_logs` aggregates, not from pulse responses.
- The Postman collection carries a documented, **disabled** placeholder request for it so the
  gap is visible, not a working call.

**Status: pending specification.** It needs the question set, the answer scale, the
once-per-period rule and the aggregation target agreed before any of it can be built or
documented.

---

## 11. Unresolved documentation items

Things that could not be confirmed from the code, or where the code and the specification
disagree. Nothing in the sections above was invented to fill these gaps.

| # | Item |
|---|---|
| **U1** | ~~**Who may create and lock a baseline.**~~ **Resolved.** `organization.reporting_settings.manage` is now a delegated permission held by `ORG_OWNER` as well as `PIVOT_SUPER_ADMIN`, so the Organization Portal can create and lock baselines as the specification intends. `ORG_ADMIN`, `ORG_ANALYST`, `ORG_MEMBER` and `PIVOT_SUPPORT` still do not hold it. |
| **U2** | **`reporting_config.min_group_size` is read by nothing.** Organizations can carry the key (the test fixtures set it to `5`), but `OrganizationReportRules` uses the fixed constant `20`. Decision D2 asked for a fixed floor of 20, so the behaviour looks intended — but the dead configuration key should be removed or honoured, and it is unclear which. |
| **U3** | **Work-category challenges (D4).** `features.work_challenges` reports `true` on Premium and Custom while the data is always `null` and `status: "deferred"`. A client that trusts the feature flag will render an empty card. The flag's intended meaning is unresolved. |
| **U4** | ~~**Reclaimed time may double-count (D7).**~~ **Resolved.** Decision D7 itself is answered: focus minutes are not added to reclaimed minutes, and a test asserts it. The real defect was separate — the aggregator summed one row per app while each row repeated the event's minutes, inflating `reclaimed_minutes` by the event's app count. It now counts each event once, matching the personal report. See [section 9](#9-data-pipeline-console). Values aggregated before this fix are still inflated in `organization_daily_metrics`; there is no backfill in this release (task 9 is deferred), so they stay as they are until a backfill is built. |
| **U5** | ~~**`app-block-log` index and show are broken routes.**~~ **Resolved.** The resource is now `->only(['store', 'update', 'destroy'])`, matching the other five log resources, so the two unimplemented GET routes answer `405` instead of `500`. No revision of this repository has ever had an `index` or `show` method on `AppBlockLogController`, so no client could have depended on them working. Use `GET /app-block-log/user/logs` and `GET /app-block-log/user/statistics`. See [section 8.4](#84-log-get-routes-resolved-task-5). |
| **U6** | **`engagement.blocking_adoption` denominator.** The rate divides `organization_daily_metrics.blocking_members` by `eligible_members`, while the suppression check uses the distinct-contributor count for `blocking_members`. The two can differ (the worked example shows `21 ÷ 25` released on a 20-contributor count). Whether the numerator should be the stored column or the contributor count was not stated anywhere. |
| **U7** | **`screen_time.top_apps` in the personal report is not capped.** The specification asks for "Top Apps"; `app_blocking.top_apps` is capped at 5 but `screen_time.top_apps` returns every app the user has used in the window. Whether that is intended, or should also be 5, is unresolved. |
| **U8** | **Complements of published counts.** Decision D2 shows seat and eligible-member counts unconditionally. Any distinct-member count of 20 or more (for example `summary.challenge_participants`, or `engagement.blocking_adoption.rate_percent` with the seat count) can therefore be subtracted from the eligible count to give the size of the group that did *not* take part, even when that group is below 20. `challenges.challenge_participation` now hides `not_yet`, `denominator` and `participation_percentage` in that case, but the general pattern across endpoints is a property of D2 and has not been decided. |
| **U8** | **90-day personal graphs (D1).** The specification lists `range=90d` for `/user/usage-report`; the code accepts only `7d` and `30d`. Decision D1 deferred 90 days until a per-user daily summary table exists. No such table is present. |
| **U9** | **Empty `suppression_reasons` serialises as `[]`.** This is a PHP artefact, not a deliberate contract. If the frontend needs a stable object type, the service must cast it; it has not been changed here. |
| **U10** | **`features.mood_trends`.** Hard-coded `false` with no code path that can ever set it `true`. Its intended meaning is unknown; it may be a leftover. |
| **U11** | ~~**The exact `404` body for another user's log record.**~~ **Resolved.** Confirmed against a live response: `404` `{"message": "Requested endpoint was not found."}`. Laravel's handler calls `prepareException()` — which rewrites `ModelNotFoundException` into `NotFoundHttpException` — *before* `renderViaCallbacks()`, so the `ModelNotFoundException` callback in `bootstrap/app.php` is unreachable and the generic body is returned. Organization controllers are unaffected: `OrganizationApiExceptionRenderer` registers on `NotFoundHttpException` and reads `getPrevious()`. |

---

## Demo report data (Staging and local testing only)

Two dedicated demo organizations let you try every report range and the k-anonymity rules without real members.

| Organization | Slug | Members | Package | Shows |
|---|---|---|---|---|
| Large | `demo-reports-large` | 42 (24 on day one, the rest join over time) | Premium | Every metric visible: each of the 20 metric keys has at least 21 distinct members every day |
| Small | `demo-reports-small` | 12 | Premium | Every behavioral and population value suppressed with a `Fewer than 20 ...` reason |

Both hold 365 complete UTC days ending yesterday, daily rows, participant fingerprints (written with `OrganizationReportParticipant`, so `APP_KEY` is never read or printed), weekly rows, and a locked baseline. The large organization also has 3 pending invitations.

Three test accounts (`demo-owner@`, `demo-admin@`, `demo-analyst@` `demo-reports.invalid`) hold `ORG_OWNER`, `ORG_ADMIN` and `ORG_ANALYST` in both organizations and each has an Organization Dashboard account. Their passwords are generated on every run and printed once.

Aggregation never rebuilds a demo organization: `reporting_config.demo_seed = true` makes `OrganizationMetricsAggregator::writeForDate()` return the stored row without writing, so every aggregation path leaves it alone: the nightly job today, and the backfill command and the raw-log date sealer once they are released.

### Commands

```
php artisan organization:reports:seed-demo [--days=365] [--reseed]                      # dry run: prints the target and counts, writes nothing
php artisan organization:reports:seed-demo --execute --confirm-database=<name> [--staging-confirmed] [--reseed] [--days=365]
php artisan organization:reports:cleanup-demo                                           # dry run
php artisan organization:reports:cleanup-demo --execute --confirm-database=<name> [--staging-confirmed]
```

Writing needs all of these on the server that runs the command; any one missing refuses the write:

- `ORGANIZATION_DEMO_SEED_ENABLED=true` (off by default; set it for the run only).
- `ORGANIZATION_DEMO_SEED_ALLOWED_TARGETS=<host>:<port>/<database>` (comma-separated, exact match, no wildcard, empty by default). Put only the Staging database here, on the Staging server. A server whose connection is not on the list, Production included, cannot write, and `--staging-confirmed` does not bypass it. A connection that uses a URL or separate read/write hosts is refused because its target cannot be verified.
- `--confirm-database` equal to the database shown in the target summary.
- `--staging-confirmed` as well when `APP_ENV` is `production` (a Staging server may use that value).

The dry run prints the exact `target=` value to copy into the allowlist.

Cleanup deletes only the two demo slugs when both carry the marker, the demo users recorded in the marker (each with an `@demo-reports.invalid` email and no membership or role outside the demo organizations), and their rows. It refuses, and deletes nothing, if a demo organization holds a member or role holder the seed did not create, or an invitation to an address outside `@demo-reports.invalid`.

### Verifying

Seeding runs the consistency checks itself (date coverage, `report_version` match, per-key distinct counts against the daily columns, weekly rows, the 20-member rule) and exits non-zero if any fails. Then call, as each of the three accounts, `GET /api/v1/organizations/{id}/reports/{summary|engagement|productivity|challenges|wellbeing|baseline}?range=7d|30d|90d|12m`. The large organization returns data; the small one returns `null` values with `suppression_reasons`.
