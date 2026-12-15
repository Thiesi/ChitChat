import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { forcedColorsAxe, storeDark } from './support/forced-colors.js';
import { STEWARDING } from './support/stewarding.js';

// Operational settings: the username reservation (#164; system-settings.md),
// operable inside ChitChat like every other setting. S6b (#172, spec comment
// 6842902529): the Dusk frame, one styled confirmation for a save with
// consequences, the lockdown sign-out question, System status, and the
// admin-settings baseline. Presentation only: the real page against
// intercepted APIs.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const admin = { id: 1, username: 'Root', roles: ['super_admin'], session_version: 1 };
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
const settings = (extra = {}) => ({
  registration_enabled: true, guest_access_enabled: false, mfa_required_for_admin_roles: false,
  audit_retention_days: 0, deleted_attachment_retention_days: 0, deleted_room_grace_days: 30,
  direct_message_retention_days: 0, login_attempt_retention_days: 30, orphan_attachment_grace_hours: 24,
  realtime_event_retention_hours: 24, room_message_retention_days: 0, uploads_need_trust: false,
  search_engines: 'keep_out', search_engine_extra_paths: [], search_engines_index_available: true,
  updated_at: '2026-11-01T10:00:00Z', ...extra,
});

const SYSTEM_STATUS = {
  generated_at: '2026-11-12T10:00:00Z',
  application: { name: 'ChitChat', version: '3.9.0', environment: 'production' },
  database: { name: 'chitchat', size_bytes: 52428800, query_latency_ms: 0.412, lock_manager_waits: 0, lock_manager_waits_scope: 'all_roles' },
  realtime: { active_sse_connections: 4, active_sse_users: 3, active_presence_leases: 3, active_presence_users: 3, retained_events: 1200 },
  attachments: { active_files: 18, deleted_files: 2, tracked_bytes: 7340032, storage_available: true, disk_free_bytes: 10737418240, disk_total_bytes: 21474836480, disk_used_percent: 50 },
  security: {
    failed_logins_24h: 1, rate_limit_rows: 6,
    rate_limit_policies: { login: { maximum_attempts: 10, window_seconds: 900 }, register: { maximum_attempts: 5, window_seconds: 3600 } },
    rate_limit_decisions: [{ policy: 'login', allowed: 40, rejected: 1, last_rejected_at: '2026-11-12T09:00:00Z' }],
  },
  maintenance: {
    overdue: false, maximum_age_hours: 26, latest_success_age_seconds: 3600,
    latest_run: { status: 'succeeded', dry_run: false, finished_at: '2026-11-12T09:00:00Z', duration_ms: 812, result: null, error_message: null },
    latest_successful_destructive_run: { finished_at: '2026-11-12T09:00:00Z' },
  },
  metrics: { enabled: false },
};

async function fixture(page, { current = settings({ username_reservation_days: 365 }), status = SYSTEM_STATUS } = {}) {
  const requests = [];
  await page.clock.setFixedTime(new Date('2026-11-12T12:00:00Z'));
  await page.route('**/installation-icon.php*', (route) => route.fulfill({ contentType: 'image/png', body: PNG }));
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname.replace('/api/v1/', '');
    if (request.method() === 'POST') requests.push({ path, body: request.postDataJSON?.() ?? null });
    // The authenticator key card has its own spec (presentation-totp); here it stays out of the way (it hides on 403).
    if (path === 'admin/settings/totp/get.php') return route.fulfill({ status: 403, json: { error: { code: 'forbidden', message: 'Forbidden.' } } });
    if (path === 'admin/settings/update.php') {
      const body = request.postDataJSON();
      return route.fulfill({ json: { settings: { ...current, ...body, updated_at: '2026-11-12T10:00:00Z' } } });
    }
    const responses = {
      'session.php': { user: admin, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], stewarding: STEWARDING.superAdmin },
      'admin/settings/get.php': { settings: current },
      'admin/settings/lockdown/get.php': { lockdown: { enabled: false, custom_message: null, since: null } },
      'admin/settings/lockdown/update.php': { lockdown: { enabled: true, custom_message: null, since: '2026-11-12T10:00:00Z', signed_out: 3 } },
      'admin/system-status.php': { status },
      // #429 part B: the "on ChitChat" checkbox and the Sign-in description card show only when the
      // server offers them, so the fixture offers both: the axe passes and the baseline then cover them.
      'admin/settings/application-name/get.php': { application_name: { default: 'ChitChat', override: null, show_platform_line: true } },
      'admin/settings/sign-in-description/get.php': { sign_in_description: { text: '', lang: 'en', maximum_length: 1000 } },
      'admin/settings/registration-protection/get.php': { registration_protection: { overrides: { rate_limit_max_attempts: null, rate_limit_window_seconds: null, min_fill_seconds: null, proof_of_work_bits: null }, defaults: { rate_limit_max_attempts: 5, rate_limit_window_seconds: 3600, min_fill_seconds: 3, proof_of_work_bits: 16 }, effective: { rate_limit_max_attempts: 5, rate_limit_window_seconds: 3600, min_fill_seconds: 3, proof_of_work_bits: 16 } } },
      'admin/policies.php': { policies: { rules: { source: 'none', markdown: '', url: null, version: 0, updated_at: null }, privacy: { source: 'none', markdown: '', url: null, version: 0, updated_at: null }, legal_notice: { url: null } } },
      // #462 PR 5: no theme, and this server can take one.
      'admin/settings/theme/get.php': { installation_theme: null, upload_policy: { enabled: true, reason: null, max_bytes: 4194304 } },
      'admin/settings/sign-in-decoration/get.php': { sign_in_decoration: { value: 'off', options: ['off', 'winter', 'spring', 'celebration'] } },
      'admin/settings/accessibility-feedback/get.php': { accessibility_feedback: { enabled: true, url: null, default_url: 'https://github.com/Thiesi/ChitChat/issues/new?template=accessibility.yml', effective_url: 'https://github.com/Thiesi/ChitChat/issues/new?template=accessibility.yml' } },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
  return requests;
}

const field = (page) => page.getByRole('spinbutton', { name: /Username reservation in days/ });

async function open(page) {
  await page.goto('/admin-settings.php');
  await expect(page.locator('#settings-shell')).toBeVisible();
}

test('the reservation shows the server’s value with what it means, and saves with the policy', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await expect(field(page)).toHaveValue('365');
  await expect(field(page)).toHaveAccessibleName(/0 releases it at once\. It’s always held while a change is pending\./);
  await expect(field(page)).toHaveAttribute('min', '0');
  await expect(field(page)).toHaveAttribute('max', '3650');
  await field(page).fill('30');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => requests.find((entry) => entry.path === 'admin/settings/update.php')?.body?.username_reservation_days).toBe(30);
  await expect(field(page)).toHaveValue('30');
});

test('0 releases a name at once and is saved as 0', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await field(page).fill('0');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => requests.find((entry) => entry.path === 'admin/settings/update.php')?.body?.username_reservation_days).toBe(0);
});

test('out of range is refused by the form, and nothing is sent', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await field(page).fill('4000');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  expect(await field(page).evaluate((input) => input.validity.rangeOverflow)).toBe(true);
  expect(requests.some((entry) => entry.path === 'admin/settings/update.php')).toBe(false);
});

test('an older server without the setting: no field, and the save leaves it out', async ({ page }) => {
  const requests = await fixture(page, { current: settings() });
  await open(page);
  await expect(page.locator('#username-reservation-field')).toBeHidden();
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => requests.some((entry) => entry.path === 'admin/settings/update.php')).toBe(true);
  expect('username_reservation_days' in requests.find((entry) => entry.path === 'admin/settings/update.php').body).toBe(false);
});

for (const theme of ['light', 'dark']) {
  test(`${theme}: the retention card with the reservation passes axe at 1280 and 360px`, async ({ page }) => {
    await page.addInitScript((choice) => localStorage.setItem('chitchat-theme', choice), theme);
    await fixture(page);
    for (const width of [1280, 360]) {
      await page.setViewportSize({ width, height: 900 });
      await open(page);
      await field(page).focus();
      await page.mouse.move(0, 0);
      const result = await new AxeBuilder({ page }).include('#settings-form').withTags(WCAG).analyze();
      expect(result.violations, `${width}`).toEqual([]);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    }
  });
}

// ---- S6b, #456 A2: one question per save, only for what that save changes ----

const askData = (page) => page.getByRole('dialog', { name: 'Save data and maintenance?' });
const askAccess = (page) => page.getByRole('dialog', { name: 'Save access?' });
const saveAccess = (page) => page.getByRole('button', { name: 'Save access', exact: true });
const saves = (requests) => requests.filter((entry) => entry.path === 'admin/settings/update.php');
const RETENTION_LINE = 'Nonzero retention values permanently delete older data when maintenance runs.';
const GUEST_LINE = 'Switching guest access off ends every guest visit at once.';
const MFA_LINE = 'Passkey-based MFA becomes required for every administrative role. Existing administrators must already be enrolled, and future role grants will be refused until the target account enrolls.';

test('a save with no consequences asks nothing', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  await expect(askData(page)).toHaveCount(0);
  await saveAccess(page).click();
  await expect.poll(() => saves(requests).length).toBe(2);
  await expect(askAccess(page)).toHaveCount(0);
});

test('Access: each consequence of its own that applies is a line in one styled question; Cancel saves nothing', async ({ page }) => {
  let native = 0;
  page.on('dialog', (dialog) => { native += 1; void dialog.dismiss(); });
  const requests = await fixture(page, { current: settings({ guest_access_enabled: true, username_reservation_days: 365 }) });
  await open(page);
  await page.locator('#guest-access-enabled').selectOption('0');
  await page.locator('#admin-mfa-required').selectOption('1');
  await saveAccess(page).click();
  await expect(askAccess(page).getByRole('listitem')).toHaveText([GUEST_LINE, MFA_LINE]);
  await expect(askAccess(page).getByRole('button', { name: 'Cancel' })).toBeFocused();
  await page.mouse.move(0, 0);
  const result = await new AxeBuilder({ page }).include('.confirm-dialog').withTags(WCAG).analyze();
  expect(result.violations).toEqual([]);
  await page.keyboard.press('Escape');
  expect(saves(requests)).toEqual([]);

  await saveAccess(page).click();
  await askAccess(page).getByRole('button', { name: 'Save access', exact: true }).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  expect(saves(requests)[0].body).toMatchObject({ guest_access_enabled: false, mfa_required_for_admin_roles: true });
  await expect(page.locator('.toast', { hasText: 'Access saved.' })).toBeVisible();
  expect(native).toBe(0);
});

// #496: switching "Uploads need trust" on says who keeps uploading; switching it off needs no question.
const UPLOADS_LINE = 'Accounts that exist now keep uploading, unless a steward has already decided otherwise or their sign-in provider has withheld its upload grant. Accounts created from now on can upload only once a steward trusts them, or their sign-in provider grants it.';

test('Access: switching uploads need trust on is its one line and is saved; off is saved without a question', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await expect(page.getByRole('combobox', { name: 'Uploads need trust' })).toHaveValue('0');
  await page.getByRole('combobox', { name: 'Uploads need trust' }).selectOption('1');
  await saveAccess(page).click();
  await expect(askAccess(page).getByRole('listitem')).toHaveText([UPLOADS_LINE]);
  await page.mouse.move(0, 0);
  const result = await new AxeBuilder({ page }).include('.confirm-dialog').withTags(WCAG).analyze();
  expect(result.violations).toEqual([]);
  await askAccess(page).getByRole('button', { name: 'Save access', exact: true }).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  expect(saves(requests)[0].body).toMatchObject({ uploads_need_trust: true });
  await expect(page.locator('.toast', { hasText: 'Access saved.' })).toBeVisible();

  await page.getByRole('combobox', { name: 'Uploads need trust' }).selectOption('0');
  await saveAccess(page).click();
  await expect.poll(() => saves(requests).length).toBe(2);
  expect(saves(requests)[1].body).toMatchObject({ uploads_need_trust: false });
  await expect(askAccess(page)).toHaveCount(0);
});

test('Data and maintenance: nonzero retention is its one line', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await page.locator('#room-retention').fill('90');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect(askData(page).getByRole('listitem')).toHaveText([RETENTION_LINE]);
  await askData(page).getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  expect(saves(requests)[0].body.room_message_retention_days).toBe(90);
  await expect(page.locator('.toast', { hasText: 'Data and maintenance saved.' })).toBeVisible();
});

test('only what applies is listed: nonzero retention alone', async ({ page }) => {
  await fixture(page, { current: settings({ audit_retention_days: 365, username_reservation_days: 365 }) });
  await open(page);
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect(askData(page).getByRole('listitem')).toHaveText([RETENTION_LINE]);
});

test('with retention already nonzero, saving Access asks nothing about retention', async ({ page }) => {
  const requests = await fixture(page, { current: settings({ guest_access_enabled: true, audit_retention_days: 365, username_reservation_days: 365 }) });
  await open(page);
  await saveAccess(page).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  await expect(askAccess(page)).toHaveCount(0);
  await page.locator('#guest-access-enabled').selectOption('0');
  await saveAccess(page).click();
  await expect(askAccess(page).getByRole('listitem')).toHaveText([GUEST_LINE]);
});

test('saving Access leaves an unsaved retention edit alone: the saved retention is sent', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await page.locator('#room-retention').fill('90');
  await page.locator('#orphan-grace').fill('48');
  await page.locator('#registration-enabled').selectOption('0');
  await saveAccess(page).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  const body = saves(requests)[0].body;
  expect(body).toMatchObject({ registration_enabled: false, room_message_retention_days: 0, orphan_attachment_grace_hours: 24 });
  for (const key of ['username_reservation_days', 'deleted_room_grace_days', 'maintenance_max_age_hours']) expect(key in body, key).toBe(false);
  // The other form keeps its unsaved edits; Data and maintenance then saves them.
  await expect(page.locator('.toast', { hasText: 'Access saved.' })).toBeVisible();
  await expect(page.locator('#room-retention')).toHaveValue('90');
  await expect(page.locator('#orphan-grace')).toHaveValue('48');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await askData(page).getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => saves(requests).length).toBe(2);
  expect(saves(requests)[1].body).toMatchObject({ registration_enabled: false, room_message_retention_days: 90, orphan_attachment_grace_hours: 48 });
});

test('saving Data and maintenance leaves an unsaved Access edit alone: the saved access is sent', async ({ page }) => {
  const requests = await fixture(page, { current: settings({ guest_access_enabled: true, username_reservation_days: 365 }) });
  await open(page);
  await page.locator('#registration-enabled').selectOption('0');
  await page.locator('#guest-access-enabled').selectOption('0');
  await page.locator('#admin-mfa-required').selectOption('1');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  await expect(askData(page)).toHaveCount(0);
  const body = saves(requests)[0].body;
  expect(body).toMatchObject({ registration_enabled: true, mfa_required_for_admin_roles: false });
  expect('guest_access_enabled' in body).toBe(false);
  expect('android_app_promotion' in body).toBe(false);
  await expect(page.locator('.toast', { hasText: 'Data and maintenance saved.' })).toBeVisible();
  await expect(page.locator('#registration-enabled')).toHaveValue('0');
  await expect(page.locator('#guest-access-enabled')).toHaveValue('0');
});

test('each save shows its own error, next to its own button, and clears only its own', async ({ page }) => {
  await fixture(page);
  await page.route('**/api/v1/admin/settings/update.php', (route) => route.fulfill({ status: 409, json: { error: { code: 'conflict', message: 'Not saved, for a test.' } } }));
  await open(page);
  await saveAccess(page).click();
  await expect(page.locator('#access-error')).toHaveText('Not saved, for a test.');
  await expect(page.locator('#settings-save-error')).toHaveText('');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect(page.locator('#settings-save-error')).toHaveText('Not saved, for a test.');
  // Access still isn't saved, so its error stays until Access is saved again.
  await expect(page.locator('#access-error')).toHaveText('Not saved, for a test.');
});

// ---- #504: Search engines ----

const askSearch = (page) => page.getByRole('dialog', { name: 'Save search engines?' });
const saveSearch = (page) => page.getByRole('button', { name: 'Save search engines', exact: true });
const searchSelect = (page) => page.getByRole('combobox', { name: 'The public pages' });
const extraPages = (page) => page.getByRole('textbox', { name: /Additional public pages/ });
const INDEX_LINE = 'Search engines may then index the sign-in page and the published documents. robots.txt and a sitemap list them, and keep everything else out.';
const KEEP_OUT_LINE = 'Every page then asks search engines not to index it. Pages already in search results drop out as search engines visit them again.';

test('Search engines: not chosen yet says so; saving the list alone keeps it not chosen and asks nothing', async ({ page }) => {
  const requests = await fixture(page, { current: settings({ search_engines: null, search_engine_extra_paths: ['/app/privacy'] }) });
  await open(page);
  await expect(searchSelect(page)).toHaveValue('');
  await expect(searchSelect(page).locator('option:checked')).toHaveText('Not chosen yet');
  await expect(page.locator('#search-engines-unchosen')).toBeVisible();
  await expect(page.locator('#search-engines-origin')).toBeHidden();
  await expect(extraPages(page)).toHaveValue('/app/privacy');
  await expect(searchSelect(page)).toHaveAccessibleDescription(/Everything else, from chats and accounts to administration, always asks search engines not to index it\..*Nobody has chosen yet/);
  await expect(extraPages(page)).toHaveAccessibleDescription(/While search engines may index the public pages, the sitemap lists these too\..*ChitChat can’t mark them noindex/);
  await expect(page.locator('#search-engines-unchosen')).toContainText('Once you choose, “Not chosen yet” goes away.');

  await extraPages(page).fill('/app/privacy\n\n  /app/delete-account  \n');
  await saveSearch(page).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  await expect(askSearch(page)).toHaveCount(0);
  const body = saves(requests)[0].body;
  expect(body.search_engine_extra_paths).toEqual(['/app/privacy', '/app/delete-account']);
  expect('search_engines' in body).toBe(false);
  await expect(page.locator('.toast', { hasText: 'Search engines saved.' })).toBeVisible();
});

test('Search engines: choosing to index is its one line and is saved; keeping them out is its own line', async ({ page }) => {
  const requests = await fixture(page, { current: settings({ search_engines: null }) });
  await open(page);
  await searchSelect(page).selectOption('index');
  await saveSearch(page).click();
  await expect(askSearch(page).getByRole('listitem')).toHaveText([INDEX_LINE]);
  await page.mouse.move(0, 0);
  const result = await new AxeBuilder({ page }).include('.confirm-dialog').withTags(WCAG).analyze();
  expect(result.violations).toEqual([]);
  await askSearch(page).getByRole('button', { name: 'Save search engines', exact: true }).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  expect(saves(requests)[0].body).toMatchObject({ search_engines: 'index', search_engine_extra_paths: [] });
  // Chosen now: "Not chosen yet" and its note are gone.
  await expect(page.locator('#search-engines-unchosen')).toBeHidden();
  await expect(searchSelect(page).locator('option', { hasText: 'Not chosen yet' })).toBeHidden();

  await searchSelect(page).selectOption('keep_out');
  await saveSearch(page).click();
  await expect(askSearch(page).getByRole('listitem')).toHaveText([KEEP_OUT_LINE]);
  await askSearch(page).getByRole('button', { name: 'Save search engines', exact: true }).click();
  await expect.poll(() => saves(requests).length).toBe(2);
  expect(saves(requests)[1].body).toMatchObject({ search_engines: 'keep_out' });
});

test('Search engines: without APP_ORIGIN, indexing is unavailable and says why', async ({ page }) => {
  await fixture(page, { current: settings({ search_engines_index_available: false }) });
  await open(page);
  await expect(searchSelect(page).locator('option[value="index"]')).toHaveJSProperty('disabled', true);
  await expect(page.locator('#search-engines-origin')).toBeVisible();
  await expect(searchSelect(page)).toHaveAccessibleDescription(/needs APP_ORIGIN on the server/);
  await expect(page.locator('#search-engines-origin-missing')).toBeHidden();
});

test('Search engines: index chosen, then APP_ORIGIN removed, warns that they are kept out for now', async ({ page }) => {
  const requests = await fixture(page, { current: settings({ search_engines: 'index', search_engines_index_available: false }) });
  await open(page);
  await expect(searchSelect(page)).toHaveValue('index');
  const warning = page.locator('#search-engines-origin-missing');
  await expect(warning).toBeVisible();
  await expect(warning).toHaveText('APP_ORIGIN isn’t set on the server, so search engines are kept out for now. Every page asks not to be indexed and there’s no sitemap until it’s set again.');
  await expect(page.locator('#search-engines-origin')).toBeHidden();
  await expect(searchSelect(page)).toHaveAccessibleDescription(/so search engines are kept out for now/);
  await page.mouse.move(0, 0);
  const result = await new AxeBuilder({ page }).include('#search-engines-form').withTags(WCAG).analyze();
  expect(result.violations).toEqual([]);

  // The list can still be saved: the unchanged choice isn't sent, so it isn't refused for APP_ORIGIN.
  await extraPages(page).fill('/about');
  await saveSearch(page).click();
  await expect.poll(() => saves(requests).length).toBe(1);
  expect(saves(requests)[0].body.search_engine_extra_paths).toEqual(['/about']);
  expect('search_engines' in saves(requests)[0].body).toBe(false);
});

test('Search engines: a refused list shows its error by its own button; an older server shows no card', async ({ page }) => {
  await fixture(page);
  await page.route('**/api/v1/admin/settings/update.php', (route) => route.fulfill({ status: 422, json: { error: { code: 'validation_error', message: 'Additional public pages: https://x: start with a single / (a path on this server, not an address).' } } }));
  await open(page);
  await extraPages(page).fill('https://x');
  await saveSearch(page).click();
  await expect(page.locator('#search-engines-error')).toHaveText(/start with a single \//);
  await expect(page.locator('#access-error')).toHaveText('');

  await page.unrouteAll({ behavior: 'ignoreErrors' });
  const old = settings();
  delete old.search_engines;
  delete old.search_engine_extra_paths;
  delete old.search_engines_index_available;
  await fixture(page, { current: old });
  await open(page);
  await expect(page.locator('#search-engines-form')).toBeHidden();
});

for (const theme of ['light', 'dark']) {
  test(`${theme}: Search engines, not chosen and without APP_ORIGIN, passes axe at 360px`, async ({ page }) => {
    await page.addInitScript((value) => localStorage.setItem('chitchat-theme', value), theme);
    await fixture(page, { current: settings({ search_engines: null, search_engines_index_available: false, search_engine_extra_paths: ['/app/privacy'] }) });
    await page.setViewportSize({ width: 360, height: 800 });
    await open(page);
    await page.mouse.move(0, 0);
    const result = await new AxeBuilder({ page }).include('#search-engines-form').withTags(WCAG).analyze();
    expect(result.violations).toEqual([]);
  });
}

// ---- #456 A1/A4: four sections, with links to them ----

test('four sections with their cards under them, and links that move focus to each', async ({ page }) => {
  await fixture(page);
  await open(page);
  const main = page.locator('#settings-shell');
  await expect(main.getByRole('heading', { level: 2 })).toHaveText([
    'These settings apply to everyone on this server', 'Access', 'Name and appearance', 'Rules and help', 'Data and maintenance',
  ]);
  const cards = (key) => page.locator(`#settings-${key}`).getByRole('heading', { level: 3 });
  // #460: grouped by meaning, first column then second (DOM order = Tab order = phone order).
  await expect(cards('access')).toHaveText(['Maintenance lockdown', 'Registration protection', 'Access']);
  // #462 PR 5: the installation theme last, across both columns.
  await expect(cards('appearance')).toHaveText(['Application name', 'Sign-in description', 'Installation icon', 'Sign-in decoration', 'Installation theme']);
  await expect(cards('rules')).toHaveText(['Rules and legal documents', 'Accessibility feedback', 'Search engines']);
  await expect(cards('data')).toHaveText(['Content retention', 'Attachment cleanup', 'Operational ledgers']);
  const links = page.getByRole('navigation', { name: 'Sections on this page' }).getByRole('link');
  await expect(links).toHaveText(['Access', 'Name and appearance', 'Rules and help', 'Data and maintenance']);
  for (const height of await links.evaluateAll((all) => all.map((link) => link.getBoundingClientRect().height))) {
    expect(height).toBeGreaterThanOrEqual(44);
  }
  await links.filter({ hasText: 'Data and maintenance' }).click();
  await expect(page.locator('#settings-data')).toBeFocused();
  await expect(page.locator('#settings-data')).toBeInViewport();
});

// ---- #460: a two-column grid per section, clean rectangles, and pinned section links ----

const COLUMNED = ['access', 'appearance', 'data'];
const near = (actual, expected, label) => expect(Math.abs(actual - expected), `${label}: ${actual} vs ${expected}`).toBeLessThanOrEqual(1);

/** Each columned section's two columns, and the bottom of the last shown card in each. */
async function columns(page, key) {
  return page.locator(`#settings-${key} .settings-column`).evaluateAll((all) => all.map((column) => {
    const box = column.getBoundingClientRect();
    const cards = [...column.querySelectorAll(':scope > .admin-card, :scope > form > .admin-card, :scope > form.admin-card')]
      .filter((card) => card.getClientRects().length > 0);
    return { left: box.left, right: box.right, width: box.width, bottom: box.bottom, lastCardBottom: Math.max(...cards.map((card) => card.getBoundingClientRect().bottom)) };
  }));
}

async function openWide(page) {
  // With every card the server can offer, including the health checks (#310/#312).
  await fixture(page, { current: health({ maintenance_max_age_source: 'setting' }) });
  await page.setViewportSize({ width: 1280, height: 900 });
  await open(page);
  await expect(page.locator('#description-settings')).toBeVisible();
  await expect(page.locator('#accessibility-feedback-settings')).toBeVisible();
  await expect(page.locator('#health-checks')).toBeVisible();
}

test('#460 at 1280: every section uses the same two equal columns, and each ends as a clean rectangle', async ({ page }) => {
  await openWide(page);
  const all = {};
  for (const key of COLUMNED) {
    all[key] = await columns(page, key);
    expect(all[key], key).toHaveLength(2);
    near(all[key][0].width, all[key][1].width, `${key} column widths`);
    // The last shown card in each column reaches the section's bottom (the TOTP card is hidden here).
    near(all[key][0].lastCardBottom, all[key][1].lastCardBottom, `${key} card bottoms`);
    near(all[key][0].lastCardBottom, all[key][0].bottom, `${key} first column filled`);
  }
  for (const key of COLUMNED.slice(1)) {
    near(all[key][0].left, all.access[0].left, `${key} first column left`);
    near(all[key][1].left, all.access[1].left, `${key} second column left`);
  }
  for (const id of ['#settings-rules .policies-card', '#accessibility-feedback-settings', '#search-engines-form']) {
    const box = await page.locator(id).boundingBox();
    near(box.x, all.access[0].left, `${id} left`);
    near(box.x + box.width, all.access[1].right, `${id} right`);
  }
});

test('#460 at 1280: Accessibility feedback is divided on the same line as the four documents', async ({ page }) => {
  await openWide(page);
  const terms = await page.locator('.policy-form[data-policy="terms"]').boundingBox();
  const result = await page.locator('.feedback-result').boundingBox();
  near(result.x, terms.x, 'feedback divide vs Terms of service');
  const contentRight = await page.locator('#accessibility-feedback-settings').evaluate((card) => {
    const box = card.getBoundingClientRect();
    return box.right - parseFloat(getComputedStyle(card).paddingRight) - parseFloat(getComputedStyle(card).borderRightWidth);
  });
  near(result.x + result.width, contentRight, 'feedback right edge');
  // Its explanation sits as far under the heading as any other card's (the halves keep the cards' p margins).
  const gapUnderHeading = (card) => page.locator(card).evaluate((element) => {
    const heading = element.querySelector('h3').getBoundingClientRect();
    return element.querySelector('h3 ~ p, h3 ~ div > p').getBoundingClientRect().top - heading.bottom;
  });
  near(await gapUnderHeading('#accessibility-feedback-settings'), await gapUnderHeading('#application-name-form > .admin-card'), 'text under the feedback heading');
  // The error stays next to its button, under both halves.
  const error = await page.locator('#feedback-error').boundingBox();
  const button = await page.locator('#feedback-save').boundingBox();
  expect(error.y).toBeGreaterThan(result.y);
  expect(button.y).toBeGreaterThan(error.y);
  // Each document's save button sits at the bottom of its cell, so the buttons in a row line up.
  const buttons = await page.locator('.policies-card .policy-form > button').evaluateAll((all) => all.map((button) => button.getBoundingClientRect().bottom));
  expect(buttons).toHaveLength(4);
  near(buttons[0], buttons[1], 'first row of document buttons');
  near(buttons[2], buttons[3], 'second row of document buttons');
});

test('#460 on a phone: one column in DOM order, and the section links scroll away with the page', async ({ page }) => {
  await fixture(page);
  await page.setViewportSize({ width: 390, height: 844 });
  await open(page);
  await expect(page.locator('#description-settings')).toBeVisible();
  const boxes = await page.locator('.settings-section .admin-card').evaluateAll((all) => all
    .filter((card) => card.getClientRects().length > 0 && !card.parentElement.closest('.admin-card'))
    .map((card) => { const box = card.getBoundingClientRect(); return { left: box.left, top: box.top, bottom: box.bottom }; }));
  expect(boxes.length).toBeGreaterThan(10);
  for (const [index, box] of boxes.entries()) {
    near(box.left, boxes[0].left, `card ${index} left`);
    if (index > 0) expect(box.top, `card ${index} below card ${index - 1}`).toBeGreaterThanOrEqual(boxes[index - 1].bottom);
  }
  await expect(page.locator('.settings-sections')).toHaveCSS('position', 'static');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('#460 at 1280: the section links stay at the top, mark the section in view, and keep focus clear of them', async ({ page }) => {
  await openWide(page);
  const nav = page.locator('.settings-sections');
  const links = nav.getByRole('link');
  const marked = nav.locator('a[aria-current="true"]');
  await expect(marked).toHaveText(['Access']);

  // Scrolled into Name and appearance: the links are pinned, and only that one is marked.
  await page.locator('#settings-appearance').evaluate((section) => window.scrollTo(0, section.getBoundingClientRect().top + window.scrollY + 200));
  await expect(marked).toHaveText(['Name and appearance']);
  expect((await nav.boundingBox()).y).toBe(0);
  const barBottom = async () => { const box = await nav.boundingBox(); return box.y + box.height; };

  // Tab onto a field that was under the links: it comes out below them.
  await page.locator('#rp-max-attempts').focus();
  // The page's nudge for this focus runs a frame later; let it pass before scrolling by hand.
  await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  await page.locator('#rp-window').evaluate((input) => window.scrollBy(0, input.getBoundingClientRect().top - 10));
  expect((await page.locator('#rp-window').boundingBox()).y).toBeLessThan(await barBottom());
  await page.keyboard.press('Tab');
  await expect(page.locator('#rp-window')).toBeFocused();
  // WebKit needs the page's own nudge a frame later; the others get there by scroll-padding.
  const bottom = await barBottom();
  await expect.poll(async () => (await page.locator('#rp-window').boundingBox()).y).toBeGreaterThanOrEqual(bottom);

  // A link focuses its section, marks itself, and the heading sits below the links.
  await links.filter({ hasText: 'Data and maintenance' }).click();
  await expect(page.locator('#settings-data')).toBeFocused();
  await expect(marked).toHaveText(['Data and maintenance']);
  expect((await page.locator('#settings-data-heading').boundingBox()).y).toBeGreaterThanOrEqual(await barBottom());
  await links.filter({ hasText: 'Rules and help' }).click();
  await expect(page.locator('#settings-rules')).toBeFocused();
  await expect(marked).toHaveText(['Rules and help']);
  expect((await page.locator('#settings-rules-heading').boundingBox()).y).toBeGreaterThanOrEqual(await barBottom());
});

test('#460 forced colours: the pinned section links are opaque over what scrolls under them, and pass axe', async ({ page, browserName }, testInfo) => {
  test.skip(browserName === 'webkit', "WebKit's forced-colours emulation only flips the media query.");
  await page.emulateMedia({ forcedColors: 'active' });
  // Lantern dark stored: the case that once hid behind color-contrast (see forcedColorsAxe).
  await storeDark(page);
  await openWide(page);
  await page.locator('#settings-appearance').evaluate((section) => window.scrollTo(0, section.getBoundingClientRect().top + window.scrollY + 200));
  await expect(page.locator('.settings-sections a[aria-current="true"]')).toHaveText(['Name and appearance']);
  await page.mouse.move(0, 0);
  const background = await page.locator('.settings-sections').evaluate((nav) => getComputedStyle(nav).backgroundColor);
  expect(background).not.toBe('rgba(0, 0, 0, 0)');
  expect(background).not.toMatch(/rgba\(.*, 0\)$/);
  await testInfo.attach('pinned-links-forced-colours', { body: await page.screenshot({ clip: { x: 0, y: 0, width: 1280, height: 240 } }), contentType: 'image/png' });
  expect(await forcedColorsAxe(page)).toEqual([]);
});

test('lockdown: signing everyone else out asks first; saving without it doesn’t', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await page.locator('#lockdown-enabled').selectOption('1');
  await page.locator('#lockdown-sign-out').check();
  await page.getByRole('button', { name: 'Save lockdown' }).click();
  const question = page.getByRole('dialog', { name: 'Sign out everyone except Super-Administrators?' });
  await expect(question).toContainText('can’t sign in again until lockdown ends');
  await page.keyboard.press('Escape');
  expect(requests.filter((entry) => entry.path === 'admin/settings/lockdown/update.php')).toEqual([]);
  await page.getByRole('button', { name: 'Save lockdown' }).click();
  await question.getByRole('button', { name: 'Sign everyone out' }).click();
  await expect.poll(() => requests.find((entry) => entry.path === 'admin/settings/lockdown/update.php')?.body).toEqual({ enabled: true, message: null, sign_out_others: true });
});

test('the frame: the save is a steward primary, not a danger button; the notice says it plainly', async ({ page }) => {
  await fixture(page);
  await open(page);
  await expect(page.getByRole('region', { name: 'These settings apply to everyone on this server' })).toContainText('A retention of 0 keeps data for good');
  const save = page.getByRole('button', { name: 'Save data and maintenance' });
  await expect(save).toHaveClass(/primary-button/);
  await expect.poll(() => save.evaluate((button) => {
    const probe = document.createElement('span');
    probe.style.color = 'var(--steward)';
    document.body.append(probe);
    const steward = getComputedStyle(probe).color;
    probe.remove();
    return getComputedStyle(button).backgroundColor === steward;
  })).toBe(true);
});

// ---- System status ----

// #417: until ChitChat for Android is on Google Play, its setting can't be changed. The select
// says so by its look as well as its note: a dashed edge (kept in forced colours) and muted
// words, where every usable select has a solid edge.
test('the ChitChat for Android setting looks unavailable, not only says it', async ({ page }) => {
  await fixture(page);
  await open(page);
  const unavailable = page.locator('#android-app-promotion');
  await expect(unavailable).toBeDisabled();
  await expect(unavailable).toHaveAccessibleDescription(/Available once ChitChat for Android is on Google Play\./);
  const look = (locator) => locator.evaluate((node) => [getComputedStyle(node).borderTopStyle, getComputedStyle(node).color]);
  const [edge, words] = await look(unavailable);
  const [usableEdge, usableWords] = await look(page.locator('select:enabled').first());
  expect([edge, usableEdge]).toEqual(['dashed', 'solid']);
  expect(words).not.toBe(usableWords);
  await page.emulateMedia({ forcedColors: 'active' });
  expect((await look(unavailable))[0]).toBe('dashed');
});

test('System status: every card filled, the rate-limit table, and the plain note', async ({ page }) => {
  await fixture(page);
  await page.goto('/admin-status.php');
  await expect(page.locator('#status-generated')).toContainText('Measured');
  await expect(page.locator('#application-version')).toHaveText('3.9.0');
  await expect(page.locator('#maintenance-state')).toHaveText('Current');
  await expect(page.locator('#rate-limit-policies tr')).toHaveCount(2);
  // #365: a plain count with a neutral note, no warning state.
  await expect(page.locator('#database-lock-waits')).toHaveText('0');
  await expect(page.getByText('Lock-manager waits are a point sample. Brief non-zero values are normal;', { exact: false })).toBeVisible();
  await expect(page.getByText('The limits in effect on this server, and how often each one allowed or refused a request. No account or IP address is kept here.')).toBeVisible();
});

for (const [scheme, theme] of [['lantern', 'light'], ['lantern', 'dark'], ['dusk', 'dark']]) {
  test(`${scheme} ${theme}: Operational settings and System status pass axe at 1280 and 360, and reflow at 320`, async ({ page }) => {
    await page.addInitScript(([chosenScheme, chosenTheme]) => {
      localStorage.setItem('chitchat-theme', chosenTheme);
      localStorage.setItem('chitchat-scheme', chosenScheme);
    }, [scheme, theme]);
    // With the health checks and both new cards showing, in a neutral and a warning state.
    await fixture(page, {
      current: health({ maintenance_max_age_source: 'setting' }),
      status: withHealth(push({ configured: false, status: 'not_configured' }), backups({ status: 'failed', latest_run: run({ outcome: 'failure' }) })),
    });
    for (const path of ['/admin-settings.php', '/admin-status.php']) {
      for (const width of [1280, 360]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(path);
        await expect(page.locator('main')).toBeVisible();
        if (path === '/admin-settings.php') {
          // #429 part B: axe and the reflow check include both controls.
          await expect(page.locator('#description-settings')).toBeVisible();
          await expect(page.getByRole('checkbox', { name: /Say “on ChitChat” under the name/ })).toBeVisible();
        }
        await page.waitForLoadState('networkidle');
        await page.mouse.move(0, 0);
        await page.waitForTimeout(250);
        const result = await new AxeBuilder({ page }).withTags(WCAG).analyze();
        expect(result.violations, `${path} ${width}: ${result.violations.map((violation) => `${violation.id} ${violation.nodes.map((node) => node.target).join(' ')}`).join('; ')}`).toEqual([]);
        if (path === '/admin-settings.php' && width === 1280) {
          // #460: scrolled, with the section links pinned over the cards and one marked.
          await page.locator('#settings-appearance').evaluate((section) => window.scrollTo(0, section.getBoundingClientRect().top + window.scrollY + 200));
          await expect(page.locator('.settings-sections a[aria-current="true"]')).toHaveText(['Name and appearance']);
          const pinned = await new AxeBuilder({ page }).withTags(WCAG).analyze();
          expect(pinned.violations, `${path} ${width} pinned: ${pinned.violations.map((violation) => `${violation.id} ${violation.nodes.map((node) => node.target).join(' ')}`).join('; ')}`).toEqual([]);
        }
      }
      await page.setViewportSize({ width: 320, height: 700 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `${path} at 320`).toBe(true);
    }
  });
}

test('baseline: Operational settings at 1280 in Lantern dark', async ({ page, browserName }) => {
  test.skip(browserName !== 'chromium' || process.platform !== 'linux', 'Visual baselines are pinned Chromium on Linux (CI).');
  await page.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
  await fixture(page);
  await page.setViewportSize({ width: 1280, height: 900 });
  await open(page);
  await expect(page.locator('#settings-updated')).toContainText('Last changed');
  await page.waitForLoadState('networkidle');
  await page.mouse.move(0, 0);
  await expect(page).toHaveScreenshot('admin-settings-desktop.png', { animations: 'disabled', caret: 'hide', fullPage: true, maxDiffPixelRatio: 0.003, threshold: 0.2 });
});

// ---- #310, #312: phone alerts, backups and the two maximum ages ----

const push = (extra = {}) => ({
  configured: true, status: 'ok', pending_deliveries: 2, due_deliveries: 0, failed_deliveries: 1,
  oldest_pending_seconds: 40, oldest_due_seconds: null, last_sent_at: '2026-11-12T11:58:00Z', overdue_after_seconds: 300, overdue: false, ...extra,
});
const run = (extra = {}) => ({ started_at: '2026-11-12T03:00:00Z', finished_at: '2026-11-12T03:02:00Z', outcome: 'success', consistency: 'live', size_bytes: 52428800, set_name: 'set-1', error_kind: null, ...extra });
const backups = (extra = {}) => ({
  tracking_enabled: true, maximum_age_hours: 26, status: 'ok', latest_run: run(), latest_success: run(), latest_success_age_seconds: 32400, overdue: false, ...extra,
});
const withHealth = (pushValue, backupsValue, maintenance = {}) => ({
  ...SYSTEM_STATUS, push: pushValue, backups: backupsValue, maintenance: { ...SYSTEM_STATUS.maintenance, maximum_age_source: 'environment', ...maintenance },
});

async function openStatus(page, status) {
  await fixture(page, { status });
  await page.goto('/admin-status.php');
  await expect(page.locator('#status-generated')).toContainText('Measured');
}

test('System status: phone alerts and backups when all is well, and where the maintenance age comes from', async ({ page }) => {
  await openStatus(page, withHealth(push(), backups()));
  await expect(page.locator('#push-state')).toHaveText('Current');
  await expect(page.locator('#push-pending')).toHaveText('2');
  await expect(page.locator('#push-failed')).toHaveText('1');
  await expect(page.locator('#push-note')).toBeHidden();
  await expect(page.locator('#backups-state')).toHaveText('Current');
  await expect(page.locator('#backups-latest')).toContainText('Succeeded');
  await expect(page.locator('#backups-success')).toContainText('9h ago');
  await expect(page.locator('#backups-max-age')).toHaveText('26 hours');
  await expect(page.locator('#maintenance-max-age')).toHaveText('26 hours (from the server environment)');
});

test("System status: lock-manager waits say when only ChitChat's own connections are counted, and a dash from older servers", async ({ page }) => {
  await openStatus(page, { ...SYSTEM_STATUS, database: { ...SYSTEM_STATUS.database, lock_manager_waits: 2, lock_manager_waits_scope: 'own_role' } });
  await expect(page.locator('#database-lock-waits')).toHaveText('2 (ChitChat’s connections only)');
  await openStatus(page, { ...SYSTEM_STATUS, database: { name: 'chitchat', size_bytes: 52428800, query_latency_ms: 0.412 } });
  await expect(page.locator('#database-lock-waits')).toHaveText('—');
});

test('System status: push not set up is neutral, with no queue figures', async ({ page }) => {
  await openStatus(page, withHealth(push({ configured: false, status: 'not_configured' }), backups()));
  await expect(page.locator('#push-state')).toHaveText('Not set up');
  await expect(page.locator('#push-state')).toHaveClass(/neutral/);
  await expect(page.locator('#push-card')).not.toHaveClass(/status-warning-card/);
  await expect(page.locator('#push-note')).toContainText('That’s fine if you don’t use them.');
  await expect(page.locator('#push-facts')).toBeHidden();
});

test('System status: an overdue push says the sender isn’t running', async ({ page }) => {
  await openStatus(page, withHealth(push({ status: 'overdue', overdue: true, due_deliveries: 3, oldest_due_seconds: 420 }), backups()));
  await expect(page.locator('#push-state')).toHaveText('Overdue');
  await expect(page.locator('#push-card')).toHaveClass(/status-warning-card/);
  await expect(page.locator('#push-note')).toHaveText('An alert that is due has waited more than 5 minutes, so the alert sender isn’t running.');
  await expect(page.locator('#push-due')).toHaveText('3 (oldest waiting 7m)');
});

for (const [state, label, note] of [
  ['unknown', 'Unknown', 'No backup has been recorded.'],
  ['failed', 'Failed', 'The latest backup run failed.'],
  ['overdue', 'Overdue', 'The newest successful backup is older than 26 hours.'],
]) {
  test(`System status: backups ${state} is a warning that says why`, async ({ page }) => {
    const latest = state === 'unknown' ? null : run({ outcome: state === 'failed' ? 'failure' : 'success' });
    await openStatus(page, withHealth(push(), backups({ status: state, overdue: state !== 'failed', latest_run: latest, latest_success: state === 'unknown' ? null : run(), latest_success_age_seconds: state === 'unknown' ? null : 100000 })));
    await expect(page.locator('#backups-state')).toHaveText(label);
    await expect(page.locator('#backups-card')).toHaveClass(/status-warning-card/);
    await expect(page.locator('#backups-note')).toContainText(note);
  });
}

test('System status: backup tracking off is neutral; an older server shows neither card', async ({ page }) => {
  await openStatus(page, withHealth(push(), backups({ tracking_enabled: false, maximum_age_hours: 0, status: 'not_tracked' }), { maximum_age_source: 'setting' }));
  await expect(page.locator('#backups-state')).toHaveText('Not tracked');
  await expect(page.locator('#backups-max-age')).toHaveText('Off');
  await expect(page.locator('#maintenance-max-age')).toHaveText('26 hours (set in Operational settings)');
  await page.unroute('**/api/v1/**');
  await openStatus(page, SYSTEM_STATUS);
  await expect(page.locator('#push-card')).toBeHidden();
  await expect(page.locator('#backups-card')).toBeHidden();
});

const health = (extra = {}) => settings({ username_reservation_days: 365, backup_max_age_hours: 26, maintenance_max_age_hours: 26, maintenance_max_age_source: 'environment', ...extra });
const lastSave = (requests) => requests.filter((entry) => entry.path === 'admin/settings/update.php').at(-1)?.body;

test('Health checks: backup age is saved; the maintenance age from the server default is left alone unless changed', async ({ page }) => {
  const requests = await fixture(page, { current: health() });
  await open(page);
  await expect(page.getByRole('heading', { name: 'Health checks' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Use the server default' })).toBeHidden();
  await expect(page.locator('#maintenance-max-age-hint')).toHaveText('from the server environment, until you change it');
  await page.getByLabel(/Backup maximum age, in hours/).fill('48');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => lastSave(requests)?.backup_max_age_hours).toBe(48);
  expect('maintenance_max_age_hours' in lastSave(requests)).toBe(false);
});

test('Health checks: a changed maintenance age is sent; Use the server default sends null', async ({ page }) => {
  const requests = await fixture(page, { current: health({ maintenance_max_age_hours: 36, maintenance_max_age_source: 'setting' }) });
  await open(page);
  await page.getByLabel(/Maintenance maximum age, in hours/).fill('48');
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => lastSave(requests)?.maintenance_max_age_hours).toBe(48);
  await page.getByRole('button', { name: 'Use the server default' }).click();
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => requests.filter((entry) => entry.path === 'admin/settings/update.php').length).toBe(2);
  expect(lastSave(requests).maintenance_max_age_hours).toBeNull();
});

test('Health checks: an older server without them shows no card and sends neither', async ({ page }) => {
  const requests = await fixture(page);
  await open(page);
  await expect(page.locator('#health-checks')).toBeHidden();
  await page.getByRole('button', { name: 'Save data and maintenance' }).click();
  await expect.poll(() => lastSave(requests)).toBeTruthy();
  expect('backup_max_age_hours' in lastSave(requests)).toBe(false);
  expect('maintenance_max_age_hours' in lastSave(requests)).toBe(false);
});
