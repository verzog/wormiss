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
# Quote 'NOT EXISTS' as one argument, or the shell splits it and the filter breaks.
sudo -u wordpress wp post list --post_type=page --post_status=publish \
  --meta_key=_wormiss_page_key --meta_compare='NOT EXISTS' \
  --fields=ID,post_title,post_name --path=/var/www/wordpress
```

**Without WP-CLI:** wp-admin → **Pages**. Sort by Title; the duplicate families and
`sample-page` are visible. Open each twin and check its **iMIS page** editor box
(`_wormiss_page_url`) and place in the tree — keep the node whose URL/parent matches its
correct iMIS path. **An empty body is not proof of redundancy:** a menu-folder page or an
iParts-only page (a sign-in form, a map, a cart) is imported empty *on purpose*, for an
editor to fill, so judge by the iMIS source and the node's role, never by emptiness alone.
(The importer already refuses to import over the site's own system pages — WooCommerce cart/
checkout/shop/account, the front/posts/privacy pages — so those are never iMIS twins.)

## Step 3 — the prune list

| Page / family | Action | Why |
|---|---|---|
| `sample-page` | **Delete** | WordPress default; no `_wormiss_page_key`, so the import never recreates it. |
| `SYS-iframe-test` (under About Us) | **Draft + detach** (not delete) | A RiSE test node — but it *has* a `_wormiss_page_key`, so a permanent delete comes back (see below). Draft it and tick "Stop updating from iMIS", or drop it from the source IQA. |
| `join-now`, `membership`, `education`, `accreditation`, `locate-a-doctor`, `my-account`, `cpd-requirements`, `cpd-participation-compliance`, `australia`, `new-zealand` and their `-2`/`-3`/`-nm` twins | **Keep the real node, draft the twin** | After step 1 each real node has a clean nested slug + `_wormiss_page_key`. Keep that one; **draft** the leftover twin (reversible, and it survives re-imports as a draft). |
| WooCommerce `cart`, `checkout`, `shop`, `my-account` | **Leave for now** | Gated on the WooCommerce decision (backlog 0.2). Don't prune until that's settled. |

**Draft imported pages; don't delete them.** The importer is keyed on the iMIS HierarchyKey
and recognises a suppressed node *only through an existing keyed post*: a drafted page is left
as a draft on re-import, and a detached one ("Stop updating from iMIS") is skipped entirely.
But **permanently deleting** a page whose iMIS node is still in the source query makes the
next import recreate it — *published*, if `page_import_publish` is on. So, for any page that
has a `_wormiss_page_key`, draft it (optionally detach), or remove its node from the source
IQA first; keep permanent deletion for the no-key pages only (e.g. `sample-page`). For each
family: keep the page whose `_wormiss_page_url` / parent matches its correct iMIS path, draft
the others, and confirm nothing 404s or loses a menu item.

## Step 4 — after pruning

- **Rebuild the navigation** if the managed menu is on (`page_import_menu`). Drafting a page
  does **not** update the menu on its own — the import builds it publish-only but only *during
  a run*, with no page-status hook. So after drafting, **re-run the page import** (it rebuilds
  the menu, dropping the drafted pages) — or edit the menu directly:
  - **Block theme** (e.g. sccadian): the menu is a `wp_navigation` post (wormiss's own),
    edited in **Site Editor → Navigation** — **not** Appearance → Menus, which doesn't touch it.
  - **Classic theme:** Appearance → Menus; re-add a real section if it was pointing at a twin.
- Spot-check internal links to the old flat slugs (`/join-now-2/` etc.); 2.1's nesting
  changes those URLs, so a redirect may be wanted at cutover (backlog 4.1 covers the full
  redirect map).
- Re-run the step 2 audit — the candidate list should now be just the deliberate non-iMIS
  pages (home, WooCommerce if kept).

**Done when:** one page per real section, `sample-page` deleted, `SYS-iframe-test` drafted/
detached (or dropped from the source), the managed menu rebuilt, and the only no-key pages
left are ones you deliberately keep.

## Related

- **2.3** prunes test/legacy *events* (`advanced-certificate-of-awesomeness27`,
  `tutorial-sandpit-enrolment`, `cscm-legacy-26`, the `certificate-of-dermoscopy-2…6`
  duplicates) — same draft-first caution, different post type.
