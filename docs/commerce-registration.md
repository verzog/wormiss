# Commerce & registration — paid events and courses

**Applies to:** the SCCA headless build (course/event registration, payment and reporting).
**Status:** scoping / design. No code in this doc — it is the plan the build follows.
**Decision recorded (owner, 29/11/2026):** **iMIS is the book of record for money** (option 1).
Stripe is the gateway; WordPress runs the checkout; the authoritative financial record (AR,
receivables, reporting) lives in **iMIS**. Option 2 (Stripe-authoritative + iMIS reference) is
**parked, not discarded** — see §11 — so this can be revisited without re-architecting.

> **Why this shape at all.** The owner has had repeated trouble with iMIS payments (API timeouts,
> gateway/setup issues). The goal is to stop an iMIS hiccup from *failing a sale*: money is
> captured at Stripe first, and the iMIS record is written afterwards by a retrying background job.
> iMIS stays the book of record — it is just no longer on the critical path at the moment of payment.

## The shape, in one picture

```
  Member (signed in via SSO)
        │  registers for a paid event/course on WordPress
        ▼
  wormiss creates a Stripe Checkout session   ── no card data ever touches WordPress ──┐
        │  (server-side; amount from the iMIS-synced price, not the browser)           │
        ▼                                                                              │
  Stripe-hosted checkout  ◀── member pays here; Stripe handles card data + SCA/3-DS ───┘
        │
        ▼  webhook (signed)  ──▶  WordPress marks PAID, enrols the member
        │                               │
        │                               ▼  queue an adhoc job (retry + backoff)
        │                        wormiss writes the AR transaction into iMIS
        │                        (member's iMIS ID · what they bought · amount · Stripe id)
        ▼                               │
  success page ("thanks")               ▼  on success: store the iMIS AR id against the record
                                 reconciliation task flags anything captured-but-not-posted
```

The **webhook is the source of truth for "paid"**, never the browser redirect — a member can close
the tab, and a success URL can be forged. The redirect only shows a thank-you page.

## What this changes vs "payments stay in iMIS" (read this)

`headless-imis-spec.md` (Money row) and `memberpress-replacement-spec.md` currently say payments —
**including the gateway and checkout** — stay in iMIS, and `sso-session.md` / `sso-wiring.md` list a
"**don't rebuild payments**" rule. This doc **supersedes the *gateway/checkout* half of that**, and
only that:

- **Moves to WordPress + Stripe:** the payment gateway and the checkout UX for paid event/course
  registration (previously an iMIS deep-link / iPart).
- **Stays in iMIS, unchanged:** AR, receivables, the authoritative money record, membership
  lifecycle (renewals, dunning, subscriptions), and reporting. iMIS is still the book of record.

When this is adopted, update the Money row in `headless-imis-spec.md` and the closing line of
`memberpress-replacement-spec.md` to point here, so the specs don't contradict each other.

## 1. Money model — who owns what

| Thing | Owner | Note |
|-------|-------|------|
| Card data | **Stripe only** | Never touches WordPress or iMIS → PCI **SAQ-A** (§8). |
| Taking the payment | **WordPress (wormiss) via Stripe** | Checkout session + webhook confirmation. |
| Price / fees / coupons | **iMIS** (cached into WP) | WP builds checkout from the synced price; server is authoritative, not the browser (§3). |
| AR / receivables / book of record | **iMIS** | wormiss posts a real AR transaction per paid registration (§4). |
| Settlement / payouts / bank reconciliation | **Stripe dashboard** | Reconciled against iMIS AR (§5, §7). |
| Operational record (who registered, status) | **WordPress** | A local store (§5); **not** an authoritative money record. |

## 2. The paid-registration flow

1. **Member registers** for a paid event/course on WordPress (must be signed in via SSO so we have
   the **iMIS ID** — see `sso-wiring.md`; refuse checkout if no iMIS ID is on the account).
2. **wormiss finds or creates a durable local registration record** (status `pending`) and a
   **Stripe Checkout session** server-side. To make a double-submit safe, key this on a **stable
   checkout-attempt token** (member iMIS ID + product/event code + registration instance), not a
   fresh row per click:
   - **create-or-reuse** the `pending` record for that token atomically (e.g. a unique index on the
     token with an upsert), so two near-simultaneous clicks resolve to **one** record;
   - `amount` taken from the **iMIS-synced price** (§3), never from the browser;
   - `metadata`: the local registration id, the member's iMIS ID, and the product/event code;
   - the **Stripe idempotency key** is derived from that stable token (the reused record's id), so a
     double-submit maps to the **same** Checkout session. A fresh record per click would hand Stripe
     a different key each time and defeat the dedupe — Stripe only dedupes retries that reuse a key.
3. **Member pays on the Stripe-hosted page.** Stripe handles the card and **SCA / 3-D Secure**.
4. **Stripe calls the webhook** (`checkout.session.completed`, backed by `payment_intent.succeeded`).
   wormiss **verifies the Stripe signature**, looks the record up by metadata, marks it `paid`, and
   **enrols the member right here** (the existing `Wormiss_Event_Registration` / completion path,
   §10) — enrolment follows confirmed payment, never the iMIS AR post. This step is **idempotent on
   the Stripe event id** (Stripe retries deliveries), so enrolment runs once.
5. **wormiss queues an adhoc job** to write the AR transaction to iMIS (§4). The job **retries with
   backoff**; an iMIS outage does **not** fail the sale or hold up enrolment — it only delays the
   AR post.
6. On a successful post, the record moves `paid` → `posted` and stores the **iMIS AR id**. Step 6 is
   bookkeeping only; the member was already enrolled at step 4.

## 3. Pricing — from iMIS, enforced server-side

- **Caching the price is new build work, not an existing dependency.** The event sync
  (`Wormiss_Events::normalise()` / `Wormiss_Event_Import::extras()`) pulls event and registration
  data — name, dates, registration type, the first registration option's id — but **no amount or
  currency**. The price lives on the iMIS registration option, so the sync must be **extended** to
  fetch and cache a **price + currency** per event / registration option (§9). Checkout is then
  built from that cached figure.
- **Never trust an amount from the browser** — recompute the price server-side from the cached
  product before creating the Checkout session. (A tampered form field must not change what is
  charged.)
- If the iMIS price changed between sync and purchase, the webhook records the **actual amount paid**
  and reconciliation (§5) flags the mismatch. **[finance]** decide the policy: honour the displayed
  price for that member, or refund/re-invoice the difference.
- Coupons/discounts defined in iMIS: either reflect them in the cached price, or (later) look them up
  at checkout. Keep iMIS the definition source so the AR posts cleanly.

## 4. Writing the AR transaction to iMIS (idempotent, decoupled)

- The post runs as a **background adhoc job with retry/backoff**, reusing the retry posture wormiss
  already uses for `Wormiss_Activity` / the iMIS REST client (bearer token cached, one retry on 401,
  timeout from settings). The sale is already complete at Stripe before this runs.
- **It must be a real AR transaction, not just an activity.** Today `Wormiss_Woocommerce::record_order()`
  writes an iMIS **activity** (a log line: items, order number, total in `Amount`) — useful as an
  audit trail, but **not** a receivable. Book-of-record requires posting to the iMIS AR/commerce API
  so finance, dunning and reporting see the money. **[IMIS]** confirm the exact endpoint and object
  (likely a cash-receipt or an order/invoice marked paid against the member's account) — the current
  spec documents Party/IQA/document-execute calls but not AR; this is new ground.
- **Idempotency is mandatory, and must be concurrency-safe.** Pass the local registration id as the
  AR transaction's external reference. A bare check-then-post is **not** enough: two overlapping jobs
  for the same registration can both read "no transaction yet" and both post. Guard it with a
  **per-registration atomic claim** — a conditional status transition `paid` → `posting` (an UPDATE
  only one job can win) before the post, moving to `posted` after — so exactly one job posts. Keep
  the external-reference pre-check as a second line of defence against a duplicate webhook or a
  requeue. **[IMIS]** confirm whether the AR endpoint itself accepts an atomic unique reference /
  idempotency key; if so, use it as well. Do not assume iMIS dedupes for us.
- Keep the Stripe payment-intent id on the AR transaction (or in a note) so Stripe ↔ iMIS can be
  reconciled (§5).

## 5. The local store + reconciliation

- **Store:** a durable table `{$wpdb->prefix}wormiss_registrations` (preferred over a CPT for volume
  and querying): `id`, `user_id`, `imis_id`, `product_code`, `amount`, `currency`, `status`
  (`pending` → `paid` → `posted`, plus `failed`, `refunded`), `stripe_session_id`,
  `stripe_payment_intent`, `imis_ar_id`, timestamps. This holds **no card data** — amounts, ids and
  emails only, which is ordinary metadata, not PCI-regulated.
- **Reconciliation (scheduled task, daily)** runs **two passes**:
  1. **Every unresolved local registration, regardless of age** — scan **all** records still `paid`
     (not `posted` / `refunded` / explicitly resolved), not just a recent window. A post stuck
     across several runs, or a charge first seen below the alert threshold, stays in scope until it
     posts or is resolved; a "since the last run" window would let it fall out and become a silent
     gap.
  2. **Stripe charges since the last run** — compare incrementally against the local store to catch
     charges with no local record.

  Flag:
  - `paid` but not `posted` beyond a threshold (e.g. a few hours) → the iMIS post is stuck; alert
    (and keep alerting on each run until it clears — pass 1 guarantees it stays examined).
  - a Stripe charge with **no** local record → investigate (manual payment link, etc.).
  - amount mismatches (§3).
  Email the summary to **[finance]**. "Captured at Stripe, iMIS AR pending" is a **normal transient
  state** during an iMIS outage — reconciliation is what stops it becoming a silent gap.

## 6. Refunds & cancellations

- **iMIS is the book of record, so refunds are recorded in iMIS** and reflected to Stripe:
  preferred path is a refund actioned/recorded in iMIS AR → wormiss issues the **matching Stripe
  refund via the API** → record moves to `refunded`.
- **Safety net for Stripe-initiated refunds:** if a staff member refunds in the Stripe dashboard, the
  `charge.refunded` webhook → wormiss writes the **reversing AR transaction** to iMIS (same
  idempotency discipline as §4) so the two don't drift.
- Support **partial refunds** (by amount). Cancelling a registration that was never captured just
  expires the `pending` record (and the Stripe session).

## 7. Reporting

- **Finance reporting is from iMIS** — it is the book of record (receivables, revenue, aging, member
  account history). That is the whole point of option 1.
- **Stripe dashboard** is for settlement/payout/bank reconciliation (fees, deposits, disputes).
- **WordPress reporting is operational only** — registrations by event, capacity, who has paid — and
  is **not** an authoritative money source. Don't let anyone treat the WP store as the ledger.

## 8. PCI & security posture (load-bearing)

- **PCI SAQ-A.** With Stripe Checkout (hosted) — or Stripe Elements if we ever embed — the card
  number/CVV go **straight to Stripe and never touch WordPress or iMIS**. WordPress stores only
  amounts, emails and Stripe ids, which are not PCI-regulated cardholder data. Keep it hosted/Elements;
  never build a card form that posts to WordPress.
- **Secrets never in git.** Stripe **secret key** and the **webhook signing secret** live in WP
  options (encrypted at rest where possible) or server env only. Support a **test/live mode toggle**.
  OIDC/SAML secrets, the iMIS service credential, etc. are likewise out of git (see
  `credential-rotation.md`).
- **The webhook route is public** (Stripe is not logged in) — **the signature is the authentication**.
  Verify every webhook against the signing secret and reject otherwise; make handling idempotent on
  the Stripe event id. No `require_login` / nonce here (there is no browser session), but no trust
  without a valid signature either.
- **The checkout-creation route is a member action:** require a signed-in member, a present iMIS ID,
  and a nonce; compute the amount server-side (§3). **Refunds and admin actions require a capability**
  (a dedicated `wormiss_manage_commerce`, not a bare `read`).
- Card data breach risk is confined to Stripe by design; a WordPress breach exposes registration
  metadata, not cards.

## 9. What to build in wormiss (and what already exists)

**New:**
- **Price/currency sync** — extend the existing event sync to fetch and cache each event /
  registration option's **amount + currency** (§3); it does not capture this today.
- `Wormiss_Checkout` — create-or-reuse the `pending` record on a stable attempt token (§2), then
  create the Stripe Checkout session from the synced price.
- `Wormiss_Stripe_Webhook` — a public REST route: verify signature, mark `paid`, **enrol the member**
  (§2 step 4, §10), enqueue the AR post; handle `charge.refunded`.
- An **AR poster** (adhoc job) — idempotent post to the iMIS AR/commerce API with retry/backoff.
- The `wormiss_registrations` store (§5) and a **reconciliation scheduled task** (§5).
- Settings: Stripe publishable/secret keys, webhook secret, test/live mode, the event→AR
  product/line mapping.

**Reuse / extend (already in the codebase):**
- `Wormiss_Event_Registration` — today handles **free** (`RegistrationRequired`) registration; paid
  registration slots in ahead of the enrolment step (§10).
- `Wormiss_Activity` / the iMIS REST client — the retry/token/dry-run posture the AR poster copies.
- `Wormiss_Woocommerce` — keep it (optional activity audit per order); it is **not** the book-of-record
  path. If WooCommerce is ever the storefront, its Stripe gateway can replace `Wormiss_Checkout`, with
  the same webhook→AR flow behind it.
- `Wormiss_User_Sync` / SSO — supply the member's iMIS ID (gate checkout on it).

## 10. Free vs paid registration

- **Free** (`Wormiss_Event_Registration::FREE_TYPE = 'RegistrationRequired'`) is already built and
  unchanged — no Stripe, straight to enrolment.
- **Paid** inserts the §2 flow *before* the enrolment/activity step: the member is only enrolled once
  the payment webhook has marked the registration `paid`. The AR post (§4) then happens in the
  background; enrolment does **not** wait on the AR post, so an iMIS delay doesn't block the member's
  access either.

## 11. Parked alternative — option 2 (Stripe-authoritative + iMIS reference)

Kept on record at the owner's request, for a later revisit. **Not active.**

- **What changes:** Stripe becomes the book of record for these sales; iMIS gets only a **reference
  activity** ("member X paid $Y, Stripe id Z"), not a full AR transaction. Finance reports this
  revenue **from Stripe**, not iMIS.
- **Why it's attractive:** simplest and most robust — it's essentially the existing
  `Wormiss_Woocommerce` activity path, and there is no AR double-post/reconciliation burden (§4, §5
  shrink dramatically).
- **Why it's parked:** it splits the money record across two systems (Stripe for these sales, iMIS
  for everything else), which finance may not want; member account history in iMIS would be partial.
- **Cost to switch later:** low from this design — the checkout and webhook (§2) are identical; only
  §4 changes from "post a real AR transaction" to "write a reference activity," and §5/§7 relax.
  That's the reason to build §4 behind a clear seam.

## 12. Don'ts (load-bearing)

- **Don't fulfil on the browser redirect** — only the signed webhook confirms payment (§2).
- **Don't trust a browser-supplied amount** — price is server-side from iMIS (§3).
- **Don't let a card form post to WordPress** — Stripe hosted/Elements only; stay SAQ-A (§8).
- **Don't post AR with only a check-then-post** — it races; use a per-registration atomic claim so a
  retry, a duplicate webhook or two overlapping jobs can't double-post receivables (§4).
- **Don't put Stripe keys or the webhook secret in git** (§8).
- **Don't block the member's enrolment on the iMIS AR post** — capture first, post in the background
  (§2, §10). That is the whole reliability gain.
- **Don't treat the WordPress store as the ledger** — iMIS (book of record) and Stripe (settlement)
  are authoritative; WP is operational (§7).

## 13. Open questions to confirm

- **[IMIS]** The exact AR/commerce API to post a paid transaction against a member's account (object,
  endpoint, required fields, how to carry our external reference) — §4.
- **[finance]** Policy when the iMIS price changed after display (§3); refund direction and who can
  action refunds (§6); the reconciliation recipient and threshold (§5).
- **[IT]** Stripe account ownership, test vs live keys, webhook endpoint registration, and whether a
  serverless worker is wanted to hold the Stripe secret off the WordPress box (optional hardening —
  not required for SAQ-A).
