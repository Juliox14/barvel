export function initializeBookingAuthentication(document, window, fetchImplementation = window.fetch.bind(window)) {
    const dialog = document.querySelector('[data-booking-auth-dialog]');
    if (!dialog || typeof dialog.showModal !== 'function') return;
    const frame = dialog.querySelector('[data-booking-auth-frame]');
    const status = dialog.querySelector('[data-booking-auth-status]');
    const notice = document.querySelector('[data-booking-auth-notice]');
    let opener;
    let closing = false;
    let syncing;
    let contentObserver;
    let scrollLock;
    const lockBackground = () => {
        if (scrollLock) return;
        const properties = ['position', 'top', 'left', 'width', 'overflow', 'paddingRight'];
        scrollLock = {
            x: window.scrollX, y: window.scrollY,
            styles: Object.fromEntries(properties.map((key) => [key, document.body.style[key]])),
        };
        const gutter = window.innerWidth - document.documentElement.clientWidth;
        const padding = parseFloat(window.getComputedStyle(document.body).paddingRight) || 0;
        Object.assign(document.body.style, {
            position: 'fixed', top: `-${scrollLock.y}px`, left: `-${scrollLock.x}px`,
            width: '100%', overflow: 'hidden', paddingRight: `${padding + gutter}px`,
        });
        document.documentElement.classList.add('bh-booking-auth-open');
    };
    const unlockBackground = () => {
        if (!scrollLock) return;
        const { x, y, styles } = scrollLock;
        Object.assign(document.body.style, styles);
        document.documentElement.classList.remove('bh-booking-auth-open');
        scrollLock = undefined;
        window.scrollTo(x, y);
    };
    const fitContent = () => {
        if (!dialog.open || frame.hidden) return;
        const card = frame.contentDocument?.querySelector('.bh-customer-auth-card');
        if (!card) return;
        const available = Math.max(1, (window.visualViewport?.height ?? window.innerHeight) - 32);
        frame.style.height = `${Math.min(Math.ceil(card.getBoundingClientRect().height), available)}px`;
    };
    window.addEventListener('resize', fitContent);
    window.visualViewport?.addEventListener('resize', fitContent);
    const nav = () => document.querySelector('[data-customer-state]');
    const identity = (node) => `${node?.dataset.customerId ?? ''}|${node?.dataset.customerVerified ?? ''}`;
    let lastIdentity = identity(nav());
    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content;
    const announce = (message) => {
        notice.textContent = message;
        notice.hidden = !message;
    };
    const refreshTokens = (source) => {
        const token = source.querySelector('meta[name="csrf-token"]')?.content;
        if (!token) return;
        document.querySelector('meta[name="csrf-token"]').content = token;
        document.querySelectorAll('input[name="_token"]').forEach((input) => { input.value = token; });
    };
    const close = () => {
        if (!dialog.open || closing) return;
        closing = true;
        dialog.dataset.closing = 'true';
        const delay = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 150;
        window.setTimeout(() => {
            dialog.close();
            contentObserver?.disconnect();
            unlockBackground();
            delete dialog.dataset.closing;
            closing = false;
            const target = opener?.isConnected ? opener : Array.from(nav().querySelectorAll('a')).find((link) => link.href === opener?.href) ?? nav().querySelector('a');
            target?.focus({ preventScroll: true });
        }, delay);
    };
    const restoreSummary = async () => {
        const form = document.querySelector('[data-booking-auth-resume]');
        if (!form) return;
        const button = form.querySelector('[type="submit"]');
        button.disabled = true;
        const payload = JSON.parse(form.dataset.bookingAuthResume);
        const response = await fetchImplementation(form.dataset.summaryUrl, {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: 'text/html', 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': csrf() },
            body: new URLSearchParams(payload),
        });
        if (!response.ok) throw new Error('Tu selección sigue guardada. Completa la verificación para actualizar el resumen.');
        const fresh = new window.DOMParser().parseFromString(await response.text(), 'text/html');
        const draft = fresh.querySelector('input[name="draft_id"]');
        if (!draft) throw new Error('No pudimos actualizar el resumen. Tu selección sigue guardada.');
        form.querySelector('[name="draft_id"]').value = draft.value;
        const details = fresh.querySelector('[data-booking-summary-details]');
        if (details) document.querySelector('[data-booking-summary-details]').replaceChildren(...details.childNodes);
        button.disabled = false;
    };
    const synchronize = async () => {
        if (syncing) return syncing;
        syncing = (async () => {
            const response = await fetchImplementation(dialog.dataset.bookingUrl, {
                credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'text/html' },
            });
            if (!response.ok) throw new Error('No pudimos actualizar tu sesión. Tu reserva sigue en esta página.');
            const fresh = new window.DOMParser().parseFromString(await response.text(), 'text/html');
            const freshNav = fresh.querySelector('[data-customer-state]');
            if (!freshNav) throw new Error('Vuelve a iniciar sesión para continuar. Tu selección sigue guardada.');
            refreshTokens(fresh);
            const changedIdentity = lastIdentity !== identity(freshNav);
            const current = nav();
            if (identity(current) !== identity(freshNav) || current.dataset.customerState !== freshNav.dataset.customerState) {
                current.replaceChildren(...freshNav.childNodes);
                Object.assign(current.dataset, freshNav.dataset);
            }
            const verified = freshNav.dataset.customerVerified === 'true';
            const form = document.querySelector('[data-public-booking]');
            if (changedIdentity && form) {
                const freshEmail = fresh.querySelector('[data-public-booking] [name="email"]');
                const email = form.querySelector('[name="email"]');
                if (verified && freshEmail && email) email.value = freshEmail.value;
                if (email) email.readOnly = verified;
                form.dataset.emailVerified = verified ? 'true' : 'false';
                document.dispatchEvent(new window.CustomEvent('booking:authentication-changed'));
            }
            if (changedIdentity && document.querySelector('[data-booking-auth-resume]')) await restoreSummary();
            lastIdentity = identity(freshNav);
            return freshNav;
        })().finally(() => { syncing = undefined; });
        return syncing;
    };
    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-booking-auth-open]');
        if (!trigger || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const url = new URL(trigger.href, window.location.href);
        if (url.origin !== window.location.origin) return;
        event.preventDefault();
        opener = trigger;
        frame.hidden = true;
        status.hidden = false;
        status.textContent = 'Cargando…';
        contentObserver?.disconnect();
        frame.style.removeProperty('height');
        frame.src = url.href;
        lockBackground();
        dialog.showModal();
    });
    dialog.querySelector('[data-booking-auth-close]').addEventListener('click', close);
    dialog.addEventListener('cancel', (event) => { event.preventDefault(); close(); });
    dialog.addEventListener('click', (event) => {
        const bounds = dialog.getBoundingClientRect();
        if (event.target === dialog && (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom)) close();
    });
    frame.addEventListener('load', async () => {
        if (!dialog.open || !frame.getAttribute('src')) return;
        try {
            const child = frame.contentDocument;
            if (!child || frame.contentWindow.location.origin !== window.location.origin) throw new Error('No pudimos abrir el acceso seguro.');
            refreshTokens(child);
            if (child.querySelector('[data-customer-auth-page]')) {
                child.body.classList.add('bh-customer-auth--embedded');
                child.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape') { event.preventDefault(); close(); }
                });
                child.addEventListener('click', (event) => {
                    const link = event.target.closest('a');
                    if (link && new URL(link.href).pathname === new URL(dialog.dataset.bookingUrl).pathname) {
                        event.preventDefault();
                        synchronize().then(close).catch((error) => announce(error.message));
                    }
                });
                status.hidden = true;
                frame.hidden = false;
                fitContent();
                contentObserver?.disconnect();
                contentObserver = new window.ResizeObserver(fitContent);
                contentObserver.observe(child.querySelector('.bh-customer-auth-card'));
                child.fonts?.ready.then(fitContent);
                const initial = child.querySelector('[autofocus]') ?? child.querySelector('input:not([type="hidden"])') ?? child.querySelector('h1');
                if (initial?.tagName === 'H1') initial.tabIndex = -1;
                frame.contentWindow.focus();
                initial?.focus();
                return;
            }
            frame.hidden = true;
            const session = await fetchImplementation(dialog.dataset.sessionUrl, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!session.ok) throw new Error('El acceso no se completó. Cierra y vuelve a intentarlo; tu reserva sigue guardada.');
            await synchronize();
            announce('Tu sesión se actualizó. Puedes continuar con tu reserva.');
            close();
        } catch (error) {
            status.hidden = false;
            status.textContent = error.message || 'No pudimos completar el acceso. Tu reserva sigue guardada.';
        }
    });
    // Returning from a password-reset email in another tab must refresh CSRF without replacing the booking DOM.
    window.addEventListener('focus', () => {
        if (!dialog.open) synchronize().catch((error) => announce(error.message));
    });
    dialog.addEventListener('close', () => {
        contentObserver?.disconnect();
        unlockBackground();
        synchronize().catch((error) => announce(error.message));
    });
}
