// Node.js + Playwright, PHP CLI. No requests to a real server.
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const path = require('node:path')
const { chromium } = require('playwright')
const cwd = path.resolve(__dirname, '..')

async function test(browser) {
    const page = await browser.newPage({ viewport: { width: 360, height: 800 } })
    page.setDefaultTimeout(4500)
    const errors = []
    page.on('pageerror', e => errors.push(e.message))
    await page.setContent(execFileSync(process.env.PHP_BINARY || 'php', ['tests/layout.php', 'ru', 'sso'], { cwd, encoding: 'utf8' }))
    await page.addStyleTag({ path: path.join(cwd, 'mailcow_integration/css/admin.css') })
    await page.evaluate(() => {
        window.OC = { generateUrl: url => url }
        window.calls = []
        window.fetch = async (url, opts) => {
            const args = JSON.parse(opts.body)
            window.calls.push([url.split('/admin/')[1], args])
            if (url.endsWith('/check-ids')) return Response.json({ ids: args.after ? [] : ['1', '2'] })
            if (url.endsWith('/summary')) return Response.json({ total: 2, active: 2, disabled: 0, measured: 1, used: 0, attention: 0, full: 0 })
            if (url.endsWith('/quota')) {
                if (args.quota === 6000) return Response.json({ message: 'Conflict' }, { status: 409 })
                return Response.json({ used: 0, limit: args.quota * 1048576, checkedAt: 1700000000, message: 'Changed' })
            }
            if (window.hold) await new Promise(resolve => { window.resume = resolve })
            return Response.json({ checkedAt: 1700000000, status: 'Active', observed: true, editable: true, limit: 5368709120, used: 0, issue: '', hint: '' })
        }
    })
    await page.addScriptTag({ path: path.join(cwd, 'mailcow_integration/js/admin.js') })
    const review = page.locator('[data-review-all]')
    const ready = () => page.waitForSelector('[data-review-all]:enabled')
    await review.click()
    await ready()
    assert.deepEqual(await page.evaluate(() => calls.map(c => c[0])), ['check-ids', 'report/1', 'report/2', 'check-ids', 'summary'])
    assert.equal(await page.locator('[data-count=used]').innerText(), '0 B')
    await page.locator('.mailcow-quota summary').click()
    const input = page.locator('.mailcow-quota input')
    const submit = page.locator('.mailcow-quota button')
    await input.fill('6000')
    await submit.click()
    await ready()
    assert.equal(await page.locator('[data-quota-message]').innerText(), 'Conflict')
    await input.fill('6144')
    await submit.click()
    await ready()
    assert.match(await page.locator('[data-storage]').innerText(), /6 GiB/)
    assert.deepEqual(await page.evaluate(() => calls.filter(c => c[0].endsWith('quota')).at(-1)[1]), { quota: 6144, expectedBytes: 5368709120 })
    await page.evaluate(() => { window.hold = true; window.calls = [] })
    await review.click()
    await page.waitForFunction(() => !!window.resume)
    await page.locator('[data-stop-review]').click()
    await page.evaluate(() => window.resume())
    await ready()
    assert.deepEqual(await page.evaluate(() => calls.map(c => c[0])), ['check-ids', 'report/1', 'summary'])
    assert.deepEqual(errors, [])
    console.log('PASS report pagination, zero usage, quota errors, confirmation and stopping')
}

;(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH })
    try {
        await test(browser)
    } finally {
        await browser.close()
    }
})().catch(error => {
    console.error(error)
    process.exitCode = 1
})
