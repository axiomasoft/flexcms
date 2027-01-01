// Optional dev-only probe. Chromium has no direct path to the host network for page requests.
const { chromium } = require('playwright')
const { createHash } = require('node:crypto')
const { get } = require('node:http')
const { gzipSync } = require('node:zlib')
const assert = require('node:assert/strict')
const [, , socketPath, expectedHash] = process.argv
const origin = 'https://main.example.test'
const viewport = { width: 1366, height: 768 }

function fetchLocal(path) {
  return new Promise((resolve, reject) => {
    const req = get({ socketPath, path, headers: { Host: 'main.example.test' } }, res => {
      const chunks = []
      res.on('data', chunk => chunks.push(chunk))
      res.on('error', reject)
      res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks) }))
    })
    req.setTimeout(5000, () => req.destroy(new Error('nginx timed out')))
    req.on('error', reject)
  })
}

async function navigate(browser) {
  const page = await browser.newPage({ viewport, serviceWorkers: 'block' })
  const requests = []
  const errors = []
  await page.context().route('**/*', async route => {
    try {
      const url = new URL(route.request().url())
      assert.equal(url.origin, origin)
      assert.equal(route.request().method(), 'GET')
      const html = url.pathname === '/welcome'
      assert(html || /^\/assets\/r1\/[\w.-]+\.css$/.test(url.pathname), 'Unexpected asset ' + url.pathname)
      const { status, headers, body } = await fetchLocal(url.pathname)
      assert.equal(status, 200)
      if (html) assert.equal(createHash('sha256').update(body).digest('hex'), expectedHash)
      else assert(headers['content-type'].startsWith('text/css') && body.length > 0)
      requests.push({ path: url.pathname, bytes: body.length, gzip: gzipSync(body).length })
      delete headers['transfer-encoding']
      delete headers.connection
      await route.fulfill({ status, body, headers })
    } catch (error) {
      errors.push(error.message)
      await route.abort()
    }
  })
  await page.addInitScript(() => {
    window.probe = { lcp_ms: null, cls: 0 }
    new PerformanceObserver(list => {
      window.probe.lcp_ms = list.getEntries().at(-1).startTime
    }).observe({ type: 'largest-contentful-paint', buffered: true })
    new PerformanceObserver(list => {
      for (const shift of list.getEntries()) if (!shift.hadRecentInput) window.probe.cls += shift.value
    }).observe({ type: 'layout-shift', buffered: true })
  })
  await page.goto(origin + '/welcome', { timeout: 5000 })
  assert.deepEqual(errors, [])
  await page.waitForFunction(() => window.probe.lcp_ms > 0, null, { timeout: 3000 })
  // Keep the CLS observation window below one second for this static fixture.
  await page.waitForTimeout(500)
  const metrics = await page.evaluate(() => ({
    ...window.probe,
    elements: document.querySelectorAll('*').length,
    styles: Array.from(document.styleSheets).filter(s => s.href).length,
    scripts: document.querySelectorAll('script:not([type="application/ld+json"]):not([type="application/json"])').length,
    visible: document.body.innerText.includes('Добро пожаловать в FlexCMS')
  }))
  assert.deepEqual(errors, [])
  assert(metrics.visible && metrics.styles === 2 && requests.length === 3 && metrics.scripts === 0)
  await page.close()
  return { ...metrics, requests: requests.sort((a, b) => a.path.localeCompare(b.path)) }
}

async function run() {
  const browser = await chromium.launch({ headless: true })
  try {
    const samples = []
    for (let i = 0; i < 5; i++) samples.push(await navigate(browser))
    console.log(JSON.stringify({ chromium: browser.version(), viewport, samples, correct: true }))
  } finally {
    await browser.close()
  }
}

run().catch(error => {
  console.error(error)
  process.exitCode = 1
})
