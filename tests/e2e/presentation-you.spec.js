import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { STEWARDING } from './support/stewarding.js';

// S5a (#171; spec 6731478671, addendum 6826886672): You as sections. The list
// pane has the person and six sections (Stewarding first for staff, Sign out
// last); the main pane shows the chosen one. Each section has an address,
// old anchors and deep links land in the right section, and on phones the
// list comes first and a section pushes over it. The parity table: every
// card sits in its section. Presentation only: the real page against
// intercepted APIs.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
// Push is configured so Alerts shows its settings; a registered service worker
// would answer requests past page.route (WebKit), so none is allowed here.
test.use({ serviceWorkers: 'block' });
const member = {
  id: 1, username: 'Jamie', roles: ['user'], session_version: 1, guest: false,
  rules: { accepted_version: 1, accepted_at: '2026-10-01T10:00:00Z', acceptance_required: false },
  recovery_key: { exists: true, created_at: '2026-11-01T10:00:00Z' }, username_change: null,
};
const guest = { id: 90, username: 'Guest 4821', roles: ['guest'], guest: true, session_version: 1 };
const admin = { ...member, roles: ['admin'] };
const mfaOff = {
  enabled: false, available: true, credentials: [], recovery_codes_remaining: 0, usable_methods: [],
  totp: { enabled: false, available: true, created_at: null, last_used_at: null },
};

const mfaOn = {
  ...mfaOff, enabled: true, recovery_codes_remaining: 8, usable_methods: ['webauthn', 'totp', 'recovery_code'],
  totp: { enabled: true, available: true, created_at: '2026-10-02T10:00:00Z', last_used_at: null },
  credentials: [{ id: 'cred-1', label: 'Laptop key', algorithm: 'ES256', created_at: '2026-10-01T10:00:00Z', last_used_at: null, backed_up: false }],
};

async function fixture(page, { user = member, mfa = mfaOff, stewarding = user.guest ? null : STEWARDING.none } = {}) {
  const posts = [];
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname.replace('/api/v1/', '');
    if (route.request().method() === 'POST') posts.push(path);
    if (path === 'avatars/show.php') return route.fulfill({ status: 404, body: '' });
    const responses = {
      'session.php': {
        user, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], guest_access: true, stewarding,
        capabilities: { totp: true, signed_in_sessions: true },
        web_push: { enabled: true, vapid_public_key: 'BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8U' },
      },
      'users/profile.php': { profile: { id: user.id, username: user.username, member_since: '2025-03-14T09:00:00Z', has_avatar: false }, avatars_available: true },
      'account/mfa/status.php': { mfa },
      'account/mfa/remove.php': { mfa: { ...mfa, credentials: [] } },
      'account/mfa/recovery-regenerate.php': { mfa, recovery_codes: ['aaaa-bbbb', 'cccc-dddd'] },
      'account/mfa/disable.php': {},
      'account/mfa/rename.php': { mfa: { ...mfa, credentials: (mfa?.credentials ?? []).map((credential) => ({ ...credential, label: 'Work laptop' })) } },
      'account/identities/list.php': { providers: [], identities: [], has_password: true },
      'account/sessions/list.php': { sessions: [], maximum_sessions: 50 },
      'push/preferences.php': { preferences: { mentioned_push_enabled: true, pinged_push_enabled: true, direct_message_push_enabled: false, quiet_hours: null }, devices: [] },
      'policies.php': { policies: { rules: { source: 'none', version: 0 }, privacy: { source: 'none' } } },
      'rooms/list.php': { rooms: [] },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
      'direct-messages/conversations.php': { conversations: [] },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
  return posts;
}

const list = (page) => page.getByRole('region', { name: 'You', exact: true });
const nav = (page) => page.getByRole('navigation', { name: 'Settings' });
const sectionLink = (page, name) => nav(page).getByRole('link', { name, exact: true });
const title = (page) => page.locator('#you-section-title');
const bar = (page) => page.getByRole('navigation', { name: 'Main' });

// #294: a modified click is the browser's, so the page must not cancel it.
// Opening a real tab to show that is racy (the context's new-page event can be
// lost, #296), so a last listener records whether anything cancelled the click
// and then cancels it itself: no tab opens. It is on window in the bubble
// phase, added after the page's scripts, so it runs after every app listener
// (those listen on elements or on document, never on window for clicks).
async function modifiedClick(page, target) {
  await page.evaluate(() => {
    window.__modifiedClicks = [];
    window.addEventListener('click', (event) => {
      window.__modifiedClicks.push({ prevented: event.defaultPrevented, href: event.target.closest('a')?.getAttribute('href') ?? null });
      event.preventDefault();
    }, { once: true });
  });
  await target.click({ modifiers: ['ControlOrMeta'] });
  return page.evaluate(() => window.__modifiedClicks);
}

async function open(page, width = 1280, path = '/account.php') {
  await page.setViewportSize({ width, height: 900 });
  await page.goto(path);
  await expect(page.locator('#account-loading')).toBeHidden();
}

async function axe(page, label) {
  await page.mouse.move(0, 0);
  await page.waitForTimeout(250);
  const result = await new AxeBuilder({ page }).withTags(WCAG).analyze();
  expect(result.violations, `${label}: ${result.violations.map((violation) => `${violation.id} ${violation.nodes.map((node) => node.target).join(' ')}`).join('; ')}`).toEqual([]);
}

// ---- Desktop ----

test('the list pane: the person, six sections, Sign out last; Profile opens by default', async ({ page }) => {
  await fixture(page);
  await open(page);
  await expect(list(page).getByRole('heading', { level: 1, name: 'You' })).toBeVisible();
  await expect(page.locator('#account-identity')).toHaveText('Signed in as Jamie');
  await expect(page.locator('#you-member-since')).toHaveText(/^Member since .*2025/);
  await expect(nav(page).getByRole('link')).toHaveText(['Profile', 'Alerts', 'Appearance', 'Sign-in and security', 'Privacy and data', 'Account']);
  await expect(sectionLink(page, 'Profile')).toHaveAttribute('aria-current', 'page');
  await expect(title(page)).toHaveText('Profile');
  // Sign out comes after the sections.
  const order = await list(page).evaluate((pane) => {
    const signOut = pane.querySelector('#logout-button');
    const lastLink = [...pane.querySelectorAll('.you-section-link')].at(-1);
    return Boolean(lastLink.compareDocumentPosition(signOut) & Node.DOCUMENT_POSITION_FOLLOWING);
  });
  expect(order).toBe(true);
  await expect(list(page).getByRole('button', { name: 'Sign out', exact: true })).toBeVisible();
  // The address stays clean until a section is chosen.
  expect(new URL(page.url()).hash).toBe('');
});

const PARITY = [
  ['Profile', ['Name', 'Profile picture']],
  ['Alerts', ['What should alert you?', 'Quiet hours', 'This browser', 'Devices with alerts on', 'Sounds on this device']],
  ['Appearance', ['Theme and colours', 'How dates and times look', 'Typing indicator', 'Accessibility']],
  ['Sign-in and security', ['Password and recovery', 'Recovery key', 'Passkeys and recovery codes', 'Where you’re signed in']],
  ['Privacy and data', ['Download your personal data']],
  ['Account', ['Close your account']],
];

test('parity: every card sits in its section, and only the chosen section shows', async ({ page }) => {
  await fixture(page);
  await open(page);
  for (const [section, headings] of PARITY) {
    await sectionLink(page, section).click();
    await expect(title(page), section).toHaveText(section);
    await expect(title(page)).toBeFocused();
    await expect(sectionLink(page, section)).toHaveAttribute('aria-current', 'page');
    await expect(nav(page).locator('[aria-current]')).toHaveCount(1);
    for (const heading of headings) {
      await expect(page.locator('#account-shell').getByRole('heading', { name: heading, exact: true }), `${section}: ${heading}`).toBeVisible();
    }
    // The other sections' cards are out of view.
    for (const [other, otherHeadings] of PARITY) {
      if (other === section) continue;
      await expect(page.locator('#account-shell').getByRole('heading', { name: otherHeadings[0], exact: true }), `${section} hides ${other}`).toBeHidden();
    }
  }
  // The address names the chosen section, without history entries of its own.
  await expect(page).toHaveURL(/#account$/);
});

test('Profile shows the username and when you joined; a required change says so', async ({ page }) => {
  await fixture(page, { user: { ...member, username_change: { required: true, required_at: '2026-11-10T10:00:00Z', reason: 'Offensive', sign_in_with_previous_username: true } } });
  await open(page);
  await expect(page.locator('#you-username')).toHaveText('Jamie');
  await expect(page.locator('#you-member-since-full')).toHaveText(/2025/);
  await expect(page.getByRole('link', { name: 'Choose a new username' })).toHaveAttribute('href', '/choose-username.php');
});

test('the typing indicator is a switch', async ({ page }) => {
  await fixture(page);
  await open(page, 1280, '/account.php#appearance');
  await expect(page.getByRole('switch', { name: /Show when I’m typing/ })).toBeVisible();
});

for (const [address, section] of [
  ['#alerts', 'Alerts'],
  ['#security', 'Sign-in and security'],
  ['#appearance-heading', 'Appearance'],
  ['#account-closure-heading', 'Account'],
  ['?picture=ready', 'Profile'],
  ['?recovery=create', 'Sign-in and security'],
  ['?connected=google', 'Sign-in and security'],
  // A malformed escape names no section (it must not throw and leave the pane blank).
  ['#%E0', 'Profile'],
]) {
  test(`the address ${address} opens ${section}`, async ({ page }) => {
    await fixture(page);
    await open(page, 1280, `/account.php${address}`);
    await expect(title(page)).toHaveText(section);
    await expect(sectionLink(page, section)).toHaveAttribute('aria-current', 'page');
  });
}

test('a section chosen while the page is still loading opens once it has loaded', async ({ page }) => {
  await fixture(page);
  // Hold the session back, as a slow server would; the links are already there.
  let release;
  const held = new Promise((resolve) => { release = resolve; });
  await page.route('**/api/v1/session.php', async (route) => { await held; await route.fallback(); });
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/account.php');
  await page.locator('.you-section-link[data-section="appearance"]').dispatchEvent('click');
  await expect(page).toHaveURL(/#appearance$/);
  release();
  await expect(title(page)).toHaveText('Appearance');
  await expect(page.getByRole('heading', { name: 'Theme and colours' })).toBeVisible();
});

// The page's one session answer decides what shows: the list and the sections succeed
// or fail together, and a failure is said, with Try again (a stuck hidden section
// flaked theme:31 and preferences:25 on Firefox).
const busy = { status: 503, json: { error: { code: 'unavailable', message: 'The server is busy.' } } };

test('if the page can’t load its session, it says so with Try again, and Try again loads it', async ({ page }) => {
  await fixture(page);
  let fail = true;
  await page.route('**/api/v1/session.php', (route) => (fail ? route.fulfill(busy) : route.fallback()));
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/account.php#appearance');
  const loading = page.locator('#account-loading');
  await expect(loading).toContainText('Check your connection and try again.');
  await expect(loading.getByRole('button', { name: 'Try again' })).toBeFocused();
  await expect(page.locator('#account-shell')).toBeHidden();
  await axe(page, 'load failure');
  fail = false;
  await loading.getByRole('button', { name: 'Try again' }).click();
  await expect(title(page)).toHaveText('Appearance');
  await expect(page.getByRole('heading', { name: 'Theme and colours' })).toBeVisible();
});

test('signed out meanwhile: a 401 goes to the sign-in screen, not to Try again', async ({ page }) => {
  await fixture(page);
  await page.route('**/api/v1/session.php', (route) => (new URL(page.url()).pathname === '/account.php'
    ? route.fulfill({ status: 401, json: { error: { code: 'session_revoked', message: 'You were signed out on another device.' } } })
    : route.fallback()));
  await page.goto('/account.php');
  await expect(page).toHaveURL(/\/$/);
  await expect(page.getByRole('button', { name: 'Try again' })).toHaveCount(0);
});

test('the sections start from the answer that shows the page, even if a later session request fails', async ({ page }) => {
  await fixture(page);
  let answered = 0;
  await page.route('**/api/v1/session.php', (route) => (++answered === 1 ? route.fallback() : route.fulfill(busy)));
  // you.js arrives late, as on a busy machine, so it asks after the first answer came back.
  await page.route('**/assets/js/you.js', async (route) => { await new Promise((resolve) => setTimeout(resolve, 800)); await route.fallback(); });
  await open(page);
  await sectionLink(page, 'Appearance').click();
  await expect(title(page)).toHaveText('Appearance');
  await expect(page.locator('#account-shell').getByRole('radiogroup', { name: 'Colour scheme' }).getByRole('radio', { name: 'Dusk' })).toBeVisible();
});

// The list mustn't move under the pointer while the page fills in: "Member since"
// arrives after the list shows, and its line appearing (or wrapping) shifted every
// row, so a click could start on one row and end on the next and do nothing (the
// Firefox flakes in the theme, preferences and account-closure journeys).
for (const width of [1280, 900, 360]) {
  test(`at ${width}px the rows stay put when "Member since" arrives`, async ({ page }) => {
    await fixture(page);
    let release;
    const held = new Promise((resolve) => { release = resolve; });
    await page.route('**/api/v1/users/profile.php*', async (route) => { await held; await route.fallback(); });
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/account.php');
    const account = sectionLink(page, 'Account');
    await expect(account).toBeVisible();
    const before = await account.boundingBox();
    release();
    await expect(page.locator('#you-member-since')).toHaveText(/^Member since .*2025$/);
    expect(await account.boundingBox()).toEqual(before);
  });
}

test('left while loading and back from the back/forward cache: no error, and the page loads (#270)', async ({ page }) => {
  await fixture(page);
  let asked = 0;
  // The first session request never answers (the page is left while it waits); later ones do.
  await page.route('**/api/v1/session.php', async (route) => {
    asked += 1;
    if (asked === 1) return;
    await route.fallback();
  });
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/account.php');
  await expect.poll(() => asked).toBe(1);
  const transition = (name) => page.evaluate((type) => window.dispatchEvent(new PageTransitionEvent(type, { persisted: true })), name);
  await transition('pagehide');
  await page.waitForTimeout(300);
  await expect(page.locator('#account-loading')).toHaveText('Loading account…');
  await expect(page.getByRole('button', { name: 'Try again' })).toHaveCount(0);
  await transition('pageshow');
  await expect(list(page)).toBeVisible();
  await sectionLink(page, 'Appearance').click();
  await expect(title(page)).toHaveText('Appearance');
});

test('a modified click on a section is left to the browser (a new tab at its address)', async ({ page }) => {
  await fixture(page);
  await open(page);
  expect(await modifiedClick(page, sectionLink(page, 'Alerts'))).toEqual([{ prevented: false, href: '#alerts' }]);
  await expect(title(page)).toHaveText('Profile');
  expect(new URL(page.url()).hash).toBe('');
});

test('staff see Stewarding as the first row', async ({ page }) => {
  await fixture(page, { user: admin, stewarding: STEWARDING.admin });
  await open(page);
  const steward = page.locator('#you-steward-card');
  await expect(steward).toBeVisible();
  await expect(steward.getByRole('link', { name: 'Looking after this server' })).toHaveAttribute('href', '/admin.php');
  expect(await page.locator('.you-sections > li:not([hidden]):not(.hidden)').first().getAttribute('id')).toBe('you-steward-card');
});

test('guests: the visit card, Appearance only, and Leave', async ({ page }) => {
  await fixture(page, { user: guest });
  await open(page);
  await expect(page.getByRole('heading', { name: 'Want to stay?' })).toBeVisible();
  await expect(nav(page).getByRole('link')).toHaveText(['Appearance']);
  await expect(title(page)).toHaveText('Appearance');
  await expect(page.getByRole('heading', { name: 'Theme and colours' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Typing indicator' })).toBeHidden();
  // Guests hear announcements too, so the device-only choice is theirs as well.
  await expect(page.getByRole('radiogroup', { name: 'Announce new messages' })).toBeVisible();
  await expect(list(page).getByRole('button', { name: 'Leave' })).toBeVisible();
});

// ---- S5b: copy, announcements, styled confirmations ----

test('announce new messages: All, Only messages to me, Off; saved on this device', async ({ page }) => {
  await fixture(page);
  await open(page, 1280, '/account.php#appearance');
  const group = page.getByRole('radiogroup', { name: 'Announce new messages' });
  await expect(group.getByRole('radio')).toHaveCount(3);
  await expect(group.getByRole('radio', { name: 'All' })).toBeChecked();
  const toMe = group.getByRole('radio', { name: 'Only messages to me' });
  await expect(toMe).toHaveAccessibleDescription('Mentions, pings and direct messages. Saved on this device.');
  await toMe.check();
  expect(await page.evaluate(() => localStorage.getItem('chitchat.announce'))).toBe('to-me');
  await page.reload();
  await expect(group.getByRole('radio', { name: 'Only messages to me' })).toBeChecked();
  await group.getByRole('radio', { name: 'Off' }).check();
  expect(await page.evaluate(() => localStorage.getItem('chitchat.announce'))).toBe('off');
  // All is the default, so choosing it again leaves nothing stored.
  await group.getByRole('radio', { name: 'All' }).check();
  expect(await page.evaluate(() => localStorage.getItem('chitchat.announce'))).toBeNull();
});

// Lantern Next L7 (#397): the colour schemes are named radios in one group, and the chosen
// one is told by more than colour: a full ring, its name in bold and a tick on its swatch.
// In forced colours the ring and the tick take system colours.
test('colour schemes are named radios; the chosen one has a ring, a bold name and a tick', async ({ page, browserName }) => {
  await fixture(page);
  for (const width of [1280, 320, 180]) {
    // A fresh load each time: going to the same address again only changes the hash.
    await page.goto('about:blank');
    await open(page, width, '/account.php#appearance');
    const group = page.locator('#account-shell').getByRole('radiogroup', { name: 'Colour scheme' });
    await expect(group.getByRole('radio')).toHaveCount(7);
    for (const name of ['Lantern', 'Lounge', 'Dusk', 'Ember', 'Rosé', 'Midnight, ChitChat web’s own', 'High contrast']) await expect(group.getByRole('radio', { name, exact: true })).toHaveCount(1);
    const look = (name) => group.locator('.scheme-option', { has: page.getByRole('radio', { name, exact: true }) }).evaluate((option) => {
      const style = getComputedStyle(option);
      const swatch = option.querySelector('.scheme-swatch');
      const tick = getComputedStyle(swatch, '::after');
      const box = option.getBoundingClientRect();
      return {
        ring: style.boxShadow !== 'none', weight: Number(getComputedStyle(option.querySelector('.scheme-name')).fontWeight),
        tick: tick.content !== 'none' && (tick.maskImage || tick.webkitMaskImage || '').includes('check.svg') && parseFloat(tick.width) >= 12,
        tall: box.height >= 44, inWindow: box.left >= 0 && box.right <= innerWidth + 0.5,
      };
    });
    await group.getByRole('radio', { name: 'Dusk', exact: true }).check();
    await expect(page.locator('html')).toHaveAttribute('data-scheme', 'dusk');
    expect(await look('Dusk'), `${width}`).toEqual({ ring: true, weight: 700, tick: true, tall: true, inWindow: true });
    expect(await look('Ember'), `${width}`).toMatchObject({ ring: false, tick: false, tall: true, inWindow: true });
    expect((await look('Ember')).weight).toBeLessThan(700);
    // The arrow keys move the choice, as in any radio group.
    await group.getByRole('radio', { name: 'Dusk', exact: true }).focus();
    await page.keyboard.press('ArrowRight');
    await expect(group.getByRole('radio', { name: 'Ember', exact: true })).toBeChecked();
    expect(await look('Ember'), `${width}`).toMatchObject({ ring: true, weight: 700, tick: true });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), `${width}`).toBe(true);
    await group.getByRole('radio', { name: 'Lantern', exact: true }).check();
  }

  if (browserName !== 'chromium') return;
  await page.goto('about:blank');
  await open(page, 1280, '/account.php#appearance');
  await page.emulateMedia({ forcedColors: 'active' });
  const forced = await page.locator('#account-shell .scheme-option:has(input:checked)').evaluate((option) => {
    // A colour as the browser paints it, and a stack of colours painted one over the other.
    const over = (...values) => {
      const probe = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
      for (const value of values) { probe.fillStyle = 'rgba(0,0,0,0)'; probe.fillStyle = value; probe.fillRect(0, 0, 1, 1); }
      return [...probe.getImageData(0, 0, 1, 1).data];
    };
    const swatch = option.querySelector('.scheme-swatch');
    const badge = getComputedStyle(swatch, '::before');
    const tick = getComputedStyle(swatch, '::after');
    // What the system's own colours are here, read from a probe that opts out the same way.
    const system = (keyword) => { const probe = document.createElement('span'); probe.style.cssText = 'forced-color-adjust: none; background-color: ' + keyword; document.body.append(probe); const value = getComputedStyle(probe).backgroundColor; probe.remove(); return value; };
    // What the badge sits on: the chip's own background, or the nearest one behind it.
    let ground = 'rgba(0, 0, 0, 0)';
    for (let node = option; node && over(ground)[3] === 0; node = node.parentElement) ground = getComputedStyle(node).backgroundColor;
    return {
      border: parseFloat(getComputedStyle(option).borderTopWidth), adjust: tick.forcedColorAdjust, size: parseFloat(badge.width),
      css: { badge: badge.backgroundColor, tick: tick.backgroundColor, highlight: system('Highlight'), highlightText: system('HighlightText'), ground },
      badge: over(badge.backgroundColor), tick: over(tick.backgroundColor), highlight: over(system('Highlight')), highlightText: over(system('HighlightText')),
      groundAlone: over(ground), badgeOnGround: over(ground, badge.backgroundColor), tickOnBadge: over(ground, badge.backgroundColor, tick.backgroundColor),
    };
  });
  // Every failure below prints the colours as the browser reports them.
  const seen = JSON.stringify(forced.css);
  expect(forced.border, seen).toBeGreaterThanOrEqual(2);
  expect(forced.adjust, seen).toBe('none');
  expect(forced.size, seen).toBeGreaterThanOrEqual(12);
  // The badge is the system's Highlight and the tick its HighlightText: a pair made to be read together.
  expect(forced.badge, seen).toEqual(forced.highlight);
  expect(forced.tick, seen).toEqual(forced.highlightText);
  // And they can be seen: the badge is not transparent, it changes the pixel it is painted
  // on, and the tick changes the pixel again.
  expect(forced.badge[3], seen).toBeGreaterThan(0);
  expect(forced.badgeOnGround, seen).not.toEqual(forced.groundAlone);
  expect(forced.tickOnBadge, seen).not.toEqual(forced.badgeOnGround);
  // For the record (PR #398): what this browser gives the system colours in forced colours.
  test.info().annotations.push({ type: 'forced colours', description: seen });
  console.log('forced colours on You:', seen);
});

test('settings copy is one line; the rest waits behind a named Learn more', async ({ page }) => {
  await fixture(page);
  await open(page, 1280, '/account.php#security');
  const more = page.locator('#sessions-card details.you-more');
  await expect(more.locator('summary')).toHaveAccessibleName('Learn more about sign-ins');
  await expect(more.getByText(/Up to 50 sign-ins/)).toBeHidden();
  await more.locator('summary').click();
  await expect(more.getByText(/Up to 50 sign-ins/)).toBeVisible();
  // Midnight says whose it is.
  await sectionLink(page, 'Appearance').click();
  await expect(page.getByRole('radio', { name: 'Midnight, ChitChat web’s own' })).toBeVisible();
});

test('passkeys and recovery codes ask in a styled dialog, not window.confirm; Cancel changes nothing', async ({ page }) => {
  const posts = await fixture(page, { mfa: mfaOn });
  let native = 0;
  page.on('dialog', (dialog) => { native += 1; void dialog.dismiss(); });
  await open(page, 1280, '/account.php#security');
  const card = page.locator('#mfa-heading').locator('xpath=ancestor::section[1]');
  await expect(card).toContainText('Laptop key');

  for (const [button, name, confirm, path] of [
    ['Remove', 'Remove the passkey “Laptop key”?', 'Remove passkey', 'account/mfa/remove.php'],
    ['Generate new recovery codes', 'Generate new recovery codes?', 'Generate new codes', 'account/mfa/recovery-regenerate.php'],
    ['Disable multi-factor authentication', 'Disable multi-factor authentication?', 'Disable', 'account/mfa/disable.php'],
  ]) {
    const opener = card.getByRole('button', { name: button, exact: true });
    await opener.click();
    const dialog = page.getByRole('dialog', { name });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused();
    await expect(dialog.getByRole('button', { name: confirm, exact: true })).toBeVisible();
    if (button === 'Remove') await axe(page, 'confirm dialog');
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(opener).toBeFocused();
    expect(posts).not.toContain(path);
  }

  await card.getByRole('button', { name: 'Remove', exact: true }).click();
  await page.getByRole('dialog', { name: 'Remove the passkey “Laptop key”?' }).getByRole('button', { name: 'Remove passkey' }).click();
  await expect.poll(() => posts).toContain('account/mfa/remove.php');
  expect(native).toBe(0);
});

test('renaming a passkey asks in a form dialog, not window.prompt (S7)', async ({ page }) => {
  const posts = await fixture(page, { mfa: mfaOn });
  let native = 0;
  page.on('dialog', (dialog) => { native += 1; void dialog.dismiss(); });
  await open(page, 1280, '/account.php#security');
  const card = page.locator('#mfa-heading').locator('xpath=ancestor::section[1]');
  await expect(card).toContainText('Laptop key');
  const opener = card.getByRole('button', { name: 'Rename', exact: true });

  await opener.click();
  const dialog = page.getByRole('dialog', { name: 'Rename this passkey' });
  const name = dialog.getByRole('textbox', { name: 'Name' });
  await expect(name).toBeFocused();
  await expect(name).toHaveValue('Laptop key');
  await expect(dialog.getByRole('button', { name: 'Save name' })).toHaveClass(/primary-button/);
  await axe(page, 'rename dialog');
  // Escape changes nothing; an empty name can't be saved.
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await expect(opener).toBeFocused();
  await opener.click();
  await name.fill('');
  await dialog.getByRole('button', { name: 'Save name' }).click();
  await expect(dialog).toBeVisible();
  expect(posts).not.toContain('account/mfa/rename.php');

  await name.fill('Work laptop');
  await name.press('Enter');
  await expect(dialog).toHaveCount(0);
  await expect.poll(() => posts).toContain('account/mfa/rename.php');
  await expect(card).toContainText('Work laptop');
  expect(native).toBe(0);
});

test('the rename dialog is a bottom sheet at 360 and passes axe there (S7)', async ({ page }) => {
  await fixture(page, { mfa: mfaOn });
  await open(page, 360, '/account.php#security');
  const card = page.locator('#mfa-heading').locator('xpath=ancestor::section[1]');
  await card.getByRole('button', { name: 'Rename', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: 'Rename this passkey' });
  await expect(dialog.getByRole('textbox', { name: 'Name' })).toBeFocused();
  // The sheet rises into place (Lantern Next L9): measure where it rests.
  await page.waitForFunction(() => document.getAnimations().every((animation) => animation.playState !== 'running'));
  const box = await dialog.boundingBox();
  expect(Math.round(box.width)).toBe(360);
  expect(Math.abs(box.y + box.height - page.viewportSize().height)).toBeLessThanOrEqual(1);
  await axe(page, 'rename sheet 360');
});

// ---- Phones ----

test('phones: the list first; a section pushes over it, and Back returns to its row', async ({ page }) => {
  await fixture(page);
  await open(page, 360);
  await expect(list(page)).toBeVisible();
  await expect(page.locator('#account-shell')).toBeHidden();
  await expect(bar(page)).toBeVisible();
  // Nothing is open yet, so no row claims to be current.
  await expect(nav(page).locator('[aria-current]')).toHaveCount(0);
  // Sign out is right there on the list: You, then Sign out.
  await expect(list(page).getByRole('button', { name: 'Sign out', exact: true })).toBeVisible();

  await sectionLink(page, 'Alerts').click();
  await expect(title(page)).toBeFocused();
  await expect(title(page)).toHaveText('Alerts');
  await expect(list(page)).toBeHidden();
  await expect(bar(page)).toBeHidden();
  await expect(page.getByRole('heading', { name: 'What should alert you?' })).toBeVisible();

  await page.getByRole('button', { name: 'Back to you' }).click();
  await expect(list(page)).toBeVisible();
  await expect(sectionLink(page, 'Alerts')).toBeFocused();
  await expect(bar(page)).toBeVisible();

  // The browser's back does the same.
  await sectionLink(page, 'Account').click();
  await expect(title(page)).toHaveText('Account');
  await page.goBack();
  await expect(list(page)).toBeVisible();
});

test('phones: a section address starts on that section', async ({ page }) => {
  await fixture(page);
  await open(page, 360, '/account.php#security');
  await expect(title(page)).toHaveText('Sign-in and security');
  await expect(list(page)).toBeHidden();
  await expect(page.getByRole('heading', { name: 'Password and recovery' })).toBeVisible();
});

// ---- axe and reflow ----

for (const [scheme, theme] of [['lantern', 'light'], ['lantern', 'dark'], ['dusk', 'dark']]) {
  test(`${scheme} ${theme}: You passes axe at 1280 (each section) and 360 (list and a section), and reflows at 320`, async ({ page }) => {
    await page.addInitScript(([chosenScheme, chosenTheme]) => {
      localStorage.setItem('chitchat-theme', chosenTheme);
      localStorage.setItem('chitchat-scheme', chosenScheme);
    }, [scheme, theme]);
    await fixture(page);
    await open(page, 1280);
    for (const [section] of PARITY) {
      await sectionLink(page, section).click();
      await expect(title(page)).toHaveText(section);
      await axe(page, `1280 ${section}`);
    }
    await open(page, 360);
    await axe(page, '360 list');
    await sectionLink(page, 'Sign-in and security').click();
    await expect(title(page)).toHaveText('Sign-in and security');
    await axe(page, '360 security');
    await page.setViewportSize({ width: 320, height: 700 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  });
}
