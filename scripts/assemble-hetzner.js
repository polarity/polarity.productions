// Build an isolated web root. No credentials, database dumps or live uploads.
const fs = require('node:fs')
const path = require('node:path')
const root = path.resolve(__dirname, '..')
const dir = path.join(root, '.buildt', 'hetzner')
const web = path.join(dir, 'www')
fs.mkdirSync(dir, { recursive: true })
if (fs.existsSync(web)) {
  throw Error('Output already exists. Move .buildt/hetzner/www aside before rebuilding.')
}
function copy (repo, target, allow) {
  const src = path.resolve(root, '..', repo)
  const dest = path.join(web, target)
  fs.mkdirSync(dest, { recursive: true })
  for (const name of fs.readdirSync(src)) {
    if (!allow.test(name)) continue
    fs.cpSync(path.join(src, name), path.join(dest, name), {
      recursive: true,
      filter: file => !fs.lstatSync(file).isSymbolicLink() &&
        !/^(?:\.(?!htaccess$)|config\.|__config|node_modules)|\.(?:log|bak|csv|md|sql\.gz)$/i.test(path.basename(file))
    })
  }
  if (!fs.existsSync(path.join(dest, target === 'dispenser' ? 'index.php' : 'index.html'))) {
    throw Error('Missing index in ' + target)
  }
}
if (process.argv.includes('--all')) {
  for (const name of ['spectrata', 'meq', 'glue', 'recorder', 'res', 'sc', 'md']) {
    copy('webpage.polarity-' + (name === 'sc' ? 'sc-dark' : name), 'polarity-' + name,
      /^(assets|downloads|favicon|screenshot\.jpg|[\w-]+\.html)$/)
  }
  for (const name of ['spectrum', 'spectrogram', 'vectorscope']) {
    copy('app.' + (name === 'spectrum' ? 'spectrum.analyzer' : name), name,
      /^(icons|img|utils|js|[\w.-]+\.(js|css|html|png|ico|appcache))$/)
  }
}
copy(path.join(root, 'dispenser'), 'dispenser', /^(\.htaccess|admin|assets|favicons|lib|[\w-]+\.php)$/)
fs.copyFileSync(path.join(__dirname, 'home.php'), path.join(web, 'index.php'))
fs.writeFileSync(path.join(web, '.htaccess'), "DirectoryIndex index.php index.html index.htm\nRewriteEngine On\nRewriteRule ^index\\.html?$ / [R=302,L]\n")
fs.writeFileSync(path.join(web, 'dispenser', 'home.enabled'), '')
fs.mkdirSync(path.join(web, 'dispenser', 'uploads'), { recursive: true })

console.log('Assembled', web)
