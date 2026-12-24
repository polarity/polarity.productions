#!/usr/bin/env node
// Default is a checked plan/backup. --apply performs the authorized four repairs.
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { isDeepStrictEqual } = require('node:util');
const { remote, sha256Url } = require('./repair-verified-download-links.js');
const ROOT = path.resolve(__dirname, '..');
const BASE = path.join(ROOT, 'local-inventory/2026-10-29');
const RUN = path.join(BASE, 'repairs', 'variants-' + new Date().toISOString().replace(/[:.]/g, '-'));
fs.mkdirSync(RUN, { recursive: true });
const read = name => JSON.parse(fs.readFileSync(path.join(BASE, name), 'utf8'));
const save = (name, value) => fs.writeFileSync(path.join(RUN, name), JSON.stringify(value, null, 2) + '\n');
const audit = read('remaining-review/variant-audit.json');
const matches = read('matches.json');
const detail = slug => 'https://polarity.productions/dispenser/link.php?slug=' + slug;
const dawNav = '**Project versions**\n' + [
  ['Part 1: Loop', 'dawless'], ['Part 2: Quick Mix', 'dawless-part-2-quick-mix'], ['Part 3: Arrangement', 'dawless-part-3-arrangement']
].map(([label, slug]) => `- [${label}](${detail(slug)})`).join('\n');
const stepNav = '**Available versions**\n' + [
  ['Version 2', 'step-sequencer'], ['Version 1', 'step-sequencer-v1']
].map(([label, slug]) => `- [${label}](${detail(slug)})`).join('\n');
const variants = audit.s3.filter(row => row.id === 24);
const steps = audit.s3.filter(row => row.id === 25);
const ir = audit.s3.find(row => row.id === 23);
const choices = [
  { id: 22, url: audit.simple_auto_level.url, note: 'Simple Auto-Level preset, updated for Bitwig Studio 5.3.10.' },
  { id: 23, url: ir.candidate, note: 'Current download: Polarity IR Pack 3.0, including binaural impulse responses.' },
  { id: 24, url: variants[0].candidate, note: 'Part 1: the original loop project. All three project stages are available below.\n\n' + dawNav },
  { id: 25, url: steps[1].candidate, note: 'Version 2 of the Note Grid step sequencer. The original version is also available below.\n\n' + stepNav }
];
const updates = choices.map(choice => ({ id: choice.id, old_url: matches.rows.find(row => row.link.id === choice.id).link.url, new_url: choice.url }));
const children = [
  { source_id: 24, title: 'Dawless - Part 2: Quick Mix', slug: 'dawless-part-2-quick-mix', url: variants[1].candidate, note: 'Part 2: the Quick Mix stage of Dawless.\n\n' + dawNav },
  { source_id: 24, title: 'Dawless - Part 3: Arrangement', slug: 'dawless-part-3-arrangement', url: variants[2].candidate, note: 'Part 3: the Arrangement stage of Dawless.\n\n' + dawNav },
  { source_id: 25, title: 'Step Sequencer - v1', slug: 'step-sequencer-v1', url: steps[0].candidate, note: 'Version 1 of the Note Grid step sequencer.\n\n' + stepNav }
];
const call = request => remote(request, 'repair-remaining-variants.php');
function fillDescriptions(before) {
  for (const update of updates) {
    const old = before.rows.find(row => Number(row.id) === update.id);
    update.new_description = old.description.trim() + '\n\n' + choices.find(choice => choice.id === update.id).note;
  }
  for (const child of children) {
    const old = before.rows.find(row => Number(row.id) === child.source_id);
    child.description = old.description.trim() + '\n\n' + child.note;
  }
  for (const [id, slug] of [[24, 'dawless'], [25, 'step-sequencer']]) {
    if (before.rows.find(row => Number(row.id) === id)?.slug !== slug) throw new Error('Parent slug changed; navigation requires review');
  }
}
function verify(before, after) {
  if (!after.ok) throw new Error(`Remote operation failed: ${after.error}`);
  if (after.rows.length !== before.rows.length + 3) throw new Error('Unexpected row count');
  for (const old of before.rows) {
    const update = updates.find(row => row.id === Number(old.id));
    const expected = { ...old, ...(update ? { url: update.new_url, description: update.new_description } : {}) };
    const actual = after.rows.find(row => Number(row.id) === Number(old.id));
    if (!isDeepStrictEqual(expected, actual)) throw new Error(`Unexpected row change: ${old.id}`);
  }
  let expectedTags = [...before.link_tags];
  for (const child of children) {
    const source = before.rows.find(row => Number(row.id) === child.source_id);
    const actual = after.rows.find(row => row.slug === child.slug);
    if (!actual) throw new Error('Missing variant entry');
    const expected = { ...source, id: actual.id, created_at: actual.created_at, title: child.title, slug: child.slug, url: child.url,
      description: child.description, shortlink_id: null, short_code: null, short_url: null };
    if (!isDeepStrictEqual(expected, actual)) throw new Error(`Variant metadata differs: ${child.slug}`);
    expectedTags.push(...before.link_tags.filter(tag => Number(tag.link_id) === child.source_id).map(tag => ({ ...tag, link_id: actual.id })));
  }
  expectedTags.sort((a, b) => Number(a.link_id) - Number(b.link_id) || Number(a.tag_id) - Number(b.tag_id));
  if (!isDeepStrictEqual(expectedTags, after.link_tags)) throw new Error('Tag inheritance differs');
  for (const update of updates) {
    const row = after.rows.find(row => Number(row.id) === update.id);
    if (row.shortlink_id) {
      const short = after.shortlinks[String(row.shortlink_id)];
      const old = before.shortlinks[String(row.shortlink_id)];
      const expected = { ...old, target_url: update.new_url };
      if (!isDeepStrictEqual(short, expected)) throw new Error('Shortlink metadata/target differs');
    }
  }
  const remaining = after.rows.filter(row => { try { return new URL(row.url).hostname === 'cloud.polarity.me'; } catch { return false; } }).map(row => Number(row.id)).sort((a,b) => a-b);
  if (!isDeepStrictEqual(remaining, [14,41])) throw new Error('Unexpected remaining cloud link scope');
  return { updated_ids: updates.map(row => row.id), new_entries: children.map(child => ({ id: after.rows.find(row => row.slug === child.slug).id, title: child.title, slug: child.slug })),
    preserved_existing_rows: before.rows.length - 4, remaining_cloud_ids: remaining, shortlinks_updated: Object.keys(after.shortlinks).length };
}
async function hashFile(file) {
  const md5 = crypto.createHash('md5'), sha = crypto.createHash('sha256');
  for await (const chunk of fs.createReadStream(file)) { md5.update(chunk); sha.update(chunk); }
  return { md5: md5.digest('hex'), sha256: sha.digest('hex') };
}
async function checkUrls() {
  const objects = [
    ...audit.s3.filter(row => [24,25,23].includes(row.id)).map(row => ({ url: row.candidate, size: row.size, sha256: row.sha256, file: row.local_cache })),
    { url: audit.simple_auto_level.url, size: audit.simple_auto_level.size, sha256: audit.simple_auto_level.sha256 }
  ];
  const checks = await Promise.all(objects.map(async object => {
    const response = await fetch(object.url, { method: 'HEAD', signal: AbortSignal.timeout(20000) });
    const size = Number(response.headers.get('content-length'));
    if (response.status !== 200 || size !== object.size) throw new Error('URL/size check failed: ' + object.url);
    const check = { url: object.url, status: response.status, size, etag: response.headers.get('etag') };
    if (object.file) {
      const local = await hashFile(object.file);
      if (local.sha256 !== object.sha256) throw new Error('Cached audited content changed');
      if (check.etag === '"' + local.md5 + '"') check.verification = 'S3 ETag equals MD5 of the fully audited local object';
    }
    if (!check.verification) {
      const actual = await sha256Url(object.url);
      if (actual.sha256 !== object.sha256 || actual.size !== object.size) throw new Error('Remote content changed since audit');
      check.verification = 'Full download SHA-256 equals audited content';
    }
    console.log(`Verified: ${object.url}`);
    return check;
  }));
  save('url-checks.json', checks);
}
async function main() {
  const beforeFlag = process.argv.indexOf('--before');
  if (process.argv.includes('--verify-only')) {
    if (beforeFlag < 0) throw new Error('--verify-only requires --before PATH');
    const before = JSON.parse(fs.readFileSync(process.argv[beforeFlag+1], 'utf8'));
    fillDescriptions(before);
    const actual = await call({ phase: 'verify', updates, children });
    save('fresh-readback.json', actual);
    const result = verify(before, actual);
    save('status.json', { phase: 'fresh_readback_verified', ...result });
    console.log(JSON.stringify(result));
    console.log(`Evidence: ${RUN}`);
    return;
  }
  const checkedFlag = process.argv.indexOf('--apply-from');
  if (checkedFlag >= 0) {
    if (!process.argv.includes('--apply') || !process.argv[checkedFlag+1]) throw new Error('--apply-from requires --apply and a checked dry-run directory');
    const checkedFile = path.resolve(process.argv[checkedFlag+1], 'url-checks.json');
    if (Date.now() - fs.statSync(checkedFile).mtimeMs > 10*60*1000) throw new Error('URL checks are older than ten minutes; run fresh checks');
    const checks = JSON.parse(fs.readFileSync(checkedFile, 'utf8'));
    const urls = [...updates.map(row => row.new_url), ...children.map(row => row.url)].sort();
    if (!isDeepStrictEqual(checks.map(row => row.url).sort(), urls) || checks.some(row => row.status !== 200 || !row.verification)) throw new Error('Dry-run URL checks do not match this repair');
    save('url-checks.json', checks);
    save('reused-checks.json', { source: checkedFile, checked_file_mtime: fs.statSync(checkedFile).mtime.toISOString() });
  } else await checkUrls();
  const before = await call({ phase: 'preflight', updates, children });
  save('before.json', before);
  if (!before.ok) throw new Error('Preflight failed: ' + before.error);
  fillDescriptions(before);
  save('plan.json', { updates, children });
  console.log(`Backup: ${before.rows.length} links, ${before.link_tags.length} tag assignments, ${Object.keys(before.shortlinks).length} shortlink.`);
  if (!process.argv.includes('--apply')) { console.log('Dry-run complete. Evidence: ' + RUN); return; }
  save('status.json', { phase: 'apply_started' });
  const after = await call({ phase: 'apply', updates, children, before });
  save('after.json', after);
  const result = verify(before, after);
  const fresh = await call({ phase: 'verify', updates, children });
  save('fresh-readback.json', fresh);
  verify(before, fresh);
  save('status.json', { phase: 'fresh_readback_verified', ...result });
  console.log(JSON.stringify(result));
  console.log('Applied and fresh readback verified. Evidence: ' + RUN);
}
main().catch(error => { console.error(error.message); console.error('Evidence: ' + RUN); process.exitCode = 1; });
