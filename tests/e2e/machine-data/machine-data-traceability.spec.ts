import { test, expect, Page, APIRequestContext } from '@playwright/test';
import { execSync } from 'child_process';
import fs from 'fs';
import path from 'path';

// Machine data in Traceability, end to end.
//
//   seed       a line with a press and an oven, two machine connections and
//              their tags, an order with a finished and a running batch, an
//              order nothing ran for, an operator account, a gateway token
//              (./seed.php - foundation only, no readings)
//   devices    readings, an alarm and state changes sent through the real
//              gateway API (POST /api/v1/machine-connections/{id}/signals),
//              the way a gateway or a REST device does; production context is
//              stamped on each one by the server
//   admin      traces the order, then its running batch, and reads the
//              Machine data section; a tag name carrying HTML renders as text;
//              a gateway retry with the same event ids adds nothing; an order
//              with no machine data says why; the section reads in Polish
//   operator   is refused the console; a guest is sent to sign in
//
// Run:  npx playwright test tests/e2e/machine-data
//       E2E_BASE_URL (default http://localhost:8080). The seed runs through
//       E2E_PHP (default `docker exec -i <prefix>-backend php`, prefix from
//       OPENMES_NAME_PREFIX); for a local `php artisan serve` instance set
//       E2E_PHP=php and OPENMES_APP_PATH to its backend directory.

const ADMIN = process.env.ADMIN_USERNAME || 'admin';
const PASS = process.env.ADMIN_PASSWORD || 'Admin1234!';
const BACKEND = process.env.E2E_BACKEND_CONTAINER || `${process.env.OPENMES_NAME_PREFIX || 'openmmes'}-backend`;
const PHP = process.env.E2E_PHP || `docker exec -i -e E2E_TS -e E2E_ADMIN ${BACKEND} php`;
const TS = Date.now().toString().slice(-6);
// Slows the run down enough to follow on the recording.
const PACE = Number(process.env.E2E_PACE_MS ?? 600);

type Seed = {
    order: string; quiet: string; lot1: string; lot2: string;
    plc: number; oven: number; token: string; operator: string;
    plcName: string; ovenName: string; press: string;
    tags: Record<'pressure' | 'state' | 'alarm' | 'hostile' | 'temperature', number>;
};

let seed: Seed;

test.describe.configure({ mode: 'serial' });
test.setTimeout(180_000);
// Recorded at the page's own size, so the video reads like the screen.
test.use({ viewport: { width: 1440, height: 900 }, video: { mode: 'on', size: { width: 1440, height: 900 } } });

function runSeed(): Seed {
    const out = execSync(PHP, {
        input: fs.readFileSync(path.join(__dirname, 'seed.php')),
        env: { ...process.env, E2E_TS: TS, E2E_ADMIN: ADMIN },
        encoding: 'utf8',
    });
    const line = out.split('\n').find((l) => l.startsWith('SEED_JSON '));
    if (!line) throw new Error(`seed printed no SEED_JSON:\n${out}`);
    return JSON.parse(line.slice('SEED_JSON '.length));
}

/** ISO 8601 in UTC, `minutesAgo` before now: an absolute instant, so no time zone guessing. */
const ago = (minutesAgo: number) => new Date(Date.now() - minutesAgo * 60_000).toISOString();

async function send(api: APIRequestContext, connection: number, readings: object[]) {
    const res = await api.post(`/api/v1/machine-connections/${connection}/signals`, {
        headers: { Authorization: `Bearer ${seed.token}`, Accept: 'application/json' },
        data: { readings },
    });
    expect(res.status(), await res.text()).toBe(200);
    return res.json();
}

/** The press: batch 1 (done, 6h-3h ago) and batch 2 (running since 2h ago). */
function pressReadings() {
    const t = seed.tags;
    const r: object[] = [];
    // Batch 1: pressure 170..176 every 10 min.
    for (let i = 0; i < 6; i++) r.push({ tag_id: t.pressure, value: 170 + i, ts: ago(330 - i * 10), event_id: `${TS}-b1-p${i}` });
    // Batch 2: running, then a fault with 15 min of silence, then running again.
    r.push({ tag_id: t.state, value: 'RUNNING', ts: ago(110), event_id: `${TS}-s1` });
    for (let i = 0; i < 4; i++) r.push({ tag_id: t.pressure, value: 180 + i * 2, ts: ago(100 - i * 5), event_id: `${TS}-b2-p${i}` });
    r.push({ tag_id: t.alarm, value: 1, ts: ago(80), event_id: `${TS}-a1` });
    r.push({ tag_id: t.state, value: 'FAULT', ts: ago(80), event_id: `${TS}-s2` });
    r.push({ tag_id: t.state, value: 'RUNNING', ts: ago(65), event_id: `${TS}-s3` });
    r.push({ tag_id: t.pressure, value: 189, ts: ago(60), event_id: `${TS}-b2-p9` });
    r.push({ tag_id: t.hostile, value: 1, ts: ago(58), event_id: `${TS}-h1` });
    return r;
}

/** The oven: curing step of batch 1 (3h-2h ago). */
function ovenReadings() {
    return [0, 1, 2, 3].map((i) => ({ tag_id: seed.tags.temperature, value: 158 + i * 3, ts: ago(170 - i * 10), event_id: `${TS}-o${i}` }));
}

async function login(page: Page, user: string, pass: string) {
    await page.goto('/locale/en');
    await page.goto('/login');
    await page.fill('input[name="username"]', user);
    await page.fill('input[name="password"]', pass);
    await Promise.all([page.waitForURL((u) => !u.pathname.startsWith('/login')), page.click('button[type="submit"]')]);
}

async function trace(page: Page, term: string) {
    await page.goto('/admin/traceability');
    const box = page.getByPlaceholder(/^Exact number/);
    await box.fill(term);
    await page.waitForTimeout(PACE);
    await Promise.all([page.waitForURL(/\/admin\/traceability\?q=/), box.press('Enter')]);
}

/** The Machine data card, scrolled into view for the recording. */
async function machineCard(page: Page) {
    const card = page.locator('section').filter({ has: page.getByRole('heading', { name: /^(Machine data|Dane z maszyn)$/ }) });
    await card.scrollIntoViewIfNeeded();
    await page.waitForTimeout(PACE);
    return card;
}

/** The table rows under one of the card's sub-headings (Devices, Measured values...). */
function rowsUnder(card: ReturnType<Page['locator']>, title: RegExp) {
    return card.locator('h3', { hasText: title }).locator('xpath=../following-sibling::*[1]').locator('tbody tr');
}

test.beforeAll(() => {
    seed = runSeed();
});

test('devices report through the gateway API and the order trace shows it', async ({ page, request }) => {

    await test.step('gateway sends the press and oven readings', async () => {
        const press = await send(request, seed.plc, pressReadings());
        expect(press.accepted).toBe(16);
        const oven = await send(request, seed.oven, ovenReadings());
        expect(oven.accepted).toBe(4);
    });

    await test.step('a gateway retry with the same event ids adds nothing', async () => {
        const retry = await send(request, seed.plc, pressReadings());
        expect(retry.accepted).toBe(0);
        expect(retry.duplicates).toBe(16);
    });

    await login(page, ADMIN, PASS);
    page.on('dialog', (d) => d.dismiss());

    await test.step('work order: devices, counts and the silence during the fault', async () => {
        await trace(page, seed.order);
        await expect(page.getByText(seed.order, { exact: true }).last()).toBeVisible();
        const card = await machineCard(page);
        // 16 press + 4 oven signals; the retry was not counted twice.
        await expect(card.getByText(/^20 signals$/)).toBeVisible();

        const devices = rowsUnder(card, /^Devices$/);
        await expect(devices).toHaveCount(2);
        const press = devices.filter({ hasText: seed.plcName });
        // A posting gateway is a live connection.
        await expect(press.locator('[title="Connected"]')).toBeVisible();
        await expect(press).toContainText(seed.press);
        // The fault: alarm at -80 min, next press signal at -65 min. The hours
        // between batch 1 and batch 2 are not a silence.
        await expect(press).toContainText('15m');
        await expect(devices.filter({ hasText: seed.ovenName })).toContainText('10m');
    });

    await test.step('measured values: min, max and average per value', async () => {
        const card = await machineCard(page);
        const values = rowsUnder(card, /^Measured values$/);
        const pressure = values.filter({ hasText: 'Pressure_bar' });
        await pressure.scrollIntoViewIfNeeded();
        await page.waitForTimeout(PACE);
        // Batch 1: 170..175, batch 2: 180, 182, 184, 186, 189.
        await expect(pressure.locator('td').nth(2)).toHaveText('11');
        await expect(pressure.locator('td').nth(3)).toHaveText('170');
        await expect(pressure.locator('td').nth(4)).toHaveText('189');
        await expect(pressure.locator('td').nth(6)).toHaveText('189');
        const temperature = values.filter({ hasText: 'Temperature_C' });
        await expect(temperature.locator('td').nth(3)).toHaveText('158');
        await expect(temperature.locator('td').nth(4)).toHaveText('167');
    });

    await test.step('a tag name carrying HTML is shown as text, never run', async () => {
        const card = await machineCard(page);
        const hostile = rowsUnder(card, /^Measured values$/).filter({ hasText: '<img src=x onerror="window.__xss=1">' });
        await expect(hostile).toHaveCount(1);
        expect(await page.evaluate(() => (window as any).__xss)).toBeUndefined();
    });

    await test.step('alarms and state changes carry the batch and step', async () => {
        const card = await machineCard(page);
        const alarms = rowsUnder(card, /^Alarms/);
        await alarms.first().scrollIntoViewIfNeeded();
        await page.waitForTimeout(PACE);
        await expect(alarms).toHaveCount(1);
        await expect(alarms.first()).toContainText('Overpressure');
        await expect(alarms.first()).toContainText('#2 · 1. Pressing');

        const states = rowsUnder(card, /^State changes/);
        await states.first().scrollIntoViewIfNeeded();
        await page.waitForTimeout(PACE);
        await expect(states).toHaveCount(3);
        // Newest first.
        await expect(states.nth(0)).toContainText('FAULT → RUNNING');
        await expect(states.nth(1)).toContainText('RUNNING → FAULT');
        await page.waitForTimeout(PACE * 2);
    });

    await test.step('running batch: only its own machine data', async () => {
        await page.evaluate(() => window.scrollTo(0, 0));
        await page.waitForTimeout(PACE);
        await page.getByRole('link', { name: seed.lot2 }).first().click();
        await page.waitForURL(new RegExp(`q=${seed.lot2}`));
        const card = await machineCard(page);
        // Batch 2 on the press only: 1 + 4 + 3 + 1 + 1 = 10 signals.
        await expect(card.getByText(/^10 signals$/)).toBeVisible();
        const devices = rowsUnder(card, /^Devices$/);
        await expect(devices).toHaveCount(1);
        const pressure = rowsUnder(card, /^Measured values$/).filter({ hasText: 'Pressure_bar' });
        await expect(pressure.locator('td').nth(3)).toHaveText('180');
        await expect(pressure.locator('td').nth(4)).toHaveText('189');
        await page.waitForTimeout(PACE * 2);
    });

    await test.step('an order no machine reported for says why it is empty', async () => {
        await trace(page, seed.quiet);
        const card = await machineCard(page);
        await expect(card).toContainText('No machine data was recorded for this order.');
        await expect(card).toContainText('while one of its steps is running on that workstation');
        await page.waitForTimeout(PACE * 2);
    });

    await test.step('the section reads in Polish', async () => {
        await page.goto('/locale/pl');
        await page.goto(`/admin/traceability?q=${encodeURIComponent(seed.order)}`);
        const card = await machineCard(page);
        await expect(card.getByText('Urządzenia', { exact: true })).toBeVisible();
        await expect(card.getByText('Mierzone wartości', { exact: true })).toBeVisible();
        await expect(card.getByText('Najdłuższa cisza', { exact: true })).toBeVisible();
        await page.waitForTimeout(PACE * 2);
        await page.goto('/locale/en');
    });
});

test('an operator is refused the trace and a guest is sent to sign in', async ({ page, browser }) => {
    await login(page, seed.operator, 'Operator1234!');
    const res = await page.goto(`/admin/traceability?q=${encodeURIComponent(seed.order)}`);
    expect(res?.status()).toBe(403);
    await expect(page.getByText(seed.plcName)).toHaveCount(0);
    await page.waitForTimeout(PACE * 2);

    const guest = await browser.newContext();
    const g = await guest.newPage();
    await g.goto(`/admin/traceability?q=${encodeURIComponent(seed.order)}`);
    await expect(g).toHaveURL(/\/login/);
    await guest.close();
});
