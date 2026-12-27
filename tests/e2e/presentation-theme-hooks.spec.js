import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { forcedColorsAxe, storeDark } from './support/forced-colors.js';

// #462 PR 2b: what an installation theme adds around the pages: the parent-site bar, the
// footer line, the line above the sign-in lockup and the card's accent stripe. No page
// renders a theme until PR 4, so these specs put the markup ThemeChrome renders for the
// spec's fictional "Harbour" (the golden file, which ThemeChromeTest checks against the
// helpers) where the server will put it, and the stripe colour into a same-origin
// stylesheet. Presentation only: the real pages against intercepted APIs.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const GOLDEN = readFileSync(new URL('./fixtures/theme-harbour-chrome.html', import.meta.url), 'utf8');
const part = (name) => GOLDEN.match(new RegExp(`<template data-part="${name}">(.*)</template>`))[1];
// Harbour's frame for its bar (HarbourTheme::FRAME), as the theme's stylesheet carries it
// (ThemeStylesheetTest checks the file): harbour.example's own header is 1120px wide with 24px
// at its sides, its mark 12px from the top, and 40px tall in windows up to 600px.
const FRAME_CSS = readFileSync(new URL('./fixtures/theme-harbour-frame.css', import.meta.url), 'utf8');
const FRAME = { width: 1120, padding: 24, top: 12, narrowMark: 40 };
const STRIPE = '#2f81f7';
const STRIPE_RGB = 'rgb(47, 129, 247)';
// A made-up mark for the made-up parent: a quay and a wave.
const MARK = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 48"><rect width="120" height="48" rx="8" fill="#0b3d6e"/>
<path d="M8 30q8-8 16 0t16 0 16 0 16 0 16 0 16 0 16 0" stroke="${STRIPE}" stroke-width="4" fill="none"/></svg>`;

const viewer = { id: 1, username: 'Jamie', roles: ['user'], session_version: 1 };
const rooms = [
  { id: 1, name: 'the living room', unread_count: 0, key: 'room-0', visibility: 'public', member_role: 'member', minimum_age: 0,
    inactivity_timeout_seconds: 0, info_line: 'Everyday talk.', guest_access: 'none', active_count: 3, last_activity_at: '2026-12-07T09:30:00Z' },
];

async function api(page, { user = viewer } = {}) {
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    if (path === 'events/stream.php') return route.fulfill({ contentType: 'text/event-stream', body: 'retry: 600000\n\n' });
    if (path === 'avatars/show.php') return route.fulfill({ status: 404, body: '' });
    const responses = {
      'session.php': { user, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], capabilities: { totp: true, signed_in_sessions: true } },
      'rooms/list.php': { rooms },
      'rooms/messages.php': { messages: [] },
      'rooms/message-mutations.php': { messages: [] },
      'attachments/metadata.php': { attachments: [] },
      'presence/heartbeat.php': { presence: { room_id: 1, expired: false } },
      'rooms/presence.php': { users: [{ id: 2, username: 'Rowan', is_guest: false }] },
      'rooms/mentionable-users.php': { users: [] },
      'rooms/pings.php': { pings: [] },
      'rooms/read.php': { last_read_message_id: 0 },
      'users/profile.php': { profile: { id: 1, username: 'Jamie', member_since: '2025-03-14T09:00:00Z', has_avatar: false }, avatars_available: true },
      'account/identities/list.php': { providers: [], identities: [], has_password: true },
      'account/sessions/list.php': { sessions: [], maximum_sessions: 50 },
      'policies.php': { policies: { rules: { source: 'none', version: 0 }, privacy: { source: 'none' } } },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
      'direct-messages/conversations.php': { conversations: [] },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
}

// Where the server puts each part (ThemeChromeTest checks the templates): the app's bar
// after the skip link, the sign-in bar at the top of the sign-in frame with the eyebrow
// above the lockup, a page of its own's bar right after <body>, the footer line before
// "Powered by".
function withChrome(html, { linkLabel, frame }) {
  let out = html;
  const template = (place) => part(frame ? `parent-bar-${place}-framed` : `parent-bar-${place}`);
  const bar = (place) => (linkLabel ? template(place).replace('>Programme</a>', () => `>${linkLabel}</a>`) : template(place));
  const skip = /<a class="skip-link"[^>]*>[^<]*<\/a>/;
  const shell = skip.test(out);
  const auth = out.includes('<div class="auth-frame">');
  if (shell) out = out.replace(skip, (tag) => tag + bar('shell'));
  if (auth) {
    out = out.replace('<div class="auth-frame">', (tag) => tag + bar('auth'));
    out = out.replace('<div class="lockup">', (tag) => part('eyebrow') + tag);
  }
  if (!shell && !auth) out = out.replace(/<body[^>]*>/, (tag) => tag + bar('page'));
  return out.replaceAll('<p class="powered-by">', (tag) => tag + part('footer-line'));
}

async function theme(page, { linkLabel = null, frame = false } = {}) {
  await page.route('**/theme-fixture/harbour-mark.png', (route) => route.fulfill({ contentType: 'image/svg+xml', body: MARK }));
  await page.route('**/theme-fixture.css', (route) => route.fulfill({ contentType: 'text/css', body: `:root { --accent-stripe: ${STRIPE}; }\n${frame ? FRAME_CSS : ''}` }));
  await page.route('**/*', async (route) => {
    if (route.request().resourceType() !== 'document') return route.fallback();
    const response = await route.fetch();
    // The theme's stylesheet comes right after tokens.css, before ChitChat's own.
    const body = withChrome(await response.text(), { linkLabel, frame }).replace('<link rel="stylesheet" href="/assets/css/tokens.css">', (tag) => `${tag}\n<link rel="stylesheet" href="/theme-fixture.css">`);
    await route.fulfill({ response, body });
  });
}

const token = (page, name) => page.evaluate((property) => getComputedStyle(document.documentElement).getPropertyValue(property).trim(), name);
const box = async (locator) => locator.boundingBox();
const visibleBars = (page) => page.locator('.parent-bar:visible');
const axe = async (page) => (await new AxeBuilder({ page }).withTags(WCAG).analyze()).violations.map((v) => `${v.id} ${v.nodes.map((n) => n.target).join(' ')}`);

async function expectBar(page, height) {
  await expect(visibleBars(page)).toHaveCount(1);
  const bar = visibleBars(page);
  await expect(page.getByRole('banner')).toHaveCount(1);
  await expect(bar.getByRole('link', { name: 'Harbour Collective' })).toHaveAttribute('href', 'https://harbour.example/');
  await expect(bar.getByRole('link', { name: 'Programme' })).toHaveAttribute('href', 'https://harbour.example/programme/');
  expect(await bar.locator('img').evaluate((img) => img.complete && img.naturalWidth > 0)).toBe(true);
  expect((await box(bar)).height).toBeCloseTo(height, 0);
  // Targets of at least 44px (WCAG 2.5.8 asks 24; the spec asks 44).
  for (const link of await bar.getByRole('link').all()) {
    expect((await box(link)).height).toBeGreaterThanOrEqual(44);
    expect((await box(link)).width).toBeGreaterThanOrEqual(44);
  }
  return bar;
}

async function expectFooterLine(page) {
  const line = page.locator('.theme-footer:visible');
  await expect(line).toHaveCount(1);
  await expect(line).toHaveText('Part of Harbour Collective · Pier 2 · Blue quay · Impressum · Datenschutz');
  await expect(line.getByRole('link', { name: 'Impressum' })).toHaveAttribute('lang', 'de');
  await expect(line.getByRole('link', { name: 'Datenschutz' })).toHaveAttribute('lang', 'de');
  // The first line of ChitChat's own paragraph, which keeps its documents and attribution,
  // so every layout keeps the two together, 0.35rem apart.
  expect(await line.evaluate((node) => node.parentElement.matches('p.powered-by') && node.parentElement.firstElementChild === node)).toBe(true);
  // 0.35rem; WebKit rounds it to 5.59375px.
  expect(parseFloat(await line.evaluate((node) => getComputedStyle(node).marginBottom))).toBeCloseTo(5.6, 1);
  // WebKit drops the quotes around "Segoe UI" in the computed value.
  const unquoted = (value) => value.replaceAll('"', '');
  expect(unquoted(await line.evaluate((node) => getComputedStyle(node).fontFamily))).toBe(unquoted(await token(page, '--machine-font')));
}

test('without a theme there is no bar, footer line, eyebrow or stripe, and the shells keep the whole height', async ({ page }) => {
  await api(page, { user: null });
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  await expect(page.locator('.parent-bar, .theme-footer, .sign-in-eyebrow')).toHaveCount(0);
  expect(await token(page, '--parent-bar')).toBe('0px');
  expect(await page.locator('.auth-card').evaluate((node) => getComputedStyle(node).boxShadow)).toMatch(/^rgba\(0, 0, 0, 0\) 3px 0px 0px 0px inset, /);
});

test('sign-in: the bar, the eyebrow above the lockup, the accent stripe and the footer line', async ({ page }) => {
  await api(page, { user: null });
  await theme(page);
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  const bar = await expectBar(page, 68);
  expect(await bar.getAttribute('data-place')).toBe('auth');
  expect((await box(bar)).y).toBe(0);
  expect(await token(page, '--parent-bar')).toBe('4.25rem');

  const eyebrow = page.locator('.sign-in-eyebrow');
  await expect(eyebrow).toHaveText('Pier 2 · Blue quay · Chat');
  expect(await eyebrow.evaluate((node) => getComputedStyle(node).textTransform)).toBe('uppercase');
  expect((await box(eyebrow)).y + (await box(eyebrow)).height).toBeLessThanOrEqual((await box(page.locator('#auth-title'))).y);

  expect(await page.locator('.auth-card').evaluate((node) => getComputedStyle(node).boxShadow)).toContain(`${STRIPE_RGB} 3px 0px 0px 0px inset`);
  await expectFooterLine(page);
  expect(await axe(page)).toEqual([]);

  // The sign-in screen takes the viewport less the bar.
  expect((await box(page.locator('#auth-shell'))).height).toBeGreaterThanOrEqual(860 - 68 - 1);

  await page.setViewportSize({ width: 390, height: 800 });
  await expectBar(page, 52);
  // The narrow intro has no grid gap, so the eyebrow keeps its own 0.5rem above the lockup.
  const narrowEyebrow = await box(eyebrow);
  expect((await box(page.locator('.auth-intro .lockup'))).y - (narrowEyebrow.y + narrowEyebrow.height)).toBeGreaterThanOrEqual(7.5);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  expect(await axe(page)).toEqual([]);
});

test('a room: the app\'s bar comes after the skip link, and bar plus shell are exactly one viewport', async ({ page }) => {
  await api(page);
  await theme(page);
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/?room_id=1');
  await expect(page.locator('#chat-shell')).toBeVisible();
  const bar = await expectBar(page, 68);
  expect(await bar.getAttribute('data-place')).toBe('shell');

  const shell = await box(page.locator('#chat-shell'));
  expect(shell.y).toBeCloseTo(68, 0);
  expect(shell.y + shell.height).toBeCloseTo(860, 0);
  expect((await box(page.locator('#app-nav'))).height).toBeCloseTo(860 - 68, 0);
  expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThanOrEqual(860);

  // The skip link stays first; the bar's links follow it.
  await page.keyboard.press('Tab');
  await expect(page.locator('.skip-link')).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(bar.getByRole('link', { name: 'Harbour Collective' })).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(bar.getByRole('link', { name: 'Programme' })).toBeFocused();
  expect(await axe(page)).toEqual([]);
});

test('phone: the bar shows over the room list and hides in an open conversation', async ({ page }) => {
  await api(page);
  await theme(page);
  await page.setViewportSize({ width: 390, height: 800 });
  await page.goto('/');
  await expect(page.locator('#chat-shell')).toHaveAttribute('data-stack', 'list');
  await expectBar(page, 52);
  expect(await token(page, '--parent-bar')).toBe('3.25rem');
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  expect(await axe(page)).toEqual([]);

  await page.goto('/?room_id=1');
  await expect(page.locator('#chat-shell')).toHaveAttribute('data-stack', 'conversation');
  await expect(visibleBars(page)).toHaveCount(0);
  expect(await token(page, '--parent-bar')).toBe('0px');
  const shell = await box(page.locator('#chat-shell'));
  expect(shell.y).toBe(0);
  expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThanOrEqual(800);
});

test('a long header link at 320 px: the mark gives way and never runs under the link', async ({ page }) => {
  const label = 'Programme and timetables';
  expect(label.length).toBeGreaterThanOrEqual(24);
  await api(page, { user: null });
  await theme(page, { linkLabel: label });
  await page.setViewportSize({ width: 320, height: 740 });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  const bar = visibleBars(page);
  const mark = await box(bar.locator('.parent-bar-mark'));
  const image = await box(bar.locator('.parent-bar-mark img'));
  const link = await box(bar.getByRole('link', { name: label }));
  expect(mark.x + mark.width).toBeLessThanOrEqual(link.x);
  expect(image.x + image.width).toBeLessThanOrEqual(link.x);
  // Both keep their 44px targets. The link stays on screen and inside the bar: with wide
  // fonts (CI's) it wraps onto a second line rather than leaving the viewport.
  const barBox = await box(bar);
  expect(mark.width).toBeGreaterThanOrEqual(44);
  expect(link.height).toBeGreaterThanOrEqual(44);
  expect(link.x + link.width).toBeLessThanOrEqual(320);
  expect(link.y).toBeGreaterThanOrEqual(barBox.y);
  expect(link.y + link.height).toBeLessThanOrEqual(barBox.y + barBox.height);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
});

test('You: the bar and the footer line', async ({ page }) => {
  await api(page);
  await theme(page);
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/account.php');
  await expect(page.locator('#account-shell')).toBeVisible();
  await expectBar(page, 68);
  await expectFooterLine(page);
  expect(await axe(page)).toEqual([]);
});

test('a page of its own (an unpublished document): the bar opens the page', async ({ page }) => {
  await theme(page);
  await page.setViewportSize({ width: 1280, height: 860 });
  const response = await page.goto('/rules.php');
  expect(response.status()).toBe(404);
  const bar = await expectBar(page, 68);
  expect(await bar.getAttribute('data-place')).toBe('page');
  expect((await box(bar)).y).toBe(0);
  // Its footer has the theme's line, like every page's.
  await expect(page.locator('.powered-by > .theme-footer')).toHaveCount(1);
  expect(await axe(page)).toEqual([]);
});

test('the bar reaches the window\'s edge on every page, and a scrollbar moves neither its link nor a centred page', async ({ page }) => {
  await api(page);
  await theme(page);
  await page.setViewportSize({ width: 1440, height: 900 });
  const places = async (column) => page.evaluate((selector) => {
    const rect = (node) => node.getBoundingClientRect();
    const bar = [...document.querySelectorAll('.parent-bar')].find((node) => node.offsetParent !== null);
    const columnBox = selector === null ? null : rect(document.querySelector(selector));
    return {
      bar: [rect(bar).left, rect(bar).right],
      link: innerWidth - rect(bar.querySelector('.parent-bar-link')).right,
      left: columnBox === null ? null : columnBox.left,
    };
  }, column);
  for (const [path, shown, column] of [
    ['/?room_id=1', '#chat-shell', null],
    ['/notifications.php', '.account-shell', '.account-shell'],
    ['/search.php', '.message-search-shell', '.message-search-shell'],
    ['/account.php', '#account-shell', null],
    ['/rules.php', '.policy-page', '.policy-page'],
    // An error page: its body has padding, and the bar opens it edge to edge all the same.
    ['/no-such-page', 'main.status-page', null],
  ]) {
    await page.goto(path);
    await expect(page.locator(shown)).toBeVisible();
    await expect(visibleBars(page)).toHaveCount(1);
    expect((await box(visibleBars(page))).y, path).toBe(0);
    const short = await places(column);
    expect(short.bar, path).toEqual([0, 1440]);
    expect(short.link, path).toBeCloseTo(24, 0);
    if (column === null) continue;
    // Body padding takes the room a scrollbar would: no engine shows one in these runs.
    await page.evaluate(() => { document.body.style.boxSizing = 'border-box'; document.body.style.paddingRight = '15px'; });
    const long = await places(column);
    expect(long.link, path).toBeCloseTo(24, 0);
    expect(long.left, path).toBeCloseTo(short.left, 0);
  }
});

// ---- A theme with a frame for its bar (header.frame) ----

// Where the bar and its parts are. `scrollbar` is the room a scrollbar takes in this engine,
// which the bar keeps on every page: nothing where scrollbars lie over the page.
const framed = (page) => page.evaluate(() => {
  const rect = (node) => node.getBoundingClientRect();
  const bar = [...document.querySelectorAll('.parent-bar')].find((node) => node.offsetParent !== null);
  const room = bar.querySelector('.parent-bar-room');
  const image = rect(bar.querySelector('.parent-bar-mark img'));
  const link = rect(bar.querySelector('.parent-bar-link'));
  return {
    bar: { left: rect(bar).left, right: rect(bar).right, height: rect(bar).height },
    scrollbar: room.offsetWidth - room.clientWidth,
    mark: { left: image.left, top: image.top, height: image.height },
    link: { right: link.right, top: link.top, bottom: link.bottom },
  };
});
// The frame is centred in the window less a scrollbar's room, and fills it when it is narrower.
const frameEdges = (width, scrollbar) => {
  const room = width - scrollbar;
  return { mark: Math.max(FRAME.padding, (room - FRAME.width) / 2 + FRAME.padding), link: Math.min(room - FRAME.padding, (room + FRAME.width) / 2 - FRAME.padding) };
};

test('a frame: the mark and the link sit in the parent site\'s frame on every page, with or without a scrollbar', async ({ page }) => {
  test.setTimeout(180_000);
  await api(page);
  await theme(page, { frame: true });
  for (const width of [1100, 1280, 1920]) {
    await page.setViewportSize({ width, height: 900 });
    for (const [path, shown] of [
      ['/?room_id=1', '#chat-shell'],
      ['/notifications.php', '.account-shell'],
      ['/account.php', '#account-shell'],
      ['/rules.php', '.policy-page'],
      ['/no-such-page', 'main.status-page'],
    ]) {
      const where = `${path} at ${width}`;
      await page.goto(path);
      await expect(page.locator(shown)).toBeVisible();
      await expect(visibleBars(page)).toHaveCount(1);
      const short = await framed(page);
      const want = frameEdges(width, short.scrollbar);
      // The bar's ground and line reach the window's edge; the frame keeps a scrollbar's room.
      expect(short.bar, where).toEqual({ left: 0, right: width, height: 2 * FRAME.top + 48 + 1 });
      expect(short.mark.left, where).toBeCloseTo(want.mark, 1);
      expect(short.mark.top, where).toBeCloseTo(FRAME.top, 1);
      expect(short.mark.height, where).toBeCloseTo(48, 1);
      expect(short.link.right, where).toBeCloseTo(want.link, 1);
      // Body padding takes the room a page's scrollbar would: no engine shows one in these runs.
      await page.evaluate(() => { document.body.style.boxSizing = 'border-box'; document.body.style.paddingRight = '15px'; });
      const long = await framed(page);
      expect(long.bar.right, where).toBe(width - 15);
      expect(long.mark.left, where).toBeCloseTo(short.mark.left, 1);
      expect(long.link.right, where).toBeCloseTo(short.link.right, 1);
      expect(await page.evaluate(() => document.documentElement.scrollWidth), where).toBeLessThanOrEqual(width);
    }
  }
});

test('a frame in a room: bar plus shell are exactly one viewport, and both links keep their targets and focus rings', async ({ page }) => {
  await api(page);
  await theme(page, { frame: true });
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/?room_id=1');
  await expect(page.locator('#chat-shell')).toBeVisible();
  const height = 2 * FRAME.top + 48 + 1;
  const bar = await expectBar(page, height);
  expect(await bar.getAttribute('data-place')).toBe('shell');

  const shell = await box(page.locator('#chat-shell'));
  expect(shell.y).toBeCloseTo(height, 0);
  expect(shell.y + shell.height).toBeCloseTo(860, 0);
  expect((await box(page.locator('#app-nav'))).height).toBeCloseTo(860 - height, 0);
  expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThanOrEqual(860);

  // The bar clips what leaves it, so each link's focus ring (3px, 3px away) must fit inside.
  const barBox = await box(bar);
  await page.keyboard.press('Tab');
  await expect(page.locator('.skip-link')).toBeFocused();
  for (const name of ['Harbour Collective', 'Programme']) {
    await page.keyboard.press('Tab');
    const link = bar.getByRole('link', { name });
    await expect(link).toBeFocused();
    const linkBox = await box(link);
    expect(linkBox.y - barBox.y, name).toBeGreaterThanOrEqual(6);
    expect(barBox.y + barBox.height - 1 - (linkBox.y + linkBox.height), name).toBeGreaterThanOrEqual(6);
    expect(linkBox.x, name).toBeGreaterThanOrEqual(6);
  }
  expect(await axe(page)).toEqual([]);
});

test('a frame on the sign-in page and on a phone: the smaller mark keeps its distance from the top', async ({ page }) => {
  await api(page, { user: null });
  await theme(page, { frame: true });
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  const wideHeight = 2 * FRAME.top + 48 + 1;
  const narrowHeight = 2 * FRAME.top + FRAME.narrowMark + 1;
  const bar = await expectBar(page, wideHeight);
  expect(await bar.getAttribute('data-place')).toBe('auth');
  let places = await framed(page);
  expect(places.mark.left).toBeCloseTo(frameEdges(1280, places.scrollbar).mark, 1);
  expect(places.mark.top).toBeCloseTo(FRAME.top, 1);
  // The sign-in screen takes the viewport less the bar.
  expect((await box(page.locator('#auth-shell'))).height).toBeGreaterThanOrEqual(860 - wideHeight - 1);
  expect(await axe(page)).toEqual([]);

  // One pixel above the narrow width the mark is still 48px; at it, 40px, as far from the top.
  await page.setViewportSize({ width: 601, height: 800 });
  await expectBar(page, wideHeight);
  await page.setViewportSize({ width: 600, height: 800 });
  await expectBar(page, narrowHeight);
  await page.setViewportSize({ width: 390, height: 800 });
  await expectBar(page, narrowHeight);
  places = await framed(page);
  expect(places.mark).toEqual({ left: FRAME.padding, top: FRAME.top, height: FRAME.narrowMark });
  expect(places.link.right).toBeCloseTo(390 - places.scrollbar - FRAME.padding, 1);
  // The 44px links and their focus rings still fit the lower bar.
  expect(places.link.top).toBeGreaterThanOrEqual(6);
  expect(narrowHeight - 1 - places.link.bottom).toBeGreaterThanOrEqual(6);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  expect(await axe(page)).toEqual([]);
});

test('a frame never makes the bar lower than its links need, and the bar grows with the reader\'s text size', async ({ page }) => {
  await api(page, { user: null });
  await theme(page, { frame: true, linkLabel: 'Programme and timetables' });
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  // The least a frame can ask for: 8px above a 32px mark. The bar keeps 56px for its 44px links
  // and their focus rings (3px, 3px away), plus its line; the mark sits in the middle.
  // Through the CSSOM: the pages' policy allows no inline style sheet.
  await page.evaluate(() => {
    document.documentElement.style.setProperty('--parent-mark-top', '8px');
    document.documentElement.style.setProperty('--parent-mark-height', '32px');
  });
  await expectBar(page, 57);
  let places = await framed(page);
  expect(places.mark.top).toBeCloseTo(12, 1);
  expect(places.mark.height).toBeCloseTo(32, 1);
  expect(places.link.top).toBeGreaterThanOrEqual(6);
  expect(56 - places.link.bottom).toBeGreaterThanOrEqual(6);

  // Twice the text size (a reader's setting): the bar is 3.25rem, as the plain bar on a phone,
  // so the link, which wraps onto a second line now, still fits with its focus ring.
  await page.setViewportSize({ width: 600, height: 800 });
  await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
  await expect(visibleBars(page)).toHaveCount(1);
  expect((await box(visibleBars(page))).height).toBeCloseTo(104, 0);
  places = await framed(page);
  expect(places.link.bottom - places.link.top).toBeGreaterThan(44);
  expect(places.link.top).toBeGreaterThanOrEqual(6);
  expect(103 - places.link.bottom).toBeGreaterThanOrEqual(6);
  expect((await box(page.locator('#auth-shell'))).y).toBeCloseTo(104, 0);
});

test('a frame on a phone in the app: the bar shows over the room list and hides in an open conversation', async ({ page }) => {
  await api(page);
  await theme(page, { frame: true });
  await page.setViewportSize({ width: 390, height: 800 });
  await page.goto('/');
  await expect(page.locator('#chat-shell')).toHaveAttribute('data-stack', 'list');
  const height = 2 * FRAME.top + FRAME.narrowMark + 1;
  await expectBar(page, height);
  expect((await box(page.locator('#chat-shell'))).y).toBeCloseTo(height, 0);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
  expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThanOrEqual(800);
  expect(await axe(page)).toEqual([]);

  await page.goto('/?room_id=1');
  await expect(page.locator('#chat-shell')).toHaveAttribute('data-stack', 'conversation');
  await expect(visibleBars(page)).toHaveCount(0);
  expect(await token(page, '--parent-bar')).toBe('0px');
  expect((await box(page.locator('#chat-shell'))).y).toBe(0);
  expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThanOrEqual(800);
});

test('a frame with a long header link at 320 px: the mark gives way and never runs under the link', async ({ page }) => {
  const label = 'Programme and timetables';
  await api(page, { user: null });
  await theme(page, { linkLabel: label, frame: true });
  await page.setViewportSize({ width: 320, height: 740 });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  const bar = visibleBars(page);
  const mark = await box(bar.locator('.parent-bar-mark'));
  const image = await box(bar.locator('.parent-bar-mark img'));
  const link = await box(bar.getByRole('link', { name: label }));
  expect(mark.x + mark.width).toBeLessThanOrEqual(link.x);
  expect(image.x + image.width).toBeLessThanOrEqual(link.x);
  const barBox = await box(bar);
  expect(mark.width).toBeGreaterThanOrEqual(44);
  expect(link.height).toBeGreaterThanOrEqual(44);
  expect(link.x + link.width).toBeLessThanOrEqual(320);
  expect(link.y).toBeGreaterThanOrEqual(barBox.y);
  expect(link.y + link.height).toBeLessThanOrEqual(barBox.y + barBox.height);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
});

test('forced colours: the bar has its CanvasText edge, the mark its alt text, and axe passes', async ({ page, browserName }) => {
  test.skip(browserName === 'webkit', 'WebKit only flips the media query (see the forced-colours helper).');
  await api(page);
  await theme(page);
  await storeDark(page);
  await page.emulateMedia({ forcedColors: 'active' });
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/?room_id=1');
  await expect(page.locator('#chat-shell')).toBeVisible();
  const bar = await expectBar(page, 68);
  const edge = await bar.evaluate((node) => {
    const style = getComputedStyle(node);
    const probe = document.createElement('span');
    probe.style.color = 'CanvasText';
    document.body.append(probe);
    const canvasText = getComputedStyle(probe).color;
    probe.remove();
    return { style: style.borderBottomStyle, width: style.borderBottomWidth, colour: style.borderBottomColor, canvasText };
  });
  expect(edge.style).toBe('solid');
  expect(edge.width).toBe('1px');
  expect(edge.colour).toBe(edge.canvasText);
  await expect(bar.getByRole('img', { name: 'Harbour Collective' })).toBeVisible();
  expect(await forcedColorsAxe(page)).toEqual([]);
});
