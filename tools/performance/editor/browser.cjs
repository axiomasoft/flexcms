const { chromium } = require('playwright')
const { readFileSync, existsSync, writeFileSync } = require('node:fs')
const { request } = require('node:http')
const { setTimeout: sleep } = require('node:timers/promises')
const assert = require('node:assert/strict')
const [, , directory, count, sha, cache] = process.argv
const users = JSON.parse(readFileSync(directory + '/users.json'))
const origin = 'https://main.example.test'
const recipient = 'https://recipient.example.test'
const requests = [], errors = [], actions = []
let step = 'setup'

async function serve(route) {
  const label = step
  const req = route.request()
  const url = new URL(req.url())
  if (url.origin === 'https://ui-avatars.com' && url.pathname === '/api/') {
    requests.push({step, blocked: url.origin})
    return route.abort()
  }
  assert(url.origin === origin || (cache.startsWith('--dam') && url.origin === recipient))
  const headers = await req.allHeaders()
  delete headers['accept-encoding']
  headers.host = url.host
  const content = req.postDataBuffer()
  const { status, body, response } = await new Promise((resolve, reject) => {
    const call = request({
      socketPath: directory + '/http.sock', method: req.method(),
      path: url.pathname + url.search, headers
    }, res => {
      const chunks = []
      res.on('data', chunk => chunks.push(chunk))
      res.on('error', reject)
      res.on('end', () => resolve({status: res.statusCode, response: res.headers, body: Buffer.concat(chunks)}))
    })
    call.on('error', reject)
    call.setTimeout(10000, () => call.destroy(new Error('nginx timed out')))
    call.end(content)
  })
  const path = url.pathname.replace(/\/pages\/[^/]+\/edit$/, '/pages/{id}/edit').replace(/^\/livewire-\w+\//, '/livewire/')
  const info = {
    step: label, path, status, input: content?.length || 0, output: body.length,
    ...JSON.parse(response['x-probe'] || '{}')
  }
  if (url.pathname.endsWith('/update')) {
    const component = req.postDataJSON().components[0]
    info.calls = component.calls.map(call => call.method)
    info.snapshot_in = Buffer.byteLength(component.snapshot)
    if (response['content-type']?.includes('json')) {
      const reply = JSON.parse(body).components?.[0]
      if (reply?.snapshot) {
        info.snapshot_out = Buffer.byteLength(reply.snapshot)
        info.html = Buffer.byteLength(reply.effects?.html || '')
        info.result = JSON.parse(reply.snapshot).data.status
      }
    }
  }
  requests.push(info)
  if (status >= 400) console.error(label, info.path, status)
  if (label === 'ordinary' && info.calls?.includes('save')) savedAction = req.postDataJSON().components[0]
  if (label === 'drop' && info.calls?.includes('save')) {
    updatePath = url.pathname
    savedAction = req.postDataJSON().components[0]
    return route.abort('failed')
  }
  if (label === 'retry' && info.calls?.includes('save')) assert.equal(req.postDataJSON().components[0].snapshot === savedAction.snapshot, true)
  delete response['transfer-encoding']
  delete response.connection
  delete response['x-probe']
  if (response['set-cookie']) response['set-cookie'] = response['set-cookie'].join('\n')
  await route.fulfill({ status, body, headers: response })
}

function notification(page) {
  return page.waitForResponse(resp => resp.url().endsWith('/update') &&
    resp.request().postDataJSON().components.some(c => c.calls.some(call => call.method === 'pullNotifications')))
}

async function login(browser, role) {
  step = 'login-' + role
  const context = await browser.newContext({serviceWorkers: 'block', viewport: {width: 1680, height: 1100}})
  await context.route('**/*', route => serve(route).catch(error => {
    errors.push(error.message)
    return route.abort()
  }))
  const page = await context.newPage()
  page.setDefaultTimeout(12000)
  page.on('pageerror', error => errors.push(error.message))
  await Promise.all([notification(page), page.goto(origin + '/admin/login')])
  assert((await context.cookies()).some(c => c.name === '__Host-staff_sid' && c.secure && c.httpOnly))
  await page.locator('input[type=email]').fill(users[role])
  await page.locator('input[type=password]').fill(users.password)
  await Promise.all([
    notification(page),
    page.waitForURL(origin + '/admin'),
    page.locator('button[type=submit]').first().click()
  ])
  return page
}

let updatePath, savedAction

async function act(page, label, method, perform) {
  step = label
  const started = performance.now()
  const posted = label === 'drop'
    ? page.waitForEvent('requestfailed', req => req.url().endsWith('/update'))
    : page.waitForResponse(resp => resp.url().endsWith('/update') &&
      resp.request().postDataJSON().components.some(c => c.calls.some(call => call.method === method)))
  await perform()
  const response = await posted
  if (label !== 'drop') await response.finished()
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
  const elapsed = +(performance.now() - started).toFixed(2)
  const state = await page.evaluate(() => {
    const editor = document.querySelector('.cms-editor')
    const data = editor?.__livewire?.canonical
    return {
      status: editor?.dataset.status,
      focus: document.activeElement.getAttribute('name'),
      rows: document.querySelectorAll('tbody tr').length,
      dom: document.querySelectorAll('*').length,
      version: data?.form?.expectedVersion,
      replayed: data?.lastReceipt?.replayed,
      pending: data?.hasUnsavedChanges
    }
  })
  const client = await page.context().newCDPSession(page)
  await client.send('HeapProfiler.collectGarbage')
  const counters = await client.send('Memory.getDOMCounters')
  await client.detach()
  actions.push({step, elapsed, ...state, ...counters})
  return state
}

const slug = 'input[name=page-slug]'
const slot = 'input[name="slots[seo][canonicalUrl]"]'

async function edit(page, name, field, value) {
  const input = page.locator(field)
  await input.fill(value)
  return act(page, name, field === slot ? 'setSlotField' : 'setPageMetadata', () => input.press('Tab'))
}

function save(page, name) {
  return act(page, name, 'save', () => page.locator('[data-action=save]').click())
}

function discard(page, name) {
  return act(page, name, 'discardUnsaved', () => page.locator('[wire\\:click=discardUnsaved]').click())
}

async function challenge(page, name, changed) {
  step = name
  const action = structuredClone(savedAction)
  if (changed) action.calls.unshift({method: "setPageMetadata", params: ["slug", "different-page"], path: ""})
  const path = updatePath
  return page.evaluate(async ({action, path}) => {
    const response = await fetch(path, {
      method: "POST",
      headers: {"X-Livewire": "", "Content-Type": "application/json"},
      body: JSON.stringify({_token: document.querySelector("meta[name=csrf-token]").content, components: [action]})
    })
    const reply = await response.json()
    const snapshot = reply.components?.[0]?.snapshot
    return snapshot ? JSON.parse(snapshot).data.conflictDetails[0].code : reply.code
  }, {action, path})
}

async function signal(action, ack) {
  writeFileSync(directory + '/' + action, '')
  const deadline = Date.now() + 5000
  while (!existsSync(directory + '/' + ack)) {
    assert(Date.now() < deadline)
    await sleep(20)
  }
}

async function dam(browser) {
  const files = JSON.parse(readFileSync(directory + '/files.json'))
  const sha256 = bytes => require('node:crypto').createHash('sha256').update(bytes).digest('hex')
  const guest = await browser.newContext({javaScriptEnabled: false, serviceWorkers: 'block'})
  await guest.route('**/*', route => serve(route).catch(error => {
    errors.push(error.message)
    return route.abort()
  }))
  const ssr = await guest.newPage()
  const asset = await guest.newPage()
  const received = {}
  async function image(url, index, host = origin) {
    const response = await asset.goto(new URL(url, host).href)
    const bytes = await response.body()
    assert.match(response.headers()['cache-control'], /no-store/)
    if (!index) {
      assert.equal(response.status(), 404)
      assert.equal(bytes.length, 0)
      return
    }
    assert.equal(response.status(), 200)
    assert.equal(response.headers()['content-type'], 'image/webp')
    assert.equal(bytes.toString('ascii', 0, 4), 'RIFF')
    assert.equal(bytes.toString('ascii', 8, 12), 'WEBP')
    const hash = sha256(bytes)
    assert.notEqual(hash, files[index].sha)
    if (received[index]) assert.equal(hash, received[index])
    received[index] = hash
  }
  async function page(label, alt, index, excluded, host = origin) {
    step = label
    const response = await ssr.goto(host + '/')
    assert.equal(response.status(), 200)
    const html = await response.text()
    assert(html.includes('Profile'))
    if (excluded) assert(!html.includes(excluded))
    const target = ssr.locator('img[alt="' + alt + '"]')
    if (!index) {
      assert.equal(await target.count(), 0)
      assert(!html.includes('/media/placement/'))
      return
    }
    assert.equal(await target.count(), 1)
    await target.scrollIntoViewIfNeeded()
    await target.evaluate(el => el.decode())
    assert.deepEqual(await target.evaluate(el => [el.naturalWidth, el.naturalHeight]), [64, 64])
    const url = await target.getAttribute('src')
    assert(url && html.includes(url))
    await image(url, index, host)
    return url
  }
  await page('no-image', 'Hero 1')
  const owner = await login(browser, 'owner')
  const reader = await login(browser, 'reader')
  // A cookie sentinel detects namespace collisions. It does not sign in a customer.
  await owner.context().addCookies([{
    name: '__Host-customer_sid', value: 'customer-sentinel', secure: true, httpOnly: true, url: origin + '/'
  }])
  async function open(editor) {
    await act(editor, 'list', 'pullNotifications', () => editor.goto(origin + '/admin/pages'))
    const link = editor.locator('tbody tr').first().getByRole('link', {name:'Edit', exact:true}).first()
    await act(editor, 'editor', 'pullNotifications', () => link.click())
  }
  async function picker(editor) {
    await act(editor, 'picker', 'openImagePicker', () => editor.locator('[data-image-picker="welcome.image"]').click())
  }
  await open(owner)
  for (const index of [1, 2]) {
    await picker(owner)
    const library = owner.locator('[data-media-library]')
    const item = files[index]
    if (item.id) {
      await library.locator('[wire\\:model=imageAlt]').fill('Hero ' + index)
      await act(owner, 'choose', 'chooseImage', () => library.locator('[data-media-source="' + item.id + '"] button').first().click())
    } else {
      // A file path alone omits the JPEG bytes in intercepted multipart bodies.
      const name = 'hero' + index + '.jpg'
      const file = {name, mimeType: 'image/jpeg', buffer: readFileSync(directory + '/' + name)}
      await act(owner, 'file', '_finishUpload', () => library.locator('input[type=file]').setInputFiles(file))
      const cookies = await owner.context().cookies()
      assert(cookies.some(c => c.name === '__Host-staff_sid' && c.secure && c.httpOnly))
      assert(cookies.some(c => c.name === '__Host-customer_sid' && c.value === 'customer-sentinel'))
      assert(!cookies.some(c => c.name === 'flexcms_session'))
      await act(owner, 'upload', 'uploadImage', () => library.getByText('Загрузить', {exact:true}).click())
      await library.locator('[wire\\:model=imageAlt]').fill('Hero ' + index)
      await act(owner, 'choose', 'chooseImage', () => library.getByText('Выбрать загруженное изображение').click())
    }
    if (index === 1) {
      const lost = await save(owner, 'drop')
      assert.equal(lost.version, 2)
    }
    const saved = await save(owner, index === 1 ? 'retry' : 'replace')
    assert.equal(saved.status, 'accepted')
    assert.equal(saved.version, index + 2)
    assert.equal(saved.replayed, index === 1)
    const label = index === 1 ? 'first' : 'second'
    await signal(label, label + '-ok')
    item.url = await page(label, 'Hero ' + index, index, index === 2 ? files[1].url : null)
    if (index === 1) {
      await open(reader)
      await picker(reader)
      const thumbnail = reader.locator('[data-media-source] img').first()
      await thumbnail.scrollIntoViewIfNeeded()
      await thumbnail.evaluate(el => el.decode())
      assert.equal(await thumbnail.evaluate(el => el.naturalWidth), 64)
      const preview = await thumbnail.getAttribute('src')
      assert(preview.startsWith('/media/preview/'))
      // Keep requests to staff endpoints separate from the stateless public page.
      step = 'denied-preview'
      const outsider = await browser.newContext({serviceWorkers: 'block'})
      await outsider.route('**/*', route => serve(route).catch(error => {
        errors.push(error.message)
        return route.abort()
      }))
      const direct = await outsider.newPage()
      const denied = await direct.goto(origin + preview)
      assert.equal(denied.status(), 403)
      assert.match(denied.headers()['cache-control'], /no-store/)
      assert.equal((await denied.body()).length, 0)
      await outsider.close()
      assert.equal(await reader.getByText('Места использования и отзыв').count(), 0)
      await act(reader, 'denied-review', 'reviewImageUses', () => reader.evaluate(() => {
        const file = document.querySelector('[data-media-source]').dataset.mediaSource
        document.querySelector('.cms-editor').__livewire.$wire.$call('reviewImageUses', file).catch(() => {})
      }))
      assert.equal(requests.find(r => r.step === 'denied-review' && r.calls?.includes('reviewImageUses')).status, 403)
    }
  }
  assert.notEqual(files[1].url, files[2].url)
  assert.notEqual(received[1], received[2])
  await image(files[1].url, 1)
  let shared
  for (const label of ['delete', 'restore', 'revoke', 'rollback', 'shared']) {
    await signal(label, label + '-ok')
    if (label === 'restore') {
      assert.equal(await page(label, 'Hero 2', 2), files[2].url)
    } else if (label === 'rollback' || label === 'shared') {
      shared = await page(label, label === 'rollback' ? 'Hero 1' : 'Shared', 1, files[2].url)
      await image(files[2].url)
    } else {
      await page(label, 'Hero 2', null, files[2].url)
      await asset.setExtraHTTPHeaders({'If-None-Match':'*'})
      await image(files[2].url)
      await asset.setExtraHTTPHeaders({})
    }
  }
  await signal('transfer', 'draft-ok')
  step = 'draft'
  assert.equal((await ssr.goto(recipient + '/')).status(), 404)
  await image(shared)
  await image(shared, null, recipient)
  await signal('draft-seen', 'text-ok')
  await page('text', 'Shared', null, shared, recipient)
  await signal('text-seen', 'local-ok')
  const local = await page('local', 'Local', 3, shared, recipient)
  assert.notEqual(local, shared)
  await image(local)
  await signal('local-seen', 'retry-ok')
  await page('retry-transfer', 'Local', null, local, recipient)
  await asset.setExtraHTTPHeaders({'If-None-Match':'*'})
  await image(local, null, recipient)
  await image(shared)
  assert.equal((await guest.cookies()).length, 0)
  return {mode: cache, webp: received, publisher: JSON.parse(readFileSync(directory + '/batch.json'))}
}

async function run(browser) {
  const owner = await login(browser, 'owner')
  const listing = await act(owner, 'list', 'pullNotifications', () => owner.goto(origin + '/admin/pages'))
  assert.equal(listing.rows, Math.min(Number(count), 10))
  const editLink = owner.locator('tbody tr').first().getByRole('link', {name:'Edit', exact:true}).first()
  const opening = await act(owner, 'editor', 'pullNotifications', () => editLink.click())
  assert.equal(opening.version, 1)
  const initialSlug = await owner.inputValue(slug)
  await edit(owner, 'invalid', slug, 'bad slug!')
  const failed = await save(owner, 'validation')
  assert.equal(failed.status, 'field_error')
  assert.equal(failed.focus, 'page-slug')
  assert.equal(await owner.inputValue(slug), 'bad slug!')
  assert.equal((await discard(owner, 'discard')).pending, false)
  assert.equal(await owner.inputValue(slug), initialSlug)
  const reader = await login(browser, 'reader')
  const start = await act(reader, 'reader-editor', 'pullNotifications', () => reader.goto(owner.url()))
  assert.equal(start.version, 1)
  await edit(reader, 'competing', slug, 'competing-change')
  await edit(reader, 'competing-slot', slot, origin + '/competing-change')
  await edit(owner, 'valid', slug, 'saved-editor')
  await edit(owner, 'slot', slot, origin + '/saved-editor')
  const lost = await save(owner, 'drop')
  assert.equal(lost.version, 1)
  await signal('capture', 'captured')
  const accepted = await save(owner, 'retry')
  assert.equal(accepted.replayed, true)
  assert.equal(accepted.version, 3)
  assert.equal(accepted.status, 'accepted')
  assert.equal(await challenge(owner, 'different', true), 'stale_draft')
  assert.equal(await challenge(reader, 'switched', false), 'hidden')
  const conflict = await save(reader, 'conflict')
  assert.equal(conflict.status, 'stale')
  assert.equal(await reader.locator('#draft-conflict').count(), 1)
  assert.equal(await reader.locator('.cms-editor').evaluate(el =>
    el.__livewire.canonical.dirtySlotValues.seo.canonicalUrl), origin + '/competing-change')
  await discard(reader, 'discard-conflict')
  assert.equal(await reader.inputValue(slug), 'saved-editor')
  assert.equal(await reader.inputValue(slot), origin + '/saved-editor')
  await edit(reader, 'denied-input', slug, 'forbidden-change')
  await edit(reader, 'denied-slot', slot, origin + '/forbidden-change')
  await signal('revoke', 'revoked')
  await save(reader, 'revoked')
  assert.equal(requests.find(r => r.step === 'revoked' && r.calls?.includes('save')).status, 403)
  assert.equal(await reader.inputValue(slug), 'forbidden-change')
  assert.equal(await reader.inputValue(slot), origin + '/forbidden-change')
  assert.equal(requests.find(r => r.step === 'drop' && r.calls?.includes('save')).draft_write_attempts, 2)
  for (let i = 0; i < 4; i++) {
    await edit(owner, 'cycle-' + i, slug, 'tmp-' + i)
    await discard(owner, 'cancel-' + i)
    assert.equal(await owner.inputValue(slug), 'saved-editor')
  }
  const reopened = await act(owner, 'reopen', 'pullNotifications', () => owner.reload())
  assert.equal(reopened.version, 3)
  assert.equal(await owner.inputValue(slug), 'saved-editor')
  assert.equal(await owner.inputValue(slot), origin + '/saved-editor')
  // A replay can attempt a zero-row CAS. Compare the entire persisted row from the CLI connection.
  await signal('check', 'checked')
  const id = new URL(owner.url()).pathname.split('/')[3]
  await edit(owner, 'ordinary-input', slug, 'ordinary-save')
  const ordinary = await save(owner, 'ordinary')
  assert.equal(ordinary.status, 'accepted')
  assert.equal(ordinary.replayed, false)
  assert.equal(ordinary.version, 4)
  assert.equal(await challenge(owner, 'changed-host', true), 'idempotency_conflict')
  const handle = users.handles[id]
  await act(owner, 'handle-editor', 'pullNotifications', () => owner.goto(origin + '/admin/pages/' + handle + '/edit'))
  await edit(owner, 'move-input', slug, 'moved')
  writeFileSync(directory + '/move', '')
  await save(owner, 'transfer')
  assert.equal(requests.find(r => r.step === 'transfer' && r.calls?.includes('save')).status, 404)
  await signal('switch', 'switched')
  assert.equal(await challenge(owner, 'installation', false), 'hidden')
  const switched = requests.find(r => r.step === 'installation' && r.calls?.includes('save'))
  assert.equal(switched.status, 404)
  assert.equal(switched.resolved_installation, true)
  assert.equal(switched.draft_write_attempts, 0)
}

;(async () => {
  const browser = await chromium.launch({args:['--disable-background-networking','--host-resolver-rules=MAP * ~NOTFOUND']})
  try {
    const result = cache.startsWith('--dam') ? await dam(browser) : await run(browser)
    assert.deepEqual(errors, [])
    assert.equal(requests.some(r => r.status >= 500), false)
    console.log(JSON.stringify({sha, count: Number(count), cached: cache === '--cached', chromium: browser.version(), requests, actions, ...result}))
  } finally {
    await browser.close()
  }
})().catch(error => {console.error(error); process.exitCode = 1})
