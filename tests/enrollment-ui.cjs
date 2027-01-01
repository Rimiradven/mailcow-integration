// Run with Node.js and Playwright installed. Uses the real template and JS, no server.
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')
const { chromium } = require('playwright')

async function test(browser) {
    const app = path.resolve(__dirname, '../mailcow_integration')
    const template = fs.readFileSync(path.join(app, 'templates/admin.php'), 'utf8')
    const form = template.match(/<form id="mailcow-enrollment-form"[\s\S]*?<\/form>/)[0]
    const page = await browser.newPage()
    page.setDefaultTimeout(4000)
    const errors = []
    page.on('pageerror', error => errors.push(error.message))
    await page.setContent(form.replace(/<\?php[\s\S]*?\?>/g, 'label'))
    await page.evaluate(() => {
        window.OC = { generateUrl: url => url }
        window.requests = []
        window.fetch = async (url, options) => {
            const data = JSON.parse(options.body)
            if (url.endsWith('/preview')) {
                if (data.page === 2) throw new Error('test preview failure')
                const rows = ['one', 'two', 'three'].map(name => ({
                    uid: data.page + name, address: name + '@example.org', quota: 5120, ready: true, label: 'ready',
                }))
                return Response.json({ rows, hasNext: true })
            }
            requests.push(data.uid)
            if (requests.length === 1) await new Promise(resolve => { window.resume = resolve })
            const failed = requests.length === 2
            return Response.json({ message: failed ? 'failed' : 'created' }, { status: failed ? 503 : 200 })
        }
    })
    await page.addScriptTag({ path: path.join(app, 'js/admin.js') })
    const inputs = page.locator('tbody input')
    const apply = page.locator('[data-enroll]')
    const next = page.locator('[data-page="1"]')
    const previous = page.locator('[data-page="-1"]')
    await page.locator('button[type=submit]').click()
    await next.click()
    await page.waitForSelector('input[aria-label="1one"]')
    await inputs.nth(0).check()
    await inputs.nth(1).check()
    await apply.click()
    assert.ok(await inputs.nth(2).isDisabled())
    assert.ok(await next.isDisabled())
    await page.evaluate(() => window.resume())
    await page.waitForSelector('[data-enroll]:enabled')
    assert.ok(await inputs.nth(0).isDisabled())
    assert.ok(await inputs.nth(1).isChecked())
    await apply.click()
    assert.deepEqual(await page.evaluate(() => requests), ['1one', '1two', '1two'])
    await page.waitForSelector('[data-page="1"]:enabled')
    assert.ok(await inputs.nth(2).isEnabled())
    await next.click()
    await page.waitForSelector('[data-page="-1"]:enabled')
    assert.match(await page.locator('tbody').innerText(), /1one/)
    await previous.click()
    await page.waitForSelector('input[aria-label="0one"]')
    assert.match(await page.locator('tbody').innerText(), /0one/)
    assert.ok(await previous.isDisabled())
    assert.deepEqual(errors, [])
    console.log('PASS enrollment pagination, partial failure, selection locking and retry')
}

chromium.launch({ executablePath: process.env.CHROMIUM_PATH })
    .then(async browser => {
        try {
            await test(browser)
        } finally {
            await browser.close()
        }
    }).catch(error => {
        console.error(error)
        process.exitCode = 1
    })
