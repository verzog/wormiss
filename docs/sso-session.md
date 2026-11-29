# Member SSO & session continuity (WordPress ↔ iMIS)

**Applies to:** the SCCA headless build. Companion to `headless-imis-spec.md`
(§"Sign-in / SSO / identity") and `phase3-cutover-backlog.md` (items 0.1, 3.3, 4.3). This is a
**decision note**, not a runbook — no code ships from it. It explains what the sign-in code does
today, where the session boundary is, and the options for a single sign-on when (and only when) a
member crosses from WordPress into a page still served by iMIS.

## TL;DR

- **Today:** signing in on WordPress creates a **WordPress session only**. wormiss checks the
  member's iMIS password server-to-server, then sets a WP cookie. It does **not** create an iMIS
  browser session.
- **That is fine** while everything a member touches is WordPress. It only breaks the moment they
  open a page that iMIS still serves (invoices/payments, the LMS "Access Learning Hub", the iMIS
  member portal) — iMIS sees an anonymous visitor and re-prompts for login.
- **So the real question isn't "how do we build SSO" — it's "what member pages stay in iMIS".**
  The original headless spec's answer is "as few as possible, and confirm no RiSE login is linked".
  Honour that: the dual-session problem is something you *design out*, not *engineer around*,
  wherever you can.
- **For the pages that must stay in iMIS** (realistically: payments, and the external LMS), make
  **iMIS the OAuth2 / OpenID Connect identity provider** and let WordPress authenticate against it
  (option A), or hand iMIS a short-lived **SSO-URL token** on each deep-link (option B).
- **Decision taken:** option A, **iMIS as IdP**, split by audience — **students via SAML, staff via
  OIDC** (this mirrors what iMIS is already configured to do) — with staff functions to move into
  WordPress over time. See §10 for what that means and the questions still to close.

## 1. Three different things called "SSO" — do not conflate them

| # | "SSO" | What it is | In scope here? |
|---|-------|-----------|----------------|
| 1 | **YunoHost SSOwat** | The hosting-level gate on `website.scca.nohost.me` that 302s anonymous visitors before WordPress runs. A staging/cutover concern (backlog 0.1, 4.3). | No — not member identity. |
| 2 | **wormiss iMIS sign-in** | The WordPress sign-in page that verifies a member's iMIS password and logs them into **WordPress**. | This is the current state. |
| 3 | **True WP ↔ iMIS single session** | One login that both WordPress and the remaining iMIS pages honour. | **This note.** |

A lot of confusion comes from mixing #1 (the host gate) with #3 (member SSO). They are unrelated.

## 2. What the sign-in code actually does today

`Wormiss_Sign_In::authenticate()` → `sign_in()`:

1. The member enters their **iMIS ID/email + iMIS password** on the WordPress sign-in page.
2. wormiss verifies the password **with iMIS, server-to-server**: it calls iMIS's OAuth
   `/token` (password grant) as that member (`Wormiss_Rest_Client( null, $login, $password )
   ->get_token()`). A token back = the password is correct.
3. It finds the member's WordPress user (linked by iMIS ID), and refuses lapsed members.
4. On success it calls `wp_set_current_user()` + `wp_set_auth_cookie()` — **it sets a WordPress
   auth cookie, and nothing else.**

Staff and free website accounts instead sign in with their WordPress password; only members are
checked against iMIS.

```
Browser ──login form──▶ WordPress ──OAuth /token (password grant)──▶ iMIS
                           │  ◀── token (used server-side, then dropped)
                           └── sets WP auth cookie  ⇒  WordPress session only
```

The token iMIS returns is an **API bearer token** used server-side (for the member's own data,
event registration, activity records). It is **not** the browser's iMIS login cookie
(iMIS uses its own ASP.NET forms-auth cookie, tied to the iMIS host). The two cannot be swapped.

> The separate "SSO plugin" that `Wormiss_Member` reads from is a **third-party iMIS SSO plugin**
> that stamps the iMIS ID onto the WP account. wormiss consumes that ID; it does not provide the
> plugin, and reading the ID is not the same as sharing a session.

## 3. The boundary that creates the problem

- WordPress and iMIS are **two apps with two separate session cookies**, and (today) on
  **different registrable domains** — `website.scca.nohost.me` vs `sccadev.imiscloud.com` /
  `skincancercollege.org`. Cookies cannot be shared across those domains, so there is no way to
  make one session "just work" for both without a shared identity provider.
- Result: a member logged into WordPress who clicks through to an iMIS-served page is anonymous
  there, and vice versa.

Map each member surface to where it is served and whether it needs the handoff:

| Member surface | Where served (target) | Needs WP↔iMIS session? |
|----------------|-----------------------|------------------------|
| Sign in / identity | WordPress (wormiss) | Is the front door |
| View profile / membership | WordPress (member-display) | No (WP reads via API) |
| Members-only content, blog, doctor directory | WordPress | No |
| CPD log view, "my event registrations" | WordPress (to build) | No (WP reads via API) |
| **Invoices / payments** | **iMIS** (keep — PCI/AR) | **Yes** |
| **Courses / LMS ("Access Learning Hub")** | **External LMS** | **Yes** (its own SSO) |
| Profile / address **editing** | undecided | Yes, *if* left in iMIS |

Only the **Yes** rows need section 5. The fewer of them, the less SSO you need.

## 4. The decision that comes first: what stays in iMIS

- **If nothing member-facing stays in iMIS** (everything a member does is WordPress + the external
  LMS's own SSO): the **current wormiss sign-in is sufficient**. No WP↔iMIS single session to
  build. This is the direction `headless-imis-spec.md` already chose ("confirm no RiSE login is
  linked"), and it is the cleanest outcome.
- **If invoices/payments (and any other iMIS member pages) stay in iMIS**: you reintroduce a second
  session, and you need one of the options below for those pages. Payments **should** stay in iMIS
  (do not rebuild a PCI/accounting flow in WordPress), so in practice **at least the payment path
  needs a handoff.**

So: list the iMIS pages that genuinely remain, and build SSO only for those.

## 5. Options for a true single session (best fit first)

### A. iMIS as the OAuth2 / OpenID Connect provider; WordPress a client — *recommended*
Recent iMIS (EMS/Cloud) can act as an OAuth2 / OIDC authorization server. WordPress uses an OIDC
client plugin pointed at iMIS. The member logs in **at iMIS**, is redirected back to WordPress with
a token → WP session. Because the login happened at iMIS, **iMIS already holds their session**, so
deep-links to the remaining iMIS pages need no second login.
- **Pros:** genuine single session; iMIS stays the system of record and the identity authority;
  works cross-domain; replaces wormiss's password-check sign-in cleanly.
- **Cons:** requires iMIS OAuth2/OIDC to be enabled and configured (client ID/secret, redirect
  URIs); a WP OIDC plugin; and wiring user-sync to the OIDC subject. The login journey starts (or
  bounces through) iMIS.

### B. SSO-URL / token handoff on deep-links — *pragmatic*
Keep the current separate sessions, but whenever WordPress links to an iMIS page, append a
short-lived iMIS SSO token to the URL so iMIS logs the member in transparently (iMIS supports
URL-based auto-login and the `Sign-in-embed` mechanism seen in the RiSE page source).
- **Pros:** no change to the WordPress login; incremental; only the few outbound links to iMIS
  need it.
- **Cons:** per-link plumbing; token issuance/expiry to get right; one-directional (WP→iMIS); not a
  true shared session.

### C. External IdP + SAML/OIDC (e.g., Azure AD / Entra)
If SCCA has a corporate IdP, make **both** WordPress and iMIS clients of it. One login at the IdP,
both honour it.
- **Pros:** standards-based; future-proof; covers staff tooling too.
- **Cons:** biggest setup; needs IdP admin; iMIS and WP both configured as relying parties.

### D. Current state (WordPress-only password check) — the baseline
Fine until a member crosses into an iMIS page. Keep it for the WordPress-only member experience
while A or B is decided.

## 6. Decision checklist — confirm on the live systems

The right design depends on facts only visible on the running WordPress and iMIS:

1. **Which iMIS member pages genuinely stay in iMIS after cutover?** (Drives whether any SSO is
   needed at all. Aim: payments + external LMS only.)
2. **Is a third-party iMIS SSO plugin installed/active on the WordPress site?** Which one (vendor,
   version)? It may already provide half of option A or B.
3. **Does this iMIS tenant have OAuth2 / OpenID Connect enabled** (not just the REST API)? EMS/Cloud
   generally does; older on-prem may not.
4. **Final domain plan** — will production WordPress live on `skincancercollege.org` (same
   registrable domain as iMIS) or a separate host? Same-domain opens simpler options; cross-domain
   means OIDC/SAML (A or C).
5. **Front door** — do members start on WordPress or on iMIS? (Decides where the OIDC flow begins.)

## 7. Recommendation

1. **Design the dual session out first.** Keep member-facing iMIS pages to the unavoidable minimum
   (payments; the external LMS has its own SSO). For everything else, WordPress reads iMIS data via
   the API with the member's own ID — no shared session needed, and no second login.
2. **For the pages that must stay in iMIS, use option A** (iMIS as OIDC provider, WP as client) if
   iMIS OIDC is available — it gives a real single session and keeps iMIS as the identity authority.
   Fall back to **option B** (SSO-URL handoff) if OIDC can't be enabled in time.
3. **Keep wormiss's sign-in** as the WordPress-only member login until A/B is in place; it already
   works and gates content correctly.

## 8. What wormiss gives you regardless of the choice

Whatever becomes the identity front door, these keep working on top of it — they key off the
member's iMIS ID on the WP account, not off how they logged in:

- `Wormiss_User_Sync` — members created/updated/blocked-when-lapsed from iMIS.
- `Wormiss_Members_Only` / `Wormiss_Access` — content gating by membership.
- `Wormiss_Activity` / `Wormiss_Completion` — activity & CPD records back to iMIS.
- `Wormiss_Event_Registration` — register/cancel free iMIS events.
- `Wormiss_Member_Display` — a member's own iMIS data on a WP page (profile/CPD views build on this).

## 9. Don'ts (load-bearing)

- **Don't rebuild payments/invoices** in WordPress — PCI, AR and the gateway stay in iMIS.
- **Don't create two editable copies** of member data — iMIS is the system of record; WordPress
  reads/mirrors it. `Wormiss_Member_Push` (name/email) is the only sanctioned write-back today;
  widen it only as a deliberate, scoped project.
- **Don't rely on cookie-sharing across different domains** — it won't work; use a shared IdP.
- **Don't confuse the YunoHost host gate with member SSO** (§1).

## 10. Recorded decision — iMIS as IdP, split by audience

**Decided (2026-11-29):** go with **option A** — iMIS is the identity provider, WordPress is a
client — with the protocol chosen by audience:

| Audience | Who | Protocol | iMIS role |
|----------|-----|----------|-----------|
| **Students / members** | iMIS contacts (the people in the member portal) | **SAML** | iMIS authenticates them (already configured) |
| **Staff** | SCCA employees / admins | **OpenID Connect** | iMIS authenticates them (already configured) |

> **Confirmed (2026-11-29):** iMIS already runs **SAML for students** and **OIDC for staff**. So on
> the WordPress side we add a **SAML Service Provider** (for members) and an **OIDC client** (for
> staff), both pointed at iMIS as the IdP — we are matching iMIS's existing setup, not inventing a
> second protocol.

**Direction of travel:** progressively **pull some staff functions into WordPress** (which ones is
TBA) to **reduce reliance on iMIS/RiSE**. So staff identity in WordPress is not just for login — it
is the foundation for WordPress-native staff tools later, which makes **OIDC for staff** (clean
claims → WordPress roles/capabilities) the right call.

### What this split means for the build

- **Two sign-in flows in WordPress, routed by separate entry points** — mirroring iMIS, which
  already splits staff (`/staff`) from students (`/`). WordPress has a **member sign-in** that
  starts the **SAML** flow and a **staff sign-in at a dedicated path** (e.g. `/staff`) that starts
  the **OIDC** flow. The audience self-selects by which door they use; no email-domain or attribute
  routing is needed. That staff path is also the natural home for the staff functions that move into
  WordPress later.
- **Students (SAML):** the SAML **NameID is the iMIS ID** (confirmed), so the SAML plugin stamps it
  straight onto the WordPress account and wormiss matches the member **directly** — no email→ID
  lookup. `Wormiss_User_Sync`, members-only gating and activity recording all keep working unchanged.
- **Staff (OIDC via Microsoft Entra):** WordPress points its staff OIDC client at **Entra** (as iMIS
  does) and maps an **Entra group / app role** → a **WordPress role/capability**. This is what the
  future staff tools in WordPress will authorise against, so design the role model once to cover them.
- **One or two WP SSO plugins:** likely an **OIDC client plugin** for staff plus a **SAML (or
  iMIS's own) plugin** for students, or a single plugin that handles both. wormiss sits *on top* —
  it reads the authenticated member's iMIS ID; it does not itself perform the SSO handshake.
- **wormiss is protocol-agnostic:** user-sync, `Wormiss_Members_Only`/`Wormiss_Access`,
  `Wormiss_Activity`/`Wormiss_Completion`, event registration and `Wormiss_Member_Display` all key
  off the iMIS ID on the WP account, not off how the person logged in. They work the same behind
  SAML, OAuth2 or OIDC.

### Open questions to close before wiring

1. ~~**Routing:** how does a visitor reach the student flow vs the staff flow?~~ **Answered
   (2026-11-29):** separate entry points, mirroring iMIS (`/staff` for staff, `/` for students).
   WordPress: a member sign-in (SAML) and a staff sign-in at a dedicated path such as `/staff`
   (OIDC).
2. ~~**Protocols confirmed:** does this iMIS tenant expose SAML/OAuth2 for members and OIDC for
   staff?~~ **Answered (2026-11-29):** iMIS already runs **SAML for students** and **OIDC for
   staff**. WordPress adds a SAML SP + an OIDC client accordingly.
3. **Staff identity source:** **Likely answered (2026-11-29):** staff sign in with their
   **Microsoft email**, so the staff IdP is almost certainly **Microsoft Entra ID (Azure AD)** — and
   iMIS's "OIDC for staff" is probably iMIS *federating to Entra*. If so, WordPress points its
   **staff OIDC client directly at Entra** (the same IdP iMIS trusts) → both apps honour one
   Microsoft login = real staff SSO, and the WordPress role maps from an **Entra group / app role**.
   **To confirm:** (a) WordPress talks to **Entra direct** vs **via iMIS**; (b) which Entra
   group/app role designates staff (and any admin sub-level).
4. **Claims:** **SAML (students) answered (2026-11-29):** the NameID is the **iMIS ID** → direct
   match. **Still open for staff OIDC:** what the token emits as the subject (iMIS ID? email?) and
   whether it carries a **staff role/group** claim to map to a WordPress role.
5. ~~**Logout:** is single logout (SLO) required?~~ **Answered (2026-11-29):** single logout
   **wanted where supported** (best-effort). Students: **SAML SLO** via the iMIS IdP, if iMIS
   supports it. Staff: **OIDC RP-initiated / front-channel logout** via Entra's end-session endpoint.
   Fall back to per-app logout where an SLO leg isn't available.
6. **Future staff tools:** keep a running list of the staff functions intended to move into
   WordPress, so the role/capability model is designed once to cover them (each tool is then its
   own scoped build on top of this identity).

> Each of these is an owner/iMIS-admin decision or a fact about the iMIS tenant — not something
> wormiss can choose. Once they're answered, the SSO wiring becomes a concrete, short spec.
