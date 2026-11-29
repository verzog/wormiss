# Pruning redundant imported pages before cutover

**Applies to:** the SCCA WordPress staging site. This is Phase 3 backlog item **2.2**. It is
an **owner action in wp-admin** (the plugin never deletes pages on its own — see below); this
runbook makes the decision safe and data-driven.

## Background — what 2.1 already fixed, and what's left

The page import matches each iMIS node by its stable HierarchyKey and updates it in place, so
re-runs never multiply pages (it is idempotent). The `-2`/`-3`/`-4` slugs seen on staging
(`join-now` ×4, `membership-2`, `education-3`, `accreditation-3-2`, `locate-a-doctor-2`,
`my-account-2`, `australia-2`/`new-zealand-2`, …) were **distinct same-titled RiSE nodes**
(including `-nm` "no-menu" variants) that had been given flat, title-derived slugs that
collided.

**wormiss 0.77.0 (item 2.1)** gives each imported page a slug derived from its iMIS path,
nested under its iMIS parent — so the distinct nodes read as `/membership/join-now/` vs
`/skinpro-cpd/join-now/` instead of `join-now`/`join-now-2`, and a re-import re-slugs the
existing ones. **So most of the `-2`/`-3` pages are not redundant — they are real, distinct
sections that simply get clean nested URLs.** What 2.2 removes is only the genuinely
redundant pages: RiSE test/no-menu twins the site doesn't need, and WordPress/WooCommerce
defaults.

> **The importer never deletes pages** (iMIS is the source; pages are only created/updated).
> Pruning is deliberately a manual wp-admin decision, and destructive, so do it by hand with
> the safeguards below — don't script a bulk delete.

## Step 1 — re-import first, *then* look at what remains

Run the page import once so 2.1's nested slugs are applied site-wide. Only after that are the
leftover duplicates the genuinely-redundant ones. (Pruning *before* the re-import risks
deleting a page the re-import would have tidied into a clean section.)

Confirm it ran (Wormiss → the page-import report, or the audit in step 2 below).

## Step 2 — audit: separate real nodes from prune candidates

Every imported page carries `_wormiss_page_key` (its iMIS HierarchyKey) and
`_wormiss_page_url` (its iMIS address). A page **without** `_wormiss_page_key` was **not**
imported from iMIS — it is a WordPress default, a WooCommerce page, or a hand-made page.
That is the key signal.

**With WP-CLI** (install it first — it is not on the box yet; it is also wanted for the cron
runbook, see `docs/staging-cron.md`). Run as the `wordpress` user:

```bash
# Imported iMIS nodes — each a real section; keep. Shows slug + iMIS URL.
sudo -u wordpress wp post list --post_type=page --post_status=publish,draft \
  --meta_key=_wormiss_page_key --fields=ID,post_name,post_parent --path=/var/www/wordpress

# Prune candidates — published pages with NO iMIS key (defaults, WooCommerce, hand-made).
sudo -u wordpress wp post list --post_type=page --post_status=publish \
  --meta_compare=NOT EXISTS --meta_key=_wormiss_page_key \
  --fields=ID,post_title,post_name --path=/var/www/wordpress
```

**Without WP-CLI:** wp-admin → **Pages**. Sort by Title; the duplicate families and
`sample-page` are visible. Open each twin — the real node has content and a correct parent
(breadcrumb); the redundant twin is empty or a stray no-menu copy.

## Step 3 — the prune list

| Page / family | Action | Why |
|---|---|---|
| `sample-page` | **Delete** | WordPress default; no `_wormiss_page_key`. |
| `SYS-iframe-test` (under About Us) | **Delete / draft** | RiSE test page, not real content. |
| `join-now`, `membership`, `education`, `accreditation`, `locate-a-doctor`, `my-account`, `cpd-requirements`, `cpd-participation-compliance`, `australia`, `new-zealand` and their `-2`/`-3`/`-nm` twins | **Keep the real node, draft the twin** | After step 1 each real node has a clean nested slug + `_wormiss_page_key`. Keep that one; **draft** (not delete) any leftover no-menu/empty twin so it's reversible. |
| WooCommerce `cart`, `checkout`, `shop`, `my-account` | **Leave for now** | Gated on the WooCommerce decision (backlog 0.2). Don't prune until that's settled. |

For each family: keep the page whose `_wormiss_page_url` / parent matches its correct iMIS
path; **draft** the others first (reversible), confirm nothing 404s or loses a menu item,
then delete on a later pass if you want them gone for good.

## Step 4 — after pruning

- Check the primary menu (Appearance → Menus) — drafting a page removes it from menus; re-add
  if a real section was pointing at a twin you drafted.
- Spot-check internal links to the old flat slugs (`/join-now-2/` etc.); 2.1's nesting
  changes those URLs, so a redirect may be wanted at cutover (backlog 4.1 covers the full
  redirect map).
- Re-run the step 2 audit — the candidate list should now be just the deliberate non-iMIS
  pages (home, WooCommerce if kept).

**Done when:** one page per real section, `sample-page` and `SYS-iframe-test` gone, and the
only no-key pages left are ones you deliberately keep.

## Related

- **2.3** prunes test/legacy *events* (`advanced-certificate-of-awesomeness27`,
  `tutorial-sandpit-enrolment`, `cscm-legacy-26`, the `certificate-of-dermoscopy-2…6`
  duplicates) — same draft-first caution, different post type.
