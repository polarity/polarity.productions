#!/usr/bin/env node
// Reviewable candidates only. This script has no database or upload capability.
const fs = require('node:fs');
const path = require('node:path');
const OUT = path.resolve(__dirname, '../local-inventory/2026-10-29');
const read = name => JSON.parse(fs.readFileSync(path.join(OUT, name), 'utf8'));
const links = read('links.json');
const s3 = read('s3.json');
const local = read('local.json');
const save = (name, data) => fs.writeFileSync(path.join(OUT, name), JSON.stringify(data, null, 2) + '\n');
const backup = value => /[\\/](auto-backups|backups?|\.backups)[\\/]/i.test(value);

// Explicit review rules preserve why a candidate was selected, including uncertainty.
const rules = {
  1: { status: 's3_candidate', keys: ['projects/2025-07-27_DNB_FunkPhenomenon.zip'], local: ['2025-07-27_DNB_FunkPhenomenon'], reason: 'Distinctive Phenomenon name and DNB genre match. The archive contains backups from September 21, 2025, immediately before the September 22 post, despite its July folder name. Auralbee attribution and exact published version still need confirmation.' },
  3: { status: 'local_candidate', local: ['2025-05-26_MTE_QuickDrop'], reason: 'Exact QuickDrop name; project date matches the linked video date and precedes the post by one day. No matching S3 archive was found. QuickAndDirty is a different name/date and was excluded.' },
  4: { status: 's3_candidate', keys: ['projects/2023-10-05_Gnomish.zip'], local: ['2023-10-05_MTE_Gnomish'], reason: 'Gnomish name and exact content date match. The linked blog source also names the project Gnomish.' },
  14: { status: 'unresolved', weakLocal: ['2023-02-18_cyan_rocky_road_grader'], reason: 'No name match for Echos/Echoes of Silence in S3 keys or local project paths. One local project has the same date, but date alone is insufficient evidence.' },
  15: { status: 'local_candidate', local: ['2025-11-24_TFS_173bpm_Voltage'], reason: 'Exact Voltage name and project date match the linked video date, one day before the post. No matching S3 archive was found.' },
  19: { status: 's3_candidate', keys: ['projects/2023-01-26_MH_Bad-Take.zip'], local: ['2023-01-26_MH_Bad-Take'], reason: 'Exact Bad Take name and content date match.' },
  21: { status: 's3_candidate', keys: ['projects/2023-01-19_MTE_puzzled_desired_bottom.zip'], reason: 'Distinctive puzzled desired name and exact content date match Puzzled Desire. No local main project name match was found.' },
  22: { status: 'variant_review', keys: ['tools-bitwig/Auto-Level-Fancy.bwpreset', 'tools-bitwig/Auto-Level-MultiBand.bwpreset'], reason: 'Both files belong to the Auto-Level family, but neither filename identifies the original simple preset. MultiBand already has a separate Dispenser entry (ID 267). The local reverb-and-autolevel project is from January 2022, not the November tutorial, so it is not treated as a replacement.' },
  23: { status: 'variant_review', keys: ['resources/Impulse-Responses-reddit.zip'], reason: 'Matching resource family, but the reddit package is not proven to be the Patreon Impulse 3.0 pack. Compare the included responses/version before using it.' },
  24: { status: 'variant_review', keys: ['projects/28347-LFS-2022-09-09_dawless.zip', 'projects/12332-LFS-2022-09-09_dawless-2-mix.zip', 'projects/45113-LFS-2022-09-09_dawless-3-arrangement.zip'], local: ['2022-09-09_dawless', '2022-09-09_dawless-2-mix', '2022-09-09_dawless-3-arrangement'], reason: 'Name/date match three project stages. The original record describes bounced tracks except piano. The arrangement archive contains 36 audio files versus 3 in each earlier stage, making it the leading candidate; audio counts alone do not prove it is the shared version.' },
  25: { status: 'variant_review', keys: ['tools-bitwig/Step Sequencer v1.bwpreset', 'tools-bitwig/Step Sequencer v2.bwpreset'], reason: 'Two explicit versions exist, both last modified on the August 11 tutorial date. The old share token does not reveal whether v1, v2, or both were shared. Space characters in the download URLs are encoded as %20.' },
  26: { status: 's3_candidate', keys: ['projects/2022-08-01_zero-music.zip'], local: ['2022-08-01_zero-music'], reason: 'Exact Zero Music name and content date match.' },
  27: { status: 's3_candidate', keys: ['tools-bitwig/77772-Bitwig-CombGuitar.zip'], reason: 'Distinctive CombGuitar name matches. Confirm archive contents and required impulse response dependencies before final replacement.' },
  28: { status: 's3_candidate', keys: ['tools-bitwig/Modal-Synth.bwpreset'], reason: 'Distinctive Modal Synth name and expected preset type match. The linked tutorial date is June 24, 2022, while the database content date is July 24, 2022; this date discrepancy is preserved.' },
  41: { status: 'unresolved', reason: 'No The Weight name match in the complete public S3 key list or local project/archive paths. The project may be stored under a different working title or outside the scanned root.' }
};

async function range(url, start, end) {
  const response = await fetch(url, { headers: { Range: `bytes=${start}-${end}` }, signal: AbortSignal.timeout(30000) });
  if (response.status !== 206) { await response.body?.cancel(); throw new Error(`Range request returned HTTP ${response.status}`); }
  return Buffer.from(await response.arrayBuffer());
}
async function inspectZip(object) {
  const start = Math.max(0, object.size - 65557);
  const tail = await range(object.url, start, object.size - 1);
  let end = -1;
  for (let i = tail.length - 22; i >= 0; i--) if (tail.readUInt32LE(i) === 0x06054b50 && i + 22 + tail.readUInt16LE(i + 20) === tail.length) { end = i; break; }
  if (end < 0) throw new Error('ZIP end-of-central-directory record not found');
  const count = tail.readUInt16LE(end + 10), size = tail.readUInt32LE(end + 12), offset = tail.readUInt32LE(end + 16);
  if (size > 4 * 1024 * 1024 || count === 65535 || offset === 0xffffffff) throw new Error('ZIP64/large directory requires separate inspection');
  const directory = offset >= start ? tail.subarray(offset - start, offset - start + size) : await range(object.url, offset, offset + size - 1);
  const entries = [];
  for (let pos = 0; pos + 46 <= directory.length;) {
    if (directory.readUInt32LE(pos) !== 0x02014b50) throw new Error('Invalid ZIP directory entry');
    const length = directory.readUInt16LE(pos + 28), extra = directory.readUInt16LE(pos + 30), comment = directory.readUInt16LE(pos + 32);
    entries.push({ name: directory.subarray(pos + 46, pos + 46 + length).toString('utf8'), uncompressed_size: directory.readUInt32LE(pos + 24) });
    pos += 46 + length + extra + comment;
  }
  if (entries.length !== count) throw new Error('ZIP entry count mismatch');
  return { verification: 'Central directory read with HTTP Range; file payloads and CRCs not validated', entries,
    project_files: entries.filter(x => /\.bwproject$/i.test(x.name)).map(x => x.name),
    preset_files: entries.filter(x => /\.bwpreset$/i.test(x.name)).map(x => x.name),
    audio_file_count: entries.filter(x => /\.(wav|aif|aiff|flac|mp3|ogg)$/i.test(x.name)).length };
}
async function inspect(object) {
  const result = { ...object, checked_at: new Date().toISOString() };
  try {
    const response = await fetch(object.url, { method: 'HEAD', signal: AbortSignal.timeout(20000) });
    result.http_status = response.status;
    result.content_length = Number(response.headers.get('content-length'));
    result.content_type = response.headers.get('content-type');
    result.etag = response.headers.get('etag');
    result.size_matches_listing = result.content_length === object.size;
    if (response.ok && /\.zip$/i.test(object.key)) {
      try { result.zip = await inspectZip(object); } catch (error) { result.zip_error = error.message; }
    }
  } catch (error) { result.error = error.message; }
  return result;
}
function localFiles(names = []) {
  return local.files.filter(x => !backup(x.relative) && names.some(name => x.relative.split(/[\\/]/)[0] === name));
}
async function main() {
  const old = links.rows.filter(x => { try { return new URL(x.url).hostname.toLowerCase() === 'cloud.polarity.me'; } catch { return false; } });
  const keys = [...new Set(old.flatMap(x => rules[x.id]?.keys || []))];
  const checked = [];
  for (const key of keys) {
    const object = s3.objects.find(x => x.key === key);
    if (!object) throw new Error(`Candidate not present in listing: ${key}`);
    const result = await inspect(object);
    checked.push(result);
    console.log(`${key}: HTTP ${result.http_status ?? 'error'}, ${result.zip ? `${result.zip.entries.length} ZIP entries` : result.zip_error || 'HEAD only'}`);
  }
  const rows = old.map(link => {
    const rule = rules[link.id] || { status: 'unresolved', reason: 'No review rule yet.' };
    return { link, status: rule.status, reason: rule.reason, s3_candidates: checked.filter(x => (rule.keys || []).includes(x.key)), local_candidates: localFiles(rule.local), weak_local_candidates: localFiles(rule.weakLocal) };
  });
  const counts = rows.reduce((out, row) => { out[row.status] = (out[row.status] || 0) + 1; return out; }, {});
  const sourceChecks = {
    total_links: links.rows.length, unique_link_ids: new Set(links.rows.map(x => x.id)).size,
    old_host_links: old.length, unique_old_urls: new Set(old.map(x => x.url)).size,
    s3_complete: s3.complete, s3_objects: s3.objects.length, s3_unique_keys: new Set(s3.objects.map(x => x.key)).size,
    local_complete: local.complete, local_errors: local.errors,
    local_project_files_including_backups: local.files.filter(x => x.type === 'bitwig_project').length,
    local_project_files_excluding_backup_paths: local.files.filter(x => x.type === 'bitwig_project' && !backup(x.relative)).length,
    local_archives: local.files.filter(x => x.type === 'archive').length,
    candidate_http_failures: checked.filter(x => x.http_status !== 200 || !x.size_matches_listing).map(x => x.key),
    shared_candidate_keys: checked.filter(x => rows.filter(row => row.s3_candidates.some(y => y.key === x.key)).length > 1).map(x => x.key),
    other_fields_mentioning_old_host: links.rows.flatMap(row => Object.entries(row).filter(([key, value]) => key !== 'url' && typeof value === 'string' && /cloud\.polarity\.me/i.test(value)).map(([field]) => ({ id: row.id, field }))),
    existing_s3_links: links.rows.filter(x => { try { return new URL(x.url).hostname === 'polaritymusic.s3.eu-central-1.amazonaws.com'; } catch { return false; } }).length
  };
  const result = { generated_at: new Date().toISOString(), read_only: true, counts, source_checks: sourceChecks, rows };
  save('matches.json', result);
  const lines = ['# Legacy download inventory', '', 'Status: Local read-only assessment. All mappings are candidates; no database updates, uploads, or project changes were performed.', '',
    `Captured on ${links.captured_at}. Scope: the production links table, the complete public S3 object listing, and ${local.root}.`, '',
    '## Findings', '', `Of ${links.rows.length} Dispenser entries, ${old.length} point directly to cloud.polarity.me (${sourceChecks.unique_old_urls} unique old URLs).`, '',
    `- ${counts.s3_candidate || 0} entries have a strong S3 candidate based on name, type, and date where available.`,
    `- ${counts.local_candidate || 0} entries have a strong local candidate and no matching S3 archive.`,
    `- ${counts.variant_review || 0} entries require a version or content choice.`,
    `- ${counts.unresolved || 0} entries remain unresolved.`, '',
    `S3 contains ${s3.objects.length} objects. ${checked.length} candidate objects were checked with HTTP HEAD. ${checked.filter(x => x.http_status === 200 && x.size_matches_listing).length} returned HTTP 200 with the expected size.`, '',
    `The local scan found ${sourceChecks.local_project_files_including_backups} .bwproject files, including backups; ${sourceChecks.local_project_files_excluding_backup_paths} are outside explicit backup directories. These are file counts, not counts of unique projects. It also found ${sourceChecks.local_archives} archives.`, '',
    '## Review queue', '', '| ID | Entry | Status | S3 candidates | Local candidates |', '| --- | --- | --- | ---: | ---: |',
    ...rows.map(row => `| ${row.link.id} | ${row.link.title.replace(/\|/g, '\\|')} | ${row.status} | ${row.s3_candidates.length} | ${row.local_candidates.length} |`), '',
    '## Candidate details', ''];
  for (const row of rows) {
    lines.push(`### ${row.link.id} ${row.link.title}`, '', `Status: ${row.status}. Category: ${row.link.category}. Content date: ${row.link.content_date || 'not set'}.`, '', row.reason, '', `Old URL: ${row.link.url}`, '');
    if (row.link.blog_post_url) lines.push(`Related blog post: ${row.link.blog_post_url}`, '');
    if (row.link.short_url) lines.push(`Attached shortlink: ${row.link.short_url}. Its target must be synchronized during any later repair.`, '');
    for (const object of row.s3_candidates) {
      lines.push(`- S3: [${object.key}](${object.url}); ${object.size} bytes; HTTP ${object.http_status ?? 'unverified'}.`);
      if (object.zip) {
        lines.push(`  - ZIP directory: ${object.zip.entries.length} entries, ${object.zip.audio_file_count} audio files.`);
        for (const file of [...object.zip.project_files, ...object.zip.preset_files].slice(0, 12)) lines.push(`  - Contains: \`${file}\``);
      }
      if (object.zip_error) lines.push(`  - ZIP directory inspection incomplete: ${object.zip_error}.`);
    }
    for (const file of row.local_candidates) lines.push(`- Local: [${file.name}](<${file.path.replace(/\\/g, '/')}>); ${file.size} bytes.`);
    for (const file of row.weak_local_candidates) lines.push(`- Weak lead only (same date, different name): [${file.name}](<${file.path.replace(/\\/g, '/')}>).`);
    lines.push('');
  }
  lines.push('## Further content verification', '',
    'See [Download content verification](CONTENT-VERIFICATION.md) for the subsequent full-download, archive CRC, resource, and local sample audit. Rebuild it with python scripts/verify-download-inventory.py.', '',
    '## Evidence and limits', '',
    '- Database access used a dedicated PDO connection with SET TRANSACTION READ ONLY, SELECT, and ROLLBACK. Application bootstrap and schema helpers were not loaded.',
    '- links.json retains the selected link fields and exact SELECT query. No user, member, session, or credential tables were exported.',
    '- s3.json and s3-page-1.xml preserve the complete public ListObjectsV2 result. Every continuation page is handled by the snapshot script.',
    '- local.json preserves paths, sizes, timestamps, scan errors, and scope. Symlinks were skipped. Individual presets and sample contents were not indexed locally.',
    '- matches.json preserves candidate reasons, HTTP checks, and ZIP central-directory entries. A readable ZIP directory does not validate compressed payloads, CRCs, missing external samples, plugin availability, or the exact previously shared version.',
    '- An absent name match is not proof that the content is lost. Working titles and files outside the scanned root remain possible.',
    '- No calls were made to the retired cloud host. Its unavailability was supplied by the user; this assessment concerns replacement candidates.',
    '- Project and preset content was not opened in Bitwig. Packaging and uploads remain separate future work.',
    '', '## Reproduce', '', 'Run from the repository root:', '', '```powershell', 'node scripts/inventory-downloads.js', 'node scripts/match-download-inventory.js', '```', '',
    'The first command refreshes local snapshots using the existing ignored SFTP configuration. The second refreshes HTTP and ZIP-directory checks and rebuilds this report. Both scripts only write into the ignored local-inventory directory. No update/apply mode exists.', '');
  fs.writeFileSync(path.join(OUT, 'REPORT.md'), lines.join('\n'));
  console.log(JSON.stringify({ counts, source_checks: sourceChecks }, null, 2));
}
main().catch(error => { console.error(error.message); process.exitCode = 1; });
