# To-do

## High priority: Validate Bandcamp code imports

The current CSV importer treats every non-empty value in the first column as a
download code. Bandcamp exports contain metadata and a `code` header before the
actual codes, so those rows can be imported and handed out to users.

- Accept only values matching the Bandcamp code shape `xxxx-xxxx`.
- Count and report rejected rows separately instead of silently importing them.
- Add a regression test or fixture containing the current Bandcamp export header
  followed by valid codes.
- Consider recording an import timestamp or batch ID so an import can be audited
  and rolled back reliably.

Production incident on 2026-08-27: the `Soft Orbit` import contained 100 valid
codes plus nine Bandcamp metadata/header rows. The nine invalid rows were removed
before any code for that release was claimed.

The same issue recurred on 2026-10-30 for `Edge of the Universe`: 100 valid codes
plus nine metadata/header rows were imported. The invalid rows were again removed
before any code for the release was claimed.
