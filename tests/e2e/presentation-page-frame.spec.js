import { expect, test } from '@playwright/test';
import { STEWARDING } from './support/stewarding.js';

// The frame every signed-in page shares: the navigation stays while the next page loads,
// titles start at one place, the footer ends at one place, and a page with little on it
// doesn't scroll. Presentation only: real templates and modules against intercepted API
// responses.
const member = { id: 1, username: 'Jamie', roles: ['super_admin'], session_version: 1 };
const stewarding = STEWARDING.with(STEWARDING.superAdmin, { direct_message_inspection: true });
const room = {
  id: 1, key: 'room-1', name: 'The living room', unread_count: 0, last_read_message_id: 3, visibility: 'public',
  member_role: 'member', minimum_age: 0, inactivity_timeout_seconds: 0, info_line: 'Everyday talk.', guest_access: 'read_write',
};
const messages = [1, 2, 3].map((id) => ({
  id, room_id: 1, sender_id: 2, username: 'Rowan', body: `A message with quite a few words in it, number ${id}`, type: 'text', deleted: false,
  mentions: [], reactions: [], reply_to: null, attachment: null, created_at: `2026-10-04T10:0${id}:00Z`,
}));
const privacy = { direct_messages: { admin_inspection_enabled: true, admin_inspection_role: 'super_admin' } };

async function fixture(page, { user = member, unread = 0, session = null } = {}) {
  const state = { user, stewarding };
  // The "new look" note sits above the Rooms page until it is dismissed, and moves it down.
  await page.addInitScript(() => localStorage.setItem('chitchat-new-look-seen', '1'));
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    if (path === 'events/stream.php') return route.fulfill({ contentType: 'text/event-stream', body: 'retry: 600000\n\n' });
    if (path === 'avatars/show.php') return route.fulfill({ status: 404, body: '' });
    if (path === 'session.php') {
      if (session) await session();
      return route.fulfill({ json: { user: state.user, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], privacy, stewarding: state.user ? state.stewarding : null } });
    }
    if (path === 'logout.php') state.user = null;
    const responses = {
      'rooms/list.php': { rooms: [room] },
      'rooms/messages.php': { messages },
      'rooms/message-mutations.php': { messages: [] },
      'attachments/metadata.php': { attachments: [] },
      'presence/heartbeat.php': { presence: { room_id: 1, expired: false } },
      'rooms/presence.php': { users: [] },
      'rooms/mentionable-users.php': { users: [] },
      'rooms/pings.php': { pings: [] },
      'rooms/read.php': { last_read_message_id: 3 },
      'account/notifications/list.php': { notifications: [], unread_count: unread },
      'direct-messages/conversations.php': { conversations: [] },
      'moderation/cases.php': { cases: [], has_more: false, next_before_id: null },
    };
    return route.fulfill({ json: responses[path] ?? {} });
  });
  return state;
}

const nav = (page) => page.getByRole('navigation', { name: 'Main' });
const box = (page, selector) => page.locator(selector).filter({ visible: true }).first().boundingBox();
const scrolls = (page) => page.evaluate(() => document.documentElement.scrollHeight - document.documentElement.clientHeight);

async function open(page, path, shell) {
  await page.goto(path);
  await expect(page.locator(shell)).toBeVisible();
  await expect(nav(page)).toBeVisible();
  await page.evaluate(() => document.fonts.ready);
}

test('the navigation stays while the next page waits for its session, with its counts, and the loading line moves nothing', async ({ page }) => {
  let release;
  const gate = { wait: null };
  await fixture(page, { unread: 4, session: () => gate.wait });
  await open(page, '/notifications.php', '#privacy-notifications-shell');
  await expect(nav(page).getByRole('link', { name: 'Activity, 4 unread' })).toBeVisible();
  for (const width of [1280, 390]) {
    await page.setViewportSize({ width, height: 800 });
    const before = await nav(page).boundingBox();
    gate.wait = new Promise((resolve) => { release = resolve; });
    await page.goto('/admin.php');
    await expect(page.locator('#admin-loading')).toBeVisible();
    await expect(nav(page)).toBeVisible();
    await expect(nav(page).getByRole('link', { name: 'Activity, 4 unread' })).toBeVisible();
    expect(await nav(page).boundingBox(), `${width}`).toEqual(before);
    expect(await scrolls(page), `${width}`).toBe(0);
    release();
    gate.wait = null;
    await expect(page.locator('#admin-shell')).toBeVisible();
    await open(page, '/notifications.php', '#privacy-notifications-shell');
  }
});

test('a guest’s next page shows the guest’s navigation, and signing out forgets it', async ({ page }) => {
  // Without the fade between pages: Playwright's WebKit 27.2 on Windows crashes when a signed-out
  // front page shows itself during it, with or without the code tested here.
  await page.emulateMedia({ reducedMotion: 'reduce' });
  const gate = { wait: null };
  const state = await fixture(page, { session: () => gate.wait });
  await open(page, '/account.php', '#you-list');
  const kept = () => page.evaluate(() => window.sessionStorage.getItem('chitchat-shell'));
  expect(JSON.parse(await kept())).toMatchObject({ guest: false, steward: '/admin.php' });
  // Nothing about who is signed in.
  expect(await kept()).not.toContain('Jamie');

  let release;
  gate.wait = new Promise((resolve) => { release = resolve; });
  await page.evaluate(() => window.sessionStorage.setItem('chitchat-shell', JSON.stringify({ guest: true, steward: 'javascript:alert(1)' })));
  await page.goto('/account.php');
  await expect(nav(page).getByRole('link')).toHaveText(['Rooms', 'You']);
  // The session's answer is what counts.
  release();
  gate.wait = null;
  await expect(nav(page).getByRole('link', { name: 'Stewarding' })).toHaveAttribute('href', '/admin.php');
  await expect(nav(page).getByRole('link', { name: 'Direct' })).toBeVisible();

  await page.locator('#logout-button').click();
  await expect(page.locator('#auth-shell')).toBeVisible();
  await expect(page.locator('#app-nav')).toBeHidden();
  expect(state.user).toBeNull();
  expect(await kept()).toBeNull();
});

test('1280 px: titles and footers keep their places from page to page, and no short page scrolls', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await fixture(page);
  const at = {};
  for (const [path, shell, title] of [
    ['/', '#sidebar', '#rooms-heading'],
    ['/messages.php', '#dm-list-pane', '#dm-list-title'],
    ['/account.php', '#you-list', '#you-list-title'],
    ['/search.php', '#message-search-shell', 'h1'],
    ['/notifications.php', '#privacy-notifications-shell', 'h1'],
  ]) {
    await open(page, path, shell);
    const heading = await box(page, title);
    const footer = await box(page, '.powered-by');
    at[path] = { x: Math.round(heading.x), y: Math.round(heading.y), end: Math.round(footer.y + footer.height) };
    expect(await scrolls(page), path).toBe(0);
  }
  for (const [path, place] of Object.entries(at)) {
    expect(place.y, path).toBe(at['/'].y);
    expect(Math.abs(place.end - at['/'].end), path).toBeLessThanOrEqual(1);
    // Activity is a centred column; every other title starts at one line.
    if (path !== '/notifications.php') expect(place.x, path).toBe(at['/'].x);
  }
});

test('the Stewarding pages share one place for their navigation and title', async ({ page }) => {
  await fixture(page);
  for (const width of [1280, 390]) {
    await page.setViewportSize({ width, height: 900 });
    const places = [];
    for (const [path, shell] of [['/admin.php', '#admin-shell'], ['/moderation.php', '#moderation-shell'], ['/admin-messages.php', '#inspection-shell']]) {
      await open(page, path, shell);
      const pills = await box(page, '.steward-nav');
      const title = await box(page, 'main h1');
      places.push([pills.x, pills.y, title.x, title.y].map(Math.round));
    }
    expect(places[1], `${width}`).toEqual(places[0]);
    expect(places[2], `${width}`).toEqual(places[0]);
  }
});

test.describe('phones', () => {
  test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

  test('the bottom bar is as tall as the room the page keeps for it, and the four tabs’ footers end just above it', async ({ page }) => {
    await fixture(page);
    for (const [path, shell] of [['/', '#sidebar'], ['/messages.php', '#dm-list-pane'], ['/notifications.php', '#privacy-notifications-shell'], ['/account.php', '#you-list']]) {
      await open(page, path, shell);
      const bar = await nav(page).boundingBox();
      const kept = await page.locator('.app-frame').evaluate((frame) => parseFloat(getComputedStyle(frame).paddingBottom));
      // (One pixel more: the bar's own line.)
      expect(bar.height - kept, path).toBeLessThanOrEqual(1);
      expect(bar.height - kept, path).toBeGreaterThanOrEqual(0);
      const footer = await box(page, '.powered-by');
      expect(Math.round(844 - kept - footer.y - footer.height), path).toBe(16);
      expect(await scrolls(page), path).toBe(0);
    }
  });

  for (const width of [320, 390]) {
    test(`${width} px: the emoji picker stays inside the window`, async ({ page }) => {
      await page.setViewportSize({ width, height: 760 });
      await fixture(page);
      await open(page, '/', '#sidebar');
      await page.locator('#room-list .room-button').first().click();
      await page.locator('#emoji-button').click();
      const picker = await box(page, '.emoji-picker');
      expect(picker.x).toBeGreaterThanOrEqual(0);
      expect(picker.x + picker.width).toBeLessThanOrEqual(width);
    });
  }
});

test('390 px: the search for people follows Administration’s heading without a hole', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await fixture(page);
  await open(page, '/admin.php', '#admin-shell');
  const words = await box(page, '.panel-heading > div');
  const form = await box(page, '.panel-heading form');
  expect(form.y - words.y - words.height).toBeLessThanOrEqual(16);
});

test('Activity with nothing new: the words and the way back are centred under the drawing, which holds together', async ({ page }) => {
  await fixture(page);
  for (const width of [1280, 390]) {
    await page.setViewportSize({ width, height: 844 });
    await open(page, '/notifications.php', '#privacy-notifications-empty');
    const at = await page.locator('#privacy-notifications-empty').evaluate((node) => {
      const middle = (box) => (box.left + box.right) / 2;
      return {
        whole: middle(node.getBoundingClientRect()),
        parts: [...node.children].map((child) => middle(child.getBoundingClientRect())),
        // The bubble and its dot are pseudo-elements: where the grid puts both.
        drawing: getComputedStyle(node).justifyItems,
      };
    });
    for (const part of at.parts) expect(part).toBeCloseTo(at.whole, 0);
    expect(at.drawing).toBe('center');
  }
});

test('Direct offers “More actions” only with a conversation chosen', async ({ page }) => {
  await fixture(page);
  await open(page, '/messages.php', '#dm-list-pane');
  await expect(page.locator('#dm-empty-state')).toBeVisible();
  await expect(page.locator('#dm-more-toggle')).toBeHidden();
});

test('the exact time under someone else’s message is a chip, not a bar across the bubble', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 900 });
  await fixture(page);
  await open(page, '/', '#sidebar');
  const bubble = page.locator('#message-list article.message').nth(1).locator('.message-bubble');
  await bubble.hover();
  const chip = bubble.locator('.message-time');
  await expect.poll(async () => (await chip.boundingBox()).width).toBeGreaterThan(20);
  expect((await chip.boundingBox()).width).toBeLessThan((await bubble.boundingBox()).width / 2);
});
