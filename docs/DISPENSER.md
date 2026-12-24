
# Polarity Dispenser

Small vanilla PHP app for gated downloads, Bandcamp code claiming, and supporter access management for Patreon and YouTube members.

## What It Does

- lets supporters log in with Patreon or YouTube
- shows gated links, downloads, presets, projects, and videos by tier
- lets eligible users claim Bandcamp redemption codes per release
- includes an admin panel for releases, code imports, link management, YouTube member CSV imports, and GitHub preset imports

## Project Layout

```text
polarity.productions/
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

## Notes

### Local legacy download inventory

The read-only inventory tools snapshot production link metadata over SSH, list public S3 objects, and scan local Bitwig project/archive paths. They do not load application schema helpers, update database rows, upload files, or modify projects.

```powershell
node scripts/inventory-downloads.js
node scripts/match-download-inventory.js
```

This assessment writes to `local-inventory/2026-10-29/` (ignored by Git), including `REPORT.md`, source snapshots, and `matches.json`. It uses the existing local `sftp-config.json` and the remote app configuration without exporting credentials. The matcher contains explicit review rules for the 15 legacy links found in this snapshot; these are candidate mappings, not automatic replacement instructions. Local scanning covers `D:\Projects-Bitwig-Studio`, with presets and sample dependencies excluded. Use `node scripts/inventory-downloads.js --s3-only` to refresh only the public S3 snapshot.

For the deeper content audit, run `python scripts/verify-download-inventory.py`. It downloads the seven strong S3 candidates, checks full ZIP CRCs and current media references, and checks local Quick Drop/Voltage resources. It writes `CONTENT-VERIFICATION.md` and `content-verification.json` in the same ignored folder. The audit reuses the existing private Bitwig MCP parser checkout at `F:/GitHub/3rdParty-Bitwig/bitwig-mcp/src` (override with `BITWIG_MCP_SOURCE`); it does not access the production database or change original projects. Plugin operation and playback require a separate check in Bitwig.

Run `python scripts/package-local-downloads.py` to package the verified Quick Drop and Voltage projects into `local-inventory/2026-10-29/upload-ready/`. It preserves relative media paths and embedded plugin states, verifies every ZIP member against SHA-256 hashes, and refuses changed source files or existing output archives. The ZIPs include an English requirements note; plugin binaries and unrelated backups are excluded.

The read-only follow-up for the six remaining entries lives under `local-inventory/2026-10-29/remaining-review/REPORT.md`. Its source tool is `scripts/investigate-remaining-downloads.py`, with separate `--variants`, `--search-projects`, `--audio`, `--missing-projects`, and `--report` modes. It retains captured post evidence, full variant audits, waveform comparisons, and former project paths from Bitwig preferences. Audio comparisons require NumPy and ffmpeg/ffprobe. It has no online write mode.

For the broader tempo/channel search, use `scripts/find-fast-bitwig-projects.py`, followed by `--compare-renders`, `--inspect`, and `--report`. It scans the local project root afresh, reads actual stored tempos, counts metadata channels (including groups/returns/master), and produces linked candidate tables under `local-inventory/2026-10-29/fast-project-search/`. Missing/partial metadata is recorded, and waveform comparisons are ranking evidence rather than proof of project identity. Original projects and online data remain untouched.

The authorized variant repair is implemented separately in `scripts/repair-remaining-variants.js` with its in-memory remote PHP helper. Default execution verifies the seven download targets and saves a production backup; `--apply` updates entries 22–25 and adds two Dawless stages plus Step Sequencer v1. Variant entries inherit their parent's tier, metadata, and tags; descriptions link to gated detail pages. The existing Auto-Level shortlink is synchronized. Results and independent production readbacks are saved under the ignored `repairs/` folder. The script refuses duplicate variants and unexpected source changes; rerunning an already applied repair requires reviewing the live state first.

### Application operations

- The app auto-creates the configured database and applies `dispenser/lib/db/schema.sql` on startup.
- The admin panel lives at `/dispenser/admin/` and is protected with HTTP Basic Auth from `dispenser/config.php`.
- Production shortlinks are created through the blog API, not by connecting directly to the blog database. See [docs/SHORTLINK-INTEGRATION.md](SHORTLINK-INTEGRATION.md).
- The current UI styling already has an established dark green visual direction; future UI changes should preserve that rather than redesign it.
