#!/usr/bin/env node

const inputUrl = process.argv[2]
const maxRedirects = 8
const timeoutMs = 15000

function printResult (result) {
  process.stdout.write(JSON.stringify(result))
}

function isHttpUrl (value) {
  try {
    const url = new URL(value)
    return url.protocol === 'http:' || url.protocol === 'https:'
  } catch {
    return false
  }
}

async function fetchRedirect (url, method) {
  const response = await fetch(url, {
    method,
    redirect: 'manual',
    headers: {
      'User-Agent': 'app.dispenser-patreon-import/1.0'
    },
    signal: AbortSignal.timeout(timeoutMs)
  })

  if (response.body) {
    await response.body.cancel().catch(() => {})
  }

  return response
}

async function resolveUrl (startUrl) {
  let current = startUrl
  const chain = [current]
  let status = null

  for (let i = 0; i < maxRedirects; i++) {
    let response

    try {
      response = await fetchRedirect(current, 'HEAD')
    } catch (error) {
      response = await fetchRedirect(current, 'GET')
    }

    status = response.status

    if (status === 405 || status === 403) {
      try {
        response = await fetchRedirect(current, 'GET')
        status = response.status
      } catch {
        // Keep the HEAD status when GET also fails.
      }
    }

    if (status >= 300 && status < 400) {
      const location = response.headers.get('location')
      if (!location) break

      current = new URL(location, current).toString()
      chain.push(current)
      continue
    }

    break
  }

  return {
    ok: true,
    url: current,
    status,
    chain
  }
}

if (!inputUrl || !isHttpUrl(inputUrl)) {
  printResult({
    ok: false,
    error: 'Expected an http or https URL.'
  })
  process.exit(inputUrl ? 2 : 1)
}

resolveUrl(inputUrl)
  .then(printResult)
  .catch(error => {
    printResult({
      ok: false,
      error: error && error.message ? error.message : String(error)
    })
    process.exit(1)
  })
