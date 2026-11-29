# Jabali Panel — WHMCS Provisioning Module

Provisions Jabali Panel hosting accounts from WHMCS via the Jabali
Automation API (HMAC-signed; no admin password stored in WHMCS).

## Install

1. Copy this directory to your WHMCS installation as
   `modules/servers/jabali/` (the folder name must be exactly `jabali`).
2. In Jabali Panel, mint an automation token:
   **Server API Access** (`/jabali-admin/automation`) → **Create token** with scopes:
   - `read:status`, `read:users`, `read:packages`, `write:users`,
     `write:domains` (baseline; create fails with `scope_denied` without
     `write:domains`, because the order's domain is created with the account)
   - `delete:users` (needed for Terminate)
   Copy the token **ID** and **secret** — the secret is shown only once.
3. In WHMCS: **System Settings → Servers → Add New Server**
   - Module: *Jabali Panel*
   - Hostname: panel hostname (e.g. `panel.example.com`)
   - Port: `8443` (default). If your host's outbound firewall blocks 8443
     (e.g. CSF's default `TCP_OUT`), the panel admin can turn on
     **Server API Access → "Also serve the API on port 443"** in the panel
     and you set this to `443` instead. 8443 stays the recommended default.
   - Username: the automation token **ID**
   - Password: the automation token **secret**
   - Click **Test Connection** — it reports the panel's advertised
     capabilities.
4. Create a product with Module = *Jabali Panel* and pick the Jabali
   package in Module Settings (or paste the package ULID in the override
   field).

5. **Required:** add a product **custom field** named `jabali_user_id`
   (type text, **Admin Only** ticked) to each Jabali product.

### The `jabali_user_id` custom field

The module stores the Jabali user ID there at CreateAccount and uses only
that ID afterwards. It never picks an account by username or email.
CreateAccount refuses to run until the product has the field, and a field
without **Admin Only** does not count.

For an account made another way, enter its ID (26 characters, from the
panel) in the service's `jabali_user_id` field. Until a service has an ID,
suspend, terminate, password, package, usage and single sign-on stop with
a message saying so.

## Operation support

Suspend/Unsuspend and Test Connection work against any current Jabali
Panel. Create, Terminate, Change Password, Change Package, SSO and usage
sync additionally require a panel version that advertises the matching
capability (`users.create`, `users.delete`, `users.password`,
`users.package`, `users.login_token`, `usage.read`) — the module
feature-detects and returns a clear error otherwise. See
`docs/API-CONTRACT.md` at the repository root.

## Troubleshooting

- **Clock skew error** — the automation API allows ±5 minutes between
  WHMCS and the panel. Sync both hosts with NTP.
- **`scope_denied`** — re-mint the token with the scopes listed above
  (`write:domains` is the one most often missing).
- **TLS errors** — the panel must serve a browser-trusted certificate on
  `:8443` (Jabali issues one via Let's Encrypt; see panel docs). The
  module intentionally has no "ignore certificate" switch.
- Module log: **Utilities → Logs → Module Log** (secrets are scrubbed).

## Requirements

WHMCS 8.x, PHP 7.4+ with curl and json extensions.
