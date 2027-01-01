(() => {
    'use strict'
    function start() {
        const root = document.getElementById('mailcow-dashboard')
        if (!root || root.dataset.ready) return
        root.dataset.ready = '1'
        const controls = [...root.querySelectorAll('[data-kind]')]
        const feedback = root.querySelector('[data-feedback]')
        const refresh = root.querySelector('[data-refresh]')
        const result = root.querySelector('[data-result]')
        const copy = root.querySelector('[data-copy]')
        const copyText = copy?.textContent
        let busy = false
        let timer
        function clearSecret() {
            if (!result) return
            clearTimeout(timer)
            result.hidden = true
            if (!busy) result.closest('section').querySelector('button[type="submit"]').disabled = false
            result.querySelector('code').textContent = ''
            copy.textContent = copyText
        }
        window.addEventListener('pagehide', clearSecret)
        root.querySelector('[data-hide]')?.addEventListener('click', clearSecret)
        copy?.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(result.querySelector('code').textContent)
                copy.textContent = copy.dataset.done
            } catch {
                copy.textContent = copy.dataset.manual
            }
        })
        function size(value) {
            if (value < 0) return root.dataset.unknown
            const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB']
            let index = 0
            while (value >= 1024 && index < units.length - 1) {
                value /= 1024
                index++
            }
            return value.toLocaleString(undefined, { maximumFractionDigits: 2 }) + ' ' + units[index]
        }
        async function post(route, data) {
            const response = await fetch(OC.generateUrl('/apps/mailcow_integration/personal/' + route), {
                method: 'POST', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', requesttoken: OC.requestToken },
                body: JSON.stringify(data),
            })
            const payload = await response.json()
            if (response.ok) return payload
            if (response.status === 403 && !payload.personalError) {
                return { error: root.dataset.confirm }
            }
            return { error: payload.message || root.dataset.error }
        }
        function render(control, data) {
            const kind = control.dataset.kind
            const form = control.querySelector('form')
            const list = control.querySelector('[data-list]')
            const items = data[kind]
            form.hidden = !Array.isArray(items) || items.length >= 10
            list.replaceChildren()
            if (!Array.isArray(items)) {
                list.textContent = control.dataset.unavailable
                return
            }
            if (kind === 'aliases') {
                const input = form.elements.label
                input.oninput = () => {
                    control.querySelector('[data-preview]').textContent = data.prefix +
                        (input.value.trim().toLowerCase() || input.placeholder) + '@' + data.address.split('@')[1]
                }
                input.oninput()
            }
            if (!items.length) list.textContent = control.dataset.empty
            for (const item of items) {
                const row = document.createElement('div')
                row.className = 'mc-fields'
                const name = document.createElement('span')
                name.textContent = item.name + (item.active ? '' : ' · ' + control.dataset.inactive)
                const button = document.createElement('button')
                button.type = 'button'
                button.textContent = control.dataset.remove
                button.addEventListener('click', () => {
                    if (window.confirm(control.dataset.prompt + '\n' + item.name)) {
                        update({ kind, action: 'revoke', value: item.ref })
                    }
                })
                row.append(name, button)
                list.append(row)
            }
        }
        async function update(change) {
            if (busy) return
            busy = true
            root.setAttribute('aria-busy', 'true')
            for (const button of root.querySelectorAll('button:not([data-hide]):not([data-copy])')) button.disabled = true
            feedback.textContent = ''
            let confirmed = false
            try {
                if (change) {
                    if (change.kind === 'passwords') clearSecret()
                    const response = await post('manage', change)
                    if (response.error) {
                        feedback.textContent = response.error
                        return
                    }
                    confirmed = true
                    if (response.secret) {
                        clearSecret()
                        result.querySelector('code').textContent = response.secret
                        result.hidden = false
                        timer = setTimeout(clearSecret, 60000)
                    }
                    feedback.textContent = root.dataset.changed
                    if (change.action === 'create') {
                        controls.find(el => el.dataset.kind === change.kind).querySelector('form').reset()
                    }
                }
                const data = await post('overview', {})
                if (data.error) {
                    feedback.textContent = data.error
                    for (const control of controls) render(control, {})
                    return
                }
                const meter = root.querySelector('meter')
                meter.hidden = data.limit <= 0 || data.used < 0
                meter.value = meter.hidden ? 0 : Math.min(100, 100 * data.used / data.limit)
                root.querySelector('[data-size]').textContent = size(data.used) + ' / ' +
                    (data.limit === 0 ? root.dataset.unlimited : size(data.limit))
                root.querySelector('[data-auth]').textContent = ' · ' + (data.sso ? root.dataset.sso : root.dataset.local)
                for (const control of controls) render(control, data)
            } catch {
                feedback.textContent = change && !confirmed ? root.dataset.retry : root.dataset.error
                for (const control of controls) render(control, {})
            } finally {
                for (const button of root.querySelectorAll('button')) button.disabled = false
                if (result && !result.hidden) result.closest('section').querySelector('button[type="submit"]').disabled = true
                busy = false
                root.removeAttribute('aria-busy')
            }
        }
        refresh.addEventListener('click', () => update())
        for (const control of controls) {
            const form = control.querySelector('form')
            form.addEventListener('submit', event => {
                event.preventDefault()
                if (form.hidden || busy) return
                if (result && !result.hidden && control.dataset.kind === 'passwords') return
                update({ kind: control.dataset.kind, action: 'create', value: form.elements.label.value })
            })
        }
        update()
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start)
    else start()
})()
