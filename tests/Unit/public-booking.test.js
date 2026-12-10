import test from 'node:test';
import assert from 'node:assert/strict';
import { requestVerification, createAvailabilityLoader, initializePublicBooking } from '../../resources/js/public-booking.js';

test('professional changes render category groups safely and keep uncategorized services last', async () => {
    const element = (properties = {}) => ({
        children: [], listeners: {}, dataset: {}, hidden: false, disabled: false, textContent: '', value: '',
        append(...children) { this.children.push(...children); },
        replaceChildren(...children) { this.children = children; },
        addEventListener(name, listener) { this.listeners[name] = listener; },
        setAttribute(name, value) { this[name] = value; },
        querySelector() { return null; },
        ...properties,
    });
    const professional = element({ value: 'any', name: 'barber_id' });
    const serviceList = element();
    const serviceFieldset = element();
    const serviceStatus = element();
    const dateField = element({ value: '2026-10-05', min: '2026-10-05', max: '2026-10-10' });
    const slotList = element();
    const slotStatus = element();
    const selectedSlot = element();
    const serviceInput = element();
    const submit = element();
    const form = element({
        dataset: { emailVerified: 'true', availabilityReady: 'false' },
        querySelector: (selector) => ({ '[name="service_id"]': serviceInput, '[data-slot-submit]': submit })[selector] ?? null,
    });
    const filters = element({
        dataset: { bookingUrl: '/booking', availabilityUrl: '/availability' },
        reportValidity: () => true,
        querySelector: (selector) => ({
            '[name="barber_id"]': professional, '[name="date"]': dateField,
            '[data-service-list]': serviceList, '[data-service-fieldset]': serviceFieldset,
            '[data-service-status]': serviceStatus, '[data-step-panel="2"]': element(),
            '[data-step-panel="3"]': element(), '[data-date-options]': null,
            '[data-date-picker]': null, '[data-calendar-grid]': null,
            '[data-calendar-status]': null, '[data-slot-fieldset]': element(),
            '[name="service_id"]:checked': null,
        })[selector] ?? null,
    });
    const nodes = {
        '[data-availability]': filters, '[data-public-booking]': form,
        '[data-slot-list]': slotList, '[data-slot-status]': slotStatus,
        '[data-selected-slot]': selectedSlot,
    };
    const document = {
        listeners: {},
        addEventListener(name, listener) { this.listeners[name] = listener; },
        dispatchEvent(event) { this.listeners[event.type]?.(event); },
        querySelector: (selector) => nodes[selector] ?? null,
        querySelectorAll: (selector) => nodes[selector] ? [nodes[selector]] : [],
        createElement: (tagName) => element({ tagName }),
    };
    const services = [
        { id: 11, name: 'Corte', description: '<script>bad()</script>', price: '200.00', price_from: '180.00', duration_minutes: 30, category_id: 4, category_name: '<img src=x onerror=bad()>' },
        { id: 12, name: 'Barba', description: null, price: '100.00', duration_minutes: 20, category_id: 4, category_name: '<img src=x onerror=bad()>' },
        { id: 13, name: 'Extra', description: null, price: '50.00', duration_minutes: 10, category_id: null, category_name: null },
    ];
    let requestedUrl;
    initializePublicBooking(document, async (url) => {
        requestedUrl = url;
        return { ok: true, json: async () => ({ services }) };
    });

    await professional.listeners.change();

    assert.equal(new URL(requestedUrl, 'http://localhost').searchParams.get('barber_id'), 'any');
    assert.deepEqual(serviceList.children.map((node) => node.tagName === 'h3' ? node.textContent : node.children[1].children[0].textContent), [
        '<img src=x onerror=bad()>', 'Corte', 'Barba', 'Otros servicios', 'Extra',
    ]);
    assert.deepEqual(serviceList.children.filter((node) => node.tagName === 'h3').map((node) => node.className), ['mb-2', 'mb-2']);
    assert.equal(serviceList.children[1].children[0].name, 'service_id');
    assert.equal(serviceList.children[1].children[0].value, '11');
    assert.equal(serviceList.children[1].children[2].textContent, 'Desde $180.00');
    assert.equal(serviceFieldset.disabled, false);
    assert.equal(serviceStatus.hidden, true);
    assert.equal(serviceInput.value, '');
    assert.equal(submit.disabled, true);
});

test('verification sends JSON with CSRF and same-origin credentials', async () => {
    let received;
    const result = await requestVerification('/verify', { email: 'guest@example.com', code: '123456' }, 'csrf', async (url, options) => {
        received = { url, options };
        return { ok: true, json: async () => ({ verified: true }) };
    });
    assert.deepEqual(result, { verified: true });
    assert.equal(received.url, '/verify');
    assert.equal(received.options.credentials, 'same-origin');
    assert.equal(received.options.headers['X-CSRF-TOKEN'], 'csrf');
    assert.deepEqual(JSON.parse(received.options.body), { email: 'guest@example.com', code: '123456' });
});

test('rejected code gives an actionable message without treating it as verified', async () => {
    await assert.rejects(requestVerification('/verify', {}, 'csrf', async () => ({ ok: false, json: async () => ({ verified: false }) })), /Código incorrecto o vencido/);
});

test('network failure is surfaced without claiming email success', async () => {
    await assert.rejects(requestVerification('/issue', {}, 'csrf', async () => { throw new Error('offline'); }), /offline/);
});

const slot = { starts_at: '2026-10-05T10:00', barber_id: 7, barber_name: 'María' };

test('availability fetches the chosen filters without navigation and reports loading then ready', async () => {
    const states = [];
    let request;
    const load = createAvailabilityLoader({
        onState: (state) => states.push(state),
        fetchImplementation: async (url, options) => {
            request = { url, options };
            return { ok: true, json: async () => ({ slots: [slot] }) };
        },
    });
    await load('/availability', { service_id: '2', barber_id: '', date: '2026-10-05' });
    const query = new URL(request.url, 'http://localhost').searchParams;
    assert.equal(query.get('service_id'), '2');
    assert.equal(query.get('date'), '2026-10-05');
    assert.equal(query.has('barber_id'), false);
    assert.equal(request.options.credentials, 'same-origin');
    assert.equal(request.options.headers.Accept, 'application/json');
    assert.deepEqual(states.map(({ status }) => status), ['loading', 'ready']);
    assert.deepEqual(states[0].slots, []);
    assert.deepEqual(states[1].slots, [slot]);
});

test('obsolete responses cannot replace the current service slots even if abort is ignored', async () => {
    const states = [];
    const pending = [];
    const load = createAvailabilityLoader({
        onState: (state) => states.push(state),
        fetchImplementation: (url, options) => new Promise((resolve) => pending.push({ resolve, options })),
    });
    const first = load('/availability', { service_id: '1', date: '2026-10-05' });
    const second = load('/availability', { service_id: '2', date: '2026-10-06' });
    assert.equal(pending[0].options.signal.aborted, true);
    const current = { ...slot, starts_at: '2026-10-06T11:00' };
    pending[1].resolve({ ok: true, json: async () => ({ slots: [current] }) });
    await second;
    pending[0].resolve({ ok: true, json: async () => ({ slots: [slot] }) });
    await first;
    assert.deepEqual(states.at(-1).slots, [current]);
    assert.equal(states.filter(({ status }) => status === 'ready').length, 1);
});

test('empty and failed availability clear old selection and expose recoverable state', async () => {
    for (const response of [{ ok: true, json: async () => ({ slots: [] }) }, { ok: false, json: async () => ({}) }]) {
        const states = [];
        const load = createAvailabilityLoader({ onState: (state) => states.push(state), fetchImplementation: async () => response });
        await load('/availability', { service_id: '1', date: '2026-10-05' });
        assert.equal(states.at(-1).status, response.ok ? 'empty' : 'error');
        assert.deepEqual(states.at(-1).slots, []);
    }
});

function element(properties = {}) {
    return {
        children: [], listeners: {}, dataset: {}, value: '', hidden: false, disabled: false, textContent: '',
        append(...children) { this.children.push(...children); },
        replaceChildren(...children) { this.children = children; },
        setAttribute(name, value) { this[name] = value; },
        addEventListener(name, listener) { this.listeners[name] = listener; },
        querySelector(selector) {
            for (const child of this.children) {
                if (child.tagName === selector) return child;
                const found = child.querySelector?.(selector);
                if (found) return found;
            }
            return null;
        },
        ...properties,
    };
}

test('changing filters updates the actual form, clears stale slots and keeps contact fields intact', async () => {
    const selectedService = element({ value: '2', dataset: { serviceName: 'Corte clásico', servicePrice: '250.00', serviceDuration: '45' } });
    const date = element({ value: '2026-10-05', min: '2026-10-05', max: '2026-10-10' });
    const dates = element({ hidden: true });
    const picker = element({ open: true });
    const barber = element({ value: '' });
    const contact = element({ value: 'Sin perder mis datos' });
    const list = element({ children: [element({ checked: true, value: 'stale' })] });
    const status = element();
    const selected = element();
    const serviceField = element({ value: '1' });
    const submit = element();
    const fieldset = element();
    const booking = element({ dataset: { emailVerified: 'true', availabilityReady: 'true' }, children: [contact], querySelector: (selector) => ({ '[name="service_id"]': serviceField, '[name="name"]': contact, '[data-slot-submit]': submit })[selector] ?? null });
    const root = element({
        dataset: { availabilityUrl: '/availability' },
        reportValidity: () => true,
        querySelector: (selector) => ({ '[name="service_id"]:checked': selectedService, '[name="date"]': date, '[name="barber_id"]': barber, '[data-date-options]': dates, '[data-date-picker]': picker, '[data-slot-fieldset]': fieldset })[selector] ?? null,
    });
    const preview = Object.fromEntries(['service', 'duration', 'price', 'date', 'time', 'barber'].map((key) => [key, element()]));
    const mobilePrice = element();
    const nodes = { '[data-availability]': root, '[data-public-booking]': booking, '[data-slot-list]': list, '[data-slot-status]': status, '[data-selected-slot]': selected };
    const document = {
        listeners: {},
        addEventListener(name, listener) { this.listeners[name] = listener; },
        dispatchEvent(event) { this.listeners[event.type]?.(event); },
        querySelector: (selector) => nodes[selector] ?? null,
        querySelectorAll: (selector) => {
            const key = selector.match(/^\[data-booking-(.+)\]$/)?.[1];
            return preview[key] ? (key === 'price' ? [preview.price, mobilePrice] : [preview[key]]) : nodes[selector] ? [nodes[selector]] : [];
        },
        createElement: (tagName) => element({ tagName }),
    };
    initializePublicBooking(document, async () => ({ ok: true, json: async () => ({ slots: [slot] }) }));
    assert.equal(dates.hidden, false);
    assert.equal(picker.open, false);
    assert.equal(dates.children.length, 5);
    const firstDateButton = dates.children[0].querySelector('button');
    assert.equal(firstDateButton['aria-pressed'], 'true');
    assert.equal(firstDateButton.children[0].textContent, 'lun');
    assert.equal(firstDateButton.children[1].textContent, '05');
    assert.equal(preview.service.textContent, 'Corte clásico');
    assert.equal(preview.price.textContent, '$250.00');
    assert.equal(mobilePrice.textContent, '$250.00');
    assert.equal(preview.duration.textContent, '45 min');
    assert.equal(preview.date.textContent, '05/10/2026');
    assert.equal(preview.time.textContent, 'Elige un horario');
    let prevented = false;
    await root.listeners.submit({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(serviceField.value, '2');
    assert.equal(contact.value, 'Sin perder mis datos');
    assert.equal(list.children.length, 1);
    assert.equal(list.children[0].children[0].value, '7|2026-10-05T10:00');
    assert.equal(list.children[0].children[0].checked, undefined);
    assert.equal(list.children[0].children[0].form, 'public-booking-form');
    assert.equal(booking.hidden, false);
    assert.equal(submit.disabled, false);
    assert.equal(list['aria-busy'], 'false');
    const choice = list.children[0];
    const input = choice.children[0];
    input.closest = () => choice;
    list.listeners.change({ target: input });
    assert.equal(selected.textContent, '10:00 con María');
    assert.equal(preview.time.textContent, '10:00');
    assert.equal(preview.barber.textContent, 'María');
    await root.listeners.change({ target: input });
    assert.equal(preview.time.textContent, '10:00');
    assert.equal(preview.barber.textContent, 'María');
    booking.dataset.emailVerified = 'false';
    document.dispatchEvent({ type: 'booking:authentication-changed' });
    assert.equal(submit.disabled, false);
    assert.equal(serviceField.value, '2');
    assert.equal(contact.value, 'Sin perder mis datos');
    assert.equal(selected.textContent, '10:00 con María');
    await dates.children[4].querySelector('button').listeners.click();
    assert.equal(submit.disabled, false);
    assert.equal(date.value, '2026-10-09');
    assert.equal(preview.date.textContent, '09/10/2026');
    assert.equal(preview.time.textContent, 'Elige un horario');
    assert.equal(contact.value, 'Sin perder mis datos');
    assert.equal(dates.children[4].querySelector('button')['aria-pressed'], 'true');
    booking.dataset.emailVerified = 'true';
    document.dispatchEvent({ type: 'booking:authentication-changed' });
    assert.equal(submit.disabled, false);
    date.value = date.max;
    await root.listeners.change({ target: { name: 'date' } });
    assert.equal(submit.disabled, false);
    assert.equal(dates.children.length, 1);
    assert.equal(dates.children[0].querySelector('button').dataset.date, date.max);
    selectedService.value = '3';
    selectedService.dataset = { serviceName: 'Barba', servicePrice: '180.00', serviceDuration: '30' };
    await root.listeners.change({ target: { name: 'service_id' } });
    assert.equal(serviceField.value, '3');
    assert.equal(preview.service.textContent, 'Barba');
    assert.equal(preview.price.textContent, '$180.00');
    assert.equal(mobilePrice.textContent, '$180.00');
    assert.equal(preview.time.textContent, 'Elige un horario');
    assert.equal(preview.barber.textContent, 'Profesional pendiente');
    assert.equal(booking.querySelector('[name="name"]').value, 'Sin perder mis datos');
    root.reportValidity = () => false;
    await root.listeners.change({ target: { name: 'date' } });
    assert.equal(list.children.length, 0);
    assert.equal(serviceField.value, '');
    assert.equal(submit.disabled, true);
    assert.equal(fieldset.disabled, true);
    assert.equal(booking.hidden, false);
    assert.equal(contact.value, 'Sin perder mis datos');
});

test('OTP dialog validates booking data before requesting, supports six-digit paste, and uses fresh CSRF', async () => {
    const digits = Array.from({ length: 6 }, () => element({ focus() { this.focused = true; } }));
    const status = element();
    const resend = element();
    const resendButton = element({ disabled: true });
    const destination = element();
    const change = element();
    const otpSubmit = element();
    const dialog = element({ open: false, showModal() { this.open = true; }, close() { this.open = false; this.listeners.close?.(); }, querySelector(selector) {
        return ({ '[data-booking-otp-submit]': otpSubmit, '[data-booking-otp-status]': status, '[data-booking-otp-resend]': resend,
            '[data-booking-otp-resend-button]': resendButton, '[data-booking-otp-email]': destination, '[data-booking-otp-change]': change })[selector] ?? null;
    }, querySelectorAll: (selector) => selector === '[data-booking-otp-digit]' ? digits : [] });
    const email = element({ value: 'guest@example.com' });
    const submit = element({ focus() { this.focused = true; } });
    const csrf = element({ content: 'rotated-csrf' });
    let valid = false;
    let submitted = 0;
    const form = element({ dataset: { issueUrl: '/issue', verifyUrl: '/verify', emailVerified: 'false', availabilityReady: 'true' },
        reportValidity: () => valid, requestSubmit() { submitted++; },
        querySelector(selector) { return ({ '[name="email"]': email, '[data-slot-submit]': submit })[selector] ?? null; } });
    const document = { activeElement: null, querySelector(selector) { return selector === '[data-booking-otp-dialog]' ? dialog : selector === 'meta[name="csrf-token"]' ? csrf : null; },
        querySelectorAll(selector) { return selector === '[data-public-booking]' ? [form] : []; }, addEventListener() {} };
    const requests = [];
    initializePublicBooking(document, async (url, options) => {
        requests.push({ url, payload: JSON.parse(options.body), csrf: options.headers['X-CSRF-TOKEN'] });
        return { ok: true, json: async () => url === '/issue' ? { status: 'Sent' } : { verified: true } };
    });

    let prevented = false;
    form.listeners.submit({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(dialog.open, false);
    assert.equal(requests.length, 0);
    valid = true;
    form.listeners.submit({ preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(dialog.open, true);
    assert.equal(destination.textContent, 'guest@example.com');
    assert.deepEqual(requests[0], { url: '/issue', payload: { email: 'guest@example.com' }, csrf: 'rotated-csrf' });
    dialog.close();
    form.listeners.submit({ preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(requests.length, 1);
    assert.match(status.textContent, /código sigue vigente/);
    let pasted = false;
    digits[0].listeners.paste({ clipboardData: { getData: () => '123456' }, preventDefault() { pasted = true; } });
    assert.equal(pasted, true);
    assert.deepEqual(digits.map((input) => input.value), ['1', '2', '3', '4', '5', '6']);
    digits[0].value = '654321';
    digits[0].listeners.input();
    assert.deepEqual(digits.map((input) => input.value), ['6', '5', '4', '3', '2', '1']);
    digits.forEach((input, index) => { input.value = String(index + 1); });
    await otpSubmit.listeners.click();
    assert.deepEqual(requests[1], { url: '/verify', payload: { email: 'guest@example.com', code: '123456' }, csrf: 'rotated-csrf' });
    assert.equal(form.dataset.emailVerified, 'true');
    assert.equal(dialog.open, false);
    assert.equal(submitted, 1);
});

function otpDialogPage(fetchImplementation, timers = {}) {
    const digits = Array.from({ length: 6 }, () => element({ focus() { this.focused = true; } }));
    const status = element();
    const resend = element();
    const resendButton = element({ disabled: true });
    const destination = element();
    const change = element();
    const submit = element();
    const dialog = element({ open: false, showModal() { this.open = true; }, close() { this.open = false; this.listeners.close?.(); },
        querySelector(selector) { return ({ '[data-booking-otp-submit]': submit, '[data-booking-otp-status]': status, '[data-booking-otp-resend]': resend,
            '[data-booking-otp-resend-button]': resendButton, '[data-booking-otp-email]': destination, '[data-booking-otp-change]': change })[selector] ?? null; },
        querySelectorAll: (selector) => selector === '[data-booking-otp-digit]' ? digits : [] });
    const email = element({ value: 'guest@example.com', focus() {} });
    const mainSubmit = element({ focus() {} });
    const csrf = element({ content: 'csrf' });
    const form = element({ dataset: { issueUrl: '/issue', verifyUrl: '/verify', emailVerified: 'false', availabilityReady: 'true' },
        reportValidity: () => true, requestSubmit() {},
        querySelector(selector) { return ({ '[name="email"]': email, '[data-slot-submit]': mainSubmit })[selector] ?? null; } });
    const document = { activeElement: null, querySelector(selector) { return selector === '[data-booking-otp-dialog]' ? dialog : selector === 'meta[name="csrf-token"]' ? csrf : null; },
        querySelectorAll(selector) { return selector === '[data-public-booking]' ? [form] : []; }, addEventListener() {} };
    initializePublicBooking(document, fetchImplementation, timers);
    return { dialog, digits, status, resend, resendButton, email, form, submit };
}

test('OTP issue errors expose retry, queue an email change during issuance, and preserve digits on reopen', async () => {
    const pending = [];
    let failFirst = true;
    const page = otpDialogPage((url, options) => {
        if (failFirst) {
            failFirst = false;
            return Promise.reject(new Error('offline'));
        }
        return new Promise((resolve) => pending.push({ email: JSON.parse(options.body).email, resolve }));
    });
    page.form.listeners.submit({ preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(page.status.textContent, 'offline');
    assert.equal(page.resendButton.disabled, false);
    page.resendButton.listeners.click();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(pending.length, 1);
    page.email.value = 'changed@example.com';
    page.form.listeners.submit({ preventDefault() {} });
    assert.equal(page.status.textContent, 'Enviando el código…');
    pending[0].resolve({ ok: true, json: async () => ({ status: 'sent' }) });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(pending.length, 2);
    assert.equal(pending[1].email, 'changed@example.com');
    pending[1].resolve({ ok: true, json: async () => ({ status: 'sent' }) });
    await new Promise((resolve) => setImmediate(resolve));
    page.digits.forEach((input, index) => { input.value = String(index + 1); });
    page.dialog.close();
    page.form.listeners.submit({ preventDefault() {} });
    assert.deepEqual(page.digits.map((input) => input.value), ['1', '2', '3', '4', '5', '6']);
});

function fakeClock() {
    let currentTime = 0;
    let nextId = 0;
    const intervals = new Map();
    return {
        now: () => currentTime,
        setInterval: (callback) => {
            const id = ++nextId;
            intervals.set(id, callback);
            return id;
        },
        clearInterval: (id) => intervals.delete(id),
        advance(milliseconds) {
            currentTime += milliseconds;
            [...intervals.values()].forEach((callback) => callback());
        },
        get activeIntervals() { return intervals.size; },
    };
}

test('closing and reopening during pending verification recovers the action after a late reply', async () => {
    let resolveVerification;
    let requests = 0;
    const page = otpDialogPage(async (url) => {
        if (url === '/issue') return { ok: true, json: async () => ({ status: 'Sent' }) };
        requests++;
        return new Promise((resolve) => { resolveVerification = resolve; });
    });
    page.form.listeners.submit({ preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
    page.digits.forEach((input, index) => { input.value = String(index + 1); });
    const verification = page.submit.listeners.click();
    assert.equal(page.submit.disabled, true);
    page.dialog.close();
    page.form.listeners.submit({ preventDefault() {} });
    assert.equal(page.dialog.open, true);
    resolveVerification({ ok: false, json: async () => ({ errors: { code: ['Código vencido.'] } }) });
    await verification;
    assert.equal(requests, 1);
    assert.equal(page.submit.disabled, false);
    assert.match(page.status.textContent, /intenta nuevamente/i);
});

test('resend and verification stay mutually exclusive while verification is pending', async () => {
    const clock = fakeClock();
    let resolveVerification;
    const page = otpDialogPage(async (url) => url === '/issue'
        ? { ok: true, json: async () => ({ status: 'Sent' }) }
        : new Promise((resolve) => { resolveVerification = resolve; }), clock);
    page.form.listeners.submit({ preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
    clock.advance(300000);
    assert.equal(page.resendButton.disabled, false);
    page.digits.forEach((input, index) => { input.value = String(index + 1); });
    const verification = page.submit.listeners.click();
    assert.equal(page.resendButton.disabled, true);
    assert.equal(page.resendButton.hidden, true);
    resolveVerification({ ok: false, json: async () => ({ errors: { code: ['Código vencido.'] } }) });
    await verification;
    assert.equal(page.resendButton.disabled, false);
});

test('OTP verification errors stay actionable and never submit the booking', async () => {
    let submitted = false;
    const page = otpDialogPage(async (url) => url === '/verify'
        ? { ok: false, json: async () => ({ errors: { code: ['Código incorrecto.'] } }) }
        : { ok: true, json: async () => ({ status: 'Sent' }) });
    page.form.requestSubmit = () => { submitted = true; };
    page.form.listeners.submit({ preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
    page.digits.forEach((input, index) => { input.value = String(index + 1); });
    await page.submit.listeners.click();
    assert.equal(page.dialog.open, true);
    assert.match(page.status.textContent, /Código incorrecto/);
    assert.equal(page.form.dataset.emailVerified, 'false');
    assert.equal(submitted, false);
});

test('OTP resend displays only a centered MM:SS timer while cooling and enables one resend when ready', async () => {
    const clock = fakeClock();
    let sent = 0;
    const page = otpDialogPage(async () => {
        sent++;
        return { ok: true, json: async () => ({ status: 'Sent' }) };
    }, clock);
    page.form.listeners.submit({ preventDefault() {} });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(sent, 1);
    assert.equal(page.resend.textContent, '05:00');
    assert.equal(page.resendButton.hidden, true);
    clock.advance(299000);
    assert.equal(page.resend.textContent, '00:01');
    assert.equal(page.resendButton.hidden, true);
    clock.advance(1000);
    assert.equal(page.resend.textContent, '');
    assert.equal(page.resendButton.hidden, false);
    assert.equal(page.resendButton.disabled, false);
    await page.resendButton.listeners.click();
    assert.equal(sent, 2);
});

test('changing professional refreshes offered services without submitting or retaining stale booking state', async () => {
    const serviceList = element({ children: [element({ children: [element({ checked: true, value: '1' })] })] });
    const serviceField = element({ value: '1' });
    const barber = element({ value: '12' });
    const date = element({ value: '2026-10-09', min: '2026-10-05', max: '2027-01-03' });
    const slots = element({ children: [element({ checked: true, value: '7|stale' })] });
    const status = element();
    const selected = element({ textContent: '10:00 con María' });
    const serviceStatus = element();
    const servicePanel = element({ hidden: false });
    const slotPanel = element({ hidden: false });
    const serviceFieldset = element({ disabled: false });
    const submit = element({ disabled: false });
    let nativeSubmits = 0;
    let request;
    const filters = element({
        dataset: { availabilityUrl: '/availability', bookingUrl: '/booking' },
        querySelector(selector) {
            return ({ '[name="barber_id"]': barber, '[name="date"]': date,
                '[name="service_id"]:checked': serviceList.children.filter((label) => label.children[0]?.name === 'service_id').map((label) => label.children[0]).find((service) => service.checked),
                '[name="service_id"]': serviceList.children.find((label) => label.children[0]?.name === 'service_id')?.children[0], '[data-service-list]': serviceList,
                '[data-service-fieldset]': serviceFieldset, '[data-service-status]': serviceStatus,
                '[data-step-panel="2"]': servicePanel, '[data-step-panel="3"]': slotPanel,
                '[data-date-options]': element({ hidden: true }), '[data-date-picker]': element({ open: true }),
                '[data-slot-fieldset]': element() })[selector] ?? null;
        },
        querySelectorAll(selector) { return selector === '[name="service_id"]' ? serviceList.children.filter((label) => label.children[0]?.name === 'service_id').map((label) => label.children[0]) : []; },
        submit() { nativeSubmits++; },
        reportValidity: () => true,
    });
    const booking = element({
        dataset: { emailVerified: 'true', availabilityReady: 'true' },
        querySelector(selector) { return selector === '[name="service_id"]' ? serviceField : selector === '[data-slot-submit]' ? submit : null; },
    });
    const document = {
        listeners: {},
        addEventListener(name, listener) { this.listeners[name] = listener; },
        dispatchEvent(event) { this.listeners[event.type]?.(event); },
        querySelector(selector) { return ({ '[data-availability]': filters, '[data-public-booking]': booking,
            '[data-slot-list]': slots, '[data-slot-status]': status, '[data-selected-slot]': selected })[selector] ?? null; },
        querySelectorAll(selector) { return selector === '[data-availability]' ? [filters] : []; },
        createElement(tagName) { return element({ tagName }); },
    };
    const requests = [];
    let resolveObsoleteServices;
    initializePublicBooking(document, async (url, options) => {
        request = { url, options };
        requests.push(request);
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/availability') {
            return { ok: true, json: async () => ({ slots: [slot] }) };
        }
        const barberId = parsed.searchParams.get('barber_id');
        if (barberId === '13') {
            return new Promise((resolve) => { resolveObsoleteServices = resolve; });
        }
        return { ok: true, json: async () => ({ services: [
            { id: barberId === '14' ? 9 : 4, name: barberId === '14' ? 'Corte' : 'Barba', description: null, price: '180.00', duration_minutes: 30 },
        ] }) };
    });

    await barber.listeners.change({ target: barber });

    assert.equal(nativeSubmits, 0);
    assert.equal(barber.value, '12');
    assert.equal(new URL(request.url, 'http://localhost').searchParams.get('barber_id'), '12');
    assert.equal(request.options.headers.Accept, 'application/json');
    assert.equal(serviceField.value, '');
    assert.equal(date.value, date.min);
    assert.equal(slots.children.length, 0);
    assert.equal(selected.textContent, 'Selecciona un horario para ver tu elección.');
    assert.equal(serviceList.children.length, 2);
    assert.equal(serviceList.children[0].textContent, 'Otros servicios');
    assert.equal(serviceList.children[1].children[0].value, '4');
    const offeredService = serviceList.children[1].children[0];
    assert.equal(offeredService.dataset.serviceName, 'Barba');
    assert.doesNotMatch(status.textContent, /Sin preferencia/);

    offeredService.checked = true;
    await filters.listeners.change({ target: offeredService });

    const availabilityRequest = requests.at(-1);
    const availabilityQuery = new URL(availabilityRequest.url, 'http://localhost').searchParams;
    assert.equal(availabilityQuery.get('service_id'), '4');
    assert.equal(availabilityQuery.get('barber_id'), '12');
    assert.equal(availabilityQuery.get('date'), date.min);
    assert.equal(serviceField.value, '4');
    assert.equal(filters.dataset.availabilityState, 'ready');

    barber.value = '13';
    const obsoleteServiceRequest = barber.listeners.change({ target: barber });
    const obsoleteRequest = requests.at(-1);
    barber.value = '14';
    await barber.listeners.change({ target: barber });
    assert.equal(obsoleteRequest.options.signal.aborted, true);
    assert.equal(new URL(requests.at(-1).url, 'http://localhost').searchParams.get('barber_id'), '14');
    assert.equal(serviceList.children[1].children[0].value, '9');
    resolveObsoleteServices({ ok: true, json: async () => ({ services: [
        { id: 8, name: 'Obsoleto', description: null, price: '1.00', duration_minutes: 10 },
    ] }) });
    await obsoleteServiceRequest;
    assert.equal(serviceList.children[1].children[0].value, '9');
    assert.equal(serviceField.value, '');
    assert.equal(slots.children.length, 0);
    assert.equal(date.value, date.min);
});

test('verified accounts keep their existing code-free path and still need available slots', () => {
    for (const ready of ['true', 'false']) {
        const submit = element();
        const form = element({
            dataset: { emailVerified: 'true', availabilityReady: ready },
            querySelector: (selector) => selector === '[data-slot-submit]' ? submit : null,
        });
        const document = {
            listeners: {},
            addEventListener(name, listener) { this.listeners[name] = listener; },
            querySelectorAll: (selector) => selector === '[data-public-booking]' ? [form] : [],
        };
        initializePublicBooking(document);
        assert.equal(submit.disabled, ready !== 'true');
    }
});
