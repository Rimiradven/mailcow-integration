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
        result.classList.remove('mailcow-error')
        result.textContent = form.dataset.checking
        try {
            const { ok, payload } = await postMailcowSettings(route, settings)
            if (!ok || !Number.isInteger(payload.checkedAt)) {
                result.textContent = payload.message || form.dataset.failed
                result.classList.add('mailcow-error')
                return
            }
            showMailcowTime(checkedAt, payload.checkedAt)
            if (save) {
                form.elements.apiKey.value = ''
                form.elements.apiKey.placeholder = form.dataset.savedKey
            }
            result.textContent = payload.message
        } catch {
            result.textContent = form.dataset.failed
            result.classList.add('mailcow-error')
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
            result.textContent = payload.message || form.dataset.failed
            result.classList.toggle('mailcow-error', !ok)
            if (ok && typeof payload.url === 'string') {
                form.elements.url.value = payload.url
            }
        } catch {
            result.textContent = form.dataset.failed
            result.classList.add('mailcow-error')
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
        result.textContent = button.dataset.checking
        let failed = false
        for (const row of rows) {
            const status = row.querySelector('[data-status]')
            try {
                const { ok, payload } = await postMailcowSettings('/report/' + encodeURIComponent(row.dataset.id), {})
                if (!ok || !Number.isInteger(payload.checkedAt)) {
                    status.textContent = payload.message || button.dataset.error
                    failed = true
                    continue
                }
                status.textContent = payload.status
                if (payload.observed) {
                    showMailcowTime(row.querySelector('time'), payload.checkedAt)
                } else {
                    failed = true
                }
            } catch {
                status.textContent = button.dataset.error
                failed = true
            }
        }
        result.classList.toggle('mailcow-error', failed)
        result.textContent = failed ? button.dataset.failed : button.dataset.complete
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
                result.textContent = payload.message || button.dataset.error
                result.classList.toggle('mailcow-error', !ok)
                action.disabled = ok
            } catch {
                result.textContent = button.dataset.error
                result.classList.add('mailcow-error')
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
