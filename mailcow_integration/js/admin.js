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

function showMailcowFeedback(result, message, hint = '', failed = false) {
    result.querySelector('[data-message]').textContent = message
    result.classList.toggle('mailcow-error', failed)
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
    const controls = form.querySelectorAll('input, button[type="submit"]')
    form.addEventListener('submit', async (event) => {
        event.preventDefault()
        const save = event.submitter?.value === 'save'
        const route = '/connection' + (save ? '' : '/check')
        const settings = Object.fromEntries(new FormData(form))
        controls.forEach(control => { control.disabled = true })
        showMailcowFeedback(result, form.dataset.checking)
        try {
            const { ok, payload } = await postMailcowSettings(route, settings)
            if (!ok || !Number.isInteger(payload.checkedAt)) {
                showMailcowFeedback(result, payload.message || form.dataset.failed, payload.hint || mailcowRequestHint(), true)
                return
            }
            showMailcowTime(checkedAt, payload.checkedAt)
            if (save) {
                form.elements.apiKey.value = ''
                form.elements.apiKey.placeholder = form.dataset.savedKey
            }
            showMailcowFeedback(result, payload.message)
        } catch {
            showMailcowFeedback(result, form.dataset.failed, mailcowRequestHint(), true)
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
            showMailcowFeedback(result, payload.message || form.dataset.failed, ok ? '' : payload.hint || mailcowRequestHint(), !ok)
            if (ok && typeof payload.url === 'string') {
                form.elements.url.value = payload.url
            }
        } catch {
            showMailcowFeedback(result, form.dataset.failed, mailcowRequestHint(), true)
        } finally {
            button.disabled = false
        }
    })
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
        showMailcowFeedback(result, failed ? button.dataset.failed : button.dataset.complete, '', failed)
        button.disabled = false
    })
    for (const row of rows) {
        const action = row.querySelector('.mailcow-change-sso')
        action?.addEventListener('click', async () => {
            action.disabled = true
            try {
                const { ok, payload } = await postMailcowSettings('/report/' + encodeURIComponent(row.dataset.id) + '/sso', {
                    enable: action.dataset.enable === 'true',
                })
                showMailcowFeedback(result, payload.message || button.dataset.error, ok ? '' : payload.hint || mailcowRequestHint(), !ok)
                action.disabled = ok
            } catch {
                showMailcowFeedback(result, button.dataset.error, mailcowRequestHint(), true)
                action.disabled = false
            }
        })
    }
}

function bindMailcowSettings() {
    bindMailcowConnectionForm()
    bindMailcowForm('mailcow-webmail', '/webmail')
    bindMailcowForm('mailcow-sso', '/sso')
    bindMailcowReport()
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bindMailcowSettings)
} else {
    bindMailcowSettings()
}
