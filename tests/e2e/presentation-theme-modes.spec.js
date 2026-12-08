import { expect, test } from '@playwright/test';

// #462 PR 4: a light- or dark-only installation theme says so on <html> as data-theme-modes,
// and theme.js applies that mode before paint while the theme is the member's look. The member's
// stored choice isn't touched, so it returns when the theme is removed. A member who chose a
// built-in scheme keeps their own mode. The server can't hold a theme in these mocked specs, so
// they add the attribute to the page they test.
const viewer = { id: 1, username: 'Jamie', roles: ['user'], session_version: 1 };

async function api(page) {
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    if (path === 'events/stream.php') return route.fulfill({ contentType: 'text/event-stream', body: 'retry: 600000\n\n' });
    const responses = {
      'session.php': { user: viewer, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [] },
      'rooms/list.php': { rooms: [] },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
      'direct-messages/conversations.php': { conversations: [] },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
}

async function onlyMode(page, mode) {
  await page.route('**/*', async (route) => {
    if (route.request().resourceType() !== 'document') return route.fallback();
    const response = await route.fetch();
    const body = (await response.text()).replace('<html lang="en">', `<html lang="en" data-theme-modes="${mode}">`);
    await route.fulfill({ response, body });
  });
}

const stored = (page) => page.evaluate(() => window.localStorage.getItem('chitchat-theme'));
const mode = (page) => page.locator('html').getAttribute('data-theme');

test('a dark-only theme is dark whatever the member chose, and keeps their choice', async ({ page }) => {
  await page.addInitScript(() => window.localStorage.setItem('chitchat-theme', 'light'));
  await api(page);
  await onlyMode(page, 'dark');
  await page.emulateMedia({ colorScheme: 'light' });
  await page.goto('/account.php');

  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
  expect(await stored(page)).toBe('light');
  expect(await page.evaluate(() => window.chitchatTheme.forcedMode())).toBe('dark');
  // Choosing a mode stores it but the theme's mode stays.
  await page.evaluate(() => window.chitchatTheme.set('light'));
  expect(await mode(page)).toBe('dark');
  expect(await stored(page)).toBe('light');
  await page.evaluate(() => window.chitchatTheme.set('system'));
  expect(await mode(page)).toBe('dark');
});

test('under a dark-only theme, High contrast light stays light', async ({ page }) => {
  await page.addInitScript(() => {
    window.localStorage.setItem('chitchat-theme', 'light');
    window.localStorage.setItem('chitchat-scheme', 'contrast');
  });
  await api(page);
  await onlyMode(page, 'dark');
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.goto('/account.php');

  await expect(page.locator('html')).toHaveAttribute('data-scheme', 'contrast');
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  expect(await page.evaluate(() => window.chitchatTheme.forcedMode())).toBeNull();
  // Back to the default look, which is now the theme: its mode applies again, and leaving it restores theirs.
  await page.evaluate(() => window.chitchatTheme.setScheme('lantern'));
  expect(await mode(page)).toBe('dark');
  await page.evaluate(() => window.chitchatTheme.setScheme('contrast'));
  expect(await mode(page)).toBe('light');
});

test('a light-only theme is light even when the system is dark', async ({ page }) => {
  await api(page);
  await onlyMode(page, 'light');
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.goto('/account.php');

  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  expect(await stored(page)).toBeNull();
});

// What account.php prints for a dark-only theme named Harbour (#462 PR 5).
async function darkOnlyAppearance(page) {
  await page.route('**/*', async (route) => {
    if (route.request().resourceType() !== 'document') return route.fallback();
    const response = await route.fetch();
    const body = (await response.text())
      .replace('<html lang="en">', '<html lang="en" data-theme-modes="dark">')
      .replace('title="Lantern"><input type="radio" name="account-scheme" value="lantern"', 'title="Harbour"><input type="radio" name="account-scheme" value="lantern"')
      .replace('<span class="scheme-name">Lantern</span>', '<span class="scheme-name">Harbour</span>')
      .replace('</head>', '<link rel="stylesheet" href="/theme-mock/harbour-swatch.css">\n</head>')
      .replace(/(<label class="theme-select" data-theme-select-field>[\s\S]*?<\/label>)/,
        '<div class="theme-mode-row">$1\n<p class="theme-only-mode theme-mode-away" data-theme-only-mode>Harbour is dark only.</p>\n</div>')
      .replace('<p>Every scheme has a light and a dark variant.', '<p>Every built-in scheme has a light and a dark variant.');
    await route.fulfill({ response, body });
  });
  // The rule ThemeStylesheet::render() writes for Harbour (ThemeStylesheetTest checks the same line).
  await page.route('**/theme-mock/harbour-swatch.css', (route) => route.fulfill({ contentType: 'text/css',
    body: '.scheme-swatch[data-swatch="lantern"] { background: linear-gradient(135deg, #8fb3d9 50%, #0b0d10 50%); }\n' }));
}

test('Appearance: a dark-only theme replaces the mode choice only while it is chosen', async ({ page }) => {
  await api(page);
  await darkOnlyAppearance(page);
  await page.goto('/account.php#appearance');
  const shell = page.locator('#account-shell');
  const group = shell.getByRole('radiogroup', { name: 'Colour scheme' });
  const select = shell.locator('[data-theme-select-field]');
  const note = shell.getByText('Harbour is dark only.');
  const pickerTop = () => group.evaluate((picker) => Math.round(picker.getBoundingClientRect().top));

  await expect(group.getByRole('radio', { name: 'Harbour', exact: true })).toBeChecked();
  await expect(note).toBeVisible();
  await expect(select).toBeHidden();
  const top = await pickerTop();
  // A built-in scheme keeps its own light and dark; the picker stays where it was.
  await group.getByRole('radio', { name: 'High contrast', exact: true }).check();
  await expect(select).toBeVisible();
  await expect(note).toBeHidden();
  expect(Math.abs((await pickerTop()) - top)).toBeLessThanOrEqual(1);
  await group.getByRole('radio', { name: 'Harbour', exact: true }).check();
  await expect(note).toBeVisible();
  await expect(select).toBeHidden();
  await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
});

test('baseline: Appearance with a dark-only theme in Lantern\'s place', async ({ page, browserName }) => {
  test.skip(browserName !== 'chromium' || process.platform !== 'linux', 'Visual baselines are pinned Chromium on Linux (CI).');
  await page.emulateMedia({ colorScheme: 'dark', reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 1280, height: 900 });
  await api(page);
  await darkOnlyAppearance(page);
  await page.goto('/account.php#appearance');
  const shell = page.locator('#account-shell');
  const group = shell.getByRole('radiogroup', { name: 'Colour scheme' });
  await expect(group.getByRole('radio', { name: 'Harbour', exact: true })).toBeChecked();
  await expect(shell.getByText('Harbour is dark only.')).toBeVisible();
  await page.waitForLoadState('networkidle');
  await page.mouse.move(0, 0);
  const appearanceCard = shell.locator('.account-card:has([data-scheme-radio])');
  await expect(appearanceCard).toHaveCount(1);
  await expect(appearanceCard).toHaveScreenshot('appearance-theme-dark-only.png', { animations: 'disabled', caret: 'hide', maxDiffPixelRatio: 0.003, threshold: 0.2 });
});

test('without a theme the member choice applies as before', async ({ page }) => {
  await page.addInitScript(() => window.localStorage.setItem('chitchat-theme', 'light'));
  await api(page);
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.goto('/account.php');

  await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
  expect(await page.evaluate(() => window.chitchatTheme.forcedMode())).toBeNull();
});
