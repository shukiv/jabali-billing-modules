# Operator runbook

How to connect a billing system to a Jabali Panel host. Replace
`your-panel-host` with your panel's hostname throughout.

## 1. Mint an automation token

In the panel: **Server API Access** (`/jabali-admin/automation`) → **Create token**,
or via the CLI:

```
jabali automation-token mint <name> --scope read:status --scope read:users \
  --scope read:packages --scope write:users --scope write:domains \
  --scope delete:users
```

The **secret is shown once** — store it in the billing system's server
settings immediately. A write-capable token is admin-equivalent for the
accounts it can touch: prefer per-server tokens, set an expiry, restrict by
source IP where supported, and keep the kill-switch (revoke) handy.

### Scopes

| Scope | Grants |
|---|---|
| `read:status` | Connection test |
| `read:users` | Find accounts, read usage |
| `read:packages` | Package dropdown in product settings |
| `write:users` | Create, suspend/unsuspend, change password, change package, mint SSO link |
| `write:domains` | Create the order's domain together with the account |
| `delete:users` | Terminate (destructive; separate from `write:*` by design) |
| `assert:domain_ownership` | Optional: the new account's domain is verified at once instead of waiting for DNS proof. Not included in `write:*`; grant it only to a billing system you trust. |

Grant only what the modules you use need. Suspend/unsuspend + test work with
`read:status` + `write:users`.

**`write:domains` is required for orders with a domain.** All three modules
send the order's domain when they create the account; without the scope the
panel answers `403 scope_denied` ("creating a domain requires the
write:domains scope"). The connection test does not catch this: it checks
that the token works, not every scope. Without `read:packages` the package
dropdown stays empty; paste the package ULID into the override field.

## 2. Install the module

Copy the module folder into your billing system's module directory:

| System | Destination |
|---|---|
| WHMCS  | `modules/servers/jabali/` |
| Blesta | `components/modules/jabali/` |
| WiseCP | `coremio/modules/Servers/Jabali/` |
| FOSSBilling | `library/Server/Manager/` (`Jabali.php` and the `Jabali/` folder) |
| ClientExec | `plugins/server/jabali/` (`PluginJabali.php` and `lib/`) |

Set files owner-readable by the web user; keep the directory layout intact
(the module loads its bundled client from `lib/`, or from `Jabali/` for FOSSBilling).

## 3. Add the server / connection

In the billing admin, add a Jabali **server**:

| Field | Value |
|---|---|
| Hostname / Name | `your-panel-host` |
| Username | automation **token id** |
| Password | automation **token secret** |
| Port | panel port (default `8443`, always HTTPS) |

Then run the **connection test**. It should report the advertised
capabilities. "No write capabilities advertised" means the token lacks write
scopes or the panel is older than those endpoints.

## 4. Map products to packages

Each product maps to a Jabali **package id** (26-char ULID, from the panel's
Packages admin):

- WHMCS: set it in the product's module settings (config option).
- Blesta: set it on the package's module fields.
- WiseCP: set the `package_id` config option on the product.
- FOSSBilling: name the hosting plan like the package, or give the plan the
  custom value `jabali_package` (package name or id).
- ClientExec: set the product's **Package Name on Server** to the package's
  name or id.

The package id is applied at account creation and on upgrade/downgrade.

## 5. What each action does

Create → provisions the account (username + package). Suspend/unsuspend →
toggles account access. Change password / change package → applied directly.
Usage → disk/bandwidth for display. SSO → mints a single-use panel login link.
Terminate → deletes the account (requires `delete:users`).

Actions the connected panel does not advertise are disabled with a clear
message; the module keeps working for the actions it can perform.

Every action after Create uses only the panel account id the module stored
when it created the account (FOSSBilling, which cannot store one, uses the
username and acts only while the account's email is the client's). A service
whose account was made another way needs its id (26 characters, from the
panel) entered by an admin:

- WHMCS: the service's `jabali_user_id` custom field. Each Jabali product
  needs that field, type text, **Admin Only**; Create refuses to run without
  it.
- Blesta: **Jabali User ID** on the service's edit form (staff only).
- WiseCP: the **Jabali User ID** service field in the admin area.
- ClientExec: the package's **Server Acct Properties** field.

## 6. Troubleshooting

| Symptom | Likely cause / fix |
|---|---|
| 401, "check NTP" | Client/panel clock skew > ~5 min. Sync NTP on both. |
| 401, "replay detected" | An identical signed request was retried too fast; the client re-signs on retry. Persistent = check for duplicate cron runs. |
| `429 rate_limited` | Per-token write rate limit hit; back off / stagger. |
| `scope_denied` on create: "creating a domain requires the write:domains scope" | Token lacks `write:domains`; re-mint with the full scope list (§1). |
| `scope_denied` | Token missing the scope for that action; re-mint with the scope. |
| Package dropdown empty | Token lacks `read:packages`; add it or use the package-ID override. |
| "panel does not support X yet" | Panel is older than that endpoint; upgrade the panel. |
| SSO link opens to login | Panel version predates the one-click redemption; upgrade the panel. |
| "has no Jabali user ID" | The service was not created by the module, or (WHMCS) the product lacks the admin-only `jabali_user_id` field. Enter the account's id (§5). |

## 7. SSO behaviour

The SSO button mints a **single-use** panel login link (short TTL). On a
current panel, opening it logs the customer straight into their panel
dashboard. The redeeming client's IP is accepted but not bound (compensating
controls: single-use + short TTL + HTTPS).
