// Run from the repository with PHP, Node.js and Playwright installed.
const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const path = require('node:path')
const { chromium } = require('playwright')
const cwd = path.resolve(__dirname, '..')

async function check(browser, lang, mode) {
    const page = await browser.newPage()
    page.setDefaultTimeout(4000)
    const errors = []
    page.on('pageerror', e => errors.push(e.message))
    const html = execFileSync(process.env.PHP_BINARY || 'php', ['tests/layout.php', lang, mode], { cwd, encoding: 'utf8' })
    await page.setContent(html)
    // Reproduce theme defaults and the space taken by the settings panel.
    await page.addStyleTag({ content: `
        body { font: 15px/1.5 Arial; margin: 0 38px }
        input, button, select { margin: 3px; min-height: 34px; padding: 6px 12px }
        input { width: 130px }
        tr { white-space: nowrap }
        dl { display: flex }
        dt { width: 130px; text-align: end }
        dt, dd { padding: 12px; white-space: nowrap }
    ` })
    await page.addStyleTag({ path: path.join(cwd, 'mailcow_integration/css/admin.css') })
    await page.evaluate(() => {
        window.OC = { generateUrl: url => url }
        window.fetch = async url => {
            const long = 'long'.repeat(30)
            if (url.endsWith('/preview')) return Response.json({ rows: [
                { ready: true, uid: long, address: long + '@example.org', quota: 1048576, label: 'ready' },
            ], hasNext: true })
            if (url.endsWith('/history')) return Response.json({ entries: [{ attemptedAt: 1700000000, desired: "active", reason: long }] })
            throw Error('Unexpected request')
        }
    })
    await page.addScriptTag({ path: path.join(cwd, 'mailcow_integration/js/admin.js') })
    await page.locator('[data-add-rule]').click()
    await page.locator('#mailcow-enrollment-form button[type=submit]').click()
    await page.waitForSelector('[data-enrollment-preview] tbody input')
    for (const summary of await page.locator('.mailcow-guide summary, .mailcow-history summary, .mailcow-quota summary').all()) await summary.click()
    await page.waitForSelector('[data-history-entries] li')
    assert.equal(await page.locator('#mailcow-rules tbody tr').count(), 2)
    assert.equal(await page.locator('#mailcow-report tbody tr > *').count(), mode === 'sso' ? 6 : 5)

    for (const width of [320, 360, 540, 768, 1024, 1100, 1440, 1920]) {
        await page.setViewportSize({ width, height: 850 })
        const problems = await page.evaluate(() => {
            const issues = []
            for (const e of document.querySelectorAll('section, form, details, .mailcow-table-wrap, tbody td, tbody th, button, dl, dt, dd')) {
                if (e.clientWidth && e.scrollWidth > e.clientWidth + 1) issues.push(e.id || e.outerHTML.slice(0, 70))
            }
            for (const row of document.querySelectorAll('tbody tr')) {
                const compact = row.closest('.mailcow-table-wrap').clientWidth <= 62 * 16
                if ((getComputedStyle(row).display === 'grid') !== compact) issues.push('layout')
                for (const cell of row.cells) {
                    const title = row.closest('table').tHead.rows[0].cells[cell.cellIndex].textContent.trim()
                    if (!title || cell.dataset.mailcowLabel !== title) issues.push('label')
                    if (compact && (cell.clientWidth < 200 || getComputedStyle(cell, '::before').display !== 'block')) issues.push('narrow cell')
                }
            }
            for (const dt of document.querySelectorAll('dt')) {
                if (getComputedStyle(dt).textAlign !== 'start' || dt.getBoundingClientRect().bottom > dt.nextElementSibling.getBoundingClientRect().top) issues.push('endpoint')
            }
            return issues
        })
        assert.deepEqual(problems, [], lang + ' ' + mode + ' ' + width + ' ' + JSON.stringify(problems))
    }
    await page.locator('[data-remove-rule]').last().click()
    assert.equal(await page.locator('#mailcow-rules tbody tr').count(), 1)
    assert.deepEqual(errors, [])
    await page.close()
    console.log('PASS admin layout', lang, mode)
}

;(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROMIUM_PATH })
    try {
        for (const lang of ['ru', 'en']) for (const mode of ['sso', 'local']) await check(browser, lang, mode)
    } finally {
        await browser.close()
    }
})().catch(error => {
    console.error(error)
    process.exitCode = 1
})
