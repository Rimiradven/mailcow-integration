// Test only synthetic data. Render the production template and JS in an isolated browser.
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const path = require('node:path')
const { chromium } = require('playwright')
const cwd = path.resolve(__dirname, '..')

async function test(browser, lang) {
    const page = await browser.newPage()
    page.setDefaultTimeout(4500)
    const errors = []
    page.on('pageerror', e => errors.push(e.message))
    const html = execFileSync(process.env.PHP_BINARY || 'php', ['tests/layout.php', lang, 'personal'], { cwd, encoding: 'utf8' })
    await page.setContent('<style>*{box-sizing:border-box} input,button{padding:10px;min-height:34px} [hidden]{display:none}</style>' + html)
    await page.addStyleTag({ path: path.join(cwd, 'mailcow_integration/css/admin.css') })
    await page.evaluate(() => {
        window.OC = { requestToken: 'ui-test', generateUrl: s => s }
        const data = { used: 0, limit: 5368709120, address: 'alex@example.org', sso: true, passwords: [], aliases: [], prefix: 'nc-1234567890123456-' }
        window.confirm = () => window.approved
        window.requests = []
        window.fetch = async (url, opts) => {
            if (opts.headers.requesttoken !== 'ui-test' || opts.cache !== 'no-store') throw Error('missing protection')
            if (url.endsWith('overview')) return Response.json(window.offline ? { message: 'Unavailable' } : data, { status: window.offline ? 409 : 200 })
            const p = JSON.parse(opts.body)
            window.requests.push(p)
            if (p.value === 'expired') return Response.json({}, { status: 403 })
            if (p.action === 'revoke') {
                data[p.kind] = []
                return Response.json({ revoked: true })
            }
            if (p.kind === 'passwords') {
                data.passwords = [{ name: p.value, ref: 'a', active: true }]
                return Response.json({ secret: 'example'.repeat(7) })
            }
            data.aliases = [{ name: data.prefix + p.value + '@example.org', ref: 'b', active: true }]
            return Response.json({ alias: data.aliases[0].name })
        }
    })
    await page.addScriptTag({ path: path.join(cwd, 'mailcow_integration/js/personal.js') })
    const refresh = page.locator('[data-refresh]')
    const ready = () => page.waitForFunction(() => document.getElementById('mailcow-dashboard').getAttribute('aria-busy') === null)
    await ready()
    assert.match(await page.locator('[data-size]').innerText(), /0 B \/ 5 GiB/)
    const pw = page.locator('[data-kind="passwords"]')
    const alias = page.locator('[data-kind="aliases"]')
    const submit = pw.locator('form button')
    await pw.locator('input').fill('expired')
    await submit.click()
    await ready()
    assert.equal(await page.locator('[data-feedback]').innerText(), await page.locator('#mailcow-dashboard').getAttribute('data-confirm'))
    await pw.locator('input').fill('Gmail')
    await submit.click()
    await ready()
    assert.ok(await submit.isDisabled())
    assert.equal(await pw.locator('code').innerText(), 'example'.repeat(7))
    await alias.locator('input').fill('shop')
    assert.match(await alias.locator('[data-preview]').innerText(), /-shop@example.org/)
    await alias.locator('form button').click()
    await ready()
    assert.match(await alias.locator('[data-list]').innerText(), /-shop@example.org/)
    for (const width of [320, 360, 540, 768, 1024, 1440, 1920]) {
        await page.setViewportSize({ width, height: 800 })
        assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, lang + ' overflow at ' + width)
    }
    await pw.locator('[data-hide]').click()
    assert.equal(await pw.locator('code').textContent(), '')
    await pw.locator('[data-list] button').click()
    assert.equal(await page.evaluate(() => requests.length), 3)
    await page.evaluate(() => { window.approved = true })
    await pw.locator('[data-list] button').click()
    await ready()
    assert.equal(await pw.locator('[data-list] button').count(), 0)
    await alias.locator('[data-list] button').click()
    await ready()
    assert.equal(await alias.locator('[data-list] button').count(), 0)
    await pw.locator('input').fill('Thunderbird')
    await submit.click()
    await ready()
    await page.evaluate(() => { window.dispatchEvent(new Event('pagehide')); window.offline = true })
    assert.equal(await pw.locator('code').textContent(), '')
    await refresh.click()
    await ready()
    assert.equal(await submit.isVisible(), false)
    assert.equal(await page.locator('[data-feedback]').innerText(), 'Unavailable')
    assert.deepEqual(errors, [])
    await page.close()
    console.log('PASS personal mailbox, secret cleanup, aliases, cancellation, permissions, offline and widths', lang)
}

;(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH })
    try {
        for (const lang of ['ru', 'en']) await test(browser, lang)
    } finally {
        await browser.close()
    }
})().catch(error => {
    console.error(error)
    process.exitCode = 1
})
