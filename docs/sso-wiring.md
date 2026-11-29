# SSO wiring — how to set it up

**Applies to:** the SCCA headless build. Implements the design decided in `sso-session.md` (read
that first for the *why*). This is the **how**: which WordPress plugins, what to configure on the
iMIS (SAML) and Microsoft Entra (OIDC) sides, how each hands the identity to wormiss, and how to
test it. Values specific to your tenants are written as `{{placeholders}}` to fill in.

> **Two staff facts still to confirm with IT** (marked **[IT]** below): whether WordPress talks to
> **Entra directly or via iMIS**, and **which Entra group/app role designates staff**. Everything
> else can be set up now, on staging.

## The shape, in one picture

```
                         ┌──────────────── students (members) ────────────────┐
  Member sign-in (/)  ──▶│ WordPress SAML Service Provider ──▶ iMIS (SAML IdP) │ NameID = iMIS ID
                         └─────────────────────────────────────────────────────┘
                         ┌──────────────────── staff ──────────────────────────┐
  Staff sign-in (/staff)─▶│ WordPress OIDC client ──▶ Microsoft Entra (OIDC)   │ group/app role → WP role
                         └─────────────────────────────────────────────────────┘
  wormiss reads the iMIS ID off the WP account (it does not do the handshake).
```

## 0. Before you start

- **Do it on staging first** (`website.scca.nohost.me`), then repeat with the production URLs at
  cutover — the SAML ACS URL, the OIDC redirect URI and the entity IDs are all **URL-specific**, so
  they change when the domain changes.
- **Keep a break-glass local admin.** Configure *neither* SSO plugin to take over `wp-login.php`
  for everyone (see §3). Keep one WordPress administrator who signs in with a password +
  application password, so a misconfigured IdP can't lock you out.
- **Secrets never go in git** — the SAML SP private key, the Entra client secret, etc. live in the
  WordPress admin / server config only.

## 1. Students — SAML (WordPress as Service Provider, iMIS as IdP)

### Plugin (candidate)
- **WP SAML Auth** (free; wraps OneLogin's `php-saml`) — has filters to map the assertion to a WP
  user, which is what we need to stamp the iMIS ID. *Alternative:* **miniOrange SAML 2.0 SSO**.
- Confirm the chosen plugin supports: custom IdP metadata, NameID/attribute → user-field mapping,
  and **matching an existing user** (not force-creating duplicates).

### Get from your iMIS admin
- iMIS's **SAML IdP metadata** (or individually: IdP **entityID**, **SSO URL**, **SLO URL**, and the
  **X.509 signing certificate**).
- Confirmation that the **SAML NameID = the iMIS ID** (already stated — `sso-session.md` §10).

### Configure the SP (WordPress)
| Setting | Value |
|---------|-------|
| SP entity ID | `{{https://website.scca.nohost.me/}}` (your WP base URL) |
| ACS (reply) URL | the plugin's assertion-consumer URL, e.g. `{{…/wp-login.php?saml_acs}}` |
| IdP entity ID / SSO URL / cert | from iMIS metadata above |
| NameID | the iMIS ID |
| **User match** | by iMIS ID → the WP user meta wormiss reads (default `imis_id`) |
| Auto-provision | match existing (users are created nightly by `Wormiss_User_Sync`); only auto-create if you want pre-sync logins |

### Hand the iMIS ID to wormiss (the integration point)
wormiss stores and reads the member's iMIS ID in the user-meta field named by the **`member_id_meta`**
setting (**Wormiss → Settings**; default **`imis_id`**). The detail that matters:
`Wormiss_User_Sync` matches and updates accounts by that **`member_id_meta`** field *directly* — it
does **not** apply the `wormiss_member_imis_id` filter (that filter only affects identity *reads*,
not the nightly sync's user matching). So for sign-in **and** sync to agree on the same account:

- **Make the SAML plugin write the NameID (iMIS ID) into the field `member_id_meta` points at**
  (default `imis_id`) — simplest: set the plugin's attribute mapping to `imis_id`.
- If the plugin can only write its *own* field, **also set `member_id_meta` to that field** in
  Wormiss → Settings, so user-sync matches it too. Setting only the `wormiss_member_imis_id` filter
  is **not enough** — `find_user()` would still look in `member_id_meta`, fall back to email, and
  break once a member's email changes (profile updates stop; a lapsed member is skipped, not blocked).

Once the iMIS ID is on the account, **everything else keeps working unchanged** — user-sync,
members-only gating, activity/CPD, event registration, member-display.

### Entry point
The **Member sign-in** link starts the SAML flow (the plugin provides a login URL, e.g.
`?saml_sso`). You can keep the existing wormiss sign-in page for staff/website accounts and point
its member button at SAML, or replace the member path with SAML entirely.

## 2. Staff — OIDC (WordPress as client, Microsoft Entra as IdP) **[IT]**

### Plugin (candidate)
- **OpenID Connect Generic Client** (daggerhart; free) — standard OIDC relying-party plugin with a
  role-mapping filter. *Alternative:* miniOrange OAuth/OIDC.

### Create an Entra App Registration (your Microsoft tenant) **[IT]**
- Register a web app; note the **Tenant ID**, **Client ID**, and a **Client secret**.
- **Redirect URI** = the plugin's callback, e.g. `{{https://website.scca.nohost.me/wp-admin/admin-ajax.php?action=openid-connect-authorize}}`.
- Emit the **group or app-role claim** so WordPress can map it to a role (configure *Token
  configuration → groups claim*, or define App Roles and assign the staff group).
- **[IT] Confirm which Entra group / app role means "staff"** (and any admin sub-level).

### Configure the OIDC client (WordPress)
| Setting | Value |
|---------|-------|
| Login endpoint | `https://login.microsoftonline.com/{{tenant-id}}/oauth2/v2.0/authorize` |
| Token endpoint | `https://login.microsoftonline.com/{{tenant-id}}/oauth2/v2.0/token` |
| Userinfo / JWKS | from the discovery doc `…/{{tenant-id}}/v2.0/.well-known/openid-configuration` |
| Client ID / secret | from the App Registration |
| Scopes | `openid profile email` (+ the groups/roles scope) |
| Identify user by | `email` / `preferred_username` (the Microsoft email) |

### Map the Entra group/app role → a WordPress role
Map the group/app-role claim to a WordPress role **at login**, using the plugin's **supported
hooks** — not a one-off filter. OpenID Connect Generic Client runs an action when it applies the
claims (`openid-connect-generic-update-user-using-current-claim`); a small snippet there reads the
group/app-role claim and calls `$user->set_role(...)`. Its `openid-connect-generic-alter-user-data`
filter can adjust the account at provisioning. (There is **no** `openid-connect-generic-user-role`
filter — confirm the exact hook names against your installed plugin version.) e.g. Entra
`{{SCCA Staff}}` → WP `editor`; `{{SCCA Admins}}` → `administrator`. **[IT]** fills the group names.

### Entry point
A **staff sign-in at `/staff`** (mirroring iMIS) starts the OIDC flow. Keep the OIDC plugin from
hijacking `wp-login.php` for everyone — expose it only on the `/staff` entry so members aren't sent
to Microsoft.

### Why this gives real staff SSO
Both **WordPress and iMIS trust the same Entra tenant**, so a staff member who has logged into
Microsoft is recognised by both — no second login when they cross between WordPress and the iMIS
`/staff` area. (If **[IT]** says staff OIDC must route **through iMIS** rather than direct to Entra,
point the endpoints at iMIS's OIDC instead; the plugin config is otherwise the same.)

## 3. Don't let SSO lock you out

- Configure **both** plugins so they do **not** auto-redirect every `wp-login.php` hit to an IdP.
  Each provides an explicit login URL used by its own entry point (Member sign-in → SAML; `/staff` →
  OIDC).
- Keep the **break-glass admin** (§0) able to reach `wp-login.php` directly.

## 4. Single logout (best-effort)

- **Students (SAML):** set the SP **SLO** endpoint and the iMIS IdP **SLO URL**; WordPress logout
  then signs the member out of iMIS too, *if iMIS exposes an SLO endpoint*.
- **Staff (OIDC):** set the plugin's **end-session** redirect (Entra's `end_session_endpoint`) so a
  **WordPress logout** propagates to Microsoft. **Caveat:** the **wormiss sign-out link is
  local-only** — `Wormiss_Sign_In::handle()` calls `wp_logout()` and redirects home *without* the
  plugin's end-session step. So send staff sign-out through the **standard WordPress logout** the
  OIDC plugin hooks (its `logout_redirect`), **not** the wormiss sign-out link — otherwise staff
  stay signed into Entra after "signing out". If you keep the wormiss sign-out for staff, treat it
  as local-only and say so.
- Where an SLO leg isn't available, fall back to per-app logout (document it for members).

## 5. Test plan (staging)

**Members (SAML):**
1. Member clicks **Member sign-in** → iMIS → back to WordPress **signed in**.
2. The WP user is the **right person** (matched by iMIS ID; no duplicate created).
3. **wormiss sees them** — members-only content unlocks, `Wormiss_Member_Display` shows their data,
   a "Mark as done"/read records an **activity** in iMIS.
4. (If any member page stays in iMIS) a deep-link stays logged in / re-prompts as expected.

**Staff (OIDC):**
1. Visit **`/staff`** → Microsoft login → back to WordPress with the **correct WP role** from the
   Entra group.
2. Staff can reach staff-only areas; a non-staff Microsoft account does **not** get a staff role.
3. Cross to the iMIS `/staff` area → **still logged in** (shared Entra).

**Logout:** sign out of WordPress → confirm the SLO behaviour you configured.

## 6. Cutover notes

- At go-live, re-issue the **SAML SP metadata** and the **Entra redirect URI** with the production
  domain (`skincancercollege.org` or the chosen host). Update iMIS and Entra with the new URLs.
- Coordinate with `Wormiss_User_Sync`: members must exist (by iMIS ID) before or at first SAML
  login, or enable auto-provision on match.

## 7. What wormiss contributes (no new build for SSO itself)

The SSO handshake is done by the SAML/OIDC plugins, not wormiss. wormiss's part is **reading the
iMIS ID off the account** and everything downstream of identity — `Wormiss_User_Sync`,
`Wormiss_Members_Only`/`Wormiss_Access`, `Wormiss_Activity`/`Wormiss_Completion`,
`Wormiss_Event_Registration`, `Wormiss_Member_Display`. The only wormiss-side setting that matters
is **which user-meta field holds the iMIS ID** (so it matches what the SAML plugin writes).

## 8. Don'ts (load-bearing)

- **Don't rebuild payments** — keep invoices/AR/the gateway in iMIS (deep-link).
- **Don't let two editable copies of member data diverge** — iMIS is the system of record.
- **Don't commit secrets** — SP key, Entra client secret stay out of git.
- **Don't force members through Microsoft** or staff through iMIS SAML — keep the two entry points
  separate (§1, §2).
- **Don't skip the break-glass admin** (§0, §3).
