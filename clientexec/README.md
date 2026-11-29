# Jabali Panel — ClientExec server plugin

Provisions Jabali Panel hosting accounts from ClientExec through the Jabali
Automation API (HMAC-signed; no panel admin password stored in ClientExec).
Needs PHP 7.4 or later.

## Install

1. Copy `PluginJabali.php` **and** the `lib/` folder into ClientExec's
   `plugins/server/jabali/` directory (the release zip holds `jabali/`:
   unzip it into `plugins/server/`).
2. In Jabali Panel, mint an automation token (**Server API Access** →
   **Create token**) with the scopes `read:status`, `read:users`,
   `read:packages`, `write:users`, `write:domains` and `delete:users`.
3. In ClientExec, add a server that uses the **Jabali** plugin:
   - Hostname: the panel hostname (e.g. `panel.example.com`)
   - Token ID / Token Secret: from step 2
   - Port: `8443`, or `443` when the panel admin turned on **Server API
     Access → "Also serve the API on port 443"**
   - **Test Connection** checks the token and that it can create, delete,
     change passwords and change packages.
4. On each hosting product, set **Package Name on Server** to the Jabali
   package's name (e.g. `Tier 1`, case does not matter) or its id.
5. Generated passwords must be at least 10 characters.

## How accounts are found

When the plugin creates an account it stores the account's id in the
package's **Server Acct Properties** field, and every later action uses only
that id. The plugin never picks an account by username or email.

For a package whose account was made another way, an admin puts the panel
account's id in **Server Acct Properties**. Until then the plugin refuses to
act on that package.

A package only ever creates a new panel account: a username that already
exists on the panel is refused. Signup usernames are cleaned into the
panel's format (lowercase letters, digits, `_` or `-`, starting with a
letter, up to 32 characters).

## What each action does

| ClientExec | Panel |
|---|---|
| Create | creates the account with the product's package and the order's domain |
| Suspend / UnSuspend | disables / enables the account |
| Delete | deletes the account and its domains |
| Password change | sets the account password |
| Package change (upgrade) | moves the account to the new product's package |
| Login to Jabali Panel | a one-time login link into the account (client and admin) |
| Username / domain / IP change | not supported; the plugin says so |

## Tested

Run against a live Jabali Panel with stand-ins for ClientExec's classes
(32 checks): create, the refusals (second create, taken username, package
without a stored id, malformed stored id), suspend, unsuspend, password,
package change, login links, an admin-entered id, and delete.
It has not yet been run inside a ClientExec install. It follows ClientExec's
sample and cPanel server plugins. Not yet checked in ClientExec itself: that
admins can edit **Server Acct Properties** and clients cannot see or change
it.
