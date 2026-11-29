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
        ▼  webhook (signed)  ──▶  WordPress marks the local registration PAID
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
2. **wormiss creates a durable local registration record** (status `pending`) and a **Stripe
   Checkout session** server-side, with:
   - `amount` taken from the **iMIS-synced price** (§3), never from the browser;
   - `metadata`: the local registration id, the member's iMIS ID, and the product/event code;
   - a **Stripe idempotency key** = the local registration id (so a double-submit can't create two
     sessions).
3. **Member pays on the Stripe-hosted page.** Stripe handles the card and **SCA / 3-D Secure**.
4. **Stripe calls the webhook** (`checkout.session.completed`, backed by `payment_intent.succeeded`).
   wormiss **verifies the Stripe signature**, looks the record up by metadata, and marks it `paid`.
   This step is **idempotent on the Stripe event id** (Stripe retries deliveries).
5. **wormiss queues an adhoc job** to write the AR transaction to iMIS (§4). The job **retries with
   backoff**; an iMIS outage does **not** fail the sale — it just delays the AR post.
6. On a successful post, the record moves to `posted` and stores the **iMIS AR id**. The member is
   enrolled (the existing `Wormiss_Event_Registration` / completion path, §10).

## 3. Pricing — from iMIS, enforced server-side

- The event/course price is **cached into WordPress by the existing event sync** (it already pulls
  event data). Checkout is built from that cached figure.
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
- **Idempotency is mandatory.** Pass the local registration id as the AR transaction's external
  reference, and **check for an existing transaction with that reference before posting**, so a job
  retry (or a duplicate webhook) never double-posts receivables. Do not assume iMIS dedupes for us.
- Keep the Stripe payment-intent id on the AR transaction (or in a note) so Stripe ↔ iMIS can be
  reconciled (§5).

## 5. The local store + reconciliation

- **Store:** a durable table `{$wpdb->prefix}wormiss_registrations` (preferred over a CPT for volume
  and querying): `id`, `user_id`, `imis_id`, `product_code`, `amount`, `currency`, `status`
  (`pending` → `paid` → `posted`, plus `failed`, `refunded`), `stripe_session_id`,
  `stripe_payment_intent`, `imis_ar_id`, timestamps. This holds **no card data** — amounts, ids and
  emails only, which is ordinary metadata, not PCI-regulated.
- **Reconciliation (scheduled task, daily):** list Stripe charges since the last run and compare
  against the local store and the posted iMIS AR ids. Flag:
  - `paid` but not `posted` beyond a threshold (e.g. a few hours) → the iMIS post is stuck; alert.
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
- `Wormiss_Checkout` — create the Stripe Checkout session from the synced price; write the `pending`
  record.
- `Wormiss_Stripe_Webhook` — a public REST route: verify signature, mark `paid`, enqueue the AR post;
  handle `charge.refunded`.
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
- **Don't post AR without an idempotency check** — a retry or duplicate webhook must not double-post
  receivables (§4).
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
