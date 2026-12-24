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
- 2026-12-12 workaround verified for Quiet Relay. The private export had 111 lines. A separate headerless file with 100 distinct first-column codes matching `^[A-Za-z0-9]{4}-[A-Za-z0-9]{4}$` produced 100 inserted, zero skipped, 100 available and zero claimed. No code was claimed for testing. The importer itself was unchanged. See `D:/Output/Releases/README.md` under “Export and import checks”.

## OAuth return after a schema bootstrap — 2026-11-09

- The Patreon callback failed with `Unknown column 'updated_at' in 'SET'` on a database created from the repository schema.
- `update_user_tier()` writes `users.updated_at`. Add the column to `dispenser/lib/db/schema.sql` and migrate older tables in `dispenser/lib/src/db.php`.
- Keep the Google membership fallback silent in `dispenser/lib/src/auth_google.php` so a missing optional owner token cannot send HTML before the callback redirect.
- Verified both redirects to gated video detail pages on local MariaDB with mocked OAuth providers, including a Google login with no owner token.

## Missing preview image on a newly created gated video — 2026-12-04

- Context: Late Dub project entry 370, with independent video and download access.
- Symptom: No thumbnail before login; the video was also incorrectly assigned the download's Premium tier.
- Cause: The entry had no uploaded `image_path` or `image_thumb_path`. `link_thumbnail_url()` deliberately suppresses YouTube's fallback image for viewers below `video_required_tier`, because the URL reveals the gated video ID. The video tier had been copied from the download tier during manual creation.
- Fix: Update only `video_required_tier` to `Basic Support` and the three image metadata fields. Store the original YouTube thumbnail locally under a random filename, plus a 480x270 JPEG preview; keep `required_tier = Premium`, existing URLs, shortlink and description unchanged.
- Paths: `dispenser/lib/src/link_render.php`; production `links` row 370 and `uploads/link-images/`; private before/after evidence under `local-inventory/2026-12-04-late-dub/`.
- Validation: Independent production readback and production renderer checks confirmed guest/Free: neither access; Basic Support/Polarity Squad: video only; Premium/Gold: both. Public image requests returned HTTP 200 JPEGs; the public detail HTML includes the local image and hides the video ID/download target. Internal-browser screenshot confirmed the thumbnail is visible before login. Existing `php scripts/verify-video-access.php` passed. No application source changes or deployment were required.
