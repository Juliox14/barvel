import { initializeBookingWizard } from './public-booking-wizard.js';

export function formatBookingPrice(value) {
    return value === undefined || value === null || value === '' || value === '—' ? '—' : `$${value}`;
}

export async function requestVerification(url, payload, csrfToken, fetchImplementation = fetch) {
    const response = await fetchImplementation(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken },
        body: JSON.stringify(payload),
    });
    const result = await response.json();
    if (!response.ok) {
        const message = Object.values(result.errors ?? {}).flat().join(' ');
        throw new Error(message || 'Código incorrecto o vencido. Revisa el código o solicita uno nuevo.');
    }
    return result;
}

export function createAvailabilityLoader({ onState, fetchImplementation = fetch }) {
    let revision = 0;
    let controller;
    const load = async (url, filters) => {
        const current = ++revision;
        controller?.abort();
        controller = new AbortController();
        const requestController = controller;
        const signal = requestController.signal;
        const timeout = setTimeout(() => requestController.abort(), 10000);
        onState({ status: 'loading', slots: [] });
        const query = new URLSearchParams(Object.entries(filters).filter(([, value]) => value !== '' && value != null));
        try {
            const response = await fetchImplementation(`${url}?${query}`, {
                credentials: 'same-origin', headers: { Accept: 'application/json' }, signal,
            });
            if (!response.ok) throw new Error('No pudimos consultar los horarios. Intenta nuevamente.');
            const result = await response.json();
            if (!Array.isArray(result.slots)) throw new Error('La respuesta de horarios no es válida. Intenta nuevamente.');
            if (current !== revision) return;
            onState({ status: result.slots.length ? 'ready' : 'empty', slots: result.slots });
        } catch (error) {
            if (current === revision) onState({ status: 'error', slots: [], message: signal.aborted ? 'La consulta tardó demasiado. Intenta nuevamente.' : error.message });
        } finally {
            clearTimeout(timeout);
        }
    };
    load.cancel = () => {
        revision++;
        controller?.abort();
        onState({ status: 'idle', slots: [] });
    };
    return load;
}

function updateBookingSubmit(form) {
    const submit = form.querySelector('[data-slot-submit]');
    if (submit) submit.disabled = form.dataset.availabilityReady !== 'true';
}

function initializeAvailability(document, fetchImplementation) {
    document.querySelectorAll('[data-availability]').forEach((filters) => {
        const form = document.querySelector('[data-public-booking]');
        const list = document.querySelector('[data-slot-list]');
        const status = document.querySelector('[data-slot-status]');
        const selected = document.querySelector('[data-selected-slot]');
        const professional = filters.querySelector('[name="barber_id"]');
        const selectedProfessional = () => professional?.type === 'radio'
            ? filters.querySelector('[name="barber_id"]:checked')?.value ?? ''
            : professional?.value ?? '';
        if (!form || !list || !status) return;
        const fieldset = filters.querySelector('[data-slot-fieldset]') ?? form.querySelector('[data-slot-fieldset]');
        const dateField = filters.querySelector('[name="date"]');
        const dates = filters.querySelector('[data-date-options]');
        const picker = filters.querySelector('[data-date-picker]');
        const calendar = filters.querySelector('[data-calendar-grid]');
        const calendarStatus = filters.querySelector('[data-calendar-status]');
        let firstDate = dateField.value;
        let calendarDays = new Map();
        let calendarLoading = false;
        let calendarRevision = 0;
        let shouldAutoSelectInitialDate = true;
        let calendarController;
        let calendarMonth = dateField.value.slice(0, 7);
        const createDateWrapper = (date, reason, scope) => {
            const wrapper = document.createElement('span');
            wrapper.className = `bh-public-date-wrap bh-public-date-wrap--${scope}`;
            if (reason !== 'closed' && reason !== 'no_slots') return wrapper;

            const tooltip = document.createElement('span');
            const tooltipId = `bh-public-date-tooltip-${scope}-${date}`;
            const tooltipText = reason === 'closed' ? 'Cerrado' : 'No quedan horarios';
            wrapper.dataset.dateTooltip = date;
            wrapper.tabIndex = 0;
            wrapper.setAttribute('role', 'group');
            wrapper.setAttribute('aria-label', `${new Intl.DateTimeFormat('es', { dateStyle: 'full', timeZone: 'UTC' }).format(new Date(`${date}T12:00:00Z`))}: ${tooltipText}`);
            wrapper.setAttribute('aria-describedby', tooltipId);
            tooltip.id = tooltipId;
            tooltip.className = 'bh-public-date-tooltip';
            tooltip.setAttribute('role', 'tooltip');
            tooltip.textContent = tooltipText;
            wrapper.append(tooltip);
            return wrapper;
        };
        const renderDates = () => {
            if (!dates) return;
            dates.replaceChildren();
            const value = dateField.value;
            if (!value || value < dateField.min || value > dateField.max) {
                dates.hidden = true;
                if (picker) picker.open = true;
                renderCalendar();
                return;
            }
            const last = new Date(`${firstDate}T12:00:00Z`);
            last.setUTCDate(last.getUTCDate() + 4);
            if (!firstDate || value < firstDate || value > last.toISOString().slice(0, 10)) firstDate = value;
            for (let offset = 0; offset < 5; offset++) {
                const day = new Date(`${firstDate}T12:00:00Z`);
                day.setUTCDate(day.getUTCDate() + offset);
                const iso = day.toISOString().slice(0, 10);
                if (iso < dateField.min || iso > dateField.max) continue;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'bh-public-date';
                button.dataset.date = iso;
                button.disabled = calendarLoading || calendarDays.get(iso)?.available === false;
                button.setAttribute('aria-pressed', String(iso === value));
                button.setAttribute('aria-label', new Intl.DateTimeFormat('es', { dateStyle: 'full', timeZone: 'UTC' }).format(day));
                const weekday = document.createElement('span');
                weekday.textContent = new Intl.DateTimeFormat('es', { weekday: 'short', timeZone: 'UTC' }).format(day).replace('.', '');
                const number = document.createElement('strong');
                number.textContent = iso.slice(-2);
                button.append(weekday, number);
                const wrapper = createDateWrapper(iso, calendarDays.get(iso)?.reason, 'strip');
                wrapper.append(button);
                button.addEventListener('click', () => {
                    shouldAutoSelectInitialDate = false;
                    dateField.value = iso;
                    if (picker) picker.open = false;
                    return refresh();
                });
                dates.append(wrapper);
            }
            dates.hidden = false;
            renderCalendar();
        };
        const renderCalendar = () => {
            if (!calendar) return;
            calendar.replaceChildren();
            const month = new Date(`${calendarMonth}-01T12:00:00Z`);
            const heading = document.createElement('strong');
            heading.textContent = new Intl.DateTimeFormat('es', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(month);
            const previous = document.createElement('button');
            previous.type = 'button';
            previous.textContent = 'Mes anterior';
            previous.dataset.calendarMove = '-1';
            const next = document.createElement('button');
            next.type = 'button';
            next.textContent = 'Mes siguiente';
            next.dataset.calendarMove = '1';
            const previousMonth = new Date(`${calendarMonth}-01T12:00:00Z`);
            previousMonth.setUTCDate(0);
            const nextMonth = new Date(`${calendarMonth}-01T12:00:00Z`);
            nextMonth.setUTCMonth(nextMonth.getUTCMonth() + 1);
            previous.disabled = previousMonth.toISOString().slice(0, 10) < dateField.min;
            next.disabled = nextMonth.toISOString().slice(0, 10) > dateField.max;
            const grid = document.createElement('div');
            grid.className = 'bh-public-calendar__days';
            const daysInMonth = new Date(Date.UTC(month.getUTCFullYear(), month.getUTCMonth() + 1, 0)).getUTCDate();
            const offset = (month.getUTCDay() + 6) % 7;
            for (let blank = 0; blank < offset; blank++) grid.append(document.createElement('span'));
            for (let day = 1; day <= daysInMonth; day++) {
                const date = `${calendarMonth}-${String(day).padStart(2, '0')}`;
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'bh-public-calendar__day';
                button.textContent = String(day);
                button.dataset.date = date;
                button.disabled = date < dateField.min || date > dateField.max || calendarLoading || calendarDays.get(date)?.available === false;
                button.setAttribute('aria-pressed', String(date === dateField.value));
                button.setAttribute('aria-label', new Intl.DateTimeFormat('es', { dateStyle: 'full', timeZone: 'UTC' }).format(new Date(`${date}T12:00:00Z`)));
                button.addEventListener('click', () => {
                    shouldAutoSelectInitialDate = false;
                    dateField.value = date;
                    refresh();
                });
                const wrapper = createDateWrapper(date, calendarDays.get(date)?.reason, 'month');
                wrapper.append(button);
                grid.append(wrapper);
            }
            calendar.append(previous, heading, next, grid);
            calendar.querySelectorAll('button[data-calendar-move]').forEach((button) => button.addEventListener('click', () => {
                const target = new Date(`${calendarMonth}-01T12:00:00Z`);
                target.setUTCMonth(target.getUTCMonth() + Number(button.dataset.calendarMove));
                const monthStart = target.toISOString().slice(0, 7);
                if ((button.dataset.calendarMove === '-1' && previous.disabled) || (button.dataset.calendarMove === '1' && next.disabled)) return;
                calendarMonth = monthStart;
                shouldAutoSelectInitialDate = false;
                loadCalendarDays();
            }));
        };
        const loadCalendarDays = async ({ refreshSlots = true } = {}) => {
            const service = filters.querySelector('[name="service_id"]:checked');
            const current = ++calendarRevision;
            calendarController?.abort();
            calendarController = new AbortController();
            calendarLoading = true;
            calendarDays = new Map();
            renderDates();
            if (!service) {
                calendarLoading = false;
                renderDates();
                if (calendarStatus) calendarStatus.textContent = 'Elige un servicio para consultar los días disponibles.';
                return;
            }
            if (calendarStatus) calendarStatus.textContent = 'Consultando días disponibles…';
            const first = `${calendarMonth}-01` < dateField.min ? dateField.min : `${calendarMonth}-01`;
            const calendarEnd = new Date(`${calendarMonth}-01T12:00:00Z`);
            calendarEnd.setUTCMonth(calendarEnd.getUTCMonth() + 1, 0);
            const last = [calendarEnd.toISOString().slice(0, 10), dateField.max].sort()[0];
            const query = new URLSearchParams({ service_id: service.value, date: first, end_date: last });
            const professional = selectedProfessional();
            if (professional) query.set('barber_id', professional);
            try {
                const response = await fetchImplementation(`${filters.dataset.availabilityUrl}?${query}`, {
                    credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: calendarController.signal,
                });
                if (!response.ok) throw new Error('No pudimos consultar los días disponibles.');
                const result = await response.json();
                if (current !== calendarRevision) return;
                calendarDays = new Map(result.days.map(({ date, available, reason }) => [date, { available, reason: ['closed', 'no_slots'].includes(reason) ? reason : null }]));
                const stripStart = new Date(`${firstDate}T12:00:00Z`);
                stripStart.setUTCDate(stripStart.getUTCDate() + 4);
                const stripEnd = [stripStart.toISOString().slice(0, 10), dateField.max].sort()[0];
                const monthEnd = calendarEnd.toISOString().slice(0, 10);
                if (stripEnd > monthEnd) {
                    const nextDay = new Date(`${monthEnd}T12:00:00Z`);
                    nextDay.setUTCDate(nextDay.getUTCDate() + 1);
                    const stripQuery = new URLSearchParams({ service_id: service.value, date: nextDay.toISOString().slice(0, 10), end_date: stripEnd });
                    const professional = selectedProfessional();
                    if (professional) stripQuery.set('barber_id', professional);
                    const stripResponse = await fetchImplementation(`${filters.dataset.availabilityUrl}?${stripQuery}`, {
                        credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: calendarController.signal,
                    });
                    if (!stripResponse.ok) throw new Error('No pudimos consultar los días cercanos.');
                    const stripResult = await stripResponse.json();
                    if (current !== calendarRevision) return;
                    stripResult.days.forEach(({ date, available, reason }) => calendarDays.set(date, {
                        available,
                        reason: ['closed', 'no_slots'].includes(reason) ? reason : null,
                    }));
                }
                const canFallback = shouldAutoSelectInitialDate && dateField.value === dateField.min;
                shouldAutoSelectInitialDate = false;
                let fallbackDate = null;
                if (canFallback && calendarDays.has(dateField.min) && calendarDays.get(dateField.min).available !== true) {
                    const firstCandidate = new Date(`${dateField.min}T12:00:00Z`);
                    const monthLastDate = new Date(`${monthEnd}T12:00:00Z`);
                    const finalDate = new Date(`${dateField.max}T12:00:00Z`);
                    const currentMonthEnd = monthLastDate < finalDate ? monthLastDate : finalDate;
                    for (let day = new Date(firstCandidate); day <= currentMonthEnd; day.setUTCDate(day.getUTCDate() + 1)) {
                        const candidate = day.toISOString().slice(0, 10);
                        if (!calendarDays.has(candidate)) throw new Error('No pudimos confirmar la disponibilidad de los próximos días.');
                        if (calendarDays.get(candidate).available === true) {
                            fallbackDate = candidate;
                            break;
                        }
                    }
                    let scanStart = new Date(`${monthEnd}T12:00:00Z`);
                    scanStart.setUTCDate(scanStart.getUTCDate() + 1);
                    while (scanStart <= finalDate && !fallbackDate && calendarDays.has(scanStart.toISOString().slice(0, 10))) {
                        const candidate = scanStart.toISOString().slice(0, 10);
                        if (calendarDays.get(candidate).available === true) {
                            fallbackDate = candidate;
                            break;
                        }
                        scanStart.setUTCDate(scanStart.getUTCDate() + 1);
                    }
                    while (scanStart <= finalDate && !fallbackDate) {
                        const scanEnd = new Date(scanStart);
                        scanEnd.setUTCDate(scanEnd.getUTCDate() + 30);
                        const boundedEnd = scanEnd > finalDate ? finalDate : scanEnd;
                        const scanQuery = new URLSearchParams({ service_id: service.value, date: scanStart.toISOString().slice(0, 10), end_date: boundedEnd.toISOString().slice(0, 10) });
                        const professional = selectedProfessional();
                        if (professional) scanQuery.set('barber_id', professional);
                        const scanResponse = await fetchImplementation(`${filters.dataset.availabilityUrl}?${scanQuery}`, {
                            credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: calendarController.signal,
                        });
                        if (!scanResponse.ok) throw new Error('No pudimos consultar los próximos días disponibles.');
                        const scanResult = await scanResponse.json();
                        if (current !== calendarRevision) return;
                        scanResult.days.forEach(({ date, available, reason }) => calendarDays.set(date, {
                            available,
                            reason: ['closed', 'no_slots'].includes(reason) ? reason : null,
                        }));
                        for (let day = new Date(scanStart); day <= boundedEnd; day.setUTCDate(day.getUTCDate() + 1)) {
                            const candidate = day.toISOString().slice(0, 10);
                            if (!calendarDays.has(candidate)) throw new Error('No pudimos confirmar la disponibilidad de los próximos días.');
                            if (calendarDays.get(candidate).available === true) {
                                fallbackDate = candidate;
                                break;
                            }
                        }
                        scanStart = new Date(boundedEnd);
                        scanStart.setUTCDate(scanStart.getUTCDate() + 1);
                    }
                }
                if (fallbackDate) {
                    dateField.value = fallbackDate;
                    calendarMonth = fallbackDate.slice(0, 7);
                } else if (calendarDays.has(dateField.value) && calendarDays.get(dateField.value).available !== true) {
                    dateField.value = '';
                    load.cancel();
                }
                calendarLoading = false;
                if (calendarStatus) calendarStatus.textContent = [...calendarDays.values()].some(({ available }) => available) ? '' : 'No hay días con horarios disponibles en este mes.';
                renderDates();
                if (fallbackDate && refreshSlots) await refresh();
            } catch (error) {
                if (current === calendarRevision && !calendarController.signal.aborted) {
                    calendarLoading = false;
                    renderDates();
                    if (picker) picker.open = true;
                    if (calendarStatus) calendarStatus.textContent = error.message || 'No pudimos consultar los días disponibles.';
                }
            }
        };
        const updatePreview = (choice = null) => {
            const service = filters.querySelector('[name="service_id"]:checked');
            const date = filters.querySelector('[name="date"]').value;
            const time = choice?.querySelector('strong')?.textContent;
            const barber = choice?.querySelector('small')?.textContent;
            const slotPrice = choice?.querySelector('[name="slot"]')?.dataset.price;
            const minimumPrice = service?.dataset.servicePriceFrom;
            const preview = {
                service: service?.dataset.serviceName ?? 'Elige un servicio',
                duration: service ? `${service.dataset.serviceDuration} min` : '—',
                price: slotPrice !== undefined && slotPrice !== null && slotPrice !== ''
                    ? formatBookingPrice(slotPrice)
                    : minimumPrice !== undefined && minimumPrice !== null && minimumPrice !== ''
                        ? `Desde ${formatBookingPrice(minimumPrice)}`
                        : formatBookingPrice(service?.dataset.servicePrice),
                date: date ? date.split('-').reverse().join('/') : 'Elige una fecha',
                time: time ?? 'Elige un horario',
                barber: barber ?? 'Profesional pendiente',
            };
            Object.entries(preview).forEach(([key, value]) => {
                document.querySelectorAll(`[data-booking-${key}]`).forEach((node) => { node.textContent = value; });
            });
        };
        updatePreview(list.querySelector('input:checked')?.closest('label'));
        const load = createAvailabilityLoader({ fetchImplementation, onState: (state) => {
            filters.dataset.availabilityState = state.status;
            list.setAttribute('aria-busy', String(state.status === 'loading'));
            list.replaceChildren();
            if (fieldset) fieldset.disabled = state.status !== 'ready';
            form.dataset.availabilityReady = String(state.status === 'ready');
            updateBookingSubmit(form);
            updatePreview();
            if (selected) selected.textContent = 'Selecciona un horario para ver tu elección.';
            status.textContent = {
                idle: 'Completa el servicio y la fecha para consultar horarios.',
                loading: 'Buscando horarios disponibles…',
                ready: `${state.slots.length} horarios disponibles. Elige el que mejor te quede.`,
                empty: 'No hay horarios para esta selección. Prueba otra fecha o elige otro profesional.',
                error: state.message ?? 'No pudimos consultar los horarios. Intenta nuevamente.',
            }[state.status];
            if (state.status === 'empty' && calendarDays.has(dateField.value)) {
                const currentDay = calendarDays.get(dateField.value);
                calendarDays.set(dateField.value, {
                    available: false,
                    reason: currentDay.reason === 'closed' ? 'closed' : 'no_slots',
                });
                dateField.value = '';
                renderDates();
                updatePreview();
            }
            state.slots.forEach((slot) => {
                const label = document.createElement('label');
                label.className = 'bh-public-choice';
                const input = document.createElement('input');
                input.type = 'radio';
                input.name = 'slot';
                input.value = `${slot.barber_id}|${slot.starts_at}`;
                if (slot.price !== undefined && slot.price !== null && slot.price !== '') input.dataset.price = slot.price;
                input.required = true;
                input.setAttribute('form', 'public-booking-form');
                const details = document.createElement('span');
                const time = document.createElement('strong');
                time.textContent = slot.starts_at.slice(11);
                const barber = document.createElement('small');
                barber.textContent = slot.barber_name;
                details.append(time, barber);
                if (slot.price !== undefined && slot.price !== null && slot.price !== '') {
                    const price = document.createElement('small');
                    price.textContent = formatBookingPrice(slot.price);
                    details.append(price);
                }
                label.append(input, details);
                list.append(label);
            });
        } });
        const refresh = async () => {
            const service = filters.querySelector('[name="service_id"]:checked');
            if (calendar && !calendarDays.has(dateField.value)) {
                await loadCalendarDays({ refreshSlots: false });
                if (calendarDays.get(dateField.value)?.available !== true) {
                    load.cancel();
                    status.textContent = 'Selecciona un día disponible para consultar horarios.';
                    return;
                }
                return refresh();
            }
            if (calendar && calendarDays.get(dateField.value)?.available !== true) {
                load.cancel();
                status.textContent = 'Selecciona un día disponible para consultar horarios.';
                return;
            }
            renderDates();
            if (!service || !filters.reportValidity()) {
                form.querySelector('[name="service_id"]').value = '';
                load.cancel();
                return;
            }
            form.querySelector('[name="service_id"]').value = service.value;
            return load(filters.dataset.availabilityUrl, {
                service_id: service.value,
                barber_id: selectedProfessional(),
                date: filters.querySelector('[name="date"]').value,
            });
        };
        let servicesRevision = 0;
        let servicesController;
        const refreshServices = async () => {
            const current = ++servicesRevision;
            servicesController?.abort();
            servicesController = undefined;
            const serviceList = filters.querySelector('[data-service-list]');
            const serviceFieldset = filters.querySelector('[data-service-fieldset]');
            const serviceStatus = filters.querySelector('[data-service-status]');
            const servicePanel = filters.querySelector('[data-step-panel="2"]');
            const slotPanel = filters.querySelector('[data-step-panel="3"]');
            const serviceInput = form.querySelector('[name="service_id"]');
            const barberId = selectedProfessional();
            if (serviceList) {
                serviceList.replaceChildren();
                serviceList.setAttribute('aria-busy', 'false');
            }
            if (serviceStatus) serviceStatus.hidden = false;
            const serviceLoading = filters.querySelector('[data-service-loading]');
            if (serviceLoading) {
                serviceLoading.hidden = true;
                serviceLoading.textContent = '';
            }
            calendarRevision++;
            calendarController?.abort();
            calendarDays = new Map();
            calendarLoading = false;
            if (calendarStatus) calendarStatus.textContent = 'Elige un servicio para consultar los días disponibles.';
            renderDates();
            if (serviceFieldset) serviceFieldset.disabled = true;
            if (serviceInput) serviceInput.value = '';
            if (servicePanel) servicePanel.hidden = !barberId;
            if (slotPanel) slotPanel.hidden = !barberId;
            dateField.value = dateField.min;
            shouldAutoSelectInitialDate = true;
            load.cancel();
            updatePreview();
            if (!barberId) {
                if (serviceStatus) {
                    serviceStatus.hidden = false;
                    serviceStatus.textContent = 'Selecciona un profesional para ver sus servicios.';
                }
                return;
            }
            if (serviceList) {
                serviceList.setAttribute('aria-busy', 'true');
                for (let index = 0; index < 3; index++) {
                    const skeleton = document.createElement('div');
                    skeleton.className = 'bh-public-service-skeleton';
                    skeleton.setAttribute('aria-hidden', 'true');
                    const details = document.createElement('span');
                    details.className = 'bh-public-service-skeleton__details';
                    const name = document.createElement('span');
                    const duration = document.createElement('span');
                    name.className = 'bh-public-service-skeleton__line';
                    duration.className = 'bh-public-service-skeleton__line bh-public-service-skeleton__line--short';
                    details.append(name, duration);
                    const price = document.createElement('span');
                    price.className = 'bh-public-service-skeleton__price';
                    skeleton.append(details, price);
                    serviceList.append(skeleton);
                }
            }
            if (serviceStatus) serviceStatus.hidden = true;
            if (serviceLoading) {
                serviceLoading.hidden = false;
                serviceLoading.textContent = 'Cargando servicios disponibles…';
            }
            const requestController = new AbortController();
            servicesController = requestController;
            try {
                const query = new URLSearchParams({ barber_id: barberId });
                const response = await fetchImplementation(`${filters.dataset.bookingUrl}?${query}`, {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal: requestController.signal,
                });
                if (!response.ok) throw new Error('No pudimos consultar los servicios. Intenta nuevamente.');
                const result = await response.json();
                if (!Array.isArray(result.services)) throw new Error('La respuesta de servicios no es válida. Intenta nuevamente.');
                if (current !== servicesRevision) return;
                if (serviceList) serviceList.replaceChildren();
                if (serviceList) serviceList.setAttribute('aria-busy', 'false');
                if (serviceLoading) serviceLoading.hidden = true;
                const groups = [];
                const groupsByCategory = new Map();
                result.services.forEach((service) => {
                    const categoryKey = service.category_id == null ? 'uncategorized' : String(service.category_id);
                    let group = groupsByCategory.get(categoryKey);
                    if (!group) {
                        group = {
                            name: service.category_id == null ? 'Otros servicios' : (service.category_name ?? ''),
                            services: [],
                        };
                        groupsByCategory.set(categoryKey, group);
                        groups.push(group);
                    }
                    group.services.push(service);
                });
                groups.forEach((group) => {
                    const heading = document.createElement('h3');
                    heading.className = 'mb-2';
                    heading.textContent = group.name;
                    serviceList.append(heading);
                    group.services.forEach((service) => {
                        const label = document.createElement('label');
                        label.className = 'bh-public-choice bh-public-service';
                        const input = document.createElement('input');
                        input.type = 'radio';
                        input.name = 'service_id';
                        input.value = String(service.id);
                        input.required = true;
                        input.dataset.serviceName = service.name;
                        input.dataset.servicePrice = service.price;
                        if (service.price_from !== undefined && service.price_from !== null && service.price_from !== '') input.dataset.servicePriceFrom = service.price_from;
                        input.dataset.serviceDuration = String(service.duration_minutes);
                        const details = document.createElement('span');
                        details.className = 'bh-public-service__details';
                        const name = document.createElement('strong');
                        name.textContent = service.name;
                        details.append(name);
                        if (service.description) {
                            const description = document.createElement('small');
                            description.textContent = service.description;
                            details.append(description);
                        }
                        const duration = document.createElement('small');
                        duration.textContent = `${service.duration_minutes} min`;
                        details.append(duration);
                        const price = document.createElement('span');
                        price.className = 'bh-public-service__price';
                        price.textContent = service.price_from !== undefined && service.price_from !== null && service.price_from !== ''
                            ? `Desde ${formatBookingPrice(service.price_from)}`
                            : formatBookingPrice(service.price);
                        label.append(input, details, price);
                        serviceList.append(label);
                    });
                });
                if (serviceFieldset) serviceFieldset.disabled = result.services.length === 0;
                if (serviceStatus) {
                    serviceStatus.hidden = result.services.length > 0;
                    serviceStatus.textContent = 'Este profesional aún no tiene servicios asignados.';
                }
            } catch (error) {
                if (current !== servicesRevision || requestController.signal.aborted) return;
                if (serviceList) {
                    serviceList.replaceChildren();
                    serviceList.setAttribute('aria-busy', 'false');
                }
                if (serviceLoading) serviceLoading.hidden = true;
                if (serviceStatus) {
                    serviceStatus.hidden = false;
                    serviceStatus.textContent = error.message || 'No pudimos consultar los servicios. Intenta nuevamente.';
                }
            }
        };
        renderDates();
        if (dates && !dates.hidden && picker) picker.open = false;
        filters.dataset.enhanced = 'true';
        if (picker) picker.dataset.enhanced = 'true';
        dateField.type = 'text';
        dateField.required = false;
        dateField.tabIndex = -1;
        dateField.setAttribute('aria-hidden', 'true');
        filters.addEventListener('submit', (event) => { event.preventDefault(); return refresh(); });
        professional?.addEventListener('change', refreshServices);
        filters.addEventListener('change', (event) => {
            if (event.target.name === 'barber_id') {
                const submittedBarber = form.querySelector('[name="barber_id"]');
                if (submittedBarber) submittedBarber.value = event.target.value;
                if (event.target !== professional) return refreshServices();
                return;
            }
            if (event.target.name === 'service_id') {
                if (dateField.value === dateField.min) shouldAutoSelectInitialDate = true;
                calendarRevision++;
                calendarController?.abort();
                calendarDays = new Map();
                calendarLoading = false;
                return refresh();
            }
            if (event.target.name === 'date') return refresh();
        });
        list.addEventListener('change', (event) => {
            if (event.target.name !== 'slot') return;
            const choice = event.target.closest?.('label');
            const time = choice?.querySelector('strong')?.textContent;
            const barber = choice?.querySelector('small')?.textContent;
            if (selected && time && barber) selected.textContent = `${time} con ${barber}`;
            updatePreview(choice);
        });
        if (calendar) loadCalendarDays();
    });
}

function initializeBookingOtpDialog(document, form, fetchImplementation, now, setIntervalImplementation, clearIntervalImplementation) {
    const dialog = document.querySelector?.('[data-booking-otp-dialog]');
    if (!dialog?.showModal) return;
    const email = form.querySelector('[name="email"]');
    const digits = [...dialog.querySelectorAll('[data-booking-otp-digit]')];
    const submit = dialog.querySelector('[data-booking-otp-submit]');
    const status = dialog.querySelector('[data-booking-otp-status]');
    const resend = dialog.querySelector('[data-booking-otp-resend]');
    const resendButton = dialog.querySelector('[data-booking-otp-resend-button]');
    const destination = dialog.querySelector('[data-booking-otp-email]');
    const change = dialog.querySelector('[data-booking-otp-change]');
    if (!email || digits.length !== 6 || !submit || !status || !resend || !resendButton || !destination || !change) return;

    let revision = 0;
    let issuing = false;
    let verifying = false;
    const cooldowns = new Map();
    const retryableEmails = new Set();
    let digitEmail = '';
    let cooldownTimer;
    const setRemaining = () => {
        const currentEmail = email.value.trim().toLowerCase();
        const cooldownUntil = cooldowns.get(currentEmail) ?? 0;
        const seconds = Math.max(0, Math.ceil((cooldownUntil - now()) / 1000));
        const minutes = String(Math.floor(seconds / 60)).padStart(2, '0');
        const remainder = String(seconds % 60).padStart(2, '0');
        resend.textContent = seconds > 0 ? `${minutes}:${remainder}` : '';
        const canResend = cooldowns.has(currentEmail) || retryableEmails.has(currentEmail);
        resendButton.hidden = !canResend || seconds > 0 || issuing || verifying;
        resendButton.disabled = !canResend || seconds > 0 || issuing || verifying;
        resendButton.textContent = retryableEmails.has(currentEmail) ? 'Reintentar envío' : 'Reenviar código';
        if (seconds === 0 && cooldownTimer !== undefined) {
            clearIntervalImplementation(cooldownTimer);
            cooldownTimer = undefined;
        }
    };
    const clearDigits = () => digits.forEach((input) => { input.value = ''; });
    const requestCode = async () => {
        if (verifying) {
            status.textContent = 'Verificando…';
            return;
        }
        if (issuing) {
            status.textContent = 'Enviando el código…';
            return;
        }
        const currentEmail = email.value.trim().toLowerCase();
        if ((cooldowns.get(currentEmail) ?? 0) > now()) {
            setRemaining();
            status.textContent = 'El código sigue vigente. Revisa tu correo.';
            return;
        }
        issuing = true;
        submit.disabled = true;
        status.textContent = 'Enviando el código…';
        const submittedEmail = email.value.trim().toLowerCase();
        retryableEmails.delete(submittedEmail);
        setRemaining();
        try {
            await requestVerification(form.dataset.issueUrl, { email: email.value }, document.querySelector?.('meta[name="csrf-token"]')?.content ?? '', fetchImplementation);
            cooldowns.set(submittedEmail, now() + 300000);
            retryableEmails.delete(submittedEmail);
            setRemaining();
            cooldownTimer ??= setIntervalImplementation(setRemaining, 1000);
            cooldownTimer?.unref?.();
            if (!dialog.open || submittedEmail !== email.value.trim().toLowerCase()) return;
            status.textContent = 'Revisa tu correo e ingresa el código.';
            digits[0].focus();
        } catch (error) {
            retryableEmails.add(submittedEmail);
            if (dialog.open && submittedEmail === email.value.trim().toLowerCase()) status.textContent = error.message || 'No pudimos enviar el código. Intenta nuevamente.';
        } finally {
            issuing = false;
            submit.disabled = false;
            setRemaining();
            if (dialog.open && submittedEmail !== email.value.trim().toLowerCase()) {
                status.textContent = 'Enviando el código a la nueva dirección…';
                requestCode();
            }
        }
    };
    form.addEventListener('submit', (event) => {
        if (form.dataset.emailVerified === 'true') return;
        event.preventDefault();
        if (!form.reportValidity() || form.dataset.availabilityReady !== 'true') return;
        destination.textContent = email.value.trim();
        status.textContent = '';
        if (!dialog.open) dialog.showModal();
        revision++;
        const currentEmail = email.value.trim().toLowerCase();
        if (currentEmail !== digitEmail) clearDigits();
        digitEmail = currentEmail;
        digits[0].focus();
        requestCode();
    });
    const verify = async () => {
        const code = digits.map((input) => input.value).join('');
        if (issuing || verifying || !/^\d{6}$/.test(code) || submit.disabled) {
            if (!/^\d{6}$/.test(code)) status.textContent = 'Ingresa los seis dígitos que recibiste por correo.';
            return;
        }
        const requestRevision = ++revision;
        verifying = true;
        submit.disabled = true;
        setRemaining();
        status.textContent = 'Verificando…';
        try {
            const result = await requestVerification(form.dataset.verifyUrl, { email: email.value, code }, document.querySelector?.('meta[name="csrf-token"]')?.content ?? '', fetchImplementation);
            if (requestRevision !== revision || !dialog.open) return;
            if (result.verified !== true) throw new Error('No pudimos verificar el correo. Revisa el código o solicita uno nuevo.');
            form.dataset.emailVerified = 'true';
            updateBookingSubmit(form);
            dialog.close();
            form.requestSubmit();
        } catch (error) {
            if (requestRevision === revision && dialog.open) status.textContent = error.message || 'No pudimos verificar el código. Intenta nuevamente.';
        } finally {
            verifying = false;
            submit.disabled = false;
            setRemaining();
            if (requestRevision !== revision && dialog.open) status.textContent = 'La verificación terminó. Intenta nuevamente.';
        }
    };
    submit.addEventListener('click', verify);
    resendButton.addEventListener('click', () => {
        if (resendButton.disabled || issuing || verifying) return;
        revision++;
        requestCode();
    });
    digits.forEach((input, index) => {
        input.addEventListener('input', () => {
            const entered = input.value.replace(/\D/g, '');
            if (entered.length > 1) {
                [...entered.slice(0, 6)].forEach((digit, digitIndex) => { if (digits[digitIndex]) digits[digitIndex].value = digit; });
                digits[Math.min(entered.length, digits.length) - 1]?.focus();
                return;
            }
            input.value = entered;
            if (input.value && index < digits.length - 1) digits[index + 1].focus();
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Backspace' && !input.value && index > 0) digits[index - 1].focus();
            if (event.key === 'Enter') { event.preventDefault(); verify(); }
        });
        input.addEventListener('paste', (event) => {
            const pasted = event.clipboardData?.getData('text')?.replace(/\D/g, '').slice(0, 6) ?? '';
            if (!pasted) return;
            event.preventDefault();
            [...pasted].forEach((digit, digitIndex) => { if (digits[digitIndex]) digits[digitIndex].value = digit; });
            digits[Math.min(pasted.length, digits.length) - 1]?.focus();
        });
    });
    change.addEventListener('click', () => { dialog.close(); email.focus(); });
    dialog.addEventListener('close', () => {
        revision++;
        if (document.activeElement !== email) form.querySelector('[data-slot-submit]')?.focus();
    });
    setRemaining();
}

export function initializePublicBooking(document, fetchImplementation = fetch, timers = {}) {
    initializeAvailability(document, fetchImplementation);
    initializeBookingWizard(document);
    const now = timers.now ?? Date.now;
    const setIntervalImplementation = timers.setInterval ?? setInterval;
    const clearIntervalImplementation = timers.clearInterval ?? clearInterval;
    document.querySelectorAll('[data-public-booking]').forEach((form) => {
        updateBookingSubmit(form);
        document.addEventListener('booking:authentication-changed', () => updateBookingSubmit(form));
        initializeBookingOtpDialog(document, form, fetchImplementation, now, setIntervalImplementation, clearIntervalImplementation);
    });
}
