# Jabali Panel — FOSSBilling server manager

Provisions Jabali Panel hosting accounts from FOSSBilling (0.8.9 and later)
through the Jabali Automation API (HMAC-signed; no admin password stored in
FOSSBilling).

## Install

1. Copy `Jabali.php` **and** the `Jabali/` folder into FOSSBilling's
   `library/Server/Manager/` directory (the release zip holds `Manager/`:
   unzip it into `library/Server/`). `Jabali.php` loads its API client from
   `Jabali/`.
2. In Jabali Panel, mint an automation token (**Server API Access** →
   **Create token**) with the scopes `read:status`, `read:users`,
   `read:packages`, `write:users`, `write:domains` and `delete:users`.
3. In FOSSBilling: **System → Hosting plans and servers → New server**:
   - Server manager: **Jabali Panel**
   - Hostname: the panel hostname (e.g. `panel.example.com`)
   - Port: `8443`, or `443` when the panel admin turned on **Server API
     Access → "Also serve the API on port 443"**
   - Automation token ID / Token secret: from step 2
   - Generated passwords are at least 16 characters, even if the server's
     password length is set lower (the panel needs at least 10).
   - **Test connection** checks the token and that it can create, delete,
     change passwords and change packages.
4. Hosting plans map to Jabali **packages by name**: a plan called `Tier 1`
   provisions the panel package `Tier 1` (case does not matter). To map a
   plan to a differently named package, give the plan the custom value
   `jabali_package` with the package's name or id.

## How accounts are found

FOSSBilling keeps no per-account data a module can store, so an order finds
its panel account by **username**, and the module acts on it only while the
panel account's email is the client's email. If a client changes their email
in FOSSBilling, change it on the panel account too: until then, suspend,
password, package and cancel for that order stop with a message saying so,
and the client's login button opens the panel login page. This keeps an old order from ever touching another
customer's account that later took the same username.

An order only ever creates a new panel account: a username that already
exists on the panel is refused. Usernames are generated from the order's
domain in the panel's format (lowercase, starting with a letter) with a
random tail. A username typed on the order form must follow the same format.

Cancel accounts through FOSSBilling, not by deleting them in the panel: an
order whose account was deleted elsewhere still holds its username.

## What each action does

| FOSSBilling | Panel |
|---|---|
| Activate | creates the account with the plan's package and the order's domain |
| Suspend / Unsuspend | disables / enables the account |
| Cancel | deletes the account and its domains |
| Change password | sets the account password |
| Change plan | moves the account to the new plan's package |
| Login to Control Panel (client) | a one-time login link into the panel |
| Change username / domain / IP | not supported; the module says so |

The admin's control-panel link opens the panel login page.

## Tested

Live-tested against a Jabali Panel with FOSSBilling's own `Server_*`
classes from 0.8.9 and from `main`: create, suspend, unsuspend, password,
package by name and by `jabali_package`, single sign-on, the refusals
(taken username, other email, unknown username), and cancel. Not yet run inside a complete FOSSBilling
install.
