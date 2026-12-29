# Organization Forgot Password: Verify OTP First

For the frontend developer. Date: 2026-12-29.

> **Status: pushed to the `staging` branch. Not released to production.** Please confirm the staging deploy
> with the backend developer before testing.

This is the Organization account password, in the same three steps as the mobile app. It does not change the
mobile app password.

## Flow

| Step | Method and endpoint | Body | Success (`200`) |
|---|---|---|---|
| 1 | `POST /api/v1/organization/auth/forgot-password` | `email` | `message` |
| 2 | `POST /api/v1/organization/auth/verify-otp` | `email`, `otp` | `message`, `reset_token` |
| 3 | `POST /api/v1/organization/auth/reset-password` | `email`, `reset_token`, `password`, `password_confirmation` | `message` |

No bearer token is needed. Send JSON with `Accept: application/json`.

```json
POST /api/v1/organization/auth/forgot-password
{ "email": "admin@example.com" }
```

```json
POST /api/v1/organization/auth/verify-otp
{ "email": "admin@example.com", "otp": "482916" }
```

```json
{ "message": "OTP verified successfully.", "reset_token": "..." }
```

```json
POST /api/v1/organization/auth/reset-password
{
  "email": "admin@example.com",
  "reset_token": "value-from-step-2",
  "password": "A-New-Password-123!",
  "password_confirmation": "A-New-Password-123!"
}
```

## Differences from the mobile app

| | Mobile app | Organization |
|---|---|---|
| Base path | `/api/v1` | `/api/v1/organization/auth` |
| Password | At least 8 characters | 12 to 72, with upper case, lower case, a number and a symbol |
| Unknown email on step 1 | `404` | `200`, same message as a known email |
| Success body | `status`, `message` | `message` only |

## Rules

- Send `otp` as a string of 6 digits, so leading zeros are kept.
- The OTP lasts 10 minutes. After 5 wrong tries, request a new one.
- After step 2 the OTP is used up. `reset_token` works once and lasts 15 minutes.
- Requesting a new OTP cancels an unused `reset_token`. A new one is sent only after 60 seconds.
- Steps 2 and 3 share one limit: 10 requests a minute, and 30 an hour for one email.
- After step 3, clear any stored Organization token and show the login screen.

## Errors

| Status | When | What to show |
|---|---|---|
| `422` with `errors` | A field is missing or invalid | The message next to the field |
| `422` without `errors` | Wrong or expired OTP or `reset_token` | `message`: `This reset code is invalid or has expired. Request a new code.` |
| `429` | Too many requests | "Too many attempts. Please try again later." |

## Unchanged

- A new staff member with no password yet receives a **setup link instead of an OTP** at step 1. That link
  still uses `reset-password` with `email`, `token`, `password`, `password_confirmation`.
- Sending `code` with the new password to `reset-password` in one call still works, so an existing integration
  does not break. New work should use the three steps above.
