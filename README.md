
# Polarity Dispenser

Small vanilla PHP app for gated downloads, Bandcamp code claiming, and supporter access management for Patreon and YouTube members.

## What It Does

- lets supporters log in with Patreon or YouTube
- shows gated links, downloads, presets, projects, and videos by tier
- lets eligible users claim Bandcamp redemption codes per release
- includes an admin panel for releases, code imports, link management, YouTube member CSV imports, and GitHub preset imports

## Project Layout

```text
app.dispenser/
|- dispenser/
|  |- index.php
|  |- bandcamp-codes.php
|  |- login.php
|  |- callback.php
|  |- callback_google.php
|  |- admin/index.php
|  |- assets/styles.css
|  |- config.sample.php
|  `- lib/
|  |  |- db/schema.sql
|  |  `- src/
|  |     |- auth.php
|  |     |- auth_google.php
|  |     `- db.php
`- AGENTS.md
```

## Requirements

- PHP with `pdo_mysql`, `curl`, and `openssl`
- MySQL or MariaDB
- OAuth apps for Patreon and Google if you want both login paths enabled

## Local Setup

1. Copy `dispenser/config.sample.php` to `dispenser/config.php`.
2. Fill in:
   - database credentials
   - `app_secret`
   - Patreon client ID, secret, redirect URI, and campaign settings
   - Google client ID, secret, redirect URI, channel ID, and optional owner refresh token
   - admin username and password
3. Make sure the configured redirect URIs match the local port you use.

## Run

```powershell
php -S localhost:8000 -t dispenser
```

Open [http://localhost:8000/index.php](http://localhost:8000/index.php).

## Deploy over SFTP

A small Node deploy script is included so you can push updates without overwriting your live config or uploaded files.

1. Run npm install once in the repo root.
2. Copy [sftp-config.sample.json](sftp-config.sample.json) to a local [sftp-config.json](sftp-config.json) file.
3. Fill in your SFTP host, username, SSH private key path, and remote app path.
4. Preview changes with npm run deploy:sftp:dry-run.
5. Deploy with ```npm run deploy:sftp.```

For the `polarity.productions` Uberspace account, the remote path is `/var/www/virtual/poliprod/html/dispenser`. The script uploads only the contents of [dispenser/](dispenser/), so repo tooling is not uploaded. It also excludes your live config files plus anything under [dispenser/uploads/](dispenser/uploads/).

## Notes

- The app auto-creates the configured database and applies `dispenser/lib/db/schema.sql` on startup.
- `dispenser/diag.php` can help verify PHP extensions, HTTPS access, and basic config state.
- The admin panel lives at `/admin/` and is protected with HTTP Basic Auth from `dispenser/config.php`.
- Production shortlinks are created through the blog API, not by connecting directly to the blog database. See [docs/SHORTLINK-INTEGRATION.md](docs/SHORTLINK-INTEGRATION.md).
- The current UI styling already has an established dark green visual direction; future UI changes should preserve that rather than redesign it.
