# Running scheduled jobs (WP-Cron) on the YunoHost deployment

**Applies to:** the SCCA WordPress site on YunoHost (`website.scca.nohost.me`), especially
while it is **behind the YunoHost SSO login**. This is Phase 3 backlog item **0.1**.

## The problem

WordPress's default cron is *web* cron: each front-end request may fire a loopback HTTP
request to `/wp-cron.php` to run due jobs. When the site is placed behind the YunoHost SSO
portal (SSOwat), that loopback request is intercepted and redirected to the login page, so
`wp-cron.php` never runs. The wormiss scheduled jobs then **silently stop**:

- the **nightly doctor sync** (`wormiss_doctor_sync_daily`)
- the **background geocoding** continuation (`wormiss_doctor_sync_geocode`)
- the resumable **event / news / page / blog imports** (their `*_more` hooks)
- the audit-log cleanup

(The Doctors settings screen now shows an **"overdue"** warning when this happens, so a
stalled cron is visible rather than silent — wormiss 0.78.0.)

## The fix — run cron from a system crontab with WP-CLI

Do this on the YunoHost server (SSH). Replace `<app>` with the WordPress app's install
directory and `<app-user>` with its system user (find both in the YunoHost admin → the
WordPress app, or under `/var/www/`).

**1. Turn off WordPress web cron.** In the site's `wp-config.php`, above the
`/* That's all, stop editing! */` line:

```php
define( 'DISABLE_WP_CRON', true );
```

**2. Add a real system cron that runs due jobs every few minutes**, as the app user. For
example create `/etc/cron.d/wormiss-wpcron`:

```
*/5 * * * * <app-user> cd /var/www/<app> && wp cron event run --due-now --quiet >/dev/null 2>&1
```

If `wp` (WP-CLI) is not on the path, use the full binary and `--path`, e.g.
`/usr/local/bin/wp cron event run --due-now --path=/var/www/<app> --quiet`. Running as the
app user (not root) keeps file ownership/permissions correct.

**3. Verify.**

```bash
sudo -u <app-user> wp cron event list --path=/var/www/<app>
```

You should see `wormiss_doctor_sync_daily` (and `_geocode`, the import `*_more` hooks, the
log cleanup) with sensible next-run times. After the cron has run once, the **"overdue"**
warning on Wormiss → Settings → Doctors clears and the wormiss audit log shows the sync.

## Notes

- **Alternative:** whitelisting `/wp-cron.php` for the SSOwat `visitors` permission would
  also let web cron run, but a WP-CLI system cron is more reliable (no loopback auth, runs
  on a fixed schedule) and is the recommended approach.
- **At cutover**, when the site is public again, web cron would work — but keep the WP-CLI
  system cron; it is the more dependable option either way.
- This is deployment configuration, not plugin code: it lives on the server, so it must be
  applied there (it cannot be shipped in the plugin).
