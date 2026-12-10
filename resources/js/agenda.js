const PIXELS_PER_MINUTE = 1.25;

export function addDays(date, amount) {
    const value = new Date(`${date}T12:00:00Z`);
    value.setUTCDate(value.getUTCDate() + amount);
    return value.toISOString().slice(0, 10);
}

export function minuteLabel(minutes) {
    return `${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
}

export function blockGeometry(appointment, firstMinute) {
    return { top: (appointment.start - firstMinute) * PIXELS_PER_MINUTE, height: (appointment.end - appointment.start) * PIXELS_PER_MINUTE };
}

export function layoutBlocks(items) {
    const result = {};
    let group = [];
    let laneEnds = [];
    let groupEnd = -1;
    const finish = () => group.forEach(item => { result[item.id].lanes = laneEnds.length; });
    for (const item of [...items].sort((a, b) => a.start - b.start || a.id - b.id)) {
        if (item.start >= groupEnd) { finish(); group = []; laneEnds = []; }
        let lane = laneEnds.findIndex(end => end <= item.start);
        if (lane === -1) { lane = laneEnds.length; }
        laneEnds[lane] = item.end;
        result[item.id] = { lane, lanes: 1 };
        group.push(item);
        groupEnd = Math.max(...laneEnds);
    }
    finish();
    return result;
}

export function slotAvailable(day, barberId, minute, busy, ignoreId = null) {
    return !!day?.windows?.some(window => Number(window.barber_id) === Number(barberId) && minute >= window.start && minute + 15 <= window.end)
        && !busy.some(item => item.id !== ignoreId && item.date === day.date && Number(item.barber_id) === Number(barberId) && item.start < minute + 15 && item.end > minute);
}

export function createAgenda(initial, endpoint, personalSpace = false) {
    return {
        data: initial,
        endpoint,
        date: initial.date,
        view: initial.view,
        filters: personalSpace ? { service_id: initial.filters.service_id, status: initial.filters.status } : { ...initial.filters },
        sort: 'time',
        direction: 'asc',
        filtersOpen: false,
        summaryOpen: true,
        loading: false,
        saving: false,
        error: '',
        notice: '',
        selectedId: null,
        rescheduleStart: '',
        rescheduleBarber: '',
        dragging: null,
        weekChooser: null,
        weekChooserTrigger: null,
        requestNumber: 0,
        timer: null,
        controller: null,
        clock: new Date(),
        init() {
            const params = new URL(window.location.href).searchParams;
            this.sort = params.get('sort') || 'time';
            this.direction = params.get('direction') || 'asc';
            const requestedAppointmentId = params.get('appointment');
            if (requestedAppointmentId !== null && /^\d+$/.test(requestedAppointmentId)) {
                const appointmentId = Number(requestedAppointmentId);
                if (Number.isSafeInteger(appointmentId) && appointmentId > 0) {
                    const appointment = this.data.appointments.find(item => item.id === appointmentId);
                    if (appointment) { this.$nextTick(() => this.open(appointment)); }
                }
            }
            if (!params.has('view') && window.matchMedia('(max-width: 639px)').matches) {
                this.view = 'list';
                this.data.view = 'list';
            }
            this.timer = window.setInterval(() => {
                this.clock = new Date();
                if (!document.hidden && !this.loading && !this.saving && !window.bhActiveSlideOverId) {
                    this.load(false);
                }
            }, 30000);
            this.$el.addEventListener('click', event => {
                const trigger = event.target.closest('[data-slide-over-trigger]');
                if (trigger) { this.lastTrigger = trigger; }
            }, true);
            this.$el.addEventListener('submit', event => {
                if (event.target.id === 'appointment-create') {
                    event.preventDefault();
                    this.create(event.target);
                }
            });
            this.popstateHandler = () => {
                const params = new URL(window.location.href).searchParams;
                this.date = params.get('date') || this.data.today;
                this.view = params.get('view') || (window.matchMedia('(max-width: 639px)').matches ? 'list' : 'day');
                this.filters = Object.fromEntries((personalSpace ? ['service_id', 'status'] : ['barber_id', 'service_id', 'status']).map(key => [key, params.get(key) || '']));
                this.load();
            };
            window.addEventListener('popstate', this.popstateHandler);
            this.viewportHandler = () => this.fitViewport();
            window.addEventListener('resize', this.viewportHandler);
            window.visualViewport?.addEventListener('resize', this.viewportHandler);
            if (window.ResizeObserver) {
                this.viewportObserver = new window.ResizeObserver(this.viewportHandler);
                for (let sibling = this.$el.previousElementSibling; sibling; sibling = sibling.previousElementSibling) {
                    this.viewportObserver.observe(sibling);
                }
                const footer = this.$el.closest('main')?.nextElementSibling;
                if (footer?.tagName === 'FOOTER') { this.viewportObserver.observe(footer); }
            }
            this.$nextTick(() => this.fitViewport());
        },
        destroy() {
            window.clearInterval(this.timer);
            this.controller?.abort();
            window.removeEventListener('popstate', this.popstateHandler);
            window.removeEventListener('resize', this.viewportHandler);
            window.visualViewport?.removeEventListener('resize', this.viewportHandler);
            this.viewportObserver?.disconnect();
        },
        get selected() {
            return this.data.appointments.find(item => item.id === this.selectedId) || null;
        },
        get activeFilterCount() {
            return Object.values(this.filters).filter(value => value !== '' && value !== null && value !== undefined).length;
        },
        get filtered() { return this.activeFilterCount > 0; },
        get singleBarberDay() { return this.view === 'day' && this.visibleBarbers.length === 1; },
        get selectedDay() {
            return this.data.days.find(day => day.date === this.date) || null;
        },
        get title() {
            return this.data.permissions?.manage ? 'Agenda' : 'Mi agenda';
        },
        get weekDays() {
            return [...(this.data.days || [])].sort((left, right) => left.date.localeCompare(right.date));
        },
        get dayWindow() {
            return this.selectedDay?.windows.find(window => window.barber_id === this.visibleBarbers[0]?.id) || null;
        },
        get nextAppointment() {
            const barberId = this.visibleBarbers[0]?.id;
            return this.data.appointments
                .filter(item => item.status === 'scheduled' && item.date === this.date && item.barber_id === barberId && item.starts_at >= this.data.now)
                .sort((left, right) => left.starts_at.localeCompare(right.starts_at) || left.id - right.id)[0] || null;
        },
        get toolbarDate() {
            if (this.view === 'week' && this.data.range) {
                const options = { day: 'numeric', month: 'long' };
                return `${this.dateLabel(this.data.range.start, options)} – ${this.dateLabel(this.data.range.end, { ...options, year: 'numeric' })}`;
            }
            const date = this.date || this.data.date;
            const label = this.dateLabel(date, { weekday: 'long', day: 'numeric', month: 'long', ...(date.slice(0, 4) !== this.data.today.slice(0, 4) ? { year: 'numeric' } : {}) });
            return label.charAt(0).toUpperCase() + label.slice(1);
        },
        pixelOffset(minutes) { return minutes * PIXELS_PER_MINUTE; },
        durationLabel(minutes) {
            const hours = Math.floor(minutes / 60);
            const remainder = minutes % 60;
            return [hours ? `${hours} h` : '', remainder ? `${remainder} min` : ''].filter(Boolean).join(' ') || '0 min';
        },
        fitViewport() {
            const main = this.$el.closest('main');
            const padding = main ? parseFloat(window.getComputedStyle(main).paddingBottom) || 0 : 0;
            const footer = main?.nextElementSibling?.tagName === 'FOOTER' ? main.nextElementSibling.getBoundingClientRect().height : 0;
            const top = this.$el.getBoundingClientRect().top + window.scrollY;
            this.$el.style.setProperty('--agenda-height', `${Math.max(0, window.innerHeight - top - padding - footer)}px`);
        },
        toggleFilters() {
            this.filtersOpen = !this.filtersOpen;
            if (this.filtersOpen) { this.$nextTick(() => this.$refs.filtersPanel.querySelector('select').focus()); }
        },
        closeFilters() {
            this.filtersOpen = false;
            this.$refs.filterTrigger.focus();
        },
        get visibleBarbers() {
            return this.data.barbers.filter(barber => !this.filters.barber_id || Number(this.filters.barber_id) === barber.id);
        },
        get unplacedAppointments() {
            const activeIds = this.visibleBarbers.map(barber => barber.id);
            return this.data.appointments.filter(item => !activeIds.includes(item.barber_id));
        },
        get firstMinute() {
            const starts = this.data.days.map(day => day.opens_at).filter(value => value !== null);
            starts.push(...this.data.appointments.map(item => item.start));
            return starts.length ? Math.floor(Math.min(...starts) / 60) * 60 : 540;
        },
        get lastMinute() {
            const ends = this.data.days.map(day => day.closes_at).filter(value => value !== null);
            ends.push(...this.data.appointments.map(item => item.end));
            return ends.length ? Math.ceil(Math.max(...ends) / 60) * 60 : 1080;
        },
        get hours() {
            return Array.from({ length: Math.ceil((this.lastMinute - this.firstMinute) / 60) }, (_, index) => this.firstMinute + index * 60);
        },
        get slots() {
            return Array.from({ length: Math.ceil((this.lastMinute - this.firstMinute) / 15) }, (_, index) => this.firstMinute + index * 15);
        },
        get calendarHeight() { return (this.lastMinute - this.firstMinute) * PIXELS_PER_MINUTE; },
        get nowMinute() {
            const parts = new Intl.DateTimeFormat('en-GB', { timeZone: this.data.timezone, hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(this.clock);
            return Number(parts.find(part => part.type === 'hour').value) * 60 + Number(parts.find(part => part.type === 'minute').value);
        },
        get nowWithinRange() {
            return this.nowMinute >= this.firstMinute && this.nowMinute <= this.lastMinute;
        },
        get showNow() {
            return this.date === this.data.today && this.nowWithinRange;
        },
        time: minuteLabel,
        dateLabel(date, options = { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }) {
            return new Intl.DateTimeFormat('es-MX', { ...options, timeZone: 'UTC' }).format(new Date(`${date}T12:00:00Z`));
        },
        historyDate(value) {
            if (!value) { return 'Sin registro'; }
            return `${this.dateLabel(value.slice(0, 10), { day: '2-digit', month: '2-digit', year: 'numeric' })} ${value.slice(11, 16)}`;
        },
        statusLabel(status) {
            return { scheduled: 'Programada', completed: 'Completada', cancelled: 'Cancelada', no_show: 'No asistió' }[status] || status;
        },
        appointmentLabel(item) {
            const details = `${this.time(item.start)}–${this.time(item.end)} · ${item.customer_name} · ${item.service_name} · ${item.barber_name} · ${item.status_label}`;
            return this.expiredScheduled(item) ? `${details} · Pendiente de registrar resultado` : details;
        },
        style(item) {
            const geometry = blockGeometry(item, this.firstMinute);
            const { lane, lanes } = layoutBlocks(this.appointmentsFor(item.date, item.barber_id))[item.id];
            return { top: `${geometry.top}px`, height: `${geometry.height}px`, left: `calc(${lane * 100 / lanes}% + 4px)`, right: `calc(${(lanes - lane - 1) * 100 / lanes}% + 4px)` };
        },
        weekStyle(item) {
            const geometry = blockGeometry(item, this.firstMinute);
            const { lane, lanes } = layoutBlocks(this.weekAppointments(item.date))[item.id];
            return { top: `${geometry.top}px`, height: `${geometry.height}px`, left: `calc(${lane * 100 / lanes}% + 2px)`, right: `calc(${(lanes - lane - 1) * 100 / lanes}% + 2px)` };
        },
        weekAvailability(day, minute) {
            if (!day || day.closed) { return []; }
            return this.visibleBarbers.map(barber => ({ barberId: barber.id, available: this.available(day, barber.id, minute) }));
        },
        weekSlotState(day, minute) {
            const availability = this.weekAvailability(day, minute);
            const available = availability.filter(item => item.available).length;
            if (!availability.length || available === 0) { return 'unavailable'; }
            return available === availability.length ? 'available' : 'partial';
        },
        weekAvailabilityLabel(day, minute) {
            const options = this.weekChooserOptions(day, minute);
            const available = options.filter(option => option.available).length;
            if (!options.length || !available) { return 'sin barberos disponibles'; }
            return available === options.length ? `disponible para ${available} ${available === 1 ? 'barbero' : 'barberos'}` : `disponibilidad parcial, ${available} de ${options.length} barberos`;
        },
        weekChooserOptions(day, minute, ignoreId = null) {
            if (!day || day.closed) { return []; }
            return this.visibleBarbers.map(barber => {
                const window = (day.windows || []).find(item => Number(item.barber_id) === barber.id && minute >= item.start && minute + 15 <= item.end) || null;
                return {
                    barberId: barber.id,
                    barberName: barber.name,
                    available: !!window && this.available(day, barber.id, minute, ignoreId),
                    window: window ? { start: window.start, end: window.end } : null,
                };
            });
        },
        openWeekChooser(day, minute, trigger = null) {
            this.weekChooser = { day, minute, appointmentId: this.dragging };
            this.weekChooserTrigger = trigger || document.activeElement;
            this.lastTrigger = this.weekChooserTrigger;
            this.$nextTick(() => {
                const dialog = [...(this.$refs.weekCalendar?.querySelectorAll('.agenda-week__chooser') || [])].find(element => element.getClientRects().length);
                dialog?.querySelector('button:not(:disabled)')?.focus();
            });
        },
        closeWeekChooser() {
            const trigger = this.weekChooserTrigger;
            this.weekChooser = null;
            this.weekChooserTrigger = null;
            trigger?.focus();
        },
        chooseWeekBarber(day, barberId, minute) {
            const appointmentId = this.weekChooser?.appointmentId ?? this.dragging;
            const option = this.weekChooserOptions(day, minute, appointmentId).find(item => item.barberId === Number(barberId));
            if (!option?.available) { return false; }
            const appointment = appointmentId && this.data.appointments.find(item => item.id === appointmentId);
            if (appointment?.can_reschedule) {
                this.dragging = null;
                this.closeWeekChooser();
                this.rescheduleAt(day, barberId, minute, appointment);
            } else {
                this.closeWeekChooser();
                this.createAt(day, barberId, minute);
            }
            return true;
        },
        slotPast(day, minute) {
            return !!day && (day.date < this.data.today || (day.date === this.data.today && minute < this.nowMinute));
        },
        get localNow() {
            const parts = new Intl.DateTimeFormat('en-CA', {
                timeZone: this.data.timezone || 'UTC',
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                hourCycle: 'h23',
            }).formatToParts(this.clock);
            const values = Object.fromEntries(parts.map(part => [part.type, part.value]));
            return `${values.year}-${values.month}-${values.day}T${values.hour}:${values.minute}`;
        },
        expiredScheduled(item) {
            return item.status === 'scheduled' && `${item.date}T${this.time(item.end)}` <= this.localNow;
        },
        appointmentsFor(date, barberId = null) {
            return this.data.appointments.filter(item => item.date === date && (barberId === null || item.barber_id === barberId));
        },
        weekAppointments(date) {
            return this.appointmentsFor(date).filter(item => this.visibleBarbers.some(barber => barber.id === item.barber_id));
        },
        statusCounts(date, barberId) {
            const counts = { scheduled: 0, completed: 0, cancelled: 0, no_show: 0 };
            for (const item of this.appointmentsFor(date, barberId)) {
                if (Object.hasOwn(counts, item.status)) { counts[item.status] += 1; }
            }
            return counts;
        },
        barberMetrics(day, barberId) {
            const windows = (day?.windows || [])
                .filter(window => Number(window.barber_id) === Number(barberId) && window.end > window.start)
                .map(window => [window.start, window.end]);
            const mergedWindows = this.mergeIntervals(windows);
            const intervals = (this.data.busy || [])
                .filter(item => item.date === day?.date && Number(item.barber_id) === Number(barberId) && item.end > item.start)
                .flatMap(item => mergedWindows
                    .map(([start, end]) => [Math.max(start, item.start), Math.min(end, item.end)])
                    .filter(([start, end]) => start < end));
            const available = mergedWindows.reduce((total, [start, end]) => total + end - start, 0);
            const occupied = this.mergeIntervals(intervals).reduce((total, [start, end]) => total + end - start, 0);
            return { available, occupied, occupancy: available > 0 ? Math.round(occupied / available * 1000) / 10 : 0 };
        },
        mergeIntervals(intervals) {
            const merged = [];
            for (const [start, end] of intervals.sort((left, right) => left[0] - right[0] || left[1] - right[1])) {
                const previous = merged.at(-1);
                if (previous && start <= previous[1]) { previous[1] = Math.max(previous[1], end); }
                else { merged.push([start, end]); }
            }
            return merged;
        },
        barberDaySummary(barber) {
            const appointments = this.appointmentsFor(this.date, barber.id);
            const windows = (this.selectedDay?.windows || []).filter(window => Number(window.barber_id) === Number(barber.id));
            const hours = windows.length ? `${this.time(Math.min(...windows.map(window => window.start)))}–${this.time(Math.max(...windows.map(window => window.end)))}` : 'No disponible';
            return `${appointments.length} ${appointments.length === 1 ? 'cita' : 'citas'} · ${hours}`;
        },
        toggleSummary() {
            this.summaryOpen = !this.summaryOpen;
            this.$nextTick(() => {
                const trigger = this.summaryOpen ? this.$refs.summaryCollapse : this.$refs.summaryReopen;
                trigger?.focus();
            });
        },
        available(day, barberId, minute, ignoreId = null) {
            return slotAvailable(day, barberId, minute, this.data.busy || [], ignoreId)
                && `${day.date}T${this.time(minute)}` > String(this.data.now).slice(0, 16);
        },
        working(day, barberId, minute) {
            return day.windows.some(window => window.barber_id === barberId && minute >= window.start && minute < window.end);
        },
        async load(showLoading = true) {
            this.controller?.abort();
            this.controller = new AbortController();
            const requestNumber = ++this.requestNumber;
            const url = new URL(this.endpoint, window.location.origin);
            url.searchParams.set('date', this.date);
            url.searchParams.set('view', this.view);
            if (this.view === 'list') {
                url.searchParams.set('sort', this.sort);
                url.searchParams.set('direction', this.direction);
            }
            for (const [key, value] of Object.entries(this.filters)) {
                if (value !== '' && value !== null && value !== undefined) { url.searchParams.set(key, value); }
            }
            this.loading = showLoading;
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: this.controller.signal });
                if (!response.ok) { throw new Error('No se pudo actualizar la agenda. Revisa la conexión o vuelve a iniciar sesión.'); }
                const payload = await response.json();
                if (requestNumber !== this.requestNumber) { return false; }
                this.data = payload;
                this.clock = new Date();
                window.history.replaceState({}, '', url);
                return true;
            } catch (error) {
                if (error.name !== 'AbortError') { this.error = error.message || 'Error de conexión. Intenta actualizar la agenda.'; }
                return false;
            } finally {
                if (requestNumber === this.requestNumber) { this.loading = false; }
            }
        },
        navigate(amount) {
            this.date = addDays(this.date, amount * (this.view === 'week' ? 7 : 1));
            this.error = '';
            this.load();
        },
        changeView(view) { this.view = view; this.load(); },
        sortUrl(column) {
            if (!['time', 'customer', 'service', 'barber'].includes(column)) { return this.endpoint; }
            const url = new URL(this.endpoint, window.location.origin);
            url.searchParams.set('date', this.date);
            url.searchParams.set('view', this.view);
            for (const [key, value] of Object.entries(this.filters)) {
                if (value !== '' && value !== null && value !== undefined) { url.searchParams.set(key, value); }
            }
            url.searchParams.set('sort', column);
            url.searchParams.set('direction', this.sort === column && this.direction === 'asc' ? 'desc' : 'asc');
            return url.toString();
        },
        sortLinkClick(event, column) {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) { return false; }
            event.preventDefault();
            return this.sortBy(column);
        },
        sortBy(column) {
            if (!['time', 'customer', 'service', 'barber'].includes(column)) { return false; }
            this.direction = this.sort === column && this.direction === 'asc' ? 'desc' : 'asc';
            this.sort = column;
            this.load();
            return true;
        },
        clearFilters() { this.filters = personalSpace ? { service_id: '', status: '' } : { barber_id: '', service_id: '', status: '' }; this.load(); },
        open(item) {
            this.selectedId = item.id;
            this.rescheduleStart = item.starts_at;
            this.rescheduleBarber = String(item.barber_id);
            this.showPanel('agenda-details');
        },
        createAt(day = null, barberId = null, minute = null) {
            this.error = '';
            const selectedDay = day?.date || this.date;
            this.$dispatch('agenda-create-prefill', {
                date: selectedDay,
                startsAt: `${selectedDay}T${this.time(minute ?? this.firstMinute)}`,
                barberId: barberId || this.filters.barber_id || (this.visibleBarbers.length === 1 ? this.visibleBarbers[0].id : ''),
            });
            this.showPanel('create-appointment');
        },
        showPanel(id) {
            this.filtersOpen = false;
            (this.lastTrigger || this.$el).dispatchEvent(new CustomEvent('form-slide-over-open', { bubbles: true, detail: { id } }));
        },
        async mutate(url, form, method = 'POST') {
            if (this.saving) { return false; }
            this.saving = true;
            this.error = '';
            this.notice = '';
            if (method !== 'POST') { form.set('_method', method); }
            try {
                const response = await fetch(url, { method: 'POST', headers: { Accept: 'application/json' }, body: form });
                const payload = await response.json().catch(() => null);
                if (!payload) {
                    this.error = 'No se pudo confirmar la operación. Revisa tu sesión y actualiza la agenda antes de repetirla.';
                    return false;
                }
                if (!response.ok) {
                    this.error = Object.values(payload.errors || {}).flat().join(' ') || payload.message || 'No se pudo guardar. Actualiza la agenda y revisa tus permisos.';
                    return false;
                }
                this.notice = payload.message || 'Operación completada correctamente.';
                return true;
            } catch {
                this.error = 'Error de conexión. No se pudo confirmar la operación. Actualiza la agenda antes de volver a intentarlo.';
                return false;
            } finally { this.saving = false; }
        },
        csrfForm() {
            const form = new FormData();
            form.set('_token', document.querySelector('meta[name="csrf-token"]').content);
            return form;
        },
        async create(form) {
            if (await this.mutate(form.action, new FormData(form))) {
                this.$dispatch('form-slide-over-close', { id: 'create-appointment' });
                if (!await this.load(false)) { this.error = 'La cita fue guardada, pero no se pudo actualizar la agenda. Usa «Actualizar agenda»; no vuelvas a crearla.'; }
            }
        },
        async action(kind) {
            const item = this.selected;
            if (!item || !item[`can_${kind}`]) { return; }
            if (['cancel', 'no_show'].includes(kind) && !window.confirm(kind === 'cancel' ? '¿Cancelar esta cita?' : '¿Marcar esta cita como no asistió?')) { return; }
            const form = this.csrfForm();
            if (kind === 'reschedule') {
                form.set('starts_at', this.rescheduleStart);
                if (this.data.permissions.manage) { form.set('barber_id', this.rescheduleBarber); }
            }
            if (await this.mutate(item.urls[kind], form, kind === 'reschedule' ? 'PUT' : 'POST')) {
                if (!await this.load(false)) { this.error = 'La operación fue guardada, pero no se pudo actualizar la agenda. Usa «Actualizar agenda» antes de repetirla.'; }
            }
        },
        startDrag(event, item) {
            if (!item.can_reschedule || this.saving) { event.preventDefault(); return; }
            this.dragging = item.id;
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', String(item.id));
        },
        async drop(event, day, barberId, minute) {
            event.preventDefault();
            const item = this.data.appointments.find(value => value.id === this.dragging);
            this.dragging = null;
            if (!item?.can_reschedule || !this.available(day, barberId, minute, item.id)) { return; }
            await this.rescheduleAt(day, barberId, minute, item);
        },
        async rescheduleAt(day, barberId, minute, item) {
            if (!item?.can_reschedule || !this.available(day, barberId, minute, item.id)) { return false; }
            const form = this.csrfForm();
            form.set('starts_at', `${day.date}T${this.time(minute)}`);
            if (this.data.permissions.manage) { form.set('barber_id', barberId); }
            if (await this.mutate(item.urls.reschedule, form, 'PUT')) { await this.load(false); return true; }
            return false;
        },
    };
}
