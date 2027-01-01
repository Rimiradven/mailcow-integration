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

function bindMailcowReport() {
    const button = document.getElementById('mailcow-report-check')
    if (!button) {
        return
    }
    const result = document.getElementById('mailcow-report-result')
    const rows = document.querySelectorAll('#mailcow-report tr[data-id]')
    button.addEventListener('click', async () => {
        button.disabled = true
        showMailcowFeedback(result, button.dataset.checking)
        let failed = false
        for (const row of rows) {
            const status = row.querySelector('[data-status]')
            try {
                const { ok, payload } = await postMailcowSettings('/report/' + encodeURIComponent(row.dataset.id), {})
                if (!ok || !Number.isInteger(payload.checkedAt)) {
                    status.textContent = payload.message || button.dataset.error
                    showMailcowHint(row, payload.hint || mailcowRequestHint())
                    failed = true
                    continue
                }
                status.textContent = payload.status
                showMailcowHint(row, payload.hint)
                row.querySelector('.mailcow-retry').hidden = !payload.canRetry
                if (payload.observed) {
                    showMailcowTime(row.querySelector('time'), payload.checkedAt)
                } else {
                    failed = true
                }
            } catch {
                status.textContent = button.dataset.error
                showMailcowHint(row, mailcowRequestHint())
                failed = true
            }
        }
        showMailcowFeedback(result, failed ? button.dataset.failed : button.dataset.complete, '', failed ? 'error' : '')
        button.disabled = false
    })
    for (const row of rows) {
        const route = '/report/' + encodeURIComponent(row.dataset.id)
        const retry = row.querySelector('.mailcow-retry')
        const history = row.querySelector('.mailcow-history')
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
