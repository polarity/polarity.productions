# Dev Notes

## Shortlinks after Uberspace split accounts — 2026-06-05
- Context: Dispenser moved to `poliprod` on `adhara.uberspace.de`; the blog and shortlink DB moved to `polarity` on `vega.uberspace.de`.
- Symptom: Existing Dispenser shortener config still used direct PDO credentials for the old blog DB host `k3no.your-database.de`.
- Root cause: Uberspace MySQL is local to each account, so `poliprod` cannot use `localhost` to write into the `polarity` account's blog DB.
- Fix: Add API mode to Dispenser shortener helpers and call `https://polarity.me/shortlink-api.php` with a shared bearer token.
- Files/paths: `dispenser/lib/src/db.php`, `dispenser/config.sample.php`, `docs/SHORTLINK-INTEGRATION.md`.
- Validation: Admin shortlink helpers still expose the same PHP functions; API mode preserves local `links.shortlink_id`, `short_code`, and `short_url` storage.
- Notes: Keep DB mode only for local/same-server development. Production should use API mode.
