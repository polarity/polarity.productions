# Dev Notes

## Shortlinks after Uberspace split accounts — 2026-06-05
- Context: Dispenser moved to `poliprod` on `adhara.uberspace.de`; the blog and shortlink DB moved to `polarity` on `vega.uberspace.de`.
- Symptom: Existing Dispenser shortener config still used direct PDO credentials for the old blog DB host `k3no.your-database.de`.
- Root cause: Uberspace MySQL is local to each account, so `poliprod` cannot use `localhost` to write into the `polarity` account's blog DB.
- Fix: Add API mode to Dispenser shortener helpers and call `https://polarity.me/shortlink-api.php` with a shared bearer token.
- Files/paths: `dispenser/lib/src/db.php`, `dispenser/config.sample.php`, `docs/SHORTLINK-INTEGRATION.md`.
- Validation: Admin shortlink helpers still expose the same PHP functions; API mode preserves local `links.shortlink_id`, `short_code`, and `short_url` storage.
- Notes: Keep DB mode only for local/same-server development. Production should use API mode.

## Bandcamp metadata rows imported as redemption codes — 2026-10-30
- Context: Production CSV imports for `Soft Orbit` on 2026-08-27 and `Edge of the Universe` on 2026-10-30.
- Symptom: Each Bandcamp export contained 100 real codes, but the admin reported 109 imported rows.
- Root cause: `import_codes_from_csv()` accepts every non-empty first-column value, including eight Bandcamp metadata lines and the `code` header.
- Fix: Transactionally delete only the nine unclaimed metadata/header rows after verifying their IDs, contents, release, status and empty claim fields. The second cleanup removed production code rows `1229` through `1237`.
- Files/paths: `dispenser/lib/src/db.php`, `docs/TODO.md`; production MySQL table `codes`.
- Validation: `Edge of the Universe` contains exactly 100 rows, all match the `xxxx-xxxx` shape, all are available, and the next selectable row is valid.
- Notes: The importer is still unsafe. Implement the validation, rejected-row reporting and regression fixture recorded in `docs/TODO.md` before the next raw Bandcamp CSV import.

## OAuth return after a schema bootstrap — 2026-11-09

- The Patreon callback failed with `Unknown column 'updated_at' in 'SET'` on a database created from the repository schema.
- `update_user_tier()` writes `users.updated_at`. Add the column to `dispenser/lib/db/schema.sql` and migrate older tables in `dispenser/lib/src/db.php`.
- Keep the Google membership fallback silent in `dispenser/lib/src/auth_google.php` so a missing optional owner token cannot send HTML before the callback redirect.
- Verified both redirects to gated video detail pages on local MariaDB with mocked OAuth providers, including a Google login with no owner token.
