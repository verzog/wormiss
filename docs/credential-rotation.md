# Rotating WordPress credentials on the YunoHost deployment

**Applies to:** the SCCA WordPress site on YunoHost (`website.scca.nohost.me`). Server-side
operations, done on the box via Webmin (**File Manager**, **Command Shell**) or an SSH
session — this is deployment configuration, not plugin code, so it lives on the server.

> **No secrets in this file — or in logs/history.** Where a step needs a secret value,
> generate it on the server and let it reach the target (MariaDB, `wp-config.php`, the
> YunoHost setting) only through a shell variable, never a literal typed on a command line
> (which bash and the MariaDB client persist to their history) and never into a chat, a
> commit, a log, or this document. If a candidate value is ever echoed into a transcript,
> log or history, treat it as burned and generate a fresh one.

This WordPress app lives at `/var/www/wordpress`, runs on PHP 8.5, and its system user is
`wordpress`; adjust the paths/versions if yours differ. Take a copy of `wp-config.php` first
(`cp wp-config.php wp-config.php.bak`) so you can roll back either change.

---

## 1. Rotate the security salts/keys

The eight keys/salts (`AUTH_KEY` … `NONCE_SALT`) sign auth cookies and nonces. Rotating them
invalidates every existing cookie, so **all logged-in users (including you) are signed out** —
a feature, not a bug, when you want to force re-authentication. No data is lost.

**Method A — WP-CLI (preferred, if installed).** One command rolls all eight in place:

```bash
sudo -u wordpress wp config shuffle-salts --path=/var/www/wordpress
```

**Method B — by hand.** Fetch a fresh set from the WordPress API and paste them in:

1. In a browser (or with `curl`) open `https://api.wordpress.org/secret-key/1.1/salt/`.
   It returns eight ready-made `define( … );` lines.
2. Webmin → **File Manager** → edit `/var/www/wordpress/wp-config.php`.
3. Replace the existing eight `define()` lines (`AUTH_KEY` through `NONCE_SALT`) with the
   eight new ones. Replace the whole block; don't mix old and new.
4. Save. You'll be logged out — sign back in to confirm.

---

## 2. Rotate the database password

The DB password lives in **three** places that must hold the *same* value, or WordPress
can't reach its database ("Error establishing a database connection"):

1. **MariaDB** — the `wordpress` DB user's actual password.
2. **`wp-config.php`** — `DB_PASSWORD`.
3. **YunoHost's stored app setting** — so future upgrades/backups/restores stay consistent.

From `wp-config.php` the database and user are both `wordpress`, host `localhost`.

**Generate the new password into a shell variable**, so the literal value is never typed on
a command line. Bash records commands *as typed*, so a later `"$NEWPASS"` is stored verbatim
(just the name) — the secret itself never reaches `~/.bash_history`. Letters/numbers only
also avoids quote/backslash traps in both the PHP string and the SQL:

```bash
NEWPASS=$(openssl rand -hex 16)
```

Need to read it off the screen to paste into `wp-config.php` by hand? Print it without
writing the value to history:

```bash
printf '%s\n' "$NEWPASS"
```

**Step 1 — change it in MariaDB** (YunoHost's MariaDB root logs in over the socket, no
password needed). Feed the SQL on **stdin** via a heredoc: the shell expands `$NEWPASS` into
what MariaDB receives, but history keeps only the literal `$NEWPASS`, and the value never
appears in the process arguments (`ps`) or in `~/.mysql_history`:

```bash
sudo mysql <<SQL
ALTER USER 'wordpress'@'localhost' IDENTIFIED BY '$NEWPASS';
FLUSH PRIVILEGES;
SQL
```
(Older MariaDB that rejects `ALTER USER`: swap the first line for
`SET PASSWORD FOR 'wordpress'@'localhost' = PASSWORD('$NEWPASS');`.)

> From here until step 2 the site shows a DB-connection error — expected; do step 2 straight
> away to close the window.

**Step 2 — update `wp-config.php`.** With WP-CLI (reads the variable, so it stays out of
history):

```bash
sudo -u wordpress wp config set DB_PASSWORD "$NEWPASS" --path=/var/www/wordpress
```

Or by hand: Webmin → **File Manager** → edit the line to the value from the `printf` above:

```php
define( 'DB_PASSWORD', 'the-new-password' );
```
Reload the site — it should connect again.

**Step 3 — keep YunoHost's setting in sync.** Find the key that holds the DB password (it's
usually `db_pwd`, but check rather than guess):

```bash
sudo cat /etc/yunohost/apps/wordpress/settings.yml
```
Set that same key, referencing the variable (not the literal, so it stays out of history):

```bash
sudo yunohost app setting wordpress db_pwd -v "$NEWPASS"
```

**Step 4 — verify, then clear the variable.** The front end and `/wp-admin` load with no DB
error (unlike the salts, this change does **not** log anyone out). Then drop the value from
the shell:

```bash
unset NEWPASS
```

**Rollback.** All three stores must always hold the *same* value, so roll them back
**together** — reverting only one leaves MariaDB and WordPress disagreeing, which is itself a
connection outage. Put the old password back in **MariaDB** (same heredoc,
`IDENTIFIED BY 'old-password'`) **and** in **`wp-config.php`** (restore `wp-config.php.bak`,
or `wp config set DB_PASSWORD`) **and**, if you had reached step 3, revert the YunoHost
`db_pwd` setting too.

### Recovery — "Error establishing a database connection"

If the site shows **Error establishing a database connection** during or after a password
rotation, the DB password in `wp-config.php` and the one MariaDB holds have fallen out of
sync (a typo, a half-finished rotation, or a quote/backslash that broke one of the two
strings). No data is lost. Confirm it's a mismatch, not a dead server:

```bash
sudo systemctl status mariadb --no-pager
```

MariaDB **running** plus repeated `Access denied for user 'wordpress'@'localhost' (using
password: YES)` in its log is the signature of a mismatch — WordPress is sending *a*
password, just the wrong one. (`using password: NO` instead means `wp-config.php` has an
empty `DB_PASSWORD`; **can't connect** rather than access-denied means the server/socket is
down — start MariaDB, don't touch the password.)

Fix by forcing **both** stores to one fresh value, so you needn't work out which side is
wrong — do the MariaDB change and reveal the value in a single block, then paste it in:

```bash
NEWPASS=$(openssl rand -hex 16)
sudo mysql <<SQL
ALTER USER 'wordpress'@'localhost' IDENTIFIED BY '$NEWPASS';
FLUSH PRIVILEGES;
SQL
printf '%s\n' "$NEWPASS"
```

Put that printed hex into `wp-config.php` `DB_PASSWORD` (WP-CLI `wp config set`, or by hand in
Webmin — the hex, **not** `$NEWPASS`, which only the shell expands), then reload the browser:
WordPress reads `wp-config.php` on every request, so nothing needs restarting. Finish with the
step 3 YunoHost sync and `unset NEWPASS` as above.

**Confirm recovery with a request that actually reaches WordPress.** While the site is behind
the YunoHost SSO portal, SSOwat intercepts anonymous requests at nginx and `302`-redirects
them to the login page *before WordPress runs* (see `docs/staging-cron.md`) — so a `302`, or
an unauthenticated `curl`, says nothing about the database and can look "recovered" while the
password is still wrong. Verify one of these instead, each of which runs WordPress and so
needs the DB:

- load `/wp-admin` in a browser that is **already signed in to the SSO portal** and get the
  dashboard (not the DB-error page); or
- `sudo -u wordpress wp db check --path=/var/www/wordpress` (if WP-CLI is installed); or
- watch `sudo journalctl -u mariadb -f` and confirm the `Access denied … (using password:
  YES)` warnings have **stopped**.

---

## Notes

- **When to rotate:** on any suspicion a value was exposed (pasted into a chat/ticket, caught
  in a log, shared with a contractor), and routinely as hygiene. The salts and the DB
  password are independent — rotate either on its own.
- **Order when doing both:** do the DB password first (silent), then the salts last (the
  salts step signs everyone out, so it's a natural end point).
- **Scan before going public.** Before the cutover flips the site out from behind SSO, check
  that no credential has leaked into a committed file or a CI log.
