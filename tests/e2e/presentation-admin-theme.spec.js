import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { STEWARDING } from './support/stewarding.js';

// #462 PR 5: Operational settings → Installation theme. The card shows what the server
// describes (the fictional Harbour theme here, never a real one), uploads a package, shows a
// refusal's problems as text, removes the theme after a confirmation, and says why uploading
// isn't available. Presentation only: the real page and module against intercepted responses.
const admin = { id: 1, username: 'Root', roles: ['super_admin'], session_version: 1 };
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
// Harbour's mark: 300 × 100, the shape of a real site mark (tests/Support/HarbourTheme::mark()).
const MARK = readFileSync(new URL('./fixtures/harbour-mark.png', import.meta.url));
const R = 'c'.repeat(64);
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const enabled = { enabled: true, reason: null, max_bytes: 4 * 1024 * 1024 };
const license = (n) => `/installation-theme-license.php?revision=${R}&license=${n}`;
const harbour = {
  revision: R, name: 'Harbour', version: '2026.12.1', about: 'Harbour Collective’s look, from harbour.example’s stylesheet at 4f2c9e1.',
  modes: ['dark'], uploaded_at: '2026-12-08T12:00:00Z', uploaded_by: { id: 1, username: 'Root' },
  swatches: [['ground', '#0b0d10'], ['surface', '#14171c'], ['text', '#d8dde5'], ['signature', '#8fb3d9'], ['live', '#4cc38a'], ['mention', '#8fb3d9']]
    .map(([role, value]) => ({ role, value })),
  swatch_mode: 'dark',
  fonts: [{ number: 1, family: 'Harbour Sans', license_url: license(1) }, { number: 2, family: 'Harbour Text', license_url: license(2) },
    { number: 3, family: 'Harbour Mono', license_url: license(3) }],
  font_roles: { display: 1, body: 2, machine: 3 },
  header: { alt: 'Harbour Collective', mark_url: `/installation-theme-mark.php?revision=${R}` },
  footer: true,
};
const refusal = {
  status: 422,
  json: { error: { code: 'theme_package_refused', message: 'The theme package was refused.', problems: [
    // As ThemeContrast and ThemePackageValidator word them.
    { key: 'colors.dark', message: 'text on ground = 2.10, needs 4.5' },
    { key: 'fonts[0].license', message: 'names a file that isn’t in the package' },
  ] } },
};

async function fixture(page, { theme = null, policy = enabled, onUpload = null, getReply = null, unreadable = false } = {}) {
  const state = { theme, unreadable, uploads: [], removes: 0 };
  await page.clock.setFixedTime(new Date('2026-12-08T14:00:00Z'));
  await page.route('**/installation-icon.php*', (route) => route.fulfill({ contentType: 'image/png', body: PNG }));
  await page.route('**/installation-theme-mark.php*', (route) => route.fulfill({ contentType: 'image/png', body: MARK }));
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname.replace('/api/v1/', '');
    if (path === 'admin/settings/theme/upload.php') {
      const body = request.postDataBuffer()?.toString('latin1') ?? '';
      state.uploads.push(/name="package"; filename="([^"]*)"/.exec(body)?.[1] ?? null);
      if (onUpload) return route.fulfill(onUpload(state));
      state.theme = harbour;
      state.unreadable = false;
      return route.fulfill({ json: { installation_theme: harbour } });
    }
    if (path === 'admin/settings/theme/remove.php') {
      state.removes += 1;
      state.theme = null;
      state.unreadable = false;
      return route.fulfill({ json: { installation_theme: null } });
    }
    if (path === 'admin/settings/theme/get.php') {
      const reply = getReply?.(state);
      if (reply) return route.fulfill(reply);
      return route.fulfill({ json: { installation_theme: state.theme, ...(state.unreadable ? { stored_theme_unreadable: true } : {}), upload_policy: policy } });
    }
    if (path === 'admin/settings/totp/get.php') return route.fulfill({ status: 403, json: { error: { code: 'forbidden', message: 'Forbidden.' } } });
    const responses = {
      'session.php': { user: admin, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], stewarding: STEWARDING.superAdmin },
      'admin/settings/get.php': { settings: { registration_enabled: true, guest_access_enabled: false, mfa_required_for_admin_roles: false, audit_retention_days: 365, deleted_attachment_retention_days: 30, deleted_room_grace_days: 30, direct_message_retention_days: 0, login_attempt_retention_days: 30, orphan_attachment_grace_hours: 24, realtime_event_retention_hours: 24, room_message_retention_days: 0, updated_at: '2026-11-01T10:00:00Z' } },
      'admin/settings/lockdown/get.php': { lockdown: { enabled: false, custom_message: null, since: null } },
      'admin/settings/application-name/get.php': { application_name: { default: 'ChitChat', override: null } },
      'admin/settings/registration-protection/get.php': { registration_protection: { overrides: { rate_limit_max_attempts: null, rate_limit_window_seconds: null, min_fill_seconds: null, proof_of_work_bits: null }, defaults: { rate_limit_max_attempts: 5, rate_limit_window_seconds: 3600, min_fill_seconds: 3, proof_of_work_bits: 16 }, effective: { rate_limit_max_attempts: 5, rate_limit_window_seconds: 3600, min_fill_seconds: 3, proof_of_work_bits: 16 } } },
      'admin/policies.php': { policies: { rules: { source: 'none', markdown: '', url: null, version: 0, updated_at: null }, privacy: { source: 'none', markdown: '', url: null, version: 0, updated_at: null }, legal_notice: { url: null } } },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
  return state;
}

const card = (page) => page.locator('#theme-settings');
const zip = (name = 'harbour.zip') => ({ name, mimeType: 'application/zip', buffer: Buffer.from('PK\x05\x06' + '\0'.repeat(18), 'latin1') });

async function open(page, width = 1280) {
  await page.setViewportSize({ width, height: 900 });
  await page.goto('/admin-settings.php');
  await expect(card(page).getByRole('heading', { name: 'Installation theme' })).toBeVisible();
}

test('without a theme: what a theme does, Lantern named as the current look, and the upload form', async ({ page }) => {
  await fixture(page);
  await open(page);
  await expect(card(page)).toContainText('Members can still pick one of the built-in schemes in Appearance.');
  await expect(card(page).getByText('ChitChat’s built-in look (Lantern).')).toBeVisible();
  const input = card(page).getByLabel('Upload a theme package');
  await expect(input).toHaveAttribute('accept', '.zip,application/zip');
  await expect(input).toHaveAccessibleDescription(/A ZIP of up to 4 MB with theme\.json at the top/);
  // The visually hidden part is positioned, so browsers join it with a space.
  const guide = card(page).getByRole('link', { name: /^How to build a theme package ?, in a new tab$/ });
  await expect(guide).toHaveAttribute('href', 'https://github.com/Thiesi/ChitChat/blob/main/INSTALL.md#installation-themes');
  await expect(guide).toHaveAttribute('target', '_blank');
  await expect(card(page).getByRole('button', { name: 'Upload and apply' })).toBeVisible();
  for (const name of ['Replace…', 'Remove theme']) await expect(card(page).getByRole('button', { name })).toBeHidden();
  await expect(card(page).getByRole('link', { name: 'Download package' })).toBeHidden();
});

test('the card sits after the icon and decoration, across both columns', async ({ page }) => {
  await fixture(page);
  await open(page);
  const [cards, theme] = await Promise.all([page.locator('#settings-appearance .settings-cards').boundingBox(), card(page).boundingBox()]);
  expect(Math.abs(theme.width - cards.width)).toBeLessThanOrEqual(1);
  const order = await page.locator('#settings-appearance .settings-cards').evaluate((cards) => [...cards.children].map((child) => child.id || child.className));
  expect(order.at(-1)).toBe('theme-settings');
});

test('the active theme: identity, colours, fonts with their licences, and what it adds', async ({ page }) => {
  await fixture(page, { theme: harbour });
  await open(page);
  await expect(card(page).locator('#theme-name')).toHaveText('Harbour');
  await expect(card(page).locator('#theme-version')).toHaveText('2026.12.1');
  await expect(card(page).getByText('Uploaded on Dec 8, 2026 by Root.')).toBeVisible();
  await expect(card(page).locator('#theme-about')).toHaveText(harbour.about);
  await expect(card(page).getByRole('heading', { name: 'Colours (dark)' })).toBeVisible();
  const swatches = card(page).locator('#theme-swatches li');
  await expect(swatches).toHaveText(['Ground #0b0d10', 'Surface #14171c', 'Text #d8dde5', 'Signature #8fb3d9', 'Live #4cc38a', 'Mention #8fb3d9']);
  // Set through the CSSOM (CSP), and drawn in the theme's own colour.
  await expect(swatches.first().locator('.theme-chip')).toHaveCSS('background-color', 'rgb(11, 13, 16)');
  expect(await swatches.first().locator('.theme-chip').getAttribute('style')).toBe('--theme-chip: #0b0d10;');
  await expect(card(page).locator('#theme-fonts > div')).toHaveText([
    'Headings and buttonsHarbour Sans · Harbour Sans licence', 'TextHarbour Text · Harbour Text licence', 'Labels and timesHarbour Mono · Harbour Mono licence',
  ]);
  await expect(card(page).getByRole('link', { name: 'Harbour Text licence' })).toHaveAttribute('href', license(2));
  await expect(card(page).locator('#theme-adds li')).toHaveText([
    'Dark only. People who use this look always see it dark. The built-in schemes keep their own light and dark.',
    'Adds a site header:', 'Adds a footer line',
  ]);
  await expect(card(page).getByRole('img', { name: 'Harbour Collective' })).toHaveAttribute('src', harbour.header.mark_url);
  await expect(card(page).getByLabel('Upload a theme package')).toBeHidden();
  await expect(card(page).getByRole('link', { name: 'Download package' })).toHaveAttribute('href', '/api/v1/admin/settings/theme/download.php');
  for (const name of ['Replace…', 'Remove theme']) await expect(card(page).getByRole('button', { name })).toBeVisible();
});

test('words from a package are only ever text, and a colour that isn’t #rrggbb draws no swatch', async ({ page }) => {
  const hostile = '<img src=x onerror="window.__owned=1">';
  await fixture(page, { theme: {
    ...harbour, name: hostile, version: hostile, about: hostile,
    swatches: [{ role: 'ground', value: 'red; background-image: url(x)' }, { role: 'constructor', value: '#000000' }, { role: 'text', value: '#D8DDE5' }],
    fonts: [{ number: 1, family: hostile, license_url: 'javascript:alert(1)' }], font_roles: { display: 1, body: null, machine: null },
    header: { alt: hostile, mark_url: 'https://elsewhere.example/mark.png' },
  } });
  await open(page);
  await expect(card(page).locator('#theme-name')).toHaveText(hostile);
  await expect(card(page).locator('#theme-about')).toHaveText(hostile);
  await expect(card(page).locator('#theme-swatches li')).toHaveText(['Text #d8dde5']);
  await expect(card(page).locator('#theme-fonts dd')).toHaveText(`${hostile} · `);
  await expect(card(page).locator('#theme-fonts a, #theme-adds img')).toHaveCount(0);
  await expect(card(page).locator('#theme-adds li').nth(1)).toHaveText('Adds a site header');
  expect(await card(page).locator('img[src="x"]').count()).toBe(0);
  expect(await page.evaluate(() => window.__owned)).toBeUndefined();
});

test('Upload and apply: the package goes up, the page reloads into the theme and says so', async ({ page }) => {
  const state = await fixture(page);
  await open(page);
  await card(page).getByLabel('Upload a theme package').setInputFiles(zip());
  await card(page).getByRole('button', { name: 'Upload and apply' }).click();
  await expect(card(page).locator('#theme-name')).toHaveText('Harbour');
  await expect(card(page).getByRole('status')).toHaveText('Theme applied.');
  expect(state.uploads).toEqual(['harbour.zip']);
  // One shot: another load doesn't repeat it.
  await page.reload();
  await expect(card(page).locator('#theme-name')).toHaveText('Harbour');
  await expect(card(page).locator('#theme-status')).toHaveText('');
});

test('a stored notice that isn’t one of the card’s own says nothing', async ({ page }) => {
  await page.addInitScript(() => sessionStorage.setItem('chitchat-theme-notice', 'constructor'));
  await fixture(page);
  await open(page);
  await expect(card(page).getByText('ChitChat’s built-in look (Lantern).')).toBeVisible();
  await expect(card(page).locator('#theme-status')).toHaveText('');
});

test('Upload and apply without a file asks for one and sends nothing', async ({ page }) => {
  const state = await fixture(page);
  await open(page);
  await card(page).getByRole('button', { name: 'Upload and apply' }).click();
  await expect(card(page).getByRole('alert')).toHaveText('Choose a theme package first.');
  await expect(card(page).getByLabel('Upload a theme package')).toBeFocused();
  expect(state.uploads).toEqual([]);
});

test('a refused package: every problem as text, right above the button, and the field points at them', async ({ page }) => {
  await fixture(page, { onUpload: () => refusal });
  await open(page);
  await card(page).getByLabel('Upload a theme package').setInputFiles(zip('harbour <b>draft</b>.zip'));
  await card(page).getByRole('button', { name: 'Upload and apply' }).click();
  const problems = card(page).locator('#theme-problems');
  await expect(problems).toHaveAttribute('role', 'alert');
  await expect(problems.locator('#theme-problems-lead')).toHaveText('harbour <b>draft</b>.zip wasn’t applied. Fix these 2 problems and upload it again:');
  await expect(problems.locator('li')).toHaveText(['colors.dark: text on ground = 2.10, needs 4.5', 'fonts[0].license: names a file that isn’t in the package']);
  await expect(problems.locator('li .theme-code').first()).toHaveText('colors.dark');
  expect(await problems.evaluate((box) => box.nextElementSibling?.id)).toBe('theme-upload-button');
  await expect(card(page).getByLabel('Upload a theme package')).toHaveAccessibleDescription(/wasn’t applied/);
  await expect(card(page).getByText('ChitChat’s built-in look (Lantern).')).toBeVisible();
});

test('a refusal past 50 problems counts the ones it didn’t list', async ({ page }) => {
  const listed = Array.from({ length: 50 }, (_, index) => ({ key: `fonts[${index}]`, message: 'is not WOFF2' }));
  await fixture(page, { onUpload: () => ({ status: 422, json: { error: { code: 'theme_package_refused', message: 'Refused.',
    problems: [...listed, { key: 'theme package', message: 'and 7 more problems' }] } } }) });
  await open(page);
  await card(page).getByLabel('Upload a theme package').setInputFiles(zip());
  await card(page).getByRole('button', { name: 'Upload and apply' }).click();
  await expect(card(page).locator('#theme-problems-lead')).toHaveText('harbour.zip wasn’t applied. Fix these 57 problems and upload it again:');
  await expect(card(page).locator('#theme-problems li').last()).toHaveText('theme package: and 7 more problems');
});

test('another failure says what the server said, without a list', async ({ page }) => {
  await fixture(page, { onUpload: () => ({ status: 413, json: { error: { code: 'file_too_large', message: 'The file is larger than 4 MB.' } } }) });
  await open(page);
  await card(page).getByLabel('Upload a theme package').setInputFiles(zip());
  await card(page).getByRole('button', { name: 'Upload and apply' }).click();
  await expect(card(page).locator('#theme-problems-lead')).toHaveText('The file is larger than 4 MB.');
  await expect(card(page).locator('#theme-problem-list')).toBeHidden();
  await expect(card(page).getByRole('button', { name: 'Upload and apply' })).toBeEnabled();
});

test('Replace… uploads straight away; a refusal shows above the actions and keeps the theme', async ({ page }) => {
  const state = await fixture(page, { theme: harbour, onUpload: () => refusal });
  await open(page);
  const chooser = page.waitForEvent('filechooser');
  await card(page).getByRole('button', { name: 'Replace…' }).click();
  await (await chooser).setFiles(zip('harbour-2.zip'));
  await expect(card(page).locator('#theme-problems-lead')).toHaveText('harbour-2.zip wasn’t applied. Fix these 2 problems and upload it again:');
  expect(await card(page).locator('#theme-problems').evaluate((box) => box.nextElementSibling?.id)).toBe('theme-actions');
  await expect(card(page).locator('#theme-name')).toHaveText('Harbour');
  expect(state.uploads).toEqual(['harbour-2.zip']);
});

test('Remove theme asks first; Cancel changes nothing, Remove goes back to Lantern', async ({ page }) => {
  const state = await fixture(page, { theme: harbour });
  await open(page);
  await card(page).getByRole('button', { name: 'Remove theme' }).click();
  const dialog = page.getByRole('dialog', { name: 'Remove the theme?' });
  await expect(dialog).toContainText('Everyone sees ChitChat’s built-in look again.');
  await dialog.getByRole('button', { name: 'Cancel' }).click();
  await expect(dialog).toBeHidden();
  expect(state.removes).toBe(0);

  await card(page).getByRole('button', { name: 'Remove theme' }).click();
  await page.getByRole('dialog', { name: 'Remove the theme?' }).getByRole('button', { name: 'Remove theme' }).click();
  await expect(card(page).getByText('ChitChat’s built-in look (Lantern).')).toBeVisible();
  await expect(card(page).getByRole('status')).toHaveText('Back to Lantern.');
  expect(state.removes).toBe(1);
});

for (const [reason, words] of [
  ['extensions', 'Uploading a theme isn’t available on this server. It needs the PHP extensions zip, intl and GD (with WebP). Ask whoever runs the server to add them; nothing else changes.'],
  ['upload_limit', 'Uploading a theme isn’t available on this server. Its PHP upload limits don’t leave room for a package. Ask whoever runs the server to set upload_max_filesize to at least 4M and post_max_size to at least 5M; nothing else changes.'],
]) {
  test(`uploading unavailable (${reason}): say why, offer no upload`, async ({ page }) => {
    await fixture(page, { policy: { enabled: false, reason, max_bytes: reason === 'upload_limit' ? 0 : enabled.max_bytes } });
    await open(page);
    await expect(card(page).getByRole('note')).toHaveText(words);
    await expect(card(page).getByLabel('Upload a theme package')).toBeHidden();
    await expect(card(page).getByText('ChitChat’s built-in look (Lantern).')).toBeVisible();
  });
}

test('uploading unavailable with a theme active: the theme stays removable, Replace… goes', async ({ page }) => {
  await fixture(page, { theme: harbour, policy: { enabled: false, reason: 'extensions', max_bytes: enabled.max_bytes } });
  await open(page);
  await expect(card(page).getByRole('note')).toContainText('It needs the PHP extensions zip, intl and GD (with WebP).');
  await expect(card(page).getByRole('button', { name: 'Replace…' })).toBeHidden();
  await expect(card(page).getByRole('button', { name: 'Remove theme' })).toBeVisible();
  await expect(card(page).getByRole('link', { name: 'Download package' })).toBeVisible();
});

test('a stored theme this server can’t read: Lantern, why, and Remove theme beside the upload', async ({ page }) => {
  const state = await fixture(page, { unreadable: true });
  await open(page);
  await expect(card(page).getByText('ChitChat’s built-in look (Lantern).')).toBeVisible();
  await expect(card(page).locator('#theme-unreadable')).toHaveText('The stored theme couldn’t be read on this server, so everyone sees Lantern. Remove it, or upload it again.');
  await expect(card(page).locator('#theme-unreadable')).toHaveAttribute('role', 'note');
  await expect(card(page).getByLabel('Upload a theme package')).toBeVisible();
  await expect(card(page).getByRole('button', { name: 'Remove theme' })).toBeVisible();
  await expect(card(page).getByRole('button', { name: 'Replace…' })).toBeHidden();
  await expect(card(page).getByRole('link', { name: 'Download package' })).toBeHidden();

  await card(page).getByRole('button', { name: 'Remove theme' }).click();
  const dialog = page.getByRole('dialog', { name: 'Remove the theme?' });
  await expect(dialog).toContainText('It’s deleted from this server. Everyone already sees Lantern, so nothing changes for them.');
  await expect(dialog).not.toContainText('built-in look again');
  await dialog.getByRole('button', { name: 'Remove theme' }).click();
  await expect(card(page).getByRole('status')).toHaveText('The stored theme is removed.');
  await expect(card(page).locator('#theme-unreadable')).toBeHidden();
  await expect(card(page).getByRole('button', { name: 'Remove theme' })).toBeHidden();
  expect(state.removes).toBe(1);
});

test('a stored theme this server can’t read, and no upload here: removal is still offered', async ({ page }) => {
  await fixture(page, { unreadable: true, policy: { enabled: false, reason: 'extensions', max_bytes: enabled.max_bytes } });
  await open(page);
  await expect(card(page).locator('#theme-unreadable')).toBeVisible();
  await expect(card(page).locator('#theme-unavailable')).toBeVisible();
  await expect(card(page).getByLabel('Upload a theme package')).toBeHidden();
  await expect(card(page).getByRole('button', { name: 'Remove theme' })).toBeVisible();
});

test('a failed removal of an unreadable theme shows above the actions', async ({ page }) => {
  await fixture(page, { unreadable: true });
  await page.route('**/api/v1/admin/settings/theme/remove.php', (route) => route.fulfill({ status: 503, json: { error: { code: 'unavailable', message: 'The server is busy. Try again.' } } }));
  await open(page);
  await card(page).getByRole('button', { name: 'Remove theme' }).click();
  await page.getByRole('dialog', { name: 'Remove the theme?' }).getByRole('button', { name: 'Remove theme' }).click();
  await expect(card(page).locator('#theme-problems-lead')).toHaveText('The server is busy. Try again.');
  await expect(card(page).locator('#theme-problems')).toBeVisible();
  expect(await card(page).locator('#theme-problems').evaluate((box) => box.nextElementSibling?.id)).toBe('theme-actions');
});

test('a failed load says so and offers to try again', async ({ page }) => {
  let failing = true;
  await fixture(page, { getReply: () => (failing ? { status: 503, json: { error: { code: 'unavailable', message: 'Busy.' } } } : null) });
  await open(page);
  await expect(card(page).getByText('The theme settings couldn’t be loaded.')).toBeVisible();
  await expect(card(page).getByLabel('Upload a theme package')).toBeHidden();
  failing = false;
  await card(page).getByRole('button', { name: 'Try again' }).click();
  await expect(card(page).getByText('ChitChat’s built-in look (Lantern).')).toBeVisible();
  await expect(card(page).getByText('The theme settings couldn’t be loaded.')).toBeHidden();
});

test('no card for someone the server doesn’t answer', async ({ page }) => {
  await fixture(page, { getReply: () => ({ status: 403, json: { error: { code: 'forbidden', message: 'Forbidden.' } } }) });
  await page.goto('/admin-settings.php');
  await expect(page.locator('#icon-settings')).toBeVisible();
  await expect(card(page)).toBeHidden();
});

// Visual baselines (pinned Chromium on Linux, as everywhere): the owner-approved mock-up's states.
for (const [device, width] of [['desktop', 1280], ['phone', 390]]) {
  for (const [name, options] of Object.entries({ none: {}, active: { theme: harbour }, refused: { onUpload: () => refusal, refuse: true }, unreadable: { unreadable: true } })) {
    test(`baseline: the card, ${name}, ${device}, in Lantern dark`, async ({ page, browserName }) => {
      test.skip(browserName !== 'chromium' || process.platform !== 'linux', 'Visual baselines are pinned Chromium on Linux (CI).');
      await page.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
      await fixture(page, options);
      await open(page, width);
      if (options.refuse) {
        await card(page).getByLabel('Upload a theme package').setInputFiles(zip());
        await card(page).getByRole('button', { name: 'Upload and apply' }).click();
        await expect(card(page).locator('#theme-problems li')).toHaveCount(2);
      } else {
        await expect(card(page).locator('#theme-none, #theme-active').locator('visible=true')).toHaveCount(1);
      }
      if (options.theme) await expect(card(page).locator('.theme-mark-thumb')).toHaveJSProperty('complete', true);
      if (device === 'phone') {
        // Tall enough for the whole card above the fixed tab bar: an element screenshot taller than
        // the viewport would show the bar over the card's last buttons.
        await page.setViewportSize({ width, height: 1400 });
        await card(page).evaluate((element) => element.scrollIntoView({ block: 'center' }));
      }
      await page.waitForLoadState('networkidle');
      await page.mouse.move(0, 0);
      await expect(card(page)).toHaveScreenshot(`admin-theme-${name}-${device}.png`, { animations: 'disabled', caret: 'hide', maxDiffPixelRatio: 0.003, threshold: 0.2 });
    });
  }
}

// axe over every state, both modes, with the pointer away and nothing moving.
const STATES = {
  lantern: {},
  active: { theme: harbour },
  refused: { onUpload: () => refusal, refuse: true },
  unavailable: { policy: { enabled: false, reason: 'extensions', max_bytes: enabled.max_bytes } },
  unreadable: { unreadable: true },
};
for (const mode of ['light', 'dark']) {
  for (const [name, options] of Object.entries(STATES)) {
    test(`${mode}, ${name}: the card passes axe and reflows at 320px`, async ({ page }) => {
      await page.addInitScript((choice) => localStorage.setItem('chitchat-theme', choice), mode);
      await fixture(page, options);
      await open(page, 320);
      if (options.refuse) {
        await card(page).getByLabel('Upload a theme package').setInputFiles(zip());
        await card(page).getByRole('button', { name: 'Upload and apply' }).click();
        await expect(card(page).locator('#theme-problems li')).toHaveCount(2);
      } else {
        await expect(card(page).locator('#theme-none, #theme-active').locator('visible=true')).toHaveCount(1);
      }
      await page.mouse.move(0, 0);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
      await page.evaluate(() => Promise.all(document.getAnimations().map((animation) => animation.finished.catch(() => {}))));
      const result = await new AxeBuilder({ page }).include('#theme-settings').withTags(WCAG).analyze();
      expect(result.violations).toEqual([]);
    });
  }
}
