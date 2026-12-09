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

## The fix — run cron from a system crontab

Do this on the YunoHost server. Both steps are needed. (This WordPress app lives at
`/var/www/wordpress`, runs on PHP 8.5, and its system user is `wordpress`; adjust the paths
if yours differ.)

**1. Turn off WordPress web cron.** In `/var/www/wordpress/wp-config.php`, in the custom
block that already reads *"Add any custom values between this line and the stop editing
line"* (i.e. above `/* That's all, stop editing! Happy publishing. */`):

```php
define( 'DISABLE_WP_CRON', true );
```

Directly invoking cron (step 2) still runs even with this set — it only stops WordPress
trying (and, behind SSO, failing) to spawn web cron on every page load.

**2. Add a real system cron that runs due jobs every few minutes**, as the `wordpress`
user. Two equivalent options — pick one:

- **Run `wp-cron.php` directly with PHP (what SCCA uses).** Executing the file from the
  CLI is a plain PHP process, so it bypasses the SSO/HTTP gate:

  ```
  */5 * * * * cd /var/www/wordpress && /usr/bin/php8.5 wp-cron.php >/dev/null 2>&1
  ```

- **Or WP-CLI**, if it is installed:

  ```
  */5 * * * * cd /var/www/wordpress && wp cron event run --due-now --quiet >/dev/null 2>&1
  ```

Run it as the `wordpress` user (not root) so file ownership/permissions stay correct, and
keep **one** entry — two copies are redundant (wp-cron's internal lock prevents concurrent
runs, so a duplicate is harmless but pointless).

**3. Verify.** With WP-CLI: `sudo -u wordpress wp cron event list --path=/var/www/wordpress`
should list `wormiss_doctor_sync_daily` (and `_geocode`, the import `*_more` hooks, the log
cleanup) with sensible next-run times. Without WP-CLI, just watch the plugin: once the cron
has run while the site is behind SSO, the **"overdue"** warning on Wormiss → Settings →
Doctors clears and the wormiss audit log shows the sync.

## Troubleshooting: "missing the MySQL extension" when cron runs on the CLI

If `wp-cron.php` (or WP-CLI) run from the command line prints *"Your PHP installation
appears to be missing the MySQL extension which is required by WordPress"*, or a startup
warning *"Unable to load dynamic library 'mysqli.so' … undefined symbol:
mysqlnd_global_stats"*, the command-line PHP is missing the MySQL driver even though the
website itself works. On Debian/YunoHost, PHP extensions are enabled per SAPI, so `mysqli`
can be on for FPM (the web) yet off for the CLI — and the system cron in step 2 runs on the
CLI.

Enable it for the CLI, as root, using the site's PHP version (SCCA runs 8.5):

```
phpenmod -v 8.5 -s cli mysqlnd mysqli
php8.5 -m | grep mysqli   # should print: mysqli
```

Enable **both** `mysqlnd` and `mysqli`: `mysqlnd` must load first (it is `; priority=10`
against mysqli's `20`), and the "undefined symbol: mysqlnd_global_stats" error is exactly
`mysqli` loading before it. Like the rest of this runbook, this is server configuration, not
plugin code, so it is applied on the server and is not shipped in the plugin.

## Notes

- **Alternative:** whitelisting `/wp-cron.php` for the SSOwat `visitors` permission would
  also let web cron run, but a system cron (either option in step 2) is more reliable — no
  loopback auth, runs on a fixed schedule — and is the recommended approach.
- **At cutover**, when the site is public again, web cron would work — but keep the system
  cron; it is the more dependable option either way.
- This is deployment configuration, not plugin code: it lives on the server, so it must be
  applied there (it cannot be shipped in the plugin).
