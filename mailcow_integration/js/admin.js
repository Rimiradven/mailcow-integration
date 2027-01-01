async function postMailcowSettings(route, settings) {
    const response = await fetch(OC.generateUrl('/apps/mailcow_integration/admin' + route), {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            requesttoken: OC.requestToken,
        },
        body: JSON.stringify(settings),
    })
    return { ok: response.ok, payload: await response.json() }
}

function showMailcowHint(element, message) {
    const hint = element.querySelector('[data-hint]')
    hint.textContent = typeof message === 'string' ? message : ''
    hint.hidden = hint.textContent === ''
}

function showMailcowFeedback(result, message, hint = '', state = '') {
    result.querySelector('[data-message]').textContent = message
    result.classList.toggle('mailcow-error', state === 'error')
    result.classList.toggle('mailcow-success', state === 'success')
    showMailcowHint(result, hint)
}

function mailcowRequestHint() {
    return document.getElementById('mailcow-connection').dataset.requestHint
}

function showMailcowTime(element, checkedAt) {
    const time = new Date(checkedAt * 1000)
    element.dateTime = time.toISOString()
    element.textContent = time.toLocaleString()
}

function bindMailcowConnectionForm() {
    const form = document.getElementById('mailcow-connection-form')
    if (!form) {
        return
    }

    const result = document.getElementById('mailcow-connection-result')
    const checkedAt = document.getElementById('mailcow-checked-at')
    const diagnostics = document.getElementById('mailcow-diagnostics')
    const list = diagnostics.querySelector('ul')
    let report
    diagnostics.querySelector('[data-download]').addEventListener('click', () => {
        if (!report) {
            return
        }
        const url = URL.createObjectURL(new Blob([JSON.stringify(report, null, 2)], { type: 'application/json' }))
        const link = document.createElement('a')
        link.href = url
        link.download = 'mailcow-connection-diagnostics.json'
        link.click()
        setTimeout(() => URL.revokeObjectURL(url), 1000)
    })
    const controls = form.querySelectorAll('input, button[type="submit"]')
    form.addEventListener('submit', async (event) => {
        event.preventDefault()
        const save = event.submitter?.value === 'save'
        const route = '/connection' + (save ? '' : '/check')
        const settings = Object.fromEntries(new FormData(form))
        controls.forEach(control => { control.disabled = true })
        diagnostics.hidden = true
        report = undefined
        showMailcowFeedback(result, form.dataset.checking)
        try {
            const { ok, payload } = await postMailcowSettings(route, settings)
            if (Array.isArray(payload.diagnostics?.steps)) {
                report = payload.diagnostics
                list.replaceChildren(...report.steps.map(step => {
                    const item = document.createElement('li')
                    item.textContent = step.label + ' · ' + step.result
                    return item
                }))
                diagnostics.hidden = false
                diagnostics.open = !ok
            }
            if (!ok || !Number.isInteger(payload.checkedAt)) {
                showMailcowFeedback(result, payload.message || form.dataset.failed, payload.hint || mailcowRequestHint(), 'error')
                return
            }
            showMailcowTime(checkedAt, payload.checkedAt)
            if (save) {
                form.elements.apiKey.value = ''
                form.elements.apiKey.placeholder = form.dataset.savedKey
            }
            showMailcowFeedback(result, payload.message, '', 'success')
        } catch {
            showMailcowFeedback(result, form.dataset.failed, mailcowRequestHint(), 'error')
        } finally {
            controls.forEach(control => { control.disabled = false })
        }
    })
}

function bindMailcowForm(id, route) {
    const form = document.getElementById(id + '-form')
    if (!form) {
        return
    }
    const result = document.getElementById(id + '-result')
    const button = form.querySelector('button')
    form.addEventListener('submit', async (event) => {
        event.preventDefault()
        button.disabled = true
        try {
            const { ok, payload } = await postMailcowSettings(route, Object.fromEntries(new FormData(form)))
            showMailcowFeedback(result, payload.message || form.dataset.failed, ok ? '' : payload.hint || mailcowRequestHint(), ok ? '' : 'error')
            if (ok && typeof payload.url === 'string') {
                form.elements.url.value = payload.url
            }
        } catch {
            showMailcowFeedback(result, form.dataset.failed, mailcowRequestHint(), 'error')
        } finally {
            button.disabled = false
        }
    })
}

async function showMailcowHistory(details, route, fallback) {
    const result = details.querySelector('[data-history-result]')
    const list = details.querySelector('[data-history-entries]')
    try {
        const { ok, payload } = await postMailcowSettings(route + '/history', {})
        if (!ok) {
            result.textContent = payload.message || fallback
            return
        }
        const entries = payload.entries.map(entry => {
            const item = document.createElement('li')
            const attemptedAt = new Date(entry.attemptedAt * 1000).toLocaleString()
            const lines = [attemptedAt, entry.source, details.dataset.desired + ' · ' + entry.desired, entry.status, entry.reason]
            if (entry.nextAt) {
                lines.push(details.dataset.next + ' · ' + new Date(entry.nextAt * 1000).toLocaleString())
            }
            item.textContent = lines.filter(Boolean).join(' · ')
            return item
        })
        list.replaceChildren(...entries)
        result.textContent = entries.length === 0 ? details.dataset.empty : ''
    } catch {
        result.textContent = fallback
    }
}

// Reuse the translated table headings, including the optional SSO column.
function labelMailcowRow(row) {
    const headers = row.closest('table').tHead.rows[0].cells
    for (const cell of row.cells) {
        cell.dataset.mailcowLabel = headers[cell.cellIndex].textContent.trim()
    }
}

function bindMailcowEnrollment() {
    const form = document.getElementById('mailcow-enrollment-form')
    if (!form) {
        return
    }
    const result = document.getElementById('mailcow-enrollment-result')
    const body = form.querySelector('tbody')
    const actions = form.querySelector('[data-enrollment-actions]')
    const table = form.querySelector('[data-enrollment-preview]')
    const previous = form.querySelector('[data-page="-1"]')
    const next = form.querySelector('[data-page="1"]')
    const apply = form.querySelector('[data-enroll]')
    const submit = form.querySelector('button[type="submit"]')
    const feedback = (message, failed = false) => showMailcowFeedback(result, message, '', failed ? 'error' : '')
    let rows = []
    let page = 0
    let search = ''
    let hasNext = false
    let busy = false

    function updateControls() {
        submit.disabled = busy
        form.elements.search.disabled = busy
        previous.disabled = busy || page === 0
        next.disabled = busy || !hasNext
        apply.disabled = busy || !body.querySelector('input:checked:not(:disabled)')
    }

    async function preview(requestedPage, query) {
        if (busy) return
        busy = true
        updateControls()
        feedback('')
        try {
            const { ok, payload } = await postMailcowSettings('/enrollment/preview', { search: query, page: requestedPage })
            if (!ok) {
                feedback(payload.message || form.dataset.failed, true)
                return
            }
            page = requestedPage
            search = query
            hasNext = payload.hasNext
            rows = payload.rows
            body.replaceChildren()
            table.hidden = rows.length === 0
            actions.hidden = rows.length === 0 && page === 0
            if (rows.length === 0) {
                feedback(form.dataset.empty)
            }
            for (const [index, row] of rows.entries()) {
                const line = body.insertRow()
                const user = line.insertCell()
                if (row.ready) {
                    const select = document.createElement('input')
                    select.type = 'checkbox'
                    select.dataset.index = index
                    select.setAttribute('aria-label', row.uid)
                    user.append(select)
                }
                user.append(document.createTextNode(row.uid))
                line.insertCell().textContent = row.address
                line.insertCell().textContent = row.quota || '—'
                line.insertCell().textContent = row.label
                labelMailcowRow(line)
            }
        } catch {
            feedback(form.dataset.failed, true)
        } finally {
            form.elements.search.value = search
            busy = false
            updateControls()
        }
    }

    form.addEventListener('submit', event => {
        event.preventDefault()
        preview(0, form.elements.search.value)
    })
    for (const control of [previous, next]) {
        control.addEventListener('click', () => {
            preview(page + Number(control.dataset.page), search)
        })
    }
    body.addEventListener('change', updateControls)
    apply.addEventListener('click', async () => {
        if (busy) return
        busy = true
        updateControls()
        const inputs = body.querySelectorAll('input:not(:disabled)')
        const selected = Array.from(inputs).filter(input => input.checked)
        inputs.forEach(input => { input.disabled = true })
        try {
            for (const input of selected) {
                const row = rows[Number(input.dataset.index)]
                const status = input.closest('tr').lastElementChild
                try {
                    const { ok, payload } = await postMailcowSettings('/enrollment', { uid: row.uid, address: row.address, quota: row.quota })
                    status.textContent = payload.message || form.dataset.failed
                    if (ok) {
                        row.ready = false
                        input.checked = false
                    }
                } catch {
                    status.textContent = form.dataset.failed
                }
            }
        } finally {
            inputs.forEach(input => { input.disabled = !rows[Number(input.dataset.index)].ready })
            busy = false
            updateControls()
        }
    })
}

function bindMailcowRules() {
    const form = document.getElementById('mailcow-rules-form')
    if (!form) {
        return
    }
    const body = form.querySelector('tbody')
    const add = form.querySelector('[data-add-rule]')
    const save = form.querySelector('button[type="submit"]')
    const result = document.getElementById('mailcow-rules-result')
    const limit = Number(form.dataset.limit)
    const refresh = () => { add.disabled = body.rows.length >= limit }
    add.addEventListener('click', () => {
        body.append(form.querySelector('template').content.cloneNode(true))
        labelMailcowRow(body.lastElementChild)
        body.lastElementChild.querySelector('[data-group]').focus()
        refresh()
    })
    body.addEventListener('click', event => {
        const remove = event.target.closest('[data-remove-rule]')
        if (remove) {
            remove.closest('tr').remove()
            refresh()
        }
    })
    form.addEventListener('submit', async event => {
        event.preventDefault()
        const rules = Array.from(body.rows, row => ({
            group: row.querySelector('[data-group]').value.trim(),
            domain: row.querySelector('[data-domain]').value.trim(),
            quota: row.querySelector('[data-quota]').valueAsNumber,
        }))
        save.disabled = true
        try {
            const { ok, payload } = await postMailcowSettings('/enrollment/rules', { rules, restricted: form.elements.restricted.checked })
            showMailcowFeedback(result, payload.message || form.dataset.failed, '', ok ? '' : 'error')
        } catch {
            showMailcowFeedback(result, form.dataset.failed, mailcowRequestHint(), 'error')
        } finally {
            save.disabled = false
        }
    })
    refresh()
}

function mailcowSize(bytes) {
    const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB']
    let unit = 0
    while (bytes >= 1024 && unit < units.length - 1) {
        bytes /= 1024
        unit++
    }
    return bytes.toLocaleString(undefined, { maximumFractionDigits: 2 }) + ' ' + units[unit]
}

function bindMailcowReport() {
    const summary = document.querySelector('#mailcow-report .mailcow-summary')
    if (!summary) return
    const total = document.querySelector('#mailcow-report [data-total]')
    const measured = document.querySelector('#mailcow-report [data-measured]')
    const used = summary.querySelector('[data-count="used"]')
    function renderTotal(bytes) {
        used.textContent = Number(measured.textContent) ? mailcowSize(Number(bytes)) : '—'
    }
    renderTotal(summary.dataset.used)
    const button = document.getElementById('mailcow-report-check')
    if (!button) return
    const result = document.getElementById('mailcow-report-result')
    const rows = document.querySelectorAll('#mailcow-report tr[data-id]')
    const visible = new Map(Array.from(rows, row => [row.dataset.id, row]))
    const all = document.querySelector('#mailcow-report [data-review-all]')
    const stop = document.querySelector('#mailcow-report [data-stop-review]')
    const filtered = document.querySelector('[name="mailcowFilter"]').value !== 'all'
    let stopped = false

    async function refreshSummary() {
        const { ok, payload } = await postMailcowSettings('/summary', {})
        if (!ok) throw new Error('summary')
        for (const value of summary.querySelectorAll('[data-count]')) {
            if (value !== used) value.textContent = payload[value.dataset.count]
        }
        total.textContent = payload.total
        measured.textContent = payload.measured
        renderTotal(payload.used)
    }

    function storage(row, bytes, limit, editable) {
        const box = row.querySelector('.mailcow-usage')
        const meter = box.querySelector('meter')
        const label = box.querySelector('[data-storage]')
        const editor = row.querySelector('.mailcow-quota')
        const input = editor.querySelector('input')
        box.dataset.limit = limit
        const known = bytes >= 0 && limit >= 0
        editor.hidden = !known || !editable || !Number.isSafeInteger(limit)
        meter.hidden = !known || limit === 0
        if (!known) {
            label.textContent = summary.dataset.unknown
            return
        }
        const percent = limit ? Math.floor(100 * bytes / limit) : 0
        label.textContent = mailcowSize(bytes) + ' / ' + (limit ? mailcowSize(limit) + ' · ' + percent + '%' : summary.dataset.unlimited)
        meter.value = Math.min(100, percent)
        input.min = Math.max(1, Math.ceil(bytes / 1048576))
        input.value = limit ? Math.ceil(limit / 1048576) : ''
    }

    async function check(id) {
        const row = visible.get(id)
        try {
            const { ok, payload } = await postMailcowSettings('/report/' + encodeURIComponent(id), {})
            if (!ok || !Number.isInteger(payload.checkedAt)) throw new Error('report')
            if (row) {
                row.querySelector('[data-status]').textContent = payload.status
                row.querySelector('[data-issue]').textContent = payload.issue
                row.querySelector('[data-quota-message]').textContent = ''
                showMailcowHint(row, payload.hint)
                row.querySelector('.mailcow-retry').hidden = !payload.canRetry
                storage(row, payload.used, payload.limit, payload.editable)
                if (payload.observed) showMailcowTime(row.querySelector('time'), payload.checkedAt)
            }
            return payload.observed
        } catch {
            if (row) {
                row.querySelector('[data-status]').textContent = button.dataset.error
                showMailcowHint(row, mailcowRequestHint())
                storage(row, -1, -1, false)
            }
            return false
        }
    }

    async function review(everyone) {
        let count = 0
        let failed = false
        let after = ''
        stopped = false
        button.disabled = all.disabled = true
        for (const row of rows) row.querySelector('.mailcow-quota button').disabled = true
        stop.hidden = false
        showMailcowFeedback(result, button.dataset.checking)
        try {
            do {
                let ids = [...visible.keys()]
                if (everyone) {
                    const { ok, payload } = await postMailcowSettings('/check-ids', { after })
                    if (!ok || !Array.isArray(payload.ids)) throw new Error('ids')
                    ids = payload.ids
                }
                if (!ids.length) break
                for (const id of ids) {
                    if (stopped) break
                    if (!await check(id)) failed = true
                    after = id
                    showMailcowFeedback(result, button.dataset.checking + ' ' + (++count) + ' / ' + (everyone ? total.textContent : rows.length))
                }
            } while (everyone && !stopped)
            await refreshSummary()
            const message = stopped ? result.dataset.stopped : (failed ? button.dataset.failed : button.dataset.complete)
            showMailcowFeedback(result, message + ' (' + count + ')', filtered ? result.dataset.refresh : '', failed ? 'error' : '')
        } catch {
            showMailcowFeedback(result, button.dataset.failed, mailcowRequestHint(), 'error')
        } finally {
            button.disabled = all.disabled = false
            for (const row of rows) row.querySelector('.mailcow-quota button').disabled = false
            stop.hidden = true
        }
    }
    button.addEventListener('click', () => review(false))
    all.addEventListener('click', () => review(true))
    stop.addEventListener('click', () => { stopped = true })
    for (const row of rows) {
        const route = '/report/' + encodeURIComponent(row.dataset.id)
        const retry = row.querySelector('.mailcow-retry')
        const history = row.querySelector('.mailcow-history')
        const box = row.querySelector('.mailcow-usage')
        const editor = row.querySelector('.mailcow-quota')
        const form = editor.querySelector('form')
        const message = row.querySelector('[data-quota-message]')
        storage(row, Number(box.dataset.used), Number(box.dataset.limit), !editor.hidden)
        form.addEventListener('submit', async event => {
            event.preventDefault()
            const apply = form.querySelector('button')
            if (apply.disabled || editor.hidden || button.disabled) return
            apply.disabled = button.disabled = all.disabled = true
            message.textContent = ''
            try {
                const { ok, payload } = await postMailcowSettings(route + '/quota', {
                    quota: form.elements.quota.valueAsNumber, expectedBytes: Number(box.dataset.limit),
                })
                message.textContent = payload.message || button.dataset.error
                if (ok) {
                    storage(row, payload.used, payload.limit, true)
                    row.querySelector('[data-issue]').textContent = ''
                    editor.open = false
                    showMailcowTime(row.querySelector('time'), payload.checkedAt)
                    if (history.open) await showMailcowHistory(history, route, button.dataset.error)
                    await refreshSummary()
                }
            } catch {
                message.textContent = mailcowRequestHint()
            } finally {
                apply.disabled = button.disabled = all.disabled = false
            }
        })
        history.addEventListener('toggle', () => {
            if (history.open) {
                showMailcowHistory(history, route, button.dataset.error)
            }
        })
        retry.addEventListener('click', async () => {
            retry.disabled = true
            try {
                const { ok, payload } = await postMailcowSettings(route + '/retry', {})
                showMailcowFeedback(result, payload.message || button.dataset.error, payload.hint, ok ? '' : 'error')
                if (ok) {
                    row.querySelector('[data-status]').textContent = payload.status
                    showMailcowHint(row, payload.hint)
                    retry.hidden = !payload.canRetry
                    storage(row, -1, -1, false)
                    await refreshSummary()
                    if (payload.checkedAt) {
                        showMailcowTime(row.querySelector('time'), payload.checkedAt)
                    }
                    if (history.open) {
                        await showMailcowHistory(history, route, button.dataset.error)
                    }
                }
            } catch {
                showMailcowFeedback(result, button.dataset.error, mailcowRequestHint(), 'error')
            } finally {
                retry.disabled = false
            }
        })
        const action = row.querySelector('.mailcow-change-sso')
        action?.addEventListener('click', async () => {
            action.disabled = true
            try {
                const { ok, payload } = await postMailcowSettings(route + '/sso', {
                    enable: action.dataset.enable === 'true',
                })
                showMailcowFeedback(result, payload.message || button.dataset.error, ok ? '' : payload.hint || mailcowRequestHint(), ok ? '' : 'error')
                action.disabled = ok
            } catch {
                showMailcowFeedback(result, button.dataset.error, mailcowRequestHint(), 'error')
                action.disabled = false
            }
        })
    }
}

function bindMailcowSettings() {
    for (const table of document.querySelectorAll('.mailcow-table-wrap table')) {
        for (const row of table.tBodies[0].rows) {
            labelMailcowRow(row)
        }
        table.classList.add('mailcow-responsive')
    }
    bindMailcowConnectionForm()
    bindMailcowForm('mailcow-webmail', '/webmail')
    bindMailcowForm('mailcow-clients', '/clients')
    bindMailcowForm('mailcow-sso', '/sso')
    bindMailcowReport()
    bindMailcowEnrollment()
    bindMailcowRules()
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindMailcowSettings)
} else {
    bindMailcowSettings()
}
