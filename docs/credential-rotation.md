# Rotating WordPress credentials on the YunoHost deployment

**Applies to:** the SCCA WordPress site on YunoHost (`website.scca.nohost.me`). Server-side
operations, done on the box via Webmin (**File Manager**, **Command Shell**) or an SSH
session — this is deployment configuration, not plugin code, so it lives on the server.

> **No secrets in this file.** Where a step needs a secret value, generate it on the server
> and paste it only into the target (SQL prompt, `wp-config.php`, YunoHost setting) — never
> into a chat, a commit, a log, or this document. If a candidate value is ever echoed into a
> transcript or log, treat it as burned and generate a fresh one.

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

**Generate the new password** on the server and keep it to hand (don't paste it into chat).
Use a value with letters/numbers only — it avoids quote/backslash traps in both the PHP
string and the SQL:

```bash
openssl rand -hex 16
```

**Step 1 — change it in MariaDB** (YunoHost's MariaDB root logs in over the socket, no
password needed):

```bash
sudo mysql
```
```sql
ALTER USER 'wordpress'@'localhost' IDENTIFIED BY 'PASTE_NEW_PASSWORD';
FLUSH PRIVILEGES;
EXIT;
```
(Older MariaDB that rejects `ALTER USER`:
`SET PASSWORD FOR 'wordpress'@'localhost' = PASSWORD('PASTE_NEW_PASSWORD');`.)

> From here until step 2 the site shows a DB-connection error — expected; do step 2 straight
> away to close the window.

**Step 2 — update `wp-config.php`.** Webmin → **File Manager** → edit the line:

```php
define( 'DB_PASSWORD', 'PASTE_NEW_PASSWORD' );
```
Save, then reload the site — it should connect again.

**Step 3 — keep YunoHost's setting in sync.** Find the key that holds the DB password (it's
usually `db_pwd`, but check rather than guess):

```bash
sudo cat /etc/yunohost/apps/wordpress/settings.yml
```
Set that same key to the new value:

```bash
sudo yunohost app setting wordpress db_pwd -v 'PASTE_NEW_PASSWORD'
```

**Step 4 — verify.** The front end and `/wp-admin` load with no DB error. (Unlike the salts,
this change does **not** log anyone out.)

**Rollback:** set MariaDB's password back to the old one, or restore `wp-config.php.bak`.

---

## Notes

- **When to rotate:** on any suspicion a value was exposed (pasted into a chat/ticket, caught
  in a log, shared with a contractor), and routinely as hygiene. The salts and the DB
  password are independent — rotate either on its own.
- **Order when doing both:** do the DB password first (silent), then the salts last (the
  salts step signs everyone out, so it's a natural end point).
- **Scan before going public.** Before the cutover flips the site out from behind SSO, check
  that no credential has leaked into a committed file or a CI log.
