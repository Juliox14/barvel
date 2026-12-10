import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';

const dashboardPath = '/barbershops/weekly-browser-test/dashboard';

async function seedDashboard(page, scenario = 'next', multirole = false) {
    const env = { ...process.env, BARVEL_DASHBOARD_SCENARIO: scenario };
    if (multirole) env.BARVEL_DASHBOARD_MULTIROLE = '1';
    execFileSync('php', ['tests/Browser/weekly-server.php', '--seed'], { env });
    const fixture = JSON.parse(execFileSync('php', ['tests/Browser/dashboard-seed.php', '--seed'], { env }).toString());
    await page.clock.setFixedTime(new Date(fixture.now));
    return fixture;
}

async function signIn(page, email) {
    await page.goto('/login');
    await page.getByLabel('Correo electrónico', { exact: true }).fill(email);
    await page.getByLabel('Contraseña', { exact: true }).fill('Browser-test-password!42');
    await page.getByRole('button', { name: 'Entrar', exact: true }).click();
    await page.waitForURL(/dashboard/);
}

async function closeMobileNotices(page) {
    for (const name of ['Cerrar aviso de instalación', 'Cerrar aviso de notificaciones']) {
        const button = page.getByRole('button', { name, exact: true });
        if (await button.isVisible().catch(() => false)) {
            await button.click();
        }
    }
}

async function noHorizontalOverflow(page) {
    await expect(page.locator('body.bh-app')).toHaveCSS('background-color', 'rgb(12, 11, 9)');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

async function assertKeyboardFocus(page, locator) {
    await locator.focus();
    await page.keyboard.press('Tab');
    expect(await page.evaluate(() => {
        const element = document.activeElement;
        const style = getComputedStyle(element);
        return element.matches(':focus-visible') && (style.boxShadow !== 'none' || (style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0));
    })).toBe(true);
}

test('owner-barber sees unified business and personal dashboard on desktop and mobile', async ({ page }, testInfo) => {
    await seedDashboard(page, 'next', true);
    await signIn(page, 'weekly@example.test');
    await page.goto(dashboardPath);
    await closeMobileNotices(page, testInfo);

    await expect(page.locator('[data-dashboard-content]')).toHaveAttribute('data-mode', 'combined');
    await expect(page.getByRole('heading', { name: 'Resumen del negocio', exact: true })).toBeVisible();
    await expect(page.getByText('Citas del negocio', { exact: true })).toBeVisible();
    await expect(page.getByRole('region', { name: 'Mi agenda de hoy' })).toBeVisible();
    await expect(page.locator('#next-appointment-heading')).toHaveText('Owner next customer');
    const tenantNavigation = page.getByRole('navigation', { name: 'Navegación de barbería' });
    await expect(tenantNavigation.getByText('Administración', { exact: true })).toBeVisible();
    await expect(tenantNavigation.getByText('Mi espacio de barbero', { exact: true })).toBeVisible();
    for (const label of ['Inicio', 'Agenda general', 'Clientes', 'Equipo', 'Disponibilidad del equipo', 'Servicios', 'Mis citas', 'Mis servicios', 'Mi disponibilidad', 'Mi perfil profesional']) {
        await expect(tenantNavigation.getByRole('link', { name: label, exact: true })).toBeVisible();
    }
    await expect(tenantNavigation.getByRole('link', { name: 'Inicio', exact: true })).toHaveCount(1);
    await expect(page.getByRole('link', { name: 'Mi jornada', exact: true })).toHaveCount(0);
    await expect(page.getByText('Ingresos cobrados', { exact: true })).toHaveCount(0);
    await expect(page.getByText('UTC', { exact: true })).toHaveCount(0);
    const nextAppointment = page.getByRole('region', { name: 'Owner next customer' });
    await expect(nextAppointment.getByText('Precio del servicio: $45.00', { exact: true })).toBeVisible();
    const detailsLink = page.getByRole('link', { name: 'Ver detalles', exact: true });
    await expect(detailsLink).toHaveAttribute('href', /appointment=\d+/);
    await assertKeyboardFocus(page, page.getByRole('link', { name: 'Ver cita', exact: true }));
    await noHorizontalOverflow(page);
    await page.screenshot({ path: testInfo.outputPath('multirole-dashboard.png'), fullPage: true });
    const teamUrl = await tenantNavigation.getByRole('link', { name: 'Equipo', exact: true }).getAttribute('href');
    const profileUrl = await tenantNavigation.getByRole('link', { name: 'Mi perfil profesional', exact: true }).getAttribute('href');
    const mobile = page.viewportSize().width < 1024;
    if (mobile) {
        await page.getByRole('button', { name: 'Abrir menú', exact: true }).click();
        await expect(tenantNavigation.getByRole('link', { name: 'Agenda general', exact: true })).toBeInViewport();
        await page.screenshot({ path: testInfo.outputPath('multirole-navigation.png') });
        await page.keyboard.press('Escape');
    }
    await detailsLink.click();
    await expect(page.getByRole('heading', { name: 'Detalles de la cita', exact: true })).toBeVisible();
    await expect(page).toHaveURL(/\/my\/appointments/);
    await noHorizontalOverflow(page);

    await page.goto(profileUrl);
    await closeMobileNotices(page);
    await expect(page.getByLabel('Nombre profesional')).toHaveValue('Owner barber profile');
    await expect(tenantNavigation.getByRole('link', { name: 'Mi perfil profesional', exact: true })).toHaveAttribute('aria-current', 'page');
    await page.screenshot({ path: testInfo.outputPath('multirole-profile.png'), fullPage: true });
    await noHorizontalOverflow(page);

    await page.goto(teamUrl);
    await closeMobileNotices(page);
    await page.locator('article').filter({ hasText: 'Browser test owner' }).getByRole('button', { name: 'Administrar', exact: true }).click();
    const teamForm = page.getByRole('dialog', { name: 'Administrar miembro' });
    await expect(teamForm.getByRole('checkbox', { name: 'Barbero', exact: true })).toBeChecked();
    await expect(teamForm.getByRole('checkbox', { name: 'Administrador', exact: true })).toHaveCount(0);
    await page.screenshot({ path: testInfo.outputPath('multirole-team.png') });
    await page.keyboard.press('Escape');
    await expect(teamForm).not.toBeVisible();
});

test('barber sees the next personal appointment without administrative content on desktop and mobile', async ({ page }, testInfo) => {
    await seedDashboard(page);
    await signIn(page, 'dashboard.barber@example.test');
    await page.goto(dashboardPath);
    await closeMobileNotices(page, testInfo);

    await expect(page.getByRole('heading', { name: '¡Hola, Browser!', exact: true })).toBeVisible();
    await expect(page.getByText('Mi jornada', { exact: true })).toBeVisible();
    await expect(page.locator('#next-appointment-heading')).toHaveText('Personal next customer');
    const tenantNavigation = page.getByRole('navigation', { name: 'Navegación de barbería' });
    await expect(tenantNavigation.getByText('Mi espacio de barbero', { exact: true })).toBeVisible();
    for (const label of ['Inicio', 'Mis citas', 'Mis clientes', 'Mis servicios', 'Mi perfil profesional']) {
        await expect(tenantNavigation.getByRole('link', { name: label, exact: true })).toBeVisible();
    }
    for (const label of ['Clientes', 'Equipo', 'Disponibilidad del equipo', 'Horarios', 'Servicios']) {
        await expect(tenantNavigation.getByRole('link', { name: label, exact: true })).toHaveCount(0);
    }
    await expect(page.getByText('Comienza en', { exact: false })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Equipo de hoy', exact: true })).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Requiere atención', exact: true })).toHaveCount(0);
    await expect(page.getByText('Owner next customer', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Equipo', exact: true })).toHaveCount(0);
    await expect(page.getByText('UTC', { exact: true })).toHaveCount(0);
    await assertKeyboardFocus(page, page.getByRole('link', { name: 'Ver detalles', exact: true }));
    await page.getByRole('link', { name: 'Ver detalles', exact: true }).click();
    await expect(page.getByRole('heading', { name: 'Detalles de la cita', exact: true })).toBeVisible();
    await noHorizontalOverflow(page);
});

test('dashboard refresh keeps server-rendered content on failure and succeeds on retry', async ({ page }, testInfo) => {
    await seedDashboard(page);
    await signIn(page, 'weekly@example.test');
    await page.goto(dashboardPath);
    await closeMobileNotices(page, testInfo);
    await expect(page.getByText('Owner next customer', { exact: true })).toBeVisible();

    let requests = 0;
    let releaseFailure;
    let held = false;
    await page.route('**/barbershops/weekly-browser-test/dashboard**', async route => {
        if (route.request().method() !== 'GET') {
            await route.continue();
            return;
        }
        requests += 1;
        if (requests === 1) {
            held = true;
            await new Promise(resolve => { releaseFailure = resolve; });
            await route.fulfill({ status: 503, contentType: 'text/html', body: '<p>Unavailable</p>' });
            return;
        }
        await route.continue();
    });

    const refresh = page.getByRole('button', { name: 'Actualizar', exact: true });
    const durations = await refresh.evaluate(element => getComputedStyle(element).transitionDuration.split(',').map(Number.parseFloat));
    expect(durations.every(duration => duration >= 0.15 && duration <= 0.2)).toBe(true);
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await refresh.click();
    await expect.poll(() => held).toBe(true);
    await expect(page.getByText('Actualizando la jornada… El contenido actual sigue disponible.', { exact: true })).toBeVisible();
    await expect(page.locator('[data-dashboard-content]')).toHaveAttribute('aria-busy', 'true');
    const loadingButton = page.getByRole('button', { name: 'Actualizando…', exact: true });
    await expect(loadingButton).toBeDisabled();
    const motion = await loadingButton.evaluate(element => ({
        duration: getComputedStyle(element).transitionDuration,
        animations: Array.from(element.querySelectorAll('*'), child => getComputedStyle(child).animationName),
    }));
    expect(motion.duration.split(',').every(duration => parseFloat(duration) <= 0.00001)).toBe(true);
    expect(motion.animations.every(name => name === 'none')).toBe(true);
    await page.screenshot({ path: testInfo.outputPath('business-loading.png'), fullPage: true });
    releaseFailure();
    const failure = page.getByText(/No se pudo actualizar\. Se conserva el contenido actual\. Reintenta\./);
    await expect(failure).toBeVisible();
    expect(await failure.evaluate(element => {
        const [red, green, blue] = getComputedStyle(element).color.match(/[\d.]+/g).map(Number);
        return red > green * 1.2 && red > blue * 1.2;
    })).toBe(true);
    await expect(page.getByText('Owner next customer', { exact: true })).toBeVisible();
    await page.screenshot({ path: testInfo.outputPath('business-refresh-error.png'), fullPage: true });

    await page.getByRole('button', { name: 'Actualizar', exact: true }).click();
    await expect(page.getByText('Dashboard actualizado.', { exact: true })).toBeVisible();
    await expect(page.getByText('Owner next customer', { exact: true })).toBeVisible();
    expect(requests).toBe(2);
    await noHorizontalOverflow(page);
});

for (const role of ['owner', 'barber']) {
    test(`${role} dashboard adapts to tablet and laptop widths`, async ({ page }, testInfo) => {
        await seedDashboard(page, 'next', role === 'owner');
        await signIn(page, role === 'owner' ? 'weekly@example.test' : 'dashboard.barber@example.test');

        for (const width of [768, 1280]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto(dashboardPath);
            await closeMobileNotices(page);
            await expect(page.getByRole('heading', { name: role === 'owner' ? 'Resumen del negocio' : '¡Hola, Browser!', exact: true })).toBeVisible();
            if (role === 'owner') {
                await expect(page.locator('[data-dashboard-content]')).toHaveAttribute('data-mode', 'combined');
                await expect(page.getByRole('region', { name: 'Mi agenda de hoy' })).toBeVisible();
            } else {
                await expect(page.locator('[data-dashboard-content]')).toHaveAttribute('data-mode', 'personal');
                await expect(page.getByText('Mi jornada', { exact: true })).toBeVisible();
            }
            await noHorizontalOverflow(page);

            if (width < 1024) {
                await page.getByRole('button', { name: 'Abrir menú', exact: true }).click();
                await expect(page.getByRole('navigation', { name: 'Navegación de barbería' }).getByRole('link', { name: role === 'owner' ? 'Agenda general' : 'Mis citas', exact: true })).toBeInViewport();
                await page.keyboard.press('Escape');
                await expect(page.getByRole('navigation', { name: 'Navegación de barbería' }).getByRole('link', { name: role === 'owner' ? 'Agenda general' : 'Mis citas', exact: true })).not.toBeInViewport();
                await expect(page.getByRole('button', { name: 'Abrir menú', exact: true })).toBeFocused();
            } else {
                await page.getByRole('button', { name: 'Contraer menú lateral', exact: true }).click();
                await expect(page.getByRole('button', { name: 'Expandir menú lateral', exact: true })).toBeVisible();
                const sidebar = page.locator('aside.bh-sidebar');
                for (const group of await sidebar.getByRole('navigation', { name: 'Navegación de barbería' }).locator(':scope > p').all()) {
                    await expect(group).toBeHidden();
                }
                if (role === 'owner') {
                    const reports = sidebar.locator('[data-report-navigation] > summary');
                    await expect(reports).toHaveAttribute('title', 'Reportes');
                    await expect(reports.locator(':scope > span').first()).toHaveCSS('font-size', '0px');
                }
                await expect(sidebar.locator('.bh-brand img:visible')).toHaveCount(1);
                await expect(sidebar.locator('.bh-brand img:visible')).toHaveAttribute('src', /images\/isotipo\.png$/);
                await expect(sidebar.getByRole('link', { name: role === 'owner' ? 'Agenda general' : 'Mis citas', exact: true })).toBeVisible();
                await page.screenshot({ path: testInfo.outputPath(`${role}-${width}-collapsed.png`), fullPage: true });
                await noHorizontalOverflow(page);
                await page.reload();
                await expect(page.getByRole('button', { name: 'Expandir menú lateral', exact: true })).toBeVisible();
                await expect(sidebar.locator('.bh-brand img:visible')).toHaveAttribute('src', /images\/isotipo\.png$/);
                await page.setViewportSize({ width: 768, height: 900 });
                await page.getByRole('button', { name: 'Abrir menú', exact: true }).click();
                await expect(sidebar.locator('.bh-brand img:visible')).toHaveAttribute('src', /images\/logo\.png$/);
                await expect(sidebar.getByRole('navigation', { name: 'Navegación de barbería' }).locator(':scope > p').first()).toBeVisible();
                await page.keyboard.press('Escape');
                await page.setViewportSize({ width, height: 900 });
                await expect(sidebar.locator('.bh-brand img:visible')).toHaveAttribute('src', /images\/isotipo\.png$/);
                await page.getByRole('button', { name: 'Expandir menú lateral', exact: true }).click();
                await expect(sidebar.locator('.bh-brand img:visible')).toHaveAttribute('src', /images\/logo\.png$/);
                for (const group of await sidebar.getByRole('navigation', { name: 'Navegación de barbería' }).locator(':scope > p').all()) {
                    await expect(group).toBeVisible();
                }
            }

            await page.screenshot({ path: testInfo.outputPath(`${role}-${width}.png`), fullPage: true });
        }
    });
}

const personalScenarios = {
    before: 'Jornada por comenzar',
    next: 'Personal next customer',
    current: 'Personal current customer',
    finished: 'Jornada finalizada',
    off: 'Día libre',
    zero: 'Disponibilidad restante',
    multiple: 'Personal current customer',
    stale: 'Cita pendiente de actualizar',
};

for (const [scenario, title] of Object.entries(personalScenarios)) {
    test(`personal scenario ${scenario} keeps the reference hierarchy and real state`, async ({ page }, testInfo) => {
        const fixture = await seedDashboard(page, scenario);
        await signIn(page, 'dashboard.barber@example.test');
        await page.goto(dashboardPath);
        await closeMobileNotices(page);
        await expect(page.locator('#next-appointment-heading')).toHaveText(title);
        const agenda = page.getByRole('region', { name: 'Mi agenda de hoy' });
        const progress = page.getByRole('progressbar', { name: 'Completadas', exact: true });
        if (['before', 'finished', 'off', 'zero'].includes(scenario)) {
            await expect(progress).toHaveCount(0);
            await expect(agenda.getByRole('heading', { name: /Hoy no|Todavía no/ })).toBeVisible();
        }
        if (scenario === 'before') {
            await expect(agenda.getByText(/No quedan citas para hoy/)).toHaveCount(0);
        }
        if (['finished', 'off'].includes(scenario)) {
            await expect(page.getByRole('link', { name: 'Ver agenda', exact: true })).toHaveAttribute('href', new RegExp('date=' + fixture.next_working_date));
            await expect(agenda.getByRole('link', { name: 'Abrir agenda', exact: true })).toHaveAttribute('href', new RegExp('date=' + fixture.next_working_date));
        }
        if (scenario === 'multiple') {
            await expect(progress).toHaveAttribute('aria-valuenow', '25');
            await expect(agenda.getByRole('article')).toHaveCount(6);
            await expect(page.getByRole('button', { name: 'Google Calendar conectado', exact: true })).toHaveCount(1);
        } else {
            await expect(page.getByRole('button', { name: 'Conectar Google Calendar', exact: true })).toHaveCount(1);
        }
        await expect(page.getByRole('navigation', { name: 'Accesos de mi trabajo' }).getByRole('link', { name: /Google Calendar/ })).toHaveCount(0);
        const positions = await page.locator('[data-dashboard-content]').evaluate(root => {
            const rect = selector => {
                const element = root.querySelector(selector);
                if (!element) return null;
                const { top, left, right } = element.getBoundingClientRect();
                return { top, left, right };
            };
            return {
                hero: rect('[aria-labelledby="next-appointment-heading"]'),
                agenda: rect('[aria-labelledby="personal-agenda-heading"]'),
                metrics: rect('[aria-label="Resumen de mi jornada"]'),
                quick: rect('[aria-label="Accesos de mi trabajo"]'),
            };
        });
        if (page.viewportSize().width >= 1280) {
            expect(positions.hero.top).toBeLessThan(positions.metrics.top);
            expect(positions.metrics.top).toBeLessThan(positions.agenda.top);
            if (positions.quick) {
                expect(Math.abs(positions.quick.top - positions.agenda.top)).toBeLessThan(2);
                expect(positions.agenda.right).toBeLessThanOrEqual(positions.quick.left);
            }
        } else {
            expect(positions.hero.top).toBeLessThan(positions.agenda.top);
            expect(positions.agenda.top).toBeLessThan(positions.metrics.top);
            if (positions.quick) expect(positions.metrics.top).toBeLessThan(positions.quick.top);
        }
        const quickNavigation = page.getByRole('navigation', { name: 'Accesos de mi trabajo' });
        const quickLinks = quickNavigation.getByRole('link');
        if (['finished', 'off'].includes(scenario)) {
            await expect(quickNavigation).toHaveCount(0);
        } else {
            await expect(quickLinks).toHaveCount(1);
            await expect(quickLinks.first()).toHaveAttribute('href', new RegExp('date=' + fixture.next_working_date));
        }
        if (['before', 'finished', 'off'].includes(scenario)) {
            expect(await page.locator('.dashboard-personal__hero > div > div > span[aria-hidden="true"]').first().evaluate(icon => {
                const channels = getComputedStyle(icon).backgroundColor.match(/[\d.]+/g).map(Number).slice(0, 3);
                return Math.max(...channels) - Math.min(...channels) <= 30;
            })).toBe(true);
        }
        for (const link of await quickLinks.all()) {
            const href = await link.getAttribute('href');
            expect(href).toMatch(/date=\d{4}-\d{2}-\d{2}/);
        }
        await expect(page.getByRole('link', { name: /Icons8/ })).toHaveCount(1);
        await noHorizontalOverflow(page);
        await page.screenshot({ path: testInfo.outputPath(`personal-${scenario}.png`), fullPage: true });
    });
}

for (const scenario of ['before', 'next', 'current', 'finished', 'off', 'zero', 'stale', 'multiple']) {
    test(`business scenario ${scenario} presents honest operations and prioritizes attention`, async ({ page }, testInfo) => {
        const fixture = await seedDashboard(page, scenario);
        await signIn(page, 'weekly@example.test');
        await page.goto(dashboardPath);
        await closeMobileNotices(page);
        const attention = page.getByRole('region', { name: /Requiere atención/ });
        if (!['stale', 'multiple'].includes(scenario)) {
            await expect(attention).toHaveCount(0);
            if (scenario === 'before') await expect(page.getByText(/No quedan citas para hoy/)).toHaveCount(0);
        } else {
            await expect(attention).toBeVisible();
            await expect(attention.getByRole('link', { name: /ya terminó sin actualizarse/ })).toHaveAttribute('href', /appointment=\d+/);
            await expect(page.getByText(/Desglose de hoy:/)).toContainText('1 sin actualizar');
        }
        const team = page.getByRole('region', { name: 'Equipo de hoy', exact: true });
        if (!['before', 'finished'].includes(scenario)) {
            const available = team.getByText('Disponible', { exact: true }).first();
            await expect(available).toBeVisible();
            await expect(available.locator('span')).toHaveCSS('background-color', 'rgb(52, 211, 153)');
        }
        const outside = team.getByText('Fuera de horario', { exact: true }).first();
        await expect(outside).toBeVisible();
        expect(await outside.locator('span').evaluate(dot => {
            const channels = getComputedStyle(dot).backgroundColor.match(/[\d.]+/g).map(Number).slice(0, 3);
            return Math.max(...channels) - Math.min(...channels) <= 30;
        })).toBe(true);
        if (['current', 'multiple'].includes(scenario)) {
            await expect(team.getByText('Cita en horario', { exact: true }).first().locator('span')).toHaveCSS('background-color', 'rgb(218, 174, 87)');
        }
        if (scenario === 'off') {
            expect(await team.getByText('Día libre', { exact: true }).first().locator('span').evaluate(dot => {
                const channels = getComputedStyle(dot).backgroundColor.match(/[\d.]+/g).map(Number).slice(0, 3);
                return Math.max(...channels) - Math.min(...channels) <= 30;
            })).toBe(true);
        }
        await expect(page.getByText(/no tiene registros de pago/)).toHaveCount(0);
        await noHorizontalOverflow(page);
        await page.screenshot({ path: testInfo.outputPath(`business-${scenario}.png`), fullPage: true });
    });
}

test('Calendar dialog owns Escape before the underlying mobile sidebar', async ({ page }) => {
    await seedDashboard(page);
    await signIn(page, 'dashboard.barber@example.test');
    await page.goto(dashboardPath);
    await closeMobileNotices(page);
    const mobile = page.viewportSize().width < 1024;
    if (mobile) {
        await page.getByRole('button', { name: 'Abrir menú', exact: true }).click();
    }
    await page.getByRole('button', { name: 'Conectar Google Calendar', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).not.toBeVisible();
    if (mobile) {
        const agenda = page.getByRole('navigation', { name: 'Navegación de barbería' }).getByRole('link', { name: 'Mis citas', exact: true });
        await expect(agenda).toBeInViewport();
        await page.keyboard.press('Escape');
        await expect(agenda).not.toBeInViewport();
        await expect(page.getByRole('button', { name: 'Abrir menú', exact: true })).toBeFocused();
    }
});
