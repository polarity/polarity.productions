# Polarity Productions

The public homepage and Dispenser share one PHP catalog. The production build targets Hetzner.

| Task | Start here |
| --- | --- |
| Homepage and navigation | [Root entry](scripts/home.php), [catalog](dispenser/index.php), [header](dispenser/lib/src/catalog_header.php) |
| Login, downloads and Bandcamp codes | [Application guide](docs/DISPENSER.md), [admin](dispenser/admin/index.php) |
| Shortlinks and troubleshooting | [Shortlinks](docs/SHORTLINK-INTEGRATION.md), [development notes](docs/DEV-NOTES.md) |
| Build | [Hetzner assembly](scripts/assemble-hetzner.js) |
| Historical hosting | [Uberspace migration](docs/UBERSPACE-MIGRATION.md) |

## Build and check

Run `npm ci` and `npm test` with Node.js and PHP 8. Run `npm run assemble` to create
`.buildt/hetzner/www/` from this checkout. Move any existing build aside first.
The optional `npm run assemble:all` also needs the sibling plugin and browser tool repositories.

The build installs scripts/home.php as index.php and creates dispenser/home.enabled
to forward the old catalog entry to the homepage. Keep /dispenser/ for detail pages,
assets, callbacks and admin. Existing catalog records use dispenser/assets/legacy/.

For a local test, copy dispenser/config.sample.php to the built dispenser/config.php
and configure a disposable local database and local OAuth URLs. PHP applies schema
changes at startup. Run `php -S 127.0.0.1:8000 -t .buildt/hetzner/www` in a visible
terminal. Apache rewrite rules require separate testing.

## Deployment boundaries

Only publish built files. Preserve server-side dispenser/config.php, private configuration
above the web root, uploads and all other subsites. Never mirror-delete the destination.
The repository root contains private local state. Migration backups live under
`.buildt/migration-hetzner/` outside Git. Verify original.tar and snapshot.sql against
backup.sha256 before recovery. Migration reports describe paths at cutover time.

The old index.html, legacy:* commands and Uberspace scripts are historical.
Do not use them to deploy the current site or repeat the one-time homepage import.
