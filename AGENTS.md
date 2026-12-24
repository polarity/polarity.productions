# AGENTS.md

## Project Summary

Polarity Dispenser is a small framework-free PHP application that gives supporters access to gated downloads and Bandcamp redemption codes. It supports two login paths:

- Patreon OAuth for membership-based access
- Google/YouTube OAuth for channel members, with CSV import or API-based tier lookup

The app is self-contained under `dispenser/`, with application logic in `dispenser/lib/`.

## Stack

- PHP with plain include-based composition
- MySQL via PDO
- No Composer
- No frontend framework
- Styling via shared CSS variables in `dispenser/assets/styles.css`

## Repository Map

- `dispenser/index.php`
  Main downloads page. Reads all links and applies hardcoded tier hierarchy checks before showing access buttons.
- `dispenser/bandcamp-codes.php`
  Claim flow for Bandcamp redemption codes per release.
- `dispenser/login.php`
  Login chooser for Patreon and YouTube.
- `dispenser/callback.php`
  Patreon OAuth callback. Exchanges code, fetches profile, updates tier, writes session.
- `dispenser/callback_google.php`
  Google OAuth callback. Resolves YouTube channel, derives membership tier, writes session.
- `dispenser/admin/index.php`
  Basic-auth protected admin area for releases, code CSV import, link CRUD, YouTube member CSV import, and GitHub preset import.
- `dispenser/assets/styles.css`
  Shared frontend tokens and base styling for the public UI.
- `dispenser/lib/src/auth.php`
  Session handling plus Patreon OAuth helpers.
- `dispenser/lib/src/auth_google.php`
  Google OAuth helpers and YouTube membership checks.
- `dispenser/lib/src/db.php`
  PDO bootstrap, schema application, migrations, and all DB access helpers.
- `dispenser/lib/db/schema.sql`
  Canonical schema for users, releases, codes, sessions, YouTube members, and links.
- `dispenser/config.sample.php`
  Sample configuration template. Real local config lives in `dispenser/config.php`.
- `youtube-members.csv`
  Example or working CSV export used for YouTube member imports.

## Runtime Flow

### Public Pages

- `index.php` and `bandcamp-codes.php` both call `ensure_schema()` on load.
- Anonymous users can browse the shell of the site, but claiming codes requires login.
- Tier gating is currently implemented directly in page code through string-to-rank arrays, not a shared central policy object.

### Patreon Login

1. `login.php` builds the Patreon authorize URL.
2. `callback.php` validates OAuth state and exchanges the code.
3. `extract_profile_from_identity()` resolves the membership tier for the configured Patreon campaign.
4. `find_or_create_user()` and `update_user_tier()` persist the user.
5. The user session is stored in PHP session state.

### Google / YouTube Login

1. `login.php` builds the Google authorize URL.
2. `callback_google.php` exchanges the code and fetches the user's YouTube channel.
3. Membership tier is resolved from `youtube_members` first, then optionally from the YouTube API using the owner refresh token.
4. The resolved user is persisted in `users` with `auth_provider = 'youtube'`.

### Admin Area

`dispenser/admin/index.php` handles several unrelated workflows in one file:

- create releases
- import Bandcamp codes from CSV
- import YouTube members from CSV
- create, edit, and delete gated links
- fetch files from a GitHub repo and import them as preset links

Keep that file stable when making targeted fixes. It is long, but it currently acts as the operational console for the project.

### Dispenser catalog entries

- Before saving any new entry, including imports, set **Content Date** (new_link_date) to the actual publication date in YYYY-MM-DD format and **Tags** (new_link_tags) to relevant, comma-separated keywords. Reuse existing tags where possible. If the date is unclear, confirm it with Robert.
- Follow Robert’s Spectrata example (#387). The Plugin entry uses 2026-12-24 and the single tag compressor. Choose the date and tags for each item individually.
- Reopen the saved entry in the admin editor and verify both fields before reporting completion. Preserve existing dates and tags when editing unless asked to change them.

## Build and local setup

Follow [README.md](README.md) for the unified website. The root index.html is historical.
Never publish the repository root, private configuration, backups or inventory.

## Operational Notes

- The database is created automatically if it does not exist yet.
- `ensure_schema()` applies `dispenser/lib/db/schema.sql` and a few inline migrations on request startup.
- Admin auth is HTTP Basic Auth using credentials from `dispenser/config.php`.
- GitHub import in the admin panel uses public GitHub API endpoints and expects reachable network access.

## Editing Guidance

- Preserve the existing visual language unless the user explicitly wants a redesign.
- Keep the dark background, green accent palette, compact panel styling, and current information density.
- Reuse CSS tokens from `dispenser/assets/styles.css` instead of introducing unrelated new colors.
- Avoid suggesting Composer, frameworks, or major architectural rewrites for small changes.
- When changing access logic, inspect both `dispenser/index.php` and `dispenser/bandcamp-codes.php` because tier comparisons are duplicated.
- When changing persistence, update `dispenser/lib/db/schema.sql` first and then keep `ensure_schema()` migrations coherent with it.
- Treat `dispenser/config.php` as local environment state, not application source.

## Known Sharp Edges

- Tier names are string-based and duplicated across files.
- The admin panel is monolithic, so changes there can easily affect multiple workflows.
- OAuth behavior depends heavily on correct redirect URIs and provider-side configuration.
- YouTube membership can operate in CSV-only mode if the owner refresh token is absent.
