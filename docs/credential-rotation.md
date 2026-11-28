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

---

## Notes

- **When to rotate:** on any suspicion a value was exposed (pasted into a chat/ticket, caught
  in a log, shared with a contractor), and routinely as hygiene. The salts and the DB
  password are independent — rotate either on its own.
- **Order when doing both:** do the DB password first (silent), then the salts last (the
  salts step signs everyone out, so it's a natural end point).
- **Scan before going public.** Before the cutover flips the site out from behind SSO, check
  that no credential has leaked into a committed file or a CI log.
