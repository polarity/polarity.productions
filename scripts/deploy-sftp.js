#!/usr/bin/env node

const fs = require('fs')
const path = require('path')
const crypto = require('crypto')
const { pipeline } = require('stream/promises')
const { Client } = require('ssh2')

const ROOT = path.resolve(__dirname, '..')
const LOCAL_ROOT = path.join(ROOT, 'dispenser')
const MANIFEST_PATH = path.join(ROOT, '.sftp-manifest.json')
const SFTP_CONFIG_PATH = path.join(ROOT, 'sftp-config.json')
const isDryRun = process.argv.slice(2).includes('--dry-run')

const DEFAULT_EXCLUDES = [
  'config.php',
  '__config.php',
  'uploads/**'
]

function expandHomePath (filePath) {
  const value = String(filePath || '').trim()
  if (!value) return ''
  if (value === '~') return process.env.USERPROFILE || process.env.HOME || value
  if (value.startsWith('~/') || value.startsWith('~\\')) {
    return path.join(process.env.USERPROFILE || process.env.HOME || '~', value.slice(2))
  }
  return value
}

function formatError (err) {
  return err?.message || String(err)
}

function loadJson (filePath, fallback) {
  try {
    const raw = fs.readFileSync(filePath, 'utf8').replace(/^\uFEFF/, '')
    return JSON.parse(raw)
  } catch {
    return fallback
  }
}

function saveJson (filePath, data) {
  fs.mkdirSync(path.dirname(filePath), { recursive: true })
  fs.writeFileSync(filePath, JSON.stringify(data, null, 2) + '\n', 'utf8')
}

function normalizeRelativePath (relativePath) {
  return String(relativePath || '').split(path.sep).join('/').replace(/^\.\//, '')
}

function sanitizeRemotePath (remotePath) {
  const normalized = path.posix.normalize(String(remotePath || '').replace(/\\/g, '/'))
  return (!normalized || normalized === '.') ? '' : normalized
}

function isExcludedPath (relativePath, excludePatterns) {
  const rel = normalizeRelativePath(relativePath)

  return excludePatterns.some((pattern) => {
    const normalizedPattern = normalizeRelativePath(pattern)

    if (!normalizedPattern) return false

    if (normalizedPattern.endsWith('/**')) {
      const prefix = normalizedPattern.slice(0, -3)
      return rel === prefix || rel.startsWith(prefix + '/')
    }

    return rel === normalizedPattern
  })
}

function loadSftpConfigFile () {
  if (!fs.existsSync(SFTP_CONFIG_PATH)) {
    return {}
  }

  const raw = loadJson(SFTP_CONFIG_PATH, null)
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
    throw new Error(`Invalid JSON object in ${path.relative(ROOT, SFTP_CONFIG_PATH)}`)
  }

  return raw
}

function validateConfig () {
  const fileConfig = loadSftpConfigFile()
  const privateKeyPath = expandHomePath(process.env.SFTP_PRIVATE_KEY_PATH || fileConfig.privateKeyPath || '')
  const config = {
    host: process.env.SFTP_HOST || fileConfig.host || '',
    port: parseInt(String(process.env.SFTP_PORT || fileConfig.port || '22'), 10),
    username: process.env.SFTP_USERNAME || fileConfig.username || '',
    password: process.env.SFTP_PASSWORD || fileConfig.password || '',
    privateKeyPath,
    privateKeyPassphrase: process.env.SFTP_PRIVATE_KEY_PASSPHRASE || fileConfig.privateKeyPassphrase || '',
    remotePath: sanitizeRemotePath(process.env.SFTP_REMOTE_PATH || fileConfig.remotePath || ''),
    exclude: Array.isArray(fileConfig.exclude)
      ? fileConfig.exclude.map((item) => normalizeRelativePath(item)).filter(Boolean)
      : [...DEFAULT_EXCLUDES]
  }

  const missing = []
  if (!config.host) missing.push('host')
  if (!Number.isInteger(config.port) || config.port <= 0) {
    throw new Error('SFTP_PORT must be a positive integer.')
  }
  if (!config.username) missing.push('username')
  if (!config.remotePath) missing.push('remotePath')
  if (!config.password && !config.privateKeyPath) missing.push('password or privateKeyPath')
  if (config.privateKeyPath && !fs.existsSync(config.privateKeyPath)) {
    throw new Error(`SFTP private key not found: ${config.privateKeyPath}`)
  }

  if (missing.length) {
    throw new Error(
      `Missing required SFTP config: ${missing.join(', ')}. ` +
      `Set them in sftp-config.json or via SFTP_* environment variables.`
    )
  }

  return config
}

function walkFiles (dirPath, baseDir, excludePatterns) {
  const entries = fs.readdirSync(dirPath, { withFileTypes: true })
    .sort((a, b) => a.name.localeCompare(b.name))
  const files = []

  for (const entry of entries) {
    const fullPath = path.join(dirPath, entry.name)
    const relativePath = normalizeRelativePath(path.relative(baseDir, fullPath))

    if (entry.isDirectory()) {
      if (isExcludedPath(relativePath, excludePatterns)) {
        continue
      }
      files.push(...walkFiles(fullPath, baseDir, excludePatterns))
      continue
    }

    if (entry.isFile() && !isExcludedPath(relativePath, excludePatterns)) {
      files.push(fullPath)
    }
  }

  return files
}

function hashFile (filePath) {
  return new Promise((resolve, reject) => {
    const hash = crypto.createHash('sha256')
    const stream = fs.createReadStream(filePath)

    stream.on('error', reject)
    stream.on('data', (chunk) => hash.update(chunk))
    stream.on('end', () => resolve(hash.digest('hex')))
  })
}

async function buildManifest (excludePatterns) {
  if (!fs.existsSync(LOCAL_ROOT)) {
    throw new Error('Missing dispenser/ directory.')
  }

  const files = walkFiles(LOCAL_ROOT, LOCAL_ROOT, excludePatterns)
  const manifest = {}

  for (const filePath of files) {
    const relativePath = normalizeRelativePath(path.relative(LOCAL_ROOT, filePath))
    const stats = fs.statSync(filePath)
    manifest[relativePath] = {
      path: relativePath,
      sha256: await hashFile(filePath),
      size: stats.size
    }
  }

  return manifest
}

function sortManifest (manifest) {
  return Object.fromEntries(
    Object.keys(manifest)
      .sort((a, b) => a.localeCompare(b))
      .map((key) => [key, manifest[key]])
  )
}

function saveManifest (manifest) {
  saveJson(MANIFEST_PATH, sortManifest(manifest))
}

function loadManifest () {
  const raw = loadJson(MANIFEST_PATH, {})
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
    return {}
  }
  return raw
}

function diffManifest (previousManifest, currentManifest) {
  const uploads = []
  const deletes = []

  for (const relativePath of Object.keys(currentManifest).sort((a, b) => a.localeCompare(b))) {
    const previous = previousManifest[relativePath]
    const current = currentManifest[relativePath]
    if (!previous || previous.sha256 !== current.sha256 || previous.size !== current.size) {
      uploads.push(relativePath)
    }
  }

  for (const relativePath of Object.keys(previousManifest).sort((a, b) => a.localeCompare(b))) {
    if (!currentManifest[relativePath]) {
      deletes.push(relativePath)
    }
  }

  return { uploads, deletes }
}

function connectSftp (config) {
  return new Promise((resolve, reject) => {
    const client = new Client()
    let settled = false
    const connectOptions = {
      host: config.host,
      keepaliveCountMax: 6,
      keepaliveInterval: 10000,
      port: config.port,
      readyTimeout: 30000,
      username: config.username
    }

    if (config.privateKeyPath) {
      connectOptions.privateKey = fs.readFileSync(config.privateKeyPath, 'utf8')
      if (config.privateKeyPassphrase) {
        connectOptions.passphrase = config.privateKeyPassphrase
      }
    } else {
      connectOptions.password = config.password
    }

    const finish = (err, result) => {
      if (settled) return
      settled = true
      if (err) {
        try { client.end() } catch {}
        reject(err)
        return
      }
      resolve(result)
    }

    client.on('ready', () => {
      client.sftp((err, sftp) => {
        if (err) {
          finish(err)
          return
        }
        finish(null, { client, sftp })
      })
    })

    client.on('error', (err) => finish(err))
    client.on('end', () => {
      if (!settled) finish(new Error('SFTP connection ended before ready.'))
    })
    client.on('close', () => {
      if (!settled) finish(new Error('SFTP connection closed before ready.'))
    })

    client.connect(connectOptions)
  })
}

function sftpStat (sftp, remotePath) {
  return new Promise((resolve, reject) => {
    sftp.stat(remotePath, (err, stats) => {
      if (err) {
        reject(err)
        return
      }
      resolve(stats)
    })
  })
}

function sftpMkdir (sftp, remotePath) {
  return new Promise((resolve, reject) => {
    sftp.mkdir(remotePath, (err) => {
      if (err) {
        reject(err)
        return
      }
      resolve()
    })
  })
}

async function sftpPut (sftp, localPath, remotePath) {
  const source = fs.createReadStream(localPath)
  const target = sftp.createWriteStream(remotePath)
  await pipeline(source, target)
}

function sftpUnlink (sftp, remotePath) {
  return new Promise((resolve, reject) => {
    sftp.unlink(remotePath, (err) => {
      if (err) {
        reject(err)
        return
      }
      resolve()
    })
  })
}

function isNotFoundError (err) {
  const message = String(err?.message || '')
  return err?.code === 2 || err?.code === 'ENOENT' || /no such file/i.test(message)
}

function isDirectoryStat (stats) {
  if (!stats) return false
  if (typeof stats.isDirectory === 'function') return stats.isDirectory()
  return (stats.mode & fs.constants.S_IFMT) === fs.constants.S_IFDIR
}

async function ensureRemoteDir (sftp, remoteDir, cache) {
  const normalized = path.posix.normalize(remoteDir)
  if (!normalized || normalized === '.' || normalized === '/') {
    if (normalized === '/') cache.add('/')
    return
  }

  const parts = normalized.split('/').filter(Boolean)
  let current = normalized.startsWith('/') ? '/' : ''

  for (const part of parts) {
    current = current === '/' ? `/${part}` : (current ? `${current}/${part}` : part)
    if (cache.has(current)) continue

    let stats = null
    try {
      stats = await sftpStat(sftp, current)
    } catch (err) {
      if (!isNotFoundError(err)) {
        throw err
      }
    }

    if (stats) {
      if (!isDirectoryStat(stats)) {
        throw new Error(`Remote path exists and is not a directory: ${current}`)
      }
      cache.add(current)
      continue
    }

    try {
      await sftpMkdir(sftp, current)
    } catch (err) {
      let createdStats = null
      try {
        createdStats = await sftpStat(sftp, current)
      } catch (statErr) {
        if (!isNotFoundError(statErr)) {
          throw statErr
        }
      }

      if (!createdStats || !isDirectoryStat(createdStats)) {
        throw new Error(`Failed to create remote directory ${current}: ${formatError(err)}`)
      }
    }

    cache.add(current)
  }
}

function summarizeChanges (uploads, deletes) {
  console.log(`Uploads: ${uploads.length}`)
  console.log(`Deletes: ${deletes.length}`)
}

async function deployChanges (config, uploads, deletes, deployedManifest, currentManifest) {
  const { client, sftp } = await connectSftp(config)
  const ensuredDirs = new Set()

  try {
    for (const [index, relativePath] of uploads.entries()) {
      const localPath = path.join(LOCAL_ROOT, relativePath)
      const remotePath = path.posix.join(config.remotePath, relativePath)
      const remoteDir = path.posix.dirname(remotePath)
      await ensureRemoteDir(sftp, remoteDir, ensuredDirs)
      console.log(`[upload ${index + 1}/${uploads.length}] ${relativePath}`)
      await sftpPut(sftp, localPath, remotePath)
      deployedManifest[relativePath] = currentManifest[relativePath]
      saveManifest(deployedManifest)
    }

    for (const [index, relativePath] of deletes.entries()) {
      const remotePath = path.posix.join(config.remotePath, relativePath)
      console.log(`[delete ${index + 1}/${deletes.length}] ${relativePath}`)
      try {
        await sftpUnlink(sftp, remotePath)
      } catch (err) {
        if (!isNotFoundError(err)) {
          throw err
        }
      }
      delete deployedManifest[relativePath]
      saveManifest(deployedManifest)
    }
  } finally {
    client.end()
  }
}

async function main () {
  const config = validateConfig()
  const currentManifest = sortManifest(await buildManifest(config.exclude))
  const previousManifest = sortManifest(loadManifest())
  const deployedManifest = { ...previousManifest }
  const { uploads, deletes } = diffManifest(previousManifest, currentManifest)

  console.log(isDryRun ? 'SFTP deploy dry-run' : 'SFTP deploy')
  console.log(`Local root: ${path.relative(ROOT, LOCAL_ROOT)}`)
  console.log(`Remote path: ${config.remotePath}`)
  console.log(`Excluded paths: ${config.exclude.join(', ')}`)
  summarizeChanges(uploads, deletes)

  if (uploads.length) {
    for (const relativePath of uploads) {
      console.log(`  upload ${relativePath}`)
    }
  }

  if (deletes.length) {
    for (const relativePath of deletes) {
      console.log(`  delete ${relativePath}`)
    }
  }

  if (isDryRun) {
    return
  }

  if (uploads.length || deletes.length) {
    await deployChanges(config, uploads, deletes, deployedManifest, currentManifest)
  } else {
    console.log('No remote changes required.')
  }

  saveManifest(currentManifest)
  console.log(`Updated ${path.relative(ROOT, MANIFEST_PATH)}`)
}

main().catch((err) => {
  console.error(formatError(err))
  process.exit(1)
})
