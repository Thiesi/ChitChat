import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { forcedColorsAxe, storeDark } from './support/forced-colors.js';

// #462 PR 2a: an installation theme's presentation switches (data-* on <html>) and the type
// roles. There is no theme on the server until PR 4, so these specs put one into the page
// they test: they add the switches to the document and, for the roles, a stylesheet from the
// same origin. Without either every page is Lantern, exactly as before; the visual baselines
// are the guard for that. Presentation only: the real pages against intercepted APIs. The
// theme values here are the spec's fictional "Harbour", never a real brand's.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const viewer = { id: 1, username: 'Jamie', roles: ['user'], session_version: 1 };
const rooms = [
  { id: 1, name: 'the living room', unread_count: 0, key: 'room-0', visibility: 'public', member_role: 'member', minimum_age: 0,
    inactivity_timeout_seconds: 0, info_line: 'Everyday talk.', guest_access: 'none', active_count: 3, last_activity_at: '2026-12-07T09:30:00Z' },
  { id: 2, name: 'Garden', unread_count: 2, key: 'room-1', visibility: 'public', member_role: 'member', minimum_age: 0,
    inactivity_timeout_seconds: 0, info_line: 'Seeds and soil.', guest_access: 'none', active_count: 0, last_activity_at: '2026-12-06T18:00:00Z' },
];
const LAMP = 'data-presence-style="lamp" data-warm-glow="true" data-sign-in-illustration="true" data-panel-shadows="true"';
const FLAT = 'data-presence-style="ring" data-warm-glow="false" data-sign-in-illustration="false" data-panel-shadows="false"';
const ROLES_CSS = `:root {
  --display-weight: 600; --display-case: uppercase;
  --control-weight: 700; --control-case: uppercase; --control-tracking: 0.06em;
  --machine-font: monospace; --machine-tracking: 0.04em;
}`;
const ZERO_SHADOW = 'rgba(0, 0, 0, 0) 0px 0px 0px 0px';

async function api(page, { user = viewer } = {}) {
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    if (path === 'events/stream.php') return route.fulfill({ contentType: 'text/event-stream', body: 'retry: 600000\n\n' });
    if (path === 'avatars/show.php') return route.fulfill({ status: 404, body: '' });
    const responses = {
      'session.php': { user, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [] },
      'rooms/list.php': { rooms },
      'rooms/messages.php': { messages: [] },
      'rooms/message-mutations.php': { messages: [] },
      'attachments/metadata.php': { attachments: [] },
      'presence/heartbeat.php': { presence: { room_id: 1, expired: false } },
      'rooms/presence.php': { users: [{ id: 2, username: 'Rowan', is_guest: false }, { id: 3, username: 'Sam', is_guest: false }] },
      'rooms/mentionable-users.php': { users: [] },
      'rooms/pings.php': { pings: [] },
      'rooms/read.php': { last_read_message_id: 0 },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
      'direct-messages/conversations.php': { conversations: [] },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
}

// What PR 4 will render for a theme: the switches on <html> and, for token values, a stylesheet.
async function theme(page, { switches = '', css = '' } = {}) {
  if (css !== '') {
    await page.route('**/theme-fixture.css', (route) => route.fulfill({ contentType: 'text/css', body: css }));
  }
  await page.route('**/*', async (route) => {
    if (route.request().resourceType() !== 'document') return route.fallback();
    const response = await route.fetch();
    let body = await response.text();
    if (switches !== '') body = body.replace('<html lang="en">', `<html lang="en" ${switches}>`);
    if (css !== '') body = body.replace('</head>', '<link rel="stylesheet" href="/theme-fixture.css">\n</head>');
    await route.fulfill({ response, body });
  });
}

const before = (locator) => locator.evaluate((node) => {
  const style = getComputedStyle(node, '::before');
  return { content: style.content, width: style.width, height: style.height, background: style.backgroundColor,
    border: `${style.borderTopStyle} ${style.borderTopWidth} ${style.borderTopColor}`, shadow: style.boxShadow, display: style.display };
});
const token = (page, name) => page.evaluate((property) => getComputedStyle(document.documentElement).getPropertyValue(property).trim(), name);
const colour = (page, name) => page.evaluate((property) => {
  const probe = document.createElement('span');
  probe.style.color = `var(${property})`;
  document.body.append(probe);
  const value = getComputedStyle(probe).color;
  probe.remove();
  return value;
}, name);

async function openRoom(page, width = 1280) {
  await page.setViewportSize({ width, height: 860 });
  await page.goto('/?room_id=1');
  await expect(page.locator('#chat-shell')).toBeVisible();
  await expect(page.locator('#room-here')).toHaveText('2 here now');
  await expect(page.locator('.room-row-here')).toHaveText('3 here now');
}

test('without a theme there is no lamp, the ring is Lantern\'s halo, and nothing carries a switch', async ({ page }) => {
  await api(page);
  await openRoom(page);
  expect(await page.locator('html').getAttribute('data-presence-style')).toBeNull();
  expect((await before(page.locator('.room-row-here'))).content).toBe('none');
  expect((await before(page.locator('#room-here'))).content).toBe('none');
  // The halo: today's 14px glow around the header lantern.
  expect(await page.locator('#room-title .lantern').evaluate((node) => getComputedStyle(node).boxShadow)).toContain('14px 5px');
});

test('presence_style lamp: a lit lamp before "N here now" in the list and the header, and a quiet 1px ring', async ({ page }) => {
  await api(page);
  await theme(page, { switches: LAMP });
  await openRoom(page);
  const live = await colour(page, '--live');
  for (const here of [page.locator('.room-row-here'), page.locator('#room-here')]) {
    const lamp = await before(here);
    expect(lamp).toMatchObject({ content: '""', width: '8px', height: '8px', background: live });
    expect(lamp.shadow).toContain('6.4px');
    // Before the words: the lamp's box starts left of the text.
    const [lampBox, textBox] = await here.evaluate((node) => {
      const range = document.createRange();
      range.selectNodeContents(node);
      return [node.getBoundingClientRect().left, [...range.getClientRects()].pop().right];
    });
    expect(lampBox).toBeLessThan(textBox);
  }
  for (const lantern of [page.locator('#room-title .lantern'), page.locator('.room-button', { hasText: 'the living room' }).locator('.lantern')]) {
    const ring = await lantern.evaluate((node) => getComputedStyle(node).boxShadow);
    expect(ring).toContain('0px 0px 0px 3px');
    expect(ring).not.toMatch(/14px|10px/);
  }
  await test.info().attach('lamp, rooms at 1280', { body: await page.screenshot(), contentType: 'image/png' });
});

test('presence_style lamp: the connection follows the lamp set, static, with the words unchanged', async ({ page }) => {
  await api(page);
  await theme(page, { switches: LAMP });
  await openRoom(page);
  const status = page.locator('#connection-status');
  await expect(status).toHaveText('Live');
  const live = await colour(page, '--live');
  const warning = await colour(page, '--warning');
  const lit = await before(status);
  expect(lit.background).toBe(live);
  expect(parseFloat(lit.width)).toBeCloseTo(9.6, 0);
  expect(parseFloat(lit.height)).toBeCloseTo(9.6, 0);
  expect(lit.shadow).not.toBe('none');
  for (const [state, style, ink] of [['reconnecting', 'solid', warning], ['offline', 'dashed', live]]) {
    const words = await status.evaluate((node, next) => { node.dataset.state = next; return getComputedStyle(node).color; }, state);
    const lamp = await before(status);
    expect(lamp.border).toBe(`${style} 2px ${ink}`);
    expect(lamp.background).toBe('rgba(0, 0, 0, 0)');
    // The words keep Lantern's colours for each state.
    const lantern = await status.evaluate((node) => {
      document.documentElement.removeAttribute('data-presence-style');
      const value = getComputedStyle(node).color;
      document.documentElement.setAttribute('data-presence-style', 'lamp');
      return value;
    });
    expect(words).toBe(lantern);
  }
  expect(await status.evaluate((node) => getComputedStyle(node, '::before').animationName)).toBe('none');
});

test('warm_glow, sign_in_illustration and panel_shadows off: no halos, no drawing, no elevation', async ({ page }) => {
  await api(page, { user: null });
  await theme(page, { switches: FLAT });
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/');
  await expect(page.locator('.lockup-name').first()).toBeVisible();
  expect((await before(page.locator('.lockup-mark').first())).content).toBe('none');
  await expect(page.locator('.auth-art')).toBeHidden();
  for (const name of ['--shadow', '--shadow-popover', '--shadow-float', '--elev-1', '--elev-2', '--elev-3']) {
    expect(await token(page, name), name).toBe('0 0 #0000');
  }
  for (const name of ['--glow-empty', '--glow-empty-small', '--glow-status']) {
    expect(await token(page, name), name).toBe('0 0 #0000');
  }
  // The presence ring isn't a warm halo or elevation: it stays under presence_style.
  expect(await token(page, '--glow-live')).toContain('14px 5px');
  await test.info().attach('flat sign-in at 1280', { body: await page.screenshot(), contentType: 'image/png' });

  await page.goto('/no-such-page');
  await expect(page.locator('main.status-page')).toBeVisible();
  expect(await page.locator('main.status-page').evaluate((node) => getComputedStyle(node, '::before').boxShadow)).toBe(ZERO_SHADOW);
});

test('without a theme the roles compute Lantern\'s exact weights', async ({ page }) => {
  await api(page, { user: null });
  await page.goto('/');
  await expect(page.locator('#login-tab')).toBeVisible();
  const weight = (locator) => locator.evaluate((node) => getComputedStyle(node).fontWeight);
  expect(await weight(page.locator('#login-form .primary-button'))).toBe('700');
  expect(await weight(page.locator('#register-tab'))).toBe('500');
  expect(await weight(page.locator('#login-tab'))).toBe('700');
  expect(await weight(page.locator('.lockup-name').first())).toBe('800');
  expect(await page.locator('.lockup-name').first().evaluate((node) => getComputedStyle(node).textTransform)).toBe('none');
});

test('the roles follow a theme: one weight moves the hierarchy, case reaches ChitChat\'s words and never a room\'s name', async ({ page }) => {
  await api(page, { user: null });
  await theme(page, { css: ROLES_CSS });
  await page.goto('/');
  await expect(page.locator('#login-tab')).toBeVisible();
  const style = (locator) => locator.evaluate((node) => {
    const computed = getComputedStyle(node);
    return { weight: computed.fontWeight, transform: computed.textTransform, tracking: computed.letterSpacing };
  });
  // Control 700: the primary button is a step above, the resting tab a step below.
  expect(await style(page.locator('#login-form .primary-button'))).toMatchObject({ weight: '800', transform: 'uppercase' });
  expect(await style(page.locator('#register-tab'))).toMatchObject({ weight: '600', transform: 'uppercase' });
  expect(await style(page.locator('#login-tab'))).toMatchObject({ weight: '800' });
  // Display 600: the installation name is a step above, in the display case.
  expect(await style(page.locator('.lockup-name').first())).toMatchObject({ weight: '700', transform: 'uppercase' });

  await api(page);
  await openRoom(page);
  // A room's name keeps its own letters, in the list and the header; ChitChat's titles take the case.
  expect(await style(page.locator('#room-title'))).toMatchObject({ transform: 'none' });
  expect(await page.locator('.room-button', { hasText: 'the living room' }).locator('.room-name')
    .evaluate((node) => getComputedStyle(node).textTransform)).toBe('none');
  expect(await style(page.locator('.list-title').first())).toMatchObject({ transform: 'uppercase' });
  // What a machine prints: the time in a row, in the machine face and tracking.
  const time = page.locator('.room-button', { hasText: 'the living room' }).locator('.room-time');
  expect(await time.evaluate((node) => getComputedStyle(node).fontFamily)).toBe('monospace');
  await test.info().attach('roles, rooms at 1280', { body: await page.screenshot(), contentType: 'image/png' });
});

for (const mode of ['light', 'dark']) {
  test(`axe: the lamp set in Lantern ${mode}, list, header and connection`, async ({ page }) => {
    await page.addInitScript((chosen) => localStorage.setItem('chitchat-theme', chosen), mode);
    await api(page);
    await theme(page, { switches: LAMP });
    await openRoom(page);
    await page.mouse.move(0, 0);
    await page.waitForTimeout(250);
    const result = await new AxeBuilder({ page }).withTags(WCAG).analyze();
    expect(result.violations, result.violations.map((violation) => `${violation.id} ${violation.nodes.map((node) => node.target).join(' ')}`).join('; ')).toEqual([]);
  });
}

// Forced colours, with Lantern dark stored: axe without color-contrast (see forcedColorsAxe),
// and the duties checked directly: the lamps are system colours without a glow, and the
// connection's states differ by shape.
test('forced colours: axe, and the lamps are system colours with no glow and states that differ by shape', async ({ page, browserName }) => {
  test.skip(browserName === 'webkit', 'WebKit\'s forced-colours emulation only flips the media query');
  await page.emulateMedia({ forcedColors: 'active' });
  await storeDark(page);
  await api(page);
  await theme(page, { switches: LAMP });
  await openRoom(page);
  for (const here of [page.locator('#room-here'), page.locator('.room-row-here')]) {
    const lamp = await before(here);
    expect(lamp.content).toBe('""');
    expect(lamp.shadow).toBe('none');
  }
  const status = page.locator('#connection-status');
  expect((await before(status)).shadow).toBe('none');
  const shapes = [];
  for (const state of ['reconnecting', 'offline']) {
    await status.evaluate((node, next) => { node.dataset.state = next; }, state);
    shapes.push((await before(status)).border.split(' ')[0]);
  }
  expect(shapes).toEqual(['solid', 'dashed']);
  await test.info().attach('lamp in forced colours', { body: await page.screenshot(), contentType: 'image/png' });
  await status.evaluate((node) => { node.dataset.state = 'connected'; });
  await page.mouse.move(0, 0);
  expect(await forcedColorsAxe(page)).toEqual([]);
});
