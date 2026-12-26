import { test, expect, Page, Browser, Locator } from '@playwright/test';
import { ADMIN, PASS, login } from './support/app';

// "Production flow" dashboard card (#343): work in progress, quality yield,
// output per shift and downtime, narrowed by the dashboard's line filter.
//
//   guest       /admin/dashboard → login → back on the dashboard
//   admin       the card renders four numbers, none NaN/undefined; the line
//               filter narrows it
//   admin       the minute refresh asks for the card with the overview, so
//               work in progress and the running shift stay live
//   admin       a line with no production (hostile name, made through the line
//               form) gives every part of the card its own empty message, and
//               the name renders as text
//   admin       the widget switched off in Dashboard Setup → card gone, the rest
//               of the dashboard intact; switched back on
//   supervisor  without the Dashboard tab: clean refusal; with it granted in
//               Settings → Access: the card works
//   operator    clean refusal, and a partial Inertia request for the card's prop
//               (past the frontend) returns no data
//   admin       the work order report calls produced ÷ planned "Plan attainment"
//
// Labels are matched in English and Polish, so the spec runs on either UI language.
// Writes go through the UI; the run leaves the instance's settings as it found them.

const TS = Date.now().toString().slice(-6);
const HOSTILE = `<script>alert(1)</script> 🏭 שלום ${'Ж'.repeat(120)} E2E-PF-${TS}`;
const LINE_CODE = `E2E-PF-${TS}`;
const SUP_USER = `pfsup${TS}`;
const OP_USER = `pfop${TS}`;
const USER_PASS = 'Flow-Check-2026!';

test.describe.configure({ mode: 'serial' });

const esc = (s: string) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
/** Exact label in either language. */
const L = (en: string, pl: string) => new RegExp(`^(${esc(en)}|${esc(pl)})$`);
/** Label contained in a text, in either language. */
const C = (en: string, pl: string) => new RegExp(`(${esc(en)}|${esc(pl)})`);

const card = (page: Page) => page.getByTestId('production-flow');
const lineFilter = (page: Page) => page.locator('section[aria-labelledby="dashboard-last-30-days"] [role="combobox"]');

/** State the run changes, so afterAll can put it back. */
const restore = { widgetWasEnabled: true, supervisorHadDashboard: false, supervisorTouched: false, lineCreated: false };

/** Collects console errors (WebSocket noise aside) and fails on any JS dialog. */
function guard(page: Page): string[] {
  const errors: string[] = [];
  page.on('console', (m) => {
    if (m.type() === 'error' && !/websocket|ws:\/\/|wss:\/\//i.test(m.text())) errors.push(m.text());
  });
  page.on('dialog', async (d) => {
    errors.push(`unexpected dialog: ${d.message()}`);
    await d.dismiss();
  });
  return errors;
}

async function openDashboard(page: Page) {
  const response = await page.goto('/admin/dashboard');
  expect(response?.status()).toBeLessThan(400);
  await expect(card(page)).toBeVisible({ timeout: 20_000 });
}

async function figure(page: Page, id: string): Promise<string> {
  return (await card(page).getByTestId(id).locator('p').nth(1).innerText()).trim();
}

async function expectNoBrokenText(scope: Locator) {
  await expect(scope).not.toContainText(/NaN|undefined|\bnull\b|Infinity/);
}

/** Toggle the Production Flow widget in Dashboard Setup to the wanted state and save. */
async function setWidget(page: Page, enabled: boolean) {
  await page.goto('/admin/dashboard-widgets');
  const row = page.locator('div.border').filter({ has: page.getByRole('heading', { name: 'Production Flow', exact: true }) }).first();
  await expect(row).toBeVisible();
  const toggle = row.getByRole('button', { name: L(enabled ? 'Disabled' : 'Enabled', enabled ? 'Wyłączony' : 'Włączony') });
  if (await toggle.count()) {
    await toggle.click();
    await page.getByRole('button', { name: L('Save', 'Zapisz') }).click();
    await page.waitForURL(/\/admin\/dashboard$/, { timeout: 15_000 });
  }
}

async function widgetEnabled(page: Page): Promise<boolean> {
  await page.goto('/admin/dashboard-widgets');
  const row = page.locator('div.border').filter({ has: page.getByRole('heading', { name: 'Production Flow', exact: true }) }).first();
  return (await row.getByRole('button', { name: L('Enabled', 'Włączony') }).count()) > 0;
}

/** The Supervisor × Dashboard checkbox in Settings → Access. */
async function supervisorDashboardBox(page: Page): Promise<Locator> {
  await page.goto('/settings/access');
  const table = page.locator('form table').first();
  const headers = await table.locator('thead th').allInnerTexts();
  const col = headers.findIndex((h) => /^Supervisor/i.test(h.trim()));
  expect(col, 'Supervisor column in the tab matrix').toBeGreaterThan(0);
  const row = table.locator('tbody tr').filter({ has: page.locator('td:first-child', { hasText: L('Dashboard', 'Panel') }) }).first();
  return row.locator('td').nth(col).getByRole('checkbox');
}

async function setSupervisorDashboard(page: Page, granted: boolean) {
  const box = await supervisorDashboardBox(page);
  if ((await box.isChecked()) === granted) return;
  await box.click();
  await expect(box).toBeChecked({ checked: granted });
  await page.locator('form').getByRole('button', { name: L('Save', 'Zapisz') }).click();
  await page.waitForLoadState('networkidle');
  await expect(await supervisorDashboardBox(page)).toBeChecked({ checked: granted });
}

async function createUser(page: Page, username: string, role: 'Supervisor' | 'Operator') {
  await page.goto('/admin/users/create');
  const dialog = page.getByRole('dialog', { name: L('New Account', 'Nowe konto') });
  await dialog.getByRole('textbox', { name: L('Name', 'Nazwa') }).fill(`Flow ${role} ${TS}`);
  await dialog.getByRole('textbox', { name: L('Username', 'Nazwa użytkownika') }).fill(username);
  await dialog.getByRole('textbox', { name: L('Email', 'Email') }).fill(`${username}@example.test`);
  await dialog.locator('input[type="password"]').nth(0).fill(USER_PASS);
  await dialog.locator('input[type="password"]').nth(1).fill(USER_PASS);
  await dialog.getByRole('combobox').filter({ hasText: C('Select role', 'Wybierz rolę') }).click();
  await page.getByRole('option', { name: new RegExp(`^${role}`) }).click();
  await dialog.getByRole('button', { name: L('Create Account', 'Utwórz konto') }).click();
  await expect(dialog).toBeHidden({ timeout: 15_000 });
}

async function asUser(browser: Browser, username: string): Promise<{ page: Page; close: () => Promise<void> }> {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL, ignoreHTTPSErrors: true });
  const page = await context.newPage();
  await login(page, username, USER_PASS);
  return { page, close: () => context.close() };
}

/** A refusal must be clean: no 5xx, no stack trace, no card. */
async function expectRefused(page: Page) {
  const response = await page.goto('/admin/dashboard');
  expect(response?.status() ?? 0).toBeLessThan(500);
  await expect(page.locator('body')).not.toContainText(/Exception|Stack trace|Whoops/);
  await expect(card(page)).toHaveCount(0);
}

test.beforeAll(async ({ browser }) => {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL, ignoreHTTPSErrors: true });
  const page = await context.newPage();
  await login(page, ADMIN, PASS);
  restore.widgetWasEnabled = await widgetEnabled(page);
  if (!restore.widgetWasEnabled) await setWidget(page, true);
  restore.supervisorHadDashboard = await (await supervisorDashboardBox(page)).isChecked();
  await context.close();
});

test.afterAll(async ({ browser }) => {
  const context = await browser.newContext({ baseURL: test.info().project.use.baseURL, ignoreHTTPSErrors: true });
  const page = await context.newPage();
  await login(page, ADMIN, PASS);
  if ((await widgetEnabled(page)) !== restore.widgetWasEnabled) await setWidget(page, restore.widgetWasEnabled);
  if (restore.supervisorTouched) await setSupervisorDashboard(page, restore.supervisorHadDashboard);
  if (restore.lineCreated) {
    // Soft delete through the lines list (allowed: the line has no work orders).
    await page.goto('/admin/lines');
    const row = page.getByRole('row').filter({ hasText: LINE_CODE }).first();
    await expect(row).toBeVisible({ timeout: 15_000 });
    await row.getByRole('button', { name: L('Delete', 'Usuń') }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: L('Delete', 'Usuń') }).click();
    await expect(page.getByRole('row').filter({ hasText: LINE_CODE })).toHaveCount(0, { timeout: 15_000 });
  }
  await context.close();
});

test('guest is sent to log in and lands back on the dashboard', async ({ page }) => {
  await page.goto('/admin/dashboard');
  await expect(page).toHaveURL(/\/login/);
  await page.fill('input[name="username"]', ADMIN);
  await page.fill('input[name="password"]', PASS);
  await page.click('button[type="submit"]');
  await expect(page).toHaveURL(/\/admin\/dashboard/, { timeout: 15_000 });
  await expect(card(page)).toBeVisible({ timeout: 20_000 });
});

test('admin: the card shows four numbers and the line filter narrows it', async ({ page }) => {
  await login(page, ADMIN, PASS);
  // After signing in: the login throttle's 429 is the helper's business, not the dashboard's.
  const errors = guard(page);
  await openDashboard(page);

  await test.step('four figures with real values', async () => {
    for (const id of ['flow-wip', 'flow-yield', 'flow-throughput', 'flow-downtime']) {
      await expect(card(page).getByTestId(id)).toBeVisible();
      expect(await figure(page, id), id).not.toBe('');
    }
    await expectNoBrokenText(card(page));
  });

  await test.step('picking one line narrows the card', async () => {
    const all = Number((await figure(page, 'flow-wip')).replace(/\D/g, ''));
    await lineFilter(page).click();
    const options = page.getByRole('option');
    await expect(options.nth(1)).toBeVisible();
    await options.nth(1).click();
    await expect(page.locator('#dashboard-last-30-days + p')).not.toContainText(C('all lines', 'wszystkie linie'));
    const one = Number((await figure(page, 'flow-wip')).replace(/\D/g, ''));
    expect(one).toBeLessThanOrEqual(all);
    await expectNoBrokenText(card(page));
  });

  expect(errors).toEqual([]);
});

test('admin: the minute refresh brings the card along with the overview', async ({ page }) => {
  await login(page, ADMIN, PASS);
  const errors = guard(page);
  // A fake clock: the refresh runs every 60 s, the test does not wait for it.
  await page.clock.install();
  await openDashboard(page);

  const refresh = page.waitForRequest((r) => !!r.headers()['x-inertia-partial-data']);
  await page.clock.runFor(61_000);
  const request = await refresh;

  expect(request.headers()['x-inertia-partial-data'].split(',').sort()).toEqual(['overview', 'productionFlow']);
  const body = await (await request.response())!.json();
  expect(body.props.productionFlow?.wip).toBeTruthy();
  await expect(card(page)).toBeVisible();
  await expectNoBrokenText(card(page));
  expect(errors).toEqual([]);
});

test('admin: a line without production explains every empty part and shows a hostile name as text', async ({ page }) => {
  await login(page, ADMIN, PASS);
  // After signing in: the login throttle's 429 is the helper's business, not the dashboard's.
  const errors = guard(page);

  await test.step('create the line through the line form', async () => {
    await page.goto('/admin/lines/create');
    await page.fill('input[name="code"]', LINE_CODE);
    await page.fill('input[name="name"]', HOSTILE);
    await page.getByRole('button', { name: L('Create', 'Utwórz') }).click();
    await page.waitForURL(/\/admin\/lines$/);
    restore.lineCreated = true;
  });

  await test.step('pick it in the dashboard filter', async () => {
    await openDashboard(page);
    await lineFilter(page).click();
    await page.getByRole('option', { name: new RegExp(`E2E-PF-${TS}`) }).click();
    // The name is shown as text — the script tag is visible, not executed.
    await expect(page.locator('#dashboard-last-30-days + p')).toContainText('<script>alert(1)</script>');
  });

  await test.step('every part says why it is empty', async () => {
    const c = card(page);
    expect(await figure(page, 'flow-wip')).toBe('0');
    expect(await figure(page, 'flow-yield')).toBe('—');
    await expect(c.getByText(L('No batches in progress', 'Brak partii w toku'))).toBeVisible();
    await expect(c.getByText(L('No completed batches', 'Brak zakończonych partii')).first()).toBeVisible();
    await expect(c.getByText(L('No output recorded in these shifts', 'Brak zarejestrowanej produkcji w tych zmianach'))).toBeVisible();
    await expect(c.getByText(L('No stops', 'Brak postojów')).first()).toBeVisible();
    await expectNoBrokenText(c);
  });

  await test.step('a 150-character name does not push the card off the screen', async () => {
    const box = await card(page).boundingBox();
    const width = page.viewportSize()!.width;
    expect(box!.x + box!.width).toBeLessThanOrEqual(width + 1);
  });

  expect(errors).toEqual([]);
});

test('admin: switching the widget off removes only the card, switching it on brings it back', async ({ page }) => {
  await login(page, ADMIN, PASS);
  // After signing in: the login throttle's 429 is the helper's business, not the dashboard's.
  const errors = guard(page);

  await setWidget(page, false);
  await page.goto('/admin/dashboard');
  await expect(page.locator('#dashboard-last-30-days')).toBeVisible({ timeout: 20_000 });
  await expect(card(page)).toHaveCount(0);

  await setWidget(page, true);
  await openDashboard(page);
  expect(errors).toEqual([]);
});

test('supervisor: refused without the Dashboard tab, served once it is granted', async ({ page, browser }) => {
  await login(page, ADMIN, PASS);
  await createUser(page, SUP_USER, 'Supervisor');

  restore.supervisorTouched = true;
  await setSupervisorDashboard(page, false);
  const sup = await asUser(browser, SUP_USER);
  await test.step('without the tab', async () => {
    await expectRefused(sup.page);
  });

  await setSupervisorDashboard(page, true);
  await test.step('with the tab', async () => {
    const errors = guard(sup.page);
    await openDashboard(sup.page);
    for (const id of ['flow-wip', 'flow-yield', 'flow-throughput', 'flow-downtime']) {
      await expect(card(sup.page).getByTestId(id)).toBeVisible();
    }
    await expectNoBrokenText(card(sup.page));
    expect(errors).toEqual([]);
  });
  await sup.close();
});

test('operator: refused, and the prop cannot be pulled past the frontend', async ({ page, browser }) => {
  await login(page, ADMIN, PASS);
  await createUser(page, OP_USER, 'Operator');

  const op = await asUser(browser, OP_USER);
  await expectRefused(op.page);

  const response = await op.page.request.get('/admin/dashboard', {
    headers: {
      'X-Inertia': 'true',
      'X-Inertia-Partial-Component': 'admin/Dashboard',
      'X-Inertia-Partial-Data': 'productionFlow',
    },
    maxRedirects: 0,
  });
  expect(response.status()).toBeLessThan(500);
  expect(await response.text()).not.toContain('"productionFlow"');
  await op.close();
});

test('admin: the work order report says "Plan attainment", not "Yield"', async ({ page }) => {
  await login(page, ADMIN, PASS);
  await page.goto('/admin/reports');
  await page.waitForLoadState('networkidle');
  const hrefs = await page.locator('a[href*="/admin/reports/"]').evaluateAll((as) => as.map((a) => a.getAttribute('href') ?? ''));
  const report = hrefs.find((h) => /\/admin\/reports\/\d+$/.test(new URL(h, 'http://x').pathname));
  test.skip(!report, 'No work order in the report history.');
  await page.goto(report as string);
  await expect(page.getByText(L('Plan attainment', 'Realizacja planu'))).toBeVisible();
  await expect(page.getByText(L('Yield', 'Uzysk'), { exact: true })).toHaveCount(0);
});
