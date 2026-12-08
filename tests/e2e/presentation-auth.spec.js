import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

// S3 (#169): onboarding and authentication in Lantern. The installation's
// lockup is the headline (#227: its own icon, its name as the h1); the art is
// drawn from Lantern shapes; the seasonal decoration (#242's
// sign_in_decoration) sits around the lockup on the sign-in screen only.
// 16px fields, pill buttons, show/hide on every password field, and the
// strips for lockdown and "signed out". A restyle: the behaviour is unchanged,
// and the parity checklist lives here and in the recovery, rules, TOTP and
// sessions specs. Presentation only: real pages against intercepted APIs.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const member = { id: 1, username: 'Jamie', roles: ['user'], session_version: 1 };

async function fixture(page, { session = {}, requests = [], overrides = {} } = {}) {
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname.replace('/api/v1/', '');
    if (request.method() === 'POST') requests.push({ path, body: request.postDataJSON?.() ?? null });
    if (path === 'events/stream.php') return route.fulfill({ contentType: 'text/event-stream', body: 'retry: 600000\n\n' });
    if (path in overrides) {
      const value = typeof overrides[path] === 'function' ? overrides[path](request) : overrides[path];
      if (Number.isInteger(value?.status)) return route.fulfill({ status: value.status, json: value.json });
      return route.fulfill({ json: value });
    }
    const responses = {
      'session.php': {
        user: null, csrf_token: 'fixture', registration_enabled: true, guest_access: true,
        sign_in_providers: [{ id: 'google', label: 'Google' }], ...session,
      },
      'registration-challenge.php': { challenge: null },
      'password-reset/challenge.php': { challenge: null },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
  return requests;
}

async function open(page, path = '/') {
  await page.goto(path);
  await expect(page.locator('#auth-shell')).toBeVisible();
}

async function settled(page) {
  await page.evaluate(() => document.fonts.ready);
  await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
}

async function noOverflow(page) {
  await settled(page);
  const [scroll, inner] = await page.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
  expect(scroll).toBeLessThanOrEqual(inner);
}

async function axe(page, label) {
  await page.mouse.move(0, 0);
  const result = await new AxeBuilder({ page }).withTags(WCAG).analyze();
  expect(result.violations.map(({ id, nodes }) => ({ id, targets: nodes.map(({ target }) => target) })), label).toEqual([]);
}

const card = (page) => page.locator('.auth-card');

const SEASONS = ['winter', 'spring', 'celebration'];
const LONG_NAME = 'The Riverside Neighbours and Friends of the Old Mill Community Hall';

/** Boxes of the season's drawings that overlap the lockup's name. */
async function overlapsWithName(page) {
  return page.evaluate(() => {
    const name = document.querySelector('.auth-intro .lockup-name').getBoundingClientRect();
    return [...document.querySelectorAll('[data-season] svg svg > *')].filter((item) => {
      const box = item.getBoundingClientRect();
      return box.right > name.left && box.left < name.right && box.bottom > name.top && box.top < name.bottom;
    }).length;
  });
}

test('the lockup is the headline: the installation’s icon and its name, then a greeting that follows the tab', async ({ page }) => {
  await fixture(page);
  await open(page);
  const heading = page.getByRole('heading', { level: 1 });
  await expect(heading).toHaveText('ChitChat');
  await expect(heading).toHaveClass(/lockup-name/);
  // The icon is decorative: the name beside it is the text. Unchanged, as the installation set it.
  await expect(page.locator('.auth-intro .lockup-mark img')).toHaveAttribute('alt', '');
  await expect(page.locator('.auth-intro .lockup-mark img')).toHaveAttribute('src', /app-icons\/icon-192\.png|installation-icon\.php/);
  // An installation called ChitChat doesn't repeat itself (LockupTest covers renamed ones).
  await expect(page.locator('.lockup-sub')).toHaveCount(0);
  await expect(page).toHaveTitle(/ChitChat/);
  // The old tagline and welcome block are gone.
  await expect(page.locator('.tagline, .welcome-title, .guest-intro-cta')).toHaveCount(0);

  await expect(card(page).getByRole('heading', { level: 2 })).toHaveText('Welcome back');
  await page.getByRole('tab', { name: 'Register' }).click();
  await expect(card(page).getByRole('heading', { level: 2 })).toHaveText('Make yourself at home');
  await page.getByRole('tab', { name: 'Sign in' }).click();
  await expect(card(page).getByRole('heading', { level: 2 })).toHaveText('Welcome back');
  // The art is decoration, out of the accessibility tree.
  await expect(page.locator('.auth-art')).toHaveAttribute('aria-hidden', 'true');
});

test('a long installation name wraps, never truncates, and fits at 320px and at 200% zoom', async ({ page }) => {
  await fixture(page, { session: { sign_in_decoration: 'celebration' } });
  for (const width of [1280, 640, 320]) {
    await page.setViewportSize({ width, height: 800 });
    await open(page);
    await page.locator('.auth-intro .lockup-name').evaluate((node, name) => { node.textContent = name; }, LONG_NAME);
    await noOverflow(page);
    const box = await page.locator('.auth-intro .lockup-name').boundingBox();
    expect(box.x, `${width}`).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width, `${width}`).toBeLessThanOrEqual(width);
    expect(await page.locator('.auth-intro .lockup-name').evaluate((node) => getComputedStyle(node).textOverflow)).not.toBe('ellipsis');
    expect(await overlapsWithName(page), `${width}: decoration over the name`).toBe(0);
  }
});

// #422: 200% text where only the text grows (text-only zoom, a reader's own font size): the
// root's size doubles but a media query's rem stays at 16px, so the page has to measure its
// steps in its own text. Nothing runs off the side, the wordmark stays on screen, both tabs
// stay inside their control, and on a desktop the intro steps above the card, not under it.
test('at 200% text the sign-in page reflows: the wordmark, both tabs and the card stay on screen', async ({ page }) => {
  await fixture(page);
  const measure = () => page.evaluate(() => {
    const width = window.innerWidth;
    const name = document.querySelector('.auth-intro .lockup-name').getBoundingClientRect();
    const tabs = document.querySelector('.auth-tabs').getBoundingClientRect();
    const card = document.querySelector('.auth-card').getBoundingClientRect();
    const tabsOut = [...document.querySelectorAll('.auth-tabs button')].some((b) => {
      const box = b.getBoundingClientRect();
      return box.left < tabs.left - 0.5 || box.right > tabs.right + 0.5;
    });
    return {
      scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth,
      name: name.left >= 0 && name.right <= width,
      tabs: !tabsOut,
      // The intro never sits under the card: it ends above it, or beside it.
      apart: name.bottom <= card.top || name.right <= card.left,
    };
  });
  const fits = { scroll: 0, name: true, tabs: true, apart: true };
  for (const width of [320, 390, 1024, 1280]) {
    await page.setViewportSize({ width, height: 800 });
    await open(page);
    await page.evaluate(() => { document.documentElement.style.fontSize = '32px'; });
    for (const tab of ['Register', 'Sign in']) {
      await page.getByRole('tab', { name: tab }).click();
      await settled(page);
      expect(await measure(), `${width} ${tab}`).toEqual(fits);
    }
  }
  // A long name wraps beside its mark; it doesn't push the page sideways either.
  await page.setViewportSize({ width: 390, height: 800 });
  await open(page);
  await page.evaluate((name) => {
    document.documentElement.style.fontSize = '32px';
    document.querySelector('.auth-intro .lockup-name').textContent = name;
  }, LONG_NAME);
  await settled(page);
  expect(await measure(), '390 long name').toEqual(fits);
  // At 100% the steps fall where they always have: two columns at 1024, the band below.
  for (const [width, columns] of [[1024, 2], [1023, 1]]) {
    await page.setViewportSize({ width, height: 800 });
    await open(page);
    const count = await page.locator('.auth-layout').evaluate((node) => getComputedStyle(node).gridTemplateColumns.split(' ').length);
    expect(count, `${width} at 100%`).toBe(columns);
  }
});

test('16px fields and pill buttons, so phones don’t zoom and every step has one clear primary', async ({ page }) => {
  await fixture(page);
  await page.setViewportSize({ width: 360, height: 800 });
  await open(page);
  for (const selector of ['#login-username', '#login-password']) {
    await expect(page.locator(selector)).toHaveCSS('font-size', '16px');
  }
  await page.getByRole('tab', { name: 'Register' }).click();
  for (const selector of ['#register-username', '#register-password', '#register-birth-date']) {
    await expect(page.locator(selector)).toHaveCSS('font-size', '16px');
  }
  await expect(page.locator('#register-form .primary-button')).toHaveCount(1);
  const radius = await page.locator('#register-form .primary-button').evaluate((node) => parseFloat(getComputedStyle(node).borderTopLeftRadius));
  const height = await page.locator('#register-form .primary-button').evaluate((node) => node.getBoundingClientRect().height);
  expect(radius).toBeGreaterThanOrEqual(height / 2 - 1);
  await page.getByRole('tab', { name: 'Sign in' }).click();
  await expect(page.locator('#login-form .primary-button')).toHaveCount(1);
});

test('show/hide on the sign-in, registration and restore password fields', async ({ page }) => {
  await fixture(page, { overrides: { 'login.php': { status: 401, json: { error: { code: 'invalid_credentials', message: 'Wrong username or password.' } } } } });
  await open(page);
  for (const [tab, field] of [['Sign in', '#login-password'], ['Register', '#register-password']]) {
    await page.getByRole('tab', { name: tab }).click();
    const input = page.locator(field);
    const toggle = page.locator(`${field} + .password-toggle`);
    await expect(toggle).toHaveAccessibleName('Show password');
    await expect(toggle).toHaveAttribute('aria-pressed', 'false');
    await input.fill('a long secret phrase');
    await toggle.click();
    await expect(input).toHaveAttribute('type', 'text');
    await expect(toggle).toHaveAttribute('aria-pressed', 'true');
    await expect(toggle).toHaveAccessibleName('Hide password');
    await expect(input).toHaveValue('a long secret phrase');
    await toggle.press('Enter');
    await expect(input).toHaveAttribute('type', 'password');
  }
  // A shown password goes back to hidden when the form is sent.
  await page.getByRole('tab', { name: 'Sign in' }).click();
  await page.locator('#login-username').fill('Jamie');
  await page.locator('#login-password + .password-toggle').click();
  await page.locator('#login-form .primary-button').click();
  await expect(page.locator('#login-password')).toHaveAttribute('type', 'password');

  await page.goto('/restore-account.php');
  const restore = page.locator('#restore-password');
  await restore.fill('another secret phrase');
  await page.locator('#restore-password + .password-toggle').click();
  await expect(restore).toHaveAttribute('type', 'text');
  await expect(page.locator('#restore-password + .password-toggle')).toHaveAccessibleName('Hide password');
});

test('the step-up dialog’s password has show/hide too', async ({ page }) => {
  await fixture(page, { overrides: {
    'account/mfa/status.php': { mfa: { enabled: false, available: false, credentials: [] } },
    'account/identities/list.php': { providers: [], identities: [], has_password: true },
  } });
  await open(page);
  await page.evaluate(async () => { (await import('/assets/js/step-up.js')).verifyCurrentPassword().catch(() => {}); });
  const dialog = page.getByRole('dialog', { name: 'Confirm this sensitive action' });
  await expect(dialog).toBeVisible();
  const input = dialog.locator('#step-up-password');
  await expect(input).toBeFocused();
  await expect(input).toHaveCSS('font-size', '16px');
  await dialog.getByRole('button', { name: 'Show password' }).click();
  await expect(input).toHaveAttribute('type', 'text');
  await expect(dialog.getByRole('button', { name: 'Hide password' })).toHaveAttribute('aria-pressed', 'true');
  await axe(page, 'step-up dialog');
});

for (const season of SEASONS) {
  test(`${season}: drawn around the lockup, static and hidden from assistive tech, on the sign-in screen only`, async ({ page }) => {
    await fixture(page, { session: { sign_in_decoration: season } });
    await open(page);
    const layer = page.locator('[data-season]');
    await expect(layer).toBeVisible();
    await expect(layer).toHaveAttribute('aria-hidden', 'true');
    await expect(layer).toHaveAttribute('data-season-kind', season);
    expect(await layer.locator('svg svg').count()).toBeGreaterThanOrEqual(5);
    // Static: nothing moves.
    expect(await page.evaluate(() => document.querySelector('[data-season]').getAnimations({ subtree: true }).length)).toBe(0);
    // The mark is untouched: the decoration is a separate layer behind the lockup.
    await expect(page.locator('.lockup-mark svg')).toHaveCount(0);
    expect(await overlapsWithName(page)).toBe(0);
    // Gone in forced colours.
    await page.emulateMedia({ forcedColors: 'active' });
    await expect(layer).toBeHidden();
    await page.emulateMedia({ forcedColors: 'none' });
    // Never on Restore.
    await page.goto('/restore-account.php');
    await expect(page.locator('[data-season]')).toHaveCount(0);
  });
}

test('no decoration when none is chosen or the value is unknown', async ({ page }) => {
  for (const value of [undefined, null, 'halloween']) {
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await fixture(page, { session: { sign_in_decoration: value } });
    await open(page);
    await expect(page.locator('[data-season]')).toBeHidden();
    await expect(page.locator('[data-season] *')).toHaveCount(0);
  }
});

test('lockdown and "signed out" each show as one strip on the card', async ({ page }) => {
  await page.addInitScript(() => {
    if (!sessionStorage.getItem('seeded')) {
      sessionStorage.setItem('seeded', '1');
      sessionStorage.setItem('chitchat-signed-out', 'You were signed out from another device. Sign in again.');
    }
  });
  await fixture(page, { session: { lockdown: { enabled: true, message: 'Back at 18:00.' } } });
  await open(page);
  await expect(page.locator('#auth-lockdown')).toHaveText('Maintenance. Back at 18:00.');
  await expect(page.locator('#auth-notice')).toHaveText('You were signed out from another device. Sign in again.');
  await expect(page.locator('#auth-notice')).toHaveAttribute('role', 'status');
  // Once: a reload has no line.
  await page.reload();
  await expect(page.locator('#auth-shell')).toBeVisible();
  await expect(page.locator('#auth-notice')).toBeHidden();
});

test('parity: guest start, the provider link, the honeypot out of reach, and restore', async ({ page }) => {
  const requests = await fixture(page, { overrides: { 'guest/start.php': { status: 500, json: { error: { code: 'server_error', message: 'No.' } } } } });
  await open(page);
  await expect(page.getByRole('link', { name: 'Continue with Google' })).toHaveAttribute('href', '/api/v1/oidc/start.php?provider=google');
  await expect(page.getByRole('button', { name: 'Look around as a guest' })).toHaveCount(1);
  await page.getByRole('button', { name: 'Look around as a guest' }).click();
  await expect.poll(() => requests.some((entry) => entry.path === 'guest/start.php')).toBe(true);
  await page.getByRole('tab', { name: 'Register' }).click();
  await expect(page.locator('#register-website')).toHaveAttribute('tabindex', '-1');
  await expect(page.locator('.registration-trap')).toHaveAttribute('aria-hidden', 'true');
  await expect(page.locator('.registration-trap')).not.toBeInViewport();
  await page.getByRole('tab', { name: 'Sign in' }).click();
  await page.getByRole('link', { name: 'Restore a closing account' }).click();
  await expect(page).toHaveURL(/restore-account\.php$/);
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('ChitChat');
  await expect(page.getByRole('heading', { level: 2 })).toHaveText('Restore your account');
  await expect(page.locator('.lockup.lockup-horizontal')).toBeVisible();
});

for (const scheme of ['light', 'dark']) {
  test(`${scheme}: the NETWORK XXIII button comes first, with the red 23, and passes axe in forced colours too`, async ({ page, browserName }) => {
    // The stored theme too: Firefox drops an emulated scheme at the first navigation (#446).
    await page.addInitScript((choice) => localStorage.setItem('chitchat-theme', choice), scheme);
    await page.emulateMedia({ colorScheme: scheme });
    // The server lists the providers in the owner's order (#441): the central login first.
    await fixture(page, { session: { sign_in_providers: [
      { id: 'networkxxiii', label: 'NETWORK XXIII' }, { id: 'google', label: 'Google' }, { id: 'twitch', label: 'Twitch' },
    ] } });
    await open(page);
    await expect(page.locator('html')).toHaveAttribute('data-theme', scheme);
    const links = page.locator('#auth-shell a[href^="/api/v1/oidc/start.php"]');
    await expect(links).toHaveText(['Continue with NETWORK XXIII', 'Continue with Google', 'Continue with Twitch']);
    const central = page.getByRole('link', { name: 'Continue with NETWORK XXIII' });
    await expect(central).toHaveAttribute('href', '/api/v1/oidc/start.php?provider=networkxxiii');
    // Decorative and in the brand's own red: the text names the provider.
    const mark = central.locator('svg.provider-icon');
    await expect(mark).toHaveAttribute('aria-hidden', 'true');
    await expect(mark.locator('path')).toHaveCount(1);
    await expect(mark.locator('path')).toHaveAttribute('fill', '#cd2127');
    await axe(page, `${scheme} providers`);
    // WebKit only flips the forced-colors media query and repaints nothing, so there is no
    // forced-colours page to check there; Safari has no forced-colours mode (#446).
    if (browserName !== 'webkit') {
      await page.emulateMedia({ colorScheme: scheme, forcedColors: 'active' });
      await axe(page, `${scheme} providers, forced colours`);
    }
    await page.setViewportSize({ width: 320, height: 740 });
    await noOverflow(page);
  });
}

test('MFA after a password: the authenticator code first, then passkey, then a recovery code; no toggle on the code', async ({ page }) => {
  await fixture(page, { overrides: { 'login.php': { mfa_required: true, methods: ['totp', 'passkey'] } } });
  await open(page);
  await page.locator('#login-username').fill('Jamie');
  await page.locator('#login-password').fill('a long secret phrase');
  await page.locator('#login-form .primary-button').click();
  const panel = page.locator('#mfa-login-panel');
  await expect(panel).toBeVisible();
  // The card's greeting steps aside for the panel's own heading.
  await expect(page.locator('#auth-greeting')).toBeHidden();
  const order = await panel.evaluate((root) => [...root.querySelectorAll('#mfa-login-totp-code, #mfa-login-passkey, #mfa-login-recovery-code')].map((node) => node.id));
  expect(order).toEqual(['mfa-login-totp-code', 'mfa-login-passkey', 'mfa-login-recovery-code']);
  const code = panel.locator('#mfa-login-totp-code');
  await expect(code).toHaveAttribute('inputmode', 'numeric');
  await expect(code).toHaveAttribute('autocomplete', 'one-time-code');
  await expect(code).toHaveCSS('font-size', '16px');
  await expect(panel.locator('.password-toggle')).toHaveCount(0);
  await axe(page, 'MFA panel');
});

// Lantern Next L5 (#389): the second sign-in step has one main button, and the guest offer
// waits. With an authenticator code on offer the code is the filled action and the passkey
// an outline button; without one the passkey stays the filled action.
test('the second sign-in step has one main button and no guest offer', async ({ page }) => {
  const filled = (locator) => locator.evaluate((node) => {
    const probe = document.createElement('canvas').getContext('2d');
    probe.fillStyle = 'rgba(0,0,0,0)';
    probe.fillStyle = getComputedStyle(node).backgroundColor;
    probe.fillRect(0, 0, 1, 1);
    return probe.getImageData(0, 0, 1, 1).data[3] === 255;
  });
  const signIn = async (methods) => {
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await fixture(page, { overrides: { 'login.php': { mfa_required: true, methods } } });
    await open(page);
    await page.locator('#login-username').fill('Jamie');
    await page.locator('#login-password').fill('a long secret phrase');
    await page.locator('#login-form .primary-button').click();
    await expect(page.locator('#mfa-login-panel')).toBeVisible();
    await page.mouse.move(0, 0);
    await page.waitForFunction(() => document.getAnimations().every((animation) => animation.playState !== 'running'));
  };

  await signIn(['totp', 'passkey', 'recovery_code']);
  const panel = page.locator('#mfa-login-panel');
  expect(await filled(panel.getByRole('button', { name: 'Use code' }))).toBe(true);
  expect(await filled(panel.getByRole('button', { name: 'Use passkey' }))).toBe(false);
  // The outline keeps a real border, so the passkey button is still a button to the eye and in forced colours.
  expect(await panel.getByRole('button', { name: 'Use passkey' }).evaluate((node) => parseFloat(getComputedStyle(node).borderTopWidth))).toBeGreaterThanOrEqual(1);
  await expect(page.locator('[data-guest-entry]')).toBeHidden();
  await expect(page.getByRole('heading', { name: 'Complete sign-in' })).toBeVisible();
  await axe(page, 'second step with an authenticator code');

  await signIn(['passkey', 'recovery_code']);
  expect(await filled(panel.getByRole('button', { name: 'Use passkey' }))).toBe(true);
  await expect(page.locator('[data-guest-entry]')).toBeHidden();
});

// The mark family (#227; review of #395): the one-colour mark that signs "Powered by
// ChitChat" is a mask over a filled box. Forced colours repaint fills as the page's
// background, which would erase it, so there it takes the system's link colour itself.
test('forced colours: the one-colour mark beside the attribution is still drawn', async ({ page, browserName }) => {
  test.skip(browserName !== 'chromium', 'Forced colours are emulated in Chromium.');
  await fixture(page);
  await open(page);
  const link = page.locator('#auth-shell .powered-by .footer-attribution > a').first();
  await expect(link).toBeVisible();
  const mark = () => link.evaluate((node) => {
    const paint = (value) => { const probe = document.createElement('canvas').getContext('2d'); probe.fillStyle = 'rgba(0,0,0,0)'; probe.fillStyle = value; probe.fillRect(0, 0, 1, 1); return [...probe.getImageData(0, 0, 1, 1).data].join(','); };
    const before = getComputedStyle(node, '::before');
    let ground = 'rgba(0, 0, 0, 0)';
    for (let parent = node; parent && paint(ground).endsWith(',0'); parent = parent.parentElement) ground = getComputedStyle(parent).backgroundColor;
    return { fill: paint(before.backgroundColor), text: paint(getComputedStyle(node).color), ground: paint(ground), mask: before.maskImage || before.webkitMaskImage, width: parseFloat(before.width), height: parseFloat(before.height), adjust: before.forcedColorAdjust };
  });
  const plain = await mark();
  expect(plain.mask).toContain('lantern-mark-mono.svg');
  expect(plain.fill).toBe(plain.text);
  expect(plain.width).toBeGreaterThan(8);

  await page.emulateMedia({ forcedColors: 'active' });
  const forced = await mark();
  expect(forced.adjust).toBe('none');
  expect(forced.mask).toContain('lantern-mark-mono.svg');
  // Opaque, the link's own (system) colour, and not the colour of what it sits on.
  expect(forced.fill.endsWith(',255')).toBe(true);
  expect(forced.fill).toBe(forced.text);
  expect(forced.fill).not.toBe(forced.ground);
  expect(forced.width).toBeGreaterThan(8);
  expect(forced.height).toBeGreaterThan(8);
});

// The order by keyboard on the sign-in form is deliberate: the password, its show/hide
// button, "Forgot password?", then Sign in (review criteria on #381).
test('by keyboard: password, show password, Forgot password?, Sign in', async ({ page }) => {
  await fixture(page);
  await open(page);
  await page.locator('#login-password').focus();
  const stops = [];
  for (let step = 0; step < 3; step += 1) {
    await page.keyboard.press('Tab');
    stops.push(await page.evaluate(() => document.activeElement?.id || document.activeElement?.textContent?.trim()));
  }
  expect(stops[1]).toBe('forgot-password-link');
  expect(stops[2]).toBe('Sign in');
  expect(stops[0]).not.toBe('forgot-password-link');
});

// The sign-in drawing settles into place once (a signature moment). It is decoration: hidden
// from assistive technology, and with reduced motion nothing animates at all.
test('the sign-in drawing settles once, and not at all with reduced motion', async ({ page, browser }) => {
  await fixture(page);
  await page.setViewportSize({ width: 1280, height: 860 });
  await open(page);
  await expect(page.locator('.auth-art')).toHaveAttribute('aria-hidden', 'true');
  const steps = await page.locator('.auth-art .art-step').evaluateAll((nodes) => nodes.map((node) => { const style = getComputedStyle(node); return { name: style.animationName, seconds: parseFloat(style.animationDuration), count: style.animationIterationCount }; }));
  expect(steps).toHaveLength(3);
  for (const step of steps) {
    expect(step.name).toBe('art-settle');
    expect(step.count).toBe('1');
    expect(step.seconds).toBeLessThanOrEqual(0.3);
  }
  await page.waitForFunction(() => document.getAnimations().every((animation) => animation.playState !== 'running'));
  expect(await page.locator('.auth-art .art-step').evaluateAll((nodes) => nodes.map((node) => getComputedStyle(node).opacity))).toEqual(['1', '1', '1']);

  const context = await browser.newContext({ reducedMotion: 'reduce', viewport: { width: 1280, height: 860 } });
  const calm = await context.newPage();
  await fixture(calm);
  await open(calm);
  expect(await calm.evaluate(() => document.getAnimations().length)).toBe(0);
  expect(await calm.locator('.auth-art .art-step').evaluateAll((nodes) => nodes.map((node) => getComputedStyle(node).animationName))).toEqual(['none', 'none', 'none']);
  await context.close();
});

// Every state in light, dark and one variant (Lounge), at 1280 and 360px.
for (const [theme, scheme, season] of [['light', 'lantern', null], ['dark', 'lantern', 'winter'], ['light', 'lounge', 'spring'], ['dark', 'lounge', 'celebration']]) {
  test(`${theme} ${scheme}: sign-in, register and restore pass axe at 1280 and 360px${season ? ` with ${season}` : ''}`, async ({ page }, testInfo) => {
    await page.addInitScript(([choice, colours]) => {
      localStorage.setItem('chitchat-theme', choice);
      localStorage.setItem('chitchat-scheme', colours);
    }, [theme, scheme]);
    await fixture(page, { session: { sign_in_decoration: season, lockdown: { enabled: true, message: 'Back soon.' } } });
    for (const width of [1280, 360]) {
      await page.setViewportSize({ width, height: 900 });
      await open(page);
      await settled(page);
      await axe(page, `${width} sign in`);
      await noOverflow(page);
      await page.screenshot({ path: testInfo.outputPath(`auth-${theme}-${scheme}-${width}.png`), fullPage: true });
      await page.getByRole('tab', { name: 'Register' }).click();
      await page.locator('#register-password + .password-toggle').focus();
      await axe(page, `${width} register`);
      await page.goto('/restore-account.php');
      await expect(page.locator('#restore-account-form')).toBeVisible();
      await axe(page, `${width} restore`);
      await noOverflow(page);
    }
  });
}

// ---- Review of #246 ----

const REVOKED = 'You were signed out from another device. Sign in again.';
const GENERIC = 'Your session has ended. Please sign in again.';
const rooms = [{ id: 1, name: 'The living room', key: 'room-0', visibility: 'public', member_role: 'member', minimum_age: 0, inactivity_timeout_seconds: 0, info_line: '', unread_count: 0 }];

async function signedInWithStream(page, onMessages) {
  await page.addInitScript(() => {
    class FakeEventSource extends EventTarget {
      constructor(url) {
        super();
        this.url = url;
        this.readyState = 1;
        (window.__sources ??= []).push(this);
        window.setTimeout(() => this.dispatchEvent(new Event('open')), 0);
      }

      close() { this.readyState = 2; }
    }
    window.EventSource = FakeEventSource;
    window.__emitRaw = (type, data) => {
      for (const source of window.__sources ?? []) source.dispatchEvent(new MessageEvent(type, { data: JSON.stringify(data) }));
    };
  });
  let signedIn = true;
  await fixture(page, { overrides: {
    'session.php': () => ({ user: signedIn ? member : null, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [] }),
    'rooms/list.php': { rooms },
    'logout.php': () => { signedIn = false; return {}; },
  } });
  await page.route('**/api/v1/rooms/messages.php?**', onMessages);
  return { signOut: () => { signedIn = false; } };
}

const generic401 = { status: 401, json: { error: { code: 'authentication_required', message: 'Sign in.' } } };

test('#205: a plain 401 arriving after "signed out from another device" never replaces that line', async ({ page }) => {
  let release;
  const held = new Promise((resolve) => { release = resolve; });
  const session = await signedInWithStream(page, async (route) => { await held; await route.fulfill(generic401); });
  await page.goto('/');
  await expect(page.locator('#chat-shell')).toBeVisible();
  session.signOut();
  await page.evaluate(() => window.__emitRaw('forced_logout', { reason: 'session_revoked' }));
  await expect(page.locator('#auth-notice')).toHaveText(REVOKED);
  // The request that was in flight comes back as a plain 401 afterwards.
  release();
  await page.waitForTimeout(300);
  await expect(page.locator('#auth-notice')).toHaveText(REVOKED);
  // Spoken, not only shown: the strip was filled with the shell.
  await expect(page.locator('#announcer')).toHaveText(REVOKED);
});

test('#205: "signed out from another device" replaces an earlier generic line', async ({ page }) => {
  const session = await signedInWithStream(page, (route) => route.fulfill(generic401));
  await page.goto('/');
  await expect(page.locator('#auth-notice')).toHaveText(GENERIC);
  session.signOut();
  await page.evaluate(() => window.__emitRaw('forced_logout', { reason: 'session_revoked' }));
  await expect(page.locator('#auth-notice')).toHaveText(REVOKED);
  await expect(page.locator('#announcer')).toHaveText(REVOKED);
});

test('the card is not named by a heading that is hidden in reset or MFA', async ({ page }) => {
  await fixture(page);
  await open(page, '/?reset=1');
  await expect(page.getByRole('region', { name: 'Set a new password' })).toBeVisible();
  await expect(page.locator('.auth-card')).not.toHaveAttribute('aria-labelledby', /.*/);
});

test('step-up completion shows the lockup, and its heading follows the outcome', async ({ page }) => {
  // The page closes itself when done; keep it open to look at it.
  await page.addInitScript(() => { window.close = () => {}; });
  await page.goto('/step-up-complete.php?confirmed=1');
  await expect(page.getByRole('heading', { level: 1 })).toHaveText('ChitChat');
  await expect(page.locator('.lockup.lockup-horizontal')).toBeVisible();
  await expect(page.getByRole('heading', { level: 2 })).toHaveText('Confirmed');
  await page.goto('/step-up-complete.php?sign_in_error=The%20provider%20refused.');
  await expect(page.getByRole('heading', { level: 2 })).toHaveText('Not confirmed');
  await expect(page.locator('#step-up-complete-error')).toHaveText('The provider refused.');
  await axe(page, 'step-up completion, failed');
});
