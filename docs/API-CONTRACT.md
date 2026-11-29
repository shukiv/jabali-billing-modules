# Jabali Panel — Automation API contract

What the WHMCS / Blesta / WiseCP / FOSSBilling / ClientExec modules in this repository call on a Jabali
Panel host, and how the wire protocol works. This is the single source of
truth for the shared client (`shared/src/JabaliApiClient.php`).

All module traffic uses the **Automation API** with HMAC-signed requests — no
panel session, no cookies.

## 1. Authentication

```
Authorization: Jabali-HMAC kid=<token-id>, ts=<unix-seconds>, sig=<hex>

sig = hex(HMAC_SHA256(secret,
                       METHOD || "\n"
                    || PATH   || "\n"   // PATH includes the query string
                    || ts     || "\n"
                    || hex(sha256(BODY))))
```

Constraints the client library honors:

| Constraint | Consequence for the client |
|---|---|
| ~5-minute clock-skew window | A skew-related 401 is reported distinctly ("check NTP"). |
| Signature replay-block | A retry MUST re-sign with a fresh `ts` — never resend an identical signature. |
| Signed PATH includes the query string | Sign exactly the path+query bytes that go on the wire. |
| Handler parses the signed bytes | Send exactly the signed body; no re-serialization between sign and send. |
| Read envelope vs write envelope | Client exposes both (see §3). |
| Per-token write rate limit → `429 rate_limited` | Surfaced as a retry-able error class. |
| `GET /api/v1/automation/capabilities` advertises mounted actions | Modules feature-detect and degrade gracefully (§5). |

Tokens are minted by the panel operator and scoped (`read:status` / `read:users` / `read:packages` / `write:users` /
`write:domains` / `delete:users`).
The secret is shown once at mint time.

## 2. Operation matrix

| Billing operation | WHMCS | Blesta | WiseCP | FOSSBilling | ClientExec | Endpoint | Scope |
|---|---|---|---|---|---|---|---|
| Test connection | `TestConnection` | row validation | `testConnect()` | `testConnection()` | `testConnection()` | `GET /automation/status` | `read:status` |
| Find account | stored id only (§4) | stored id only (§4) | stored id only (§4) | username + email (§4) | stored id only (§4) | `GET /automation/users` | `read:users` |
| Create account | `CreateAccount` | `addService` | `create()` | `createAccount()` | `create()` | `POST /automation/users` | `write:users` + `write:domains` (the order's domain is sent) |
| Suspend | `SuspendAccount` | `suspendService` | `suspend()` | `suspendAccount()` | `suspend()` | `POST /automation/users/:id/disable` | `write:users` |
| Unsuspend | `UnsuspendAccount` | `unsuspendService` | `unsuspend()` | `unsuspendAccount()` | `unsuspend()` | `POST /automation/users/:id/enable` | `write:users` |
| Terminate | `TerminateAccount` | `cancelService` | `terminate()` | `cancelAccount()` | `delete()` | `DELETE /automation/users/:id` | `delete:users` |
| Change password | `ChangePassword` | client action | `change_password()` | `changeAccountPassword()` | `update()` password | `POST /automation/users/:id/password` | `write:users` |
| Change package | `ChangePackage` | `changeServicePackage` | `apply_updowngrade()` | `changeAccountPackage()` | `update()` package | `PUT /automation/users/:id/package` | `write:users` |
| Panel SSO | `ServiceSingleSignOn` | client tab action | `use_clientArea_SingleSignOn()` | `getLoginUrl($account)` | `getDirectLink()` | `POST /automation/users/:id/login-token` | `write:users` |
| Usage (disk/bw) | `UsageUpdate` | usage display | `getDisk()` / `getBandwidth()` | — | — | `GET /automation/users/:id/usage` | `read:users` |
| Package list | `ConfigOptions` | `getPackageFields` | `getPlans()` | plan name → package (`resolvePackageId`) | Package Name on Server → package (`resolvePackageId`) | `GET /automation/packages` | `read:packages` |

## 3. Envelopes & error taxonomy

- **Read** responses: `{ data, total }`.
- **Write** responses: `{ ok, status, message, operation_id?, user_id? }`.
- **Write errors**: `{ ok:false, error, message }` with `error` in
  `scope_denied | not_found | conflict | unsupported | rate_limited | internal`.

`JabaliApiException` carries the HTTP status, the `error` code, a `retryable`
flag (`rate_limited`, `5xx`, network, replay), and an `isSkew` flag (401 with
large local-vs-`Date`-header drift). Retries: max 2, exponential backoff,
**always re-signed** with a fresh `ts`; never for non-idempotent writes unless
the endpoint is idempotent-by-state (suspend/enable are; create is not). A
"replay detected" 401 on an idempotent request is retried once the unix second
rolls over.

## 4. Identity semantics

The panel's unique identity is the **username**. Email is deliberately **not**
unique — one billing client may own several hosting accounts on one email.
Same email + new username creates a second account. Create only ever makes a
new account: a taken username (supplied or email-derived), or a domain that
already exists, is `409 conflict` even when the email matches. Panels before
the December 2026 release answered `200 status:"exists"` with the existing
account when the username and email both matched; the shared client turns
that answer into a `conflict` error, so no module takes an existing account.

Consequences for the modules:

- Persist the returned **user id (26-char ULID)** and act only on it.
- Never pick an account by a username or email lookup. A service without a
  stored id stops with a message until an admin enters the account's id.
- FOSSBilling is the exception (it cannot store an id); see below.

Identity mapping storage:

- WHMCS: ULID in the product's `jabali_user_id` custom field, which must be
  **Admin Only**; CreateAccount refuses to run without it.
- Blesta: service field `jabali_user_id`, set at creation or by staff on the
  service's edit form.
- WiseCP: `user_id` in the service config (from create) or the admin
  "Jabali User ID" field.
- ClientExec: ULID in the package's `Server Acct Properties` field, stored at
  creation or entered by an admin. Nothing else picks the account.
- FOSSBilling: nothing. A server manager cannot store data on the order, so
  the account is found by username (`GET /users?username=`), and the module
  acts on it only while the account's email equals the client's email. A
  username freed on the panel and taken by another customer is never touched
  through an old order.

## 5. Feature detection & graceful degradation

At configure/test time each module calls `GET /capabilities` (plus
`GET /status` as the connection test). Actions whose capability is absent are
disabled with a clear message rather than failing mid-provision:

- WHMCS: lifecycle function returns an explanatory error string (logged via `logModuleCall`).
- Blesta: an `Input` error is set with the same message.
- WiseCP: `$this->error` is set and `false` returned.

Suspend/unsuspend and the connection test work against any current panel.
