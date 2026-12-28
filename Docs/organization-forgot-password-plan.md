# Organization Dashboard: Forgot Password (Backend Plan)

Date: 2026-12-28
Status: **Option B implemented in the working tree on 2026-12-28. Not committed or deployed.**
Sections 2 to 5 describe the state before the change.

## 1. Goal

A dashboard user who forgot their password can set a new one, and a new staff member can still finish
first-time setup from the emailed link. Mobile passwords and mobile tokens are not affected.

## 2. What already exists

| Part | Where | State |
|---|---|---|
| Link flow (setup and reset) | `OrganizationDashboardPasswordService` | Built |
| 6-digit code flow | `OrganizationDashboardResetCodeService` | Built |
| Code storage (keyed hash only) | `organization_dashboard_reset_codes` migration | Built |
| Rate limits | `OrganizationServiceProvider` | Built |
| Unsafe mailer guard | `ResetCodeMailGuard` | Built |
| Audit entries | code sent, code locked, password set, password reset | Built |
| Tests | `OrganizationDashboardResetCode*Test`, `OrganizationDashboardAuthTest` | Built, see section 3 |

Security behaviour, to be kept as it is:

- The request endpoint gives the same response for known and unknown emails, and does its work after the response.
- A code lasts 10 minutes, allows 5 wrong attempts, and can be re-sent after 60 seconds (all configurable).
- A successful reset signs out every dashboard session and cancels outstanding codes and links.
- Passwords need 12+ characters with upper case, lower case, a number and a symbol (maximum 72).
- Code emails are refused on the `log` and `array` mailers in production and staging.

## 3. The problem

Commit `c2a9ee4` moved the code flow onto the old paths and commented the link routes out.

| Path under `/api/v1/organization/auth` | `origin/staging` and this branch's last commit | This working tree (uncommitted) |
|---|---|---|
| `forgot-password` | sends a code | sends a link |
| `reset-password` | accepts `code` only | accepts `token` only |
| `password-reset/request` | does not exist | sends a code |
| `password-reset/confirm` | does not exist | accepts `code` |

Effect on the committed version: a pending staff member receives a setup link, the `/set-password` page sends
`token` to `reset-password`, and the API rejects it because `code` is required. **First-time setup by link
cannot be completed.** `Docs/mobile-organization-reports-api.md` section 11.7 records nine failing
password-reset and setup-link tests on `170fb37` (not re-run for this plan).

`origin/main` has only the link flow, so the code flow is not in production.

## 4. Decision needed: which contract

| | Option A: separate paths | Option B: shared paths (recommended) |
|---|---|---|
| `forgot-password` | link | code (pending staff still get the setup link) |
| `reset-password` | `token` | `token` **or** `code` |
| `password-reset/*` | code | kept as aliases |
| Code change | already in the working tree | small: one request class, one controller method |
| Frontend calling the old paths with a code | **breaks** until it moves to `password-reset/*` | keeps working |
| Setup links | work | work |

Option B is recommended because it fixes setup without depending on which paths the frontend
(`pivot-corporate`, not checked for this plan) calls today.

## 5. Implementation steps (Option B)

Work on a new branch from `origin/staging`, which is 9 commits ahead of this branch. Do not carry over the
other uncommitted changes in this working tree.

1. **Routes** (`app/Organization/Routes/api.php`)
   - `forgot-password` stays on `requestResetCode`.
   - `reset-password` and `password-reset/confirm` point to one `resetPassword` action.
   - Both use the `organization-dashboard-reset-code-confirm` limiter, so the two paths share one guess budget.
     Confirm with a test that switching paths does not give extra attempts.
   - `password-reset/request` stays as an alias of `forgot-password`.
2. **Request** (`ResetOrganizationDashboardPasswordRequest`)
   - `token`: required without `code`. `code`: required without `token`, exactly 6 digits.
   - Reject a body that has both.
   - A format error must not use up a code attempt.
3. **Controller** (`OrganizationDashboardAuthController::resetPassword`)
   - `code` present: `OrganizationDashboardResetCodeService::confirm()`.
   - Otherwise: `OrganizationDashboardPasswordService::resetPassword()`.
4. **Clean up:** remove `forgotPassword`, its request class and its limiter if nothing else uses them.
   Keep `requestLink()` only if something still calls it. Keep `sendLink()`.

No database change is needed beyond the existing reset-code migration.

If Option A is chosen instead: commit the route and test changes already in the working tree, and have the
frontend move to `password-reset/request` and `/confirm` before the deploy.

## 6. Tests

| Case | Expected |
|---|---|
| Known, unknown and disabled email on `forgot-password` | Same 200 response; only the known active account gets mail |
| Account with a password | Code email |
| Pending staff account | Setup link email, no code |
| Member with no dashboard account | Account created, code email |
| Setup `token` on `reset-password` | 200, password set |
| `code` on `reset-password` and on `password-reset/confirm` | 200, sessions signed out |
| Both `token` and `code`, or neither | 422, no attempt used |
| Wrong, expired, used or locked code | Same 422 message |
| Attempts split across the two confirm paths | One shared limit |

Update the link-reset cases in `OrganizationDashboardAuthTest` that expect `forgot-password` to send a reset link.

Tests run only against the scratch database, after the connection is verified and the run is approved.

## 7. Documentation

- `Docs/postman/Pivot_Organization_Auth.postman_collection.json`: add `code` examples and keep `token` for setup.
- `Docs/Postman_Organization_API_Documentation_Guide.md`: rewrite the forgot and reset password sections.
- `Docs/forget_password_email_template.md` and `Docs/events-and-workshops-api.md`: match the chosen paths.

## 8. Staging and production

Each push, migration and deploy needs its own approval.

- [ ] Reset-code migration has run.
- [ ] A real mailer is configured (not `log` or `array`), with `MAIL_FROM_NAME`.
- [ ] `ORGANIZATION_DASHBOARD_URL` is set (setup links fail without it).
- [ ] `ORGANIZATION_DASHBOARD_RESET_CODE_ALLOW_LOG_MAILER` is false or unset.
- [ ] On staging: complete one forgot-password by code and one first-time setup by link, with test accounts.
- [ ] Deploy the backend and frontend together if the chosen option changes what the frontend must send.

## 9. Frontend contract (Option B)

| Screen | Call | Body |
|---|---|---|
| Forgot password | `POST forgot-password` | `email` |
| Enter code | `POST reset-password` | `email`, `code`, `password`, `password_confirmation` |
| Set password (from the link) | `POST reset-password` | `email`, `token`, `password`, `password_confirmation` |

A 429 means too many requests; show a "try again later" message.

## 10. Open questions

1. Option A or B?
2. Which paths and fields does `pivot-corporate` send today?
3. Is there a frontend screen for entering the code?
