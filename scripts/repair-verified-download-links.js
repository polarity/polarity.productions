#!/usr/bin/env node
// One-off guarded repair. Default: URL checks + local backup only; --apply writes.
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { Client } = require('ssh2');
const ROOT = path.resolve(__dirname, '..');
const BASE = path.join(ROOT, 'local-inventory/2026-10-29');
const RUN = path.join(BASE, 'repairs', new Date().toISOString().replace(/[:.]/g, '-'));
const read = name => JSON.parse(fs.readFileSync(path.join(BASE, name), 'utf8'));
const save = (name, value) => fs.writeFileSync(path.join(RUN, name), JSON.stringify(value, null, 2) + '\n');
const phpString = value => "'" + value.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
const config = JSON.parse(fs.readFileSync(path.join(ROOT, 'sftp-config.json'), 'utf8').replace(/^\uFEFF/, ''));
const matches = read('matches.json');
const content = read('content-verification.json');
const packages = read('upload-ready/package-manifest.json');

async function remote(request, helperName = 'repair-verified-download-links.php') {
  const app = config.remotePath.replace(/\\/g, '/');
  const prelude = `<?php\n$migrationAppPath = ${phpString(app)};\n$migrationConfigPath = ${phpString(path.posix.join(app, 'config.php'))};\n$migrationRequest = json_decode(base64_decode('${Buffer.from(JSON.stringify(request)).toString('base64')}'), true, 512, JSON_THROW_ON_ERROR);\n`;
  const php = prelude + fs.readFileSync(path.join(__dirname, helperName), 'utf8').replace(/^<\?php\s*/, '');
  return new Promise((resolve, reject) => {
    const client = new Client();
    client.on('error', reject);
    client.on('ready', () => client.exec('php', (error, stream) => {
      if (error) { client.end(); reject(error); return; }
      let output = '';
      stream.on('data', data => { output += data; });
      stream.stderr.on('data', () => {}); // Never forward remote diagnostics/config data.
      stream.on('close', () => {
        client.end();
        try { resolve(JSON.parse(output)); }
        catch { reject(new Error('Remote operation returned no valid JSON; inspect live state before retrying.')); }
      });
      stream.end(php);
    }));
    let keyPath = config.privateKeyPath;
    if (keyPath?.startsWith('~')) keyPath = path.join(process.env.USERPROFILE, keyPath.slice(1));
    client.connect({ host: config.host, port: config.port || 22, username: config.username,
      ...(keyPath ? { privateKey: fs.readFileSync(keyPath) } : {}),
      ...(config.password ? { password: config.password } : {}),
      ...(config.privateKeyPassphrase ? { passphrase: config.privateKeyPassphrase } : {}), readyTimeout: 20000 });
  });
}
async function sha256Url(url) {
  const response = await fetch(url, { signal: AbortSignal.timeout(180000) });
  if (response.status !== 200) { await response.body?.cancel(); throw new Error(`Download failed: HTTP ${response.status}`); }
  const hash = crypto.createHash('sha256');
  let size = 0;
  for await (const chunk of response.body) { hash.update(chunk); size += chunk.length; }
  return { size, sha256: hash.digest('hex') };
}
async function main() {
  fs.mkdirSync(RUN, { recursive: true });
  const updates = matches.rows.filter(row => row.status === 's3_candidate' || [3, 15].includes(row.link.id)).map(row => {
    const pack = packages.packages.find(pack => pack.id === row.link.id);
    const verified = content.s3.find(item => item.id === row.link.id);
    const candidate = row.s3_candidates[0];
    return { id: row.link.id, title: row.link.title, old_url: row.link.url,
      new_url: pack ? 'https://polaritymusic.s3.eu-central-1.amazonaws.com/projects/' + encodeURIComponent(path.basename(pack.path)) : verified.candidate,
      expected_size: pack?.size ?? verified.size, expected_sha256: pack?.sha256 ?? verified.sha256,
      expected_etag: pack ? null : candidate.etag, new_upload: !!pack };
  });
  if (updates.length !== 9) throw new Error('Expected nine repair entries');
  save('plan.json', updates);
  if (process.argv.includes('--verify-only')) {
    const result = await remote({ phase: 'verify', updates });
    save('fresh-readback.json', result);
    if (!result.ok) throw new Error(`Fresh readback failed: ${result.error}`);
    const baselineFlag = process.argv.indexOf('--before');
    if (baselineFlag < 0 || !process.argv[baselineFlag + 1]) throw new Error('--verify-only requires --before PATH');
    const baseline = JSON.parse(fs.readFileSync(process.argv[baselineFlag + 1], 'utf8'));
    if (baseline.rows.length !== result.rows.length) throw new Error('Fresh row count differs from backup');
    for (const old of baseline.rows) {
      const update = updates.find(item => Number(item.id) === Number(old.id));
      const actual = result.rows.find(item => Number(item.id) === Number(old.id));
      const expected = { ...old, ...(update ? { url: update.new_url } : {}) };
      if (JSON.stringify(actual) !== JSON.stringify(expected)) throw new Error(`Unexpected fresh row difference: ${old.id}`);
    }
    const remaining = result.rows.filter(row => { try { return new URL(row.url).hostname === 'cloud.polarity.me'; } catch { return false; } });
    save('status.json', { phase: 'fresh_readback_verified', changed_ids: updates.map(x => x.id), remaining_old_host_ids: remaining.map(row => Number(row.id)), attached_shortlinks_verified: Object.keys(result.shortlinks).length });
    console.log(`Fresh production readback passed: nine expected URLs, ${Object.keys(result.shortlinks).length} shortlink targets, all other row fields unchanged. ${remaining.length} unresolved/variant cloud links remain. Evidence: ${RUN}`);
    return;
  }
  const checks = await Promise.all(updates.map(async update => {
    const response = await fetch(update.new_url, { method: 'HEAD', signal: AbortSignal.timeout(20000) });
    const check = { id: update.id, url: update.new_url, checked_at: new Date().toISOString(), status: response.status,
      size: Number(response.headers.get('content-length')), etag: response.headers.get('etag') };
    if (check.status !== 200 || check.size !== update.expected_size) throw new Error(`S3 URL/size check failed: ${update.title}`);
    if (update.new_upload || check.etag !== update.expected_etag) {
      check.download = await sha256Url(update.new_url);
      if (check.download.sha256 !== update.expected_sha256 || check.download.size !== update.expected_size) throw new Error(`S3 content hash check failed: ${update.title}`);
      check.verification = 'Full download SHA-256 matches verified local package/content';
    } else check.verification = 'Size and ETag unchanged from the previously fully audited S3 object';
    console.log(`Verified S3: ${update.title} (${check.verification})`);
    return check;
  }));
  save('url-checks.json', checks);
  const before = await remote({ phase: 'preflight', updates });
  save('before.json', before);
  if (!before.ok) throw new Error(`Preflight failed: ${before.error}`);
  console.log(`Backup saved: ${before.rows.length} link rows; ${Object.keys(before.shortlinks).length} attached shortlinks.`);
  if (!process.argv.includes('--apply')) { console.log(`Dry-run complete: ${RUN}`); return; }
  save('status.json', { phase: 'apply_started', at: new Date().toISOString() });
  const after = await remote({ phase: 'apply', updates, before });
  save('after.json', after);
  if (!after.ok) throw new Error(`Repair failed (committed=${after.committed}): ${after.error}; see after.json for recovery status.`);
  const changed = [];
  for (const row of before.rows) {
    const actual = after.rows.find(item => Number(item.id) === Number(row.id));
    if (!actual) throw new Error('Post-repair row missing');
    const update = updates.find(item => Number(item.id) === Number(row.id));
    const expected = { ...row, ...(update ? { url: update.new_url } : {}) };
    if (JSON.stringify(actual) !== JSON.stringify(expected)) throw new Error(`Unexpected row difference after commit: ${row.id}`);
    if (actual.url !== row.url) changed.push(Number(row.id));
  }
  if (after.rows.length !== before.rows.length || changed.length !== 9) throw new Error('Unexpected post-repair row totals');
  for (const update of updates) {
    const row = after.rows.find(row => Number(row.id) === update.id);
    if (row.shortlink_id && after.shortlinks[String(row.shortlink_id)]?.target_url !== update.new_url) throw new Error('Shortlink readback mismatch');
  }
  save('status.json', { phase: 'verified', at: new Date().toISOString(), changed_ids: changed, unchanged_other_rows: after.rows.length - changed.length, attached_shortlinks_updated: Object.keys(after.shortlinks).length });
  console.log(`Applied and verified: ${changed.length} URL updates; ${Object.keys(after.shortlinks).length} shortlink targets; ${after.rows.length - changed.length} other rows unchanged. Evidence: ${RUN}`);
}
module.exports = { remote, sha256Url };
if (require.main === module) main().catch(error => { console.error(error.message); console.error(`Evidence directory: ${RUN}`); process.exitCode = 1; });
