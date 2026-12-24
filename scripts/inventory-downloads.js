#!/usr/bin/env node
// Read-only production link snapshot, public S3 listing, and local file inventory.
// Credentials stay in the existing ignored SFTP config and remote PHP config.
const fs = require('node:fs');
const path = require('node:path');
const { Client } = require('ssh2');

const ROOT = path.resolve(__dirname, '..');
const OUT = path.join(ROOT, 'local-inventory', '2026-10-29');
const PROJECTS = 'D:\\Projects-Bitwig-Studio';
const S3 = 'https://polaritymusic.s3.eu-central-1.amazonaws.com/';
fs.mkdirSync(OUT, { recursive: true });
const save = (name, value) => fs.writeFileSync(path.join(OUT, name), JSON.stringify(value, null, 2) + '\n');
const phpString = value => "'" + value.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";

async function databaseSnapshot() {
  const cfg = JSON.parse(fs.readFileSync(path.join(ROOT, 'sftp-config.json'), 'utf8').replace(/^\uFEFF/, ''));
  const remoteConfig = path.posix.join(cfg.remotePath.replace(/\\/g, '/'), 'config.php');
  const query = 'SELECT id, title, description, url, youtube_url, patreon_post_url, blog_post_url, category, required_tier, content_date, shortlink_id, short_code, short_url FROM links ORDER BY id';
  const php = `<?php
ini_set('display_errors', '0');
try {
  $config = require ${phpString(remoteConfig)};
  $db = $config['db'];
  $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['database']), $db['user'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $pdo->exec('SET TRANSACTION READ ONLY');
  $pdo->beginTransaction();
  $rows = $pdo->query(${phpString(query)})->fetchAll();
  $pdo->rollBack();
  echo json_encode($rows, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) { fwrite(STDERR, 'Read-only link export failed (' . get_class($e) . ').'); exit(1); }
`;
  const result = await new Promise((resolve, reject) => {
    const client = new Client();
    client.on('error', reject);
    client.on('ready', () => client.exec('php', (err, stream) => {
      if (err) { client.end(); reject(err); return; }
      let data = '', error = '';
      stream.on('data', chunk => { data += chunk; });
      stream.stderr.on('data', chunk => { error += chunk; });
      stream.on('close', code => {
        client.end();
        if (code !== 0) reject(new Error(error || `Remote PHP exited ${code}`));
        else { try { resolve(JSON.parse(data)); } catch { reject(new Error('Remote export did not return valid JSON')); } }
      });
      stream.end(php);
    }));
    let keyPath = cfg.privateKeyPath;
    if (keyPath?.startsWith('~')) keyPath = path.join(process.env.USERPROFILE, keyPath.slice(1));
    client.connect({ host: cfg.host, port: cfg.port || 22, username: cfg.username,
      ...(keyPath ? { privateKey: fs.readFileSync(keyPath) } : {}),
      ...(cfg.password ? { password: cfg.password } : {}),
      ...(cfg.privateKeyPassphrase ? { passphrase: cfg.privateKeyPassphrase } : {}), readyTimeout: 20000 });
  });
  save('links.json', { captured_at: new Date().toISOString(), source: 'Production links table via SSH/PDO read-only transaction', query, rows: result });
  console.log(`Database: ${result.length} links exported (read-only).`);
}

function xmlValue(xml, tag) {
  const raw = xml.match(new RegExp(`<${tag}>([\\s\\S]*?)</${tag}>`))?.[1];
  return raw == null ? null : raw.replace(/&#(x[0-9a-f]+|\d+);|&(amp|lt|gt|quot|apos);/gi, (whole, num, named) => num ? String.fromCodePoint(num[0].toLowerCase() === 'x' ? parseInt(num.slice(1), 16) : Number(num)) : ({ amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" })[named]);
}
async function s3Snapshot() {
  const objects = [], pages = [];
  let continuation;
  do {
    const url = new URL(S3);
    url.searchParams.set('list-type', '2');
    url.searchParams.set('encoding-type', 'url');
    if (continuation) url.searchParams.set('continuation-token', continuation);
    const response = await fetch(url, { signal: AbortSignal.timeout(30000) });
    const xml = await response.text();
    if (!response.ok) {
      save('s3.json', { captured_at: new Date().toISOString(), source: S3, complete: false, status: response.status, error: xmlValue(xml, 'Code'), objects });
      console.log(`S3 listing unavailable: HTTP ${response.status}, ${xmlValue(xml, 'Code')}`);
      return;
    }
    fs.writeFileSync(path.join(OUT, `s3-page-${pages.length + 1}.xml`), xml);
    const entries = [...xml.matchAll(/<Contents>([\s\S]*?)<\/Contents>/g)];
    for (const [, item] of entries) {
      // S3 ListObjects URL encoding represents spaces as + and literal + as %2B.
      const key = decodeURIComponent(xmlValue(item, 'Key').replace(/\+/g, ' '));
      if (!key.endsWith('/')) objects.push({ key, size: Number(xmlValue(item, 'Size')), last_modified: xmlValue(item, 'LastModified'), url: S3 + key.split('/').map(encodeURIComponent).join('/') });
    }
    pages.push({ count: entries.length, truncated: xmlValue(xml, 'IsTruncated') === 'true' });
    continuation = xmlValue(xml, 'NextContinuationToken');
    if (pages.at(-1).truncated && !continuation) throw new Error('Truncated S3 listing without continuation token');
    if (!pages.at(-1).truncated) break;
  } while (continuation);
  save('s3.json', { captured_at: new Date().toISOString(), source: S3, complete: true, pages, objects });
  console.log(`S3: ${objects.length} objects in ${pages.length} pages.`);
}
function localSnapshot() {
  const folders = [], files = [], errors = [];
  function walk(dir) {
    let entries;
    try { entries = fs.readdirSync(dir, { withFileTypes: true }); } catch (err) { errors.push({ path: dir, code: err.code }); return; }
    for (const entry of entries) {
      const full = path.join(dir, entry.name);
      if (entry.isSymbolicLink()) continue;
      if (entry.isDirectory()) {
        folders.push({ path: full, name: entry.name, relative: path.relative(PROJECTS, full) });
        walk(full);
      } else if (/\.(bwproject|zip|rar|7z)$/i.test(entry.name)) {
        try { const stat = fs.statSync(full); files.push({ path: full, name: entry.name, relative: path.relative(PROJECTS, full), size: stat.size, modified_at: stat.mtime.toISOString(), type: /\.bwproject$/i.test(entry.name) ? 'bitwig_project' : 'archive' }); }
        catch (err) { errors.push({ path: full, code: err.code }); }
      }
    }
  }
  walk(PROJECTS);
  save('local.json', { captured_at: new Date().toISOString(), root: PROJECTS, complete: errors.length === 0, scope: 'All directories and .bwproject/.zip/.rar/.7z files; symlinks skipped; sample dependencies not validated', folders, files, errors });
  console.log(`Local: ${folders.length} folders, ${files.length} project/archive files; ${errors.length} errors.`);
}
async function main() {
  if (process.argv.includes('--s3-only')) { await s3Snapshot(); return; }
  const results = await Promise.allSettled([databaseSnapshot(), s3Snapshot(), Promise.resolve().then(localSnapshot)]);
  for (let i = 0; i < results.length; i++) if (results[i].status === 'rejected') {
    console.error(['Database', 'S3', 'Local'][i] + ': ' + results[i].reason.message);
    process.exitCode = 1;
  }
}
main();
