#!/usr/bin/env node
// Backups include server source and all link rows. No credentials are recorded.
const fs = require('node:fs');
const assert = require('node:assert/strict');
const { remote } = require('./repair-verified-download-links');
const dir = 'local-inventory/2026-10-29/deactivation';
const helper = 'deactivate-missing-projects.php';
const call = async request => {
  const result = await remote(request, helper);
  if (!result.ok) throw new Error(result.error);
  return result;
};
const save = (name, data) => fs.writeFileSync(`${dir}/${name}.json`, JSON.stringify(data, null, 2));
async function main() {
  if (!process.argv.includes('--apply')) throw new Error('Requires --apply; a reviewed before.json backup must exist.');
  const before = JSON.parse(fs.readFileSync(`${dir}/before.json`, 'utf8'));
  const files = Object.fromEntries(Object.keys(before.files).map(file => [file, fs.readFileSync(`dispenser/${file}`).toString('base64')]));
  const deployed = await call({ phase: 'deploy', before, files });
  save('deployed', deployed);
  assert.deepEqual(deployed.rows.map(({ is_active, ...row }) => row), before.rows);
  assert.ok(deployed.rows.every(row => Number(row.is_active) === 1));
  for (const [file, base64] of Object.entries(files)) assert.equal(deployed.files[file].base64, base64);
  save('after', await call({ phase: 'deactivate', before: deployed }));
  const fresh = await call({ phase: 'verify' });
  save('fresh-readback', fresh);
  assert.deepEqual(fresh.rows, deployed.rows.map(row => ({ ...row, is_active: [14, 41].includes(Number(row.id)) ? 0 : row.is_active })));
  assert.deepEqual(fresh.link_tags, before.link_tags);
  assert.ok(Object.values(fresh.checks).every(check => Object.values(check).every(Boolean)));
  assert.equal(fresh.public_total, before.rows.length - 2);
  const checks = [];
  for (const row of fresh.rows.filter(row => [14, 41].includes(Number(row.id)))) {
    for (const query of [`id=${row.id}`, `slug=${row.slug}`, `slug=${row.slug}&partial=detail`]) {
      const response = await fetch(`https://polarity.productions/dispenser/link.php?${query}`);
      const body = await response.text();
      checks.push({ query, status: response.status });
      assert.equal(response.status, 404);
      assert.ok(!body.includes(row.url));
    }
  }
  const active = await fetch('https://polarity.productions/dispenser/link.php?slug=dawless-part-2-quick-mix');
  assert.equal(active.status, 200);
  const index = await fetch('https://polarity.productions/dispenser/index.php');
  assert.equal(index.status, 200);
  save('public-checks', checks);
  console.log(`Deactivated IDs 14 and 41; ${fresh.public_total} active entries. Public ID/slug/partial requests return 404; active detail and index return 200. All other row fields and tags unchanged. Evidence: ${dir}`);
}
main().catch(error => { console.error(error.message); process.exitCode = 1; });
