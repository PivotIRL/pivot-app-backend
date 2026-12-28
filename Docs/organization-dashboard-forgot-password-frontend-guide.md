# Organization Dashboard: Forgot Password, Frontend Guide

Date: 2026-12-28

> **Status of the API contract: approved and written in the backend. Not yet released to staging or production.**
> Please review it and answer the questions in section 7.

## 1. Purpose

The Organization Dashboard has two password flows:

- **Forgot password**, using a 6-digit verification code sent by email.
- **First-time staff password setup**, using a link sent by email.

Mobile app sign-in, mobile passwords and mobile tokens are not part of this.

## 2. Current integration issue

This is how the backend behaves **today**. It is not the proposal.

| Environment | `forgot-password` | `reset-password` |
|---|---|---|
| Staging | sends a 6-digit code (a pending staff account gets a setup link) | accepts `code` only |
| Production | sends a link | accepts `token` only |

On staging, the setup-link flow sends a `token` to `reset-password`, but the endpoint requires a `code`.
The request fails with `422`, so **first-time setup by link does not work on staging**.

Fixing this changes what the frontend may send, so the frontend and backend need to agree on the contract first.

## 3. API contract

**Not yet released to staging or production.**

All endpoints are public (no bearer token). Send JSON, with `Accept: application/json`.

| Action | Method | Endpoint | Request body |
|---|---|---|---|
| Request password reset | POST | `/api/v1/organization/auth/forgot-password` | `email` |
| Reset password using code | POST | `/api/v1/organization/auth/reset-password` | `email`, `code`, `password`, `password_confirmation` |
| First-time password setup | POST | `/api/v1/organization/auth/reset-password` | `email`, `token`, `password`, `password_confirmation` |

- An existing dashboard account receives a 6-digit code.
- A pending staff account (no password yet) receives a setup link, which carries a `token`.
- A read-only organization member who has never had a dashboard password also receives a code, and sets
  their first password with it.
- Both flows finish on the same `reset-password` endpoint.
- Send **either** `code` **or** `token`, never both.

The backend also keeps `password-reset/request` (same as `forgot-password`) and `password-reset/confirm`
(the code version of `reset-password`) as extra paths under `/api/v1/organization/auth/`. They are not
on staging today. New work should use the paths in the table.

### Examples

```http
POST /api/v1/organization/auth/forgot-password
{ "email": "admin@example.com" }
```

```http
POST /api/v1/organization/auth/reset-password
{
  "email": "admin@example.com",
  "code": "482916",
  "password": "A-New-Password-123!",
  "password_confirmation": "A-New-Password-123!"
}
```

```http
POST /api/v1/organization/auth/reset-password
{
  "email": "staff@example.com",
  "token": "token-from-the-setup-link",
  "password": "A-New-Password-123!",
  "password_confirmation": "A-New-Password-123!"
}
```

Send `code` as a string, so that leading zeros are kept (for example `"004821"`).

## 4. Expected user flows

These describe the contract in section 3.

### Flow A: Forgot password

1. The user opens the forgot-password screen.
2. The user enters their email address.
3. The frontend calls `forgot-password`.
4. Show the same success message every time. Never say whether the account exists.
5. An eligible account receives a 6-digit code.
6. The user enters the code and a new password.
7. The frontend calls `reset-password` with `email`, `code`, `password` and `password_confirmation`.
8. On success, send the user to the login screen.

A pending staff account that uses this screen receives a **setup link instead of a code**. The screen cannot
tell which happened, so the message should cover both, for example: "If an account exists for this email,
we have sent instructions. Check your inbox for a code or a link."

### Flow B: First-time staff password setup

1. A pending staff member receives a setup email.
2. The user opens the link.
3. The frontend reads the values from the link:

   ```text
   {dashboard URL}/set-password?token=...&email=...&type=setup
   ```

   | Query parameter | Use |
   |---|---|
   | `token` | Send as `token` |
   | `email` | Send as `email` (URL-decoded) |
   | `type` | `setup` or `reset`. Use it for the screen wording only; do not send it |

4. Show the password setup screen.
5. The user enters and confirms a new password.
6. The frontend calls `reset-password` with `email`, `token`, `password` and `password_confirmation`.
7. On success, send the user to the login screen.

A setup link lasts 72 hours. A link with `type=reset` lasts 60 minutes and uses the same screen and call.

**Not every new staff member gets a setup link.** Many receive a sign-in details email instead, with their
email, a generated password and a link to `{dashboard URL}/login`. They sign in directly and do not use
Flow B. Please make sure both `/login` and `/set-password` work in the dashboard.

## 5. Validation and error handling

### Fields

| Field | Rule |
|---|---|
| `email` | Required, a valid email address, up to 255 characters |
| `password` | 12 to 72 characters, with upper case, lower case, at least one number and at least one symbol |
| `password_confirmation` | Must match `password` |
| `code` | Exactly 6 digits |
| `token` | Taken from the link, unchanged |

### Code and link limits

These are the default values.

- A code expires after 10 minutes.
- A code allows 5 wrong attempts. After that the user must request a new one.
- A new code or link can be sent after 60 seconds. An earlier request still returns `200`, but no new email
  is sent.
- A new code replaces the previous one.

### Responses

| Status | When | What to show |
|---|---|---|
| `200` | Request accepted, or password set | The success message |
| `422` | Invalid field, or a bad code or link | See below |
| `429` | Too many requests | "Too many attempts. Please try again later." Use the `Retry-After` header if present |
| `5xx` or network error | Server or connection problem | A general "try again" message |

A successful request returns `{ "message": "..." }`:

- `forgot-password`: `If a dashboard account exists for this email, instructions have been sent.`
- `reset-password`: `Your password has been set. Please sign in.`

There are two kinds of `422`.

**Field validation.** Show the message next to the field named in `errors`:

```json
{ "message": "Invalid data provided.", "errors": { "password": ["..."] } }
```

**Bad code or link.** There is no `errors` object; show `message`:

| Flow | `message` |
|---|---|
| Code (wrong, expired, used or locked) | `This reset code is invalid or has expired. Request a new code.` |
| Link (invalid or expired) | `This password link is invalid or has expired.` |

A successful reset signs the user out of every dashboard session, so clear any stored dashboard token.

Never show or infer whether an email belongs to an account.

## 6. Frontend UI requirements

Whether any of these already exist is **Pending Confirmation**. The frontend code was not checked.

| Screen or element | Needs | Exists? |
|---|---|---|
| Forgot-password screen | Email field, same success message every time | Pending Confirmation |
| Code entry | 6-digit input, keeps the email from the previous step | Pending Confirmation |
| New password (code flow) | Password and confirmation, with the rules shown | Pending Confirmation |
| Password setup screen at `/set-password` | Reads `token`, `email` and `type` from the link | Pending Confirmation |
| Loading states | Disable the submit button while a request is running | Pending Confirmation |
| Success and error messages | As in section 5 | Pending Confirmation |
| Resend code | Calls `forgot-password` again, with a 60-second countdown | Pending Confirmation |
| Invalid or expired setup link | Show the message and a way to request a new link through forgot password | Pending Confirmation |

There is no endpoint to check a link before the form is submitted, so an expired link is only reported after
the user submits.

## 7. Questions for the frontend developer

1. Which password reset endpoints does `pivot-corporate` currently call?
2. Does the frontend currently send `token` or `code` to `reset-password`?
3. Is a 6-digit verification code entry screen already implemented?
4. Does the existing first-time staff setup flow use the emailed token link?
5. Are there any frontend changes or dependencies that could affect adopting this contract?

## 8. Integration and deployment coordination

- Agree the contract in section 3 before integration starts.
- Keep frontend and backend releases compatible with each other.
- Test both flows on staging: a password reset by code, and a first-time staff setup by link.
- If the frontend needs changes for the agreed contract, deploy the backend and frontend together.
- Handle `429` on both `forgot-password` and `reset-password`.
