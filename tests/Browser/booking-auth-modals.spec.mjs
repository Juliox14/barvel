import { execFileSync } from 'node:child_process';
import { readFileSync, existsSync, unlinkSync } from 'node:fs';
import { join } from 'node:path';
import { test, expect } from '@playwright/test';

const booking = '/barbershops/weekly-browser-test/book';
const password = 'Browser-test-password!42';
const authFrame = (page) => page.frameLocator('[data-booking-auth-frame]');

async function openBooking(page) {
    execFileSync('php', ['tests/Browser/weekly-server.php', '--seed', '--booking-auth'], { env: process.env });
    await page.goto(booking);
    await expect(page.locator('[data-booking-auth-open]')).toHaveCount(2);
}

async function login(page) {
    await page.getByRole('link', { name: 'Iniciar sesión', exact: true }).click();
    const frame = authFrame(page);
    await frame.getByLabel('Correo electrónico', { exact: true }).fill('booking-client@example.test');
    await frame.getByLabel('Contraseña', { exact: true }).fill(password);
    await frame.getByRole('button', { name: 'Iniciar sesión', exact: true }).click();
    await expect(page.locator('[data-booking-auth-dialog]')).not.toBeVisible();
    await expect(page.locator('[data-customer-state]')).toHaveAttribute('data-customer-state', 'unlinked');
}

test('tenant-branded modal switches states, handles Escape and restores booking focus', async ({ page }, testInfo) => {
    await openBooking(page);
    const join = page.locator('.bh-booking-auth-action--primary');
    await expect(join).toHaveCSS('background-color', 'rgb(36, 60, 132)');
    await expect(join).toHaveCSS('color', 'rgb(255, 255, 255)');
    await expect(join).toHaveCSS('text-decoration-line', 'none');
    await expect(page.locator('.bh-booking-auth-action--ghost')).toHaveCSS('text-decoration-line', 'none');
    await page.getByRole('link', { name: 'Iniciar sesión', exact: true }).click();
    const frame = authFrame(page);
    await expect(frame.locator('[data-customer-auth-page]')).toBeVisible();
    await expect(frame.getByLabel('Correo electrónico', { exact: true })).toBeFocused();
    await expect(frame.locator('img[src*="background"], img[src*="isotipo"]')).toHaveCount(0);
    await frame.getByRole('link', { name: '¿La olvidaste?' }).click();
    await expect(frame.getByRole('heading', { name: 'Recupera tu contraseña' })).toBeVisible();
    await frame.getByRole('link', { name: 'Volver a iniciar sesión' }).click();
    await frame.getByRole('link', { name: 'Crear cuenta', exact: true }).click();
    await expect(frame.getByRole('heading', { name: 'Crea tu cuenta', exact: true })).toBeVisible();
    expect(new URL(page.url()).pathname).toBe(booking);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.screenshot({ path: `/tmp/booking-auth-register-${testInfo.project.name}.png`, fullPage: true });
    await frame.getByLabel('Nombre completo').press('Escape');
    await expect(page.locator('[data-booking-auth-dialog]')).not.toBeVisible();
    await expect(page.getByRole('link', { name: 'Iniciar sesión', exact: true })).toBeFocused();
});

test('login keeps selections, contact data and wizard progress through session rotation', async ({ page }) => {
    await openBooking(page);
    await page.locator('.bh-public-barber-choice').nth(1).click();
    await page.locator('[data-service-list] input[type="radio"]').first().check();
    await expect(page.locator('input[name="slot"]').first()).toBeAttached();
    const service = await page.locator('[data-service-list] input:checked').inputValue();
    const professional = await page.locator('[name="barber_id"]:checked').inputValue();
    await page.locator('[data-public-booking] [name="name"]').evaluate((input) => { input.value = 'Nombre conservado'; });
    await page.locator('[data-public-booking] [name="phone"]').evaluate((input) => { input.value = '555123456'; });
    const step = await page.locator('[data-booking-wizard]').getAttribute('data-wizard-step');
    const token = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    await login(page);
    expect(new URL(page.url()).pathname).toBe(booking);
    await expect(page.locator('[data-service-list] input:checked')).toHaveValue(service);
    await expect(page.locator('[name="barber_id"]:checked')).toHaveValue(professional);
    await expect(page.locator('[data-public-booking] [name="name"]')).toHaveValue('Nombre conservado');
    await expect(page.locator('[data-public-booking] [name="phone"]')).toHaveValue('555123456');
    const wizard = page.locator('[data-booking-wizard]');
    if (step === null) {
        expect(await wizard.getAttribute('data-wizard-step')).toBeNull();
    } else {
        await expect(wizard).toHaveAttribute('data-wizard-step', step);
    }
    await expect(page.locator('[data-public-booking] [name="email"]')).toHaveValue('booking-client@example.test');
    await expect(page.locator('[data-public-booking]')).toHaveAttribute('data-email-verified', 'true');
    const freshToken = await page.locator('meta[name="csrf-token"]').getAttribute('content');
    expect(freshToken).not.toBe(token);
    await expect(page.locator('[data-public-booking] [name="_token"]')).toHaveValue(freshToken);
});

test('registration verifies by code and still requires an explicit join inside the modal', async ({ page }, testInfo) => {
    await openBooking(page);
    const mail = join(process.env.BARVEL_BROWSER_STATE_DIR, 'booking-auth-mail.json');
    if (existsSync(mail)) unlinkSync(mail);
    await page.locator('.bh-booking-auth-action--primary').click();
    const frame = authFrame(page);
    await frame.getByLabel('Nombre completo').fill('Cliente nuevo');
    await frame.getByLabel('Correo electrónico', { exact: true }).fill(`new-booking-client-${testInfo.project.name}@example.test`);
    await frame.locator('input[name="password"]').fill(password);
    await frame.locator('input[name="password_confirmation"]').fill(password);
    await frame.getByRole('button', { name: 'Crear cuenta y verificar correo' }).click();
    await expect(frame.getByRole('heading', { name: 'Verifica tu correo' })).toBeVisible();
    await expect.poll(() => existsSync(mail)).toBe(true);
    const { code } = JSON.parse(readFileSync(mail, 'utf8'));
    await frame.getByLabel('Código de verificación').fill(code);
    await frame.getByRole('button', { name: 'Verificar correo', exact: true }).click();
    await expect(frame.getByRole('button', { name: 'Confirmar que quiero unirme' })).toBeVisible();
    expect(new URL(page.url()).pathname).toBe(booking);
    await frame.getByRole('button', { name: 'Confirmar que quiero unirme' }).click();
    await expect(page.locator('[data-booking-auth-dialog]')).not.toBeVisible();
    await expect(page.locator('[data-customer-state]')).toHaveAttribute('data-customer-state', 'linked');
    await expect(page.getByRole('link', { name: 'Mi perfil', exact: true })).toBeVisible();
});


test('a guest summary is revalidated after login without moving its old session proof', async ({ page }, testInfo) => {
    await openBooking(page);
    await page.locator('.bh-public-barber-choice').nth(1).click();
    await page.locator('[data-service-list] input[type="radio"]').first().check();
    if (testInfo.project.name === 'mobile') {
        await page.getByRole('button', { name: 'Continuar', exact: true }).click();
    }
    const slot = page.getByRole('radio', { name: '09:30 First test barber', exact: true });
    await expect(slot).toBeAttached();
    await slot.locator('xpath=..').click();
    await expect(slot).toBeChecked();
    if (testInfo.project.name === 'mobile') {
        await page.getByRole('button', { name: 'Continuar', exact: true }).click();
    }
    const form = page.locator('[data-public-booking]');
    await expect(form.locator('[data-issue-code], [data-verify-code], [data-email-code]')).toHaveCount(0);
    const guestEmail = testInfo.project.name === 'mobile' ? 'booking-guest-mobile@example.test' : 'booking-client@example.test';
    await form.locator('[name="name"]').fill('');
    await form.locator('[data-slot-submit]').click();
    const otpDialog = page.locator('[data-booking-otp-dialog]');
    await expect(otpDialog).not.toBeVisible();
    await form.locator('[name="name"]').fill('Resumen conservado');
    await form.locator('[name="email"]').fill(guestEmail);
    await form.locator('[name="phone"]').fill('555123456');
    const mail = join(process.env.BARVEL_BROWSER_STATE_DIR, 'booking-auth-mail.json');
    if (existsSync(mail)) unlinkSync(mail);
    await form.locator('[data-slot-submit]').click();
    await expect(otpDialog).toBeVisible();
    await expect(otpDialog.locator('[data-booking-otp-digit]')).toHaveCount(6);
    await expect(otpDialog.locator('[data-booking-otp-digit]').first()).toHaveAttribute('maxlength', '6');
    const dialogBounds = await otpDialog.boundingBox();
    const viewport = page.viewportSize();
    if (testInfo.project.name === 'mobile') {
        expect(Math.abs(dialogBounds.y + dialogBounds.height - viewport.height)).toBeLessThanOrEqual(2);
    } else {
        expect(Math.abs(dialogBounds.y + dialogBounds.height / 2 - viewport.height / 2)).toBeLessThanOrEqual(24);
    }
    await expect.poll(() => existsSync(mail)).toBe(true);
    const { code } = JSON.parse(readFileSync(mail, 'utf8'));
    await otpDialog.getByRole('button', { name: 'Cerrar verificación' }).click();
    await expect(otpDialog).not.toBeVisible();
    await expect(form.locator('[data-slot-submit]')).toBeFocused();
    await expect(page.locator('[data-selected-slot]')).toContainText('09:30 con First test barber');
    await form.locator('[data-slot-submit]').click();
    await expect(otpDialog).toBeVisible();
    await expect(otpDialog.locator('[data-booking-otp-status]')).toContainText('sigue vigente');
    await otpDialog.locator('[data-booking-otp-digit]').first().fill(code);
    expect(await otpDialog.locator('[data-booking-otp-digit]').evaluateAll((inputs) => inputs.map((input) => input.value))).toEqual([...code]);
    await otpDialog.getByRole('button', { name: 'Verificar y reservar' }).click();
    await expect(page.getByRole('heading', { name: 'Revisa tu reserva', exact: true })).toBeVisible();
    const previous = await page.locator('input[name="draft_id"]').inputValue();
    await login(page);
    await expect(page.locator('input[name="draft_id"]')).not.toHaveValue(previous);
    await expect(page.locator('[data-booking-summary-details]')).toContainText('Resumen conservado');
    await expect(page.locator('[data-booking-summary-details]')).toContainText('booking-client@example.test');
    await page.getByRole('button', { name: 'Confirmar mi cita', exact: true }).click();
    await expect(page.getByRole('heading', { name: '¡Tu cita está confirmada!' })).toBeVisible();
    await expect(page.locator('[data-customer-state]')).toHaveAttribute('data-customer-state', 'unlinked');
});
