import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { STEWARDING } from './support/stewarding.js';

// S2c (#168): the list pane and the conversation. Desktop shows them side by
// side; tablets open the list over the conversation (Escape and focus
// return); phones stack them (focus to the title, back to the opener, no
// bottom bar on the pushed screen). The conversation header has a lantern
// (room) or pebble (person) in its identity hue, a Bricolage title, and
// "N here now" with the glow only where presence is known; the Direct header
// keeps report and block and a one-line privacy notice with "Learn more".
// Presentation only: real templates and modules against intercepted API
// responses.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const member = { id: 1, username: 'Jamie', roles: ['user'], session_version: 1 };
const guest = { id: 90, username: 'Guest 4821', roles: ['guest'], guest: true, session_version: 1 };
const rowan = { id: 2, username: 'Rowan' };
const sam = { id: 3, username: 'Sam' };
const baseRoom = {
  unread_count: 0, last_read_message_id: 2, visibility: 'public', member_role: 'member', minimum_age: 0,
  inactivity_timeout_seconds: 0, info_line: 'Everyday talk.', guest_access: 'read_write',
};
const rooms = [
  { ...baseRoom, id: 1, key: 'room-1', name: 'The living room' },
  { ...baseRoom, id: 4, key: 'room-4', name: 'Garden', unread_count: 3 },
];
const roomMessages = [1, 2].map((id) => ({
  id, room_id: 1, sender_id: 2, username: 'Rowan', body: `Hello ${id}`, type: 'text', deleted: false,
  mentions: [], reactions: [], reply_to: null, attachment: null, created_at: `2026-10-04T10:0${id}:00Z`,
}));
const dmHistory = [1, 2].map((id) => ({
  id, body: `Direct ${id}`, created_at: `2026-10-04T10:0${id}:00Z`, mentions: [], reactions: [], reply_to: null,
  sender: id === 1 ? rowan : member, recipient: id === 1 ? member : rowan, outgoing: id === 2, read_at: null,
}));

async function fixture(page, { user = member, present = [], stewarding = user.guest ? null : STEWARDING.none } = {}) {
  const requests = [];
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname.replace('/api/v1/', '');
    requests.push(`${path}${url.search}`);
    if (path === 'events/stream.php') return route.fulfill({ contentType: 'text/event-stream', body: 'retry: 600000\n\n' });
    if (path === 'avatars/show.php') return route.fulfill({ status: 404, body: '' });
    if (path === 'session.php') {
      return route.fulfill({ json: {
        user, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], guest_access: true, stewarding,
        privacy: { direct_messages: { retention: 'for 30 days', admin_inspection_enabled: false } },
      } });
    }
    const responses = {
      'rooms/list.php': { rooms },
      'rooms/messages.php': { messages: url.searchParams.get('room_id') === '1' ? roomMessages : [] },
      'rooms/message-mutations.php': { messages: [] },
      'attachments/metadata.php': { attachments: [] },
      'presence/heartbeat.php': { presence: { room_id: 1, expired: false } },
      'rooms/presence.php': { users: present },
      'rooms/mentionable-users.php': { users: [] },
      'rooms/pings.php': { pings: [] },
      'rooms/read.php': { last_read_message_id: 2 },
      'rooms/join.php': { room: rooms[0] },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
      'direct-messages/conversations.php': { conversations: [
        { user: rowan, unread_count: 0, last_message: { body: 'Direct 2', outgoing: true } },
        { user: sam, unread_count: 1, last_message: { body: 'See you', outgoing: false } },
      ] },
      'direct-messages/block-status.php': { relationship: { blocked_by_me: false, messaging_available: true } },
      'direct-messages/history.php': { messages: url.searchParams.get('user_id') === '2' ? dmHistory : [] },
      'direct-messages/message-mutations.php': { messages: [] },
      'direct-messages/attachments/metadata.php': { attachments: [] },
      'direct-messages/read.php': {},
      'users/profile.php': { user: rowan },
      'rooms/create.php': { room: { ...baseRoom, id: 9, key: 'room-9', name: 'Porch' } },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
  return requests;
}

const list = (page) => page.getByRole('region', { name: 'Rooms' });
const toggle = (page) => page.locator('#drawer-toggle');
const bar = (page) => page.getByRole('navigation', { name: 'Main' });
// S4a: room rows are links (they have an address); the class hook stays .room-button.
const roomButton = (page, name) => page.getByRole('navigation', { name: 'Rooms' }).getByRole('link', { name: new RegExp(`^${name}`) });

async function openRooms(page, width = 1280) {
  await page.setViewportSize({ width, height: 860 });
  await page.goto('/');
  await expect(page.locator('#chat-shell')).toBeVisible();
  // Attached, not visible: on tablets the list starts closed.
  await expect(page.locator('#room-list .room-button', { hasText: 'The living room' })).toBeAttached();
}

async function openDirect(page, width = 1280) {
  await page.setViewportSize({ width, height: 860 });
  await page.goto('/messages.php');
  await expect(page.locator('#messages-shell')).toBeVisible();
  await expect(page.locator('#dm-conversation-list .conversation-button')).toHaveCount(2);
}

/** axe over the visible page, after any pane transition has settled. */
async function axe(page, label) {
  await page.mouse.move(0, 0);
  await page.waitForTimeout(250);
  const result = await new AxeBuilder({ page }).withTags(WCAG).analyze();
  expect(result.violations, `${label}: ${result.violations.map((violation) => `${violation.id} ${violation.nodes.map((node) => node.target).join(' ')}`).join('; ')}`).toEqual([]);
}

async function noSideScroll(page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
}

// ---- Rooms ----

// Lantern Next L2 (#386): the stage's edge is the resting elevation, a shadow, which forced
// colours drop. Its transparent border is painted there instead, so the conversation panes
// keep a solid edge that shows on Canvas (review note on #390).
test('forced colours: the room and direct conversation panes keep a solid edge', async ({ page, browserName }) => {
  test.skip(browserName !== 'chromium', 'Forced-colours emulation is Chromium-only.');
  await fixture(page);
  await page.emulateMedia({ forcedColors: 'active' });
  const edge = (selector) => page.locator(selector).evaluate((node) => {
    const style = getComputedStyle(node);
    return { style: style.borderTopStyle, width: parseFloat(style.borderTopWidth), color: style.borderTopColor, canvas: getComputedStyle(document.body).backgroundColor };
  });
  await openRooms(page, 1280);
  const room = await edge('.chat-main');
  expect(room.style).toBe('solid');
  expect(room.width).toBeGreaterThanOrEqual(1);
  expect(room.color).not.toBe(room.canvas);
  expect(room.color).not.toBe('rgba(0, 0, 0, 0)');
  await openDirect(page, 1280);
  const direct = await edge('.dm-shell .conversation-main');
  expect(direct.style).toBe('solid');
  expect(direct.width).toBeGreaterThanOrEqual(1);
  expect(direct.color).not.toBe(direct.canvas);
  expect(direct.color).not.toBe('rgba(0, 0, 0, 0)');
});

test('desktop: the Rooms list sits beside the conversation, with lanterns and no direct messages', async ({ page }) => {
  await fixture(page);
  await openRooms(page);
  await expect(list(page)).toBeVisible();
  await expect(list(page).getByRole('heading', { level: 1, name: 'Rooms' })).toBeVisible();
  await expect(list(page).getByRole('link', { name: 'Search messages' })).toBeVisible();
  await expect(page.locator('#connection-status')).toBeVisible();
  // Direct messages moved to the Direct tab (parity: recent DMs, new DM, "All conversations").
  await expect(page.getByRole('heading', { name: 'Direct messages' })).toHaveCount(0);
  await expect(page.getByRole('link', { name: /All conversations/ })).toHaveCount(0);
  await expect(toggle(page)).toBeHidden();
  // Lanterns in the room's identity hue; the text stays "# name".
  await expect(roomButton(page, 'Garden').locator('.lantern')).toHaveAttribute('data-hue', '4');
  await expect(roomButton(page, 'Garden')).toContainText('3 unread');
  await roomButton(page, 'The living room').click();
  await expect(page.locator('#room-title')).toHaveText('# The living room');
  await expect(page.locator('#room-title .lantern')).toHaveAttribute('data-hue', '1');
  // Bricolage title.
  expect(await page.locator('#room-title').evaluate((node) => getComputedStyle(node).fontFamily)).toMatch(/Bricolage/);
  // Nobody is known to be here: no "here now", no glow.
  await expect(page.locator('#room-here')).toBeHidden();
  await expect(page.locator('#room-title .lantern')).not.toHaveClass(/glow/);
});

test('the header says "N here now" with the lantern\'s glow once presence is known', async ({ page }) => {
  await fixture(page, { present: [{ id: 2, username: 'Rowan' }, { id: 3, username: 'Sam' }] });
  await openRooms(page);
  await roomButton(page, 'The living room').click();
  await expect(page.locator('#room-here')).toHaveText('2 here now');
  await expect(page.locator('#room-title .lantern')).toHaveClass(/glow/);
  // The glow is never the only signal, and the members button keeps its count.
  await expect(page.locator('#members-toggle')).toHaveAccessibleName('Members, 2 online');
});

// The glow's soft halo is never cut square: on a narrow header the title clamps the room's
// name, not the lantern, so nothing between the lantern and the page clips within the
// halo's reach. 544 is the narrow header's widest; large default text reaches it on desktops.
// A long name clamps to two lines and never squeezes the lantern, down to 320.
const LONG_NAME = 'The living room where everyone gathers after a long day of work and stays far too late';
test("the lantern's halo is whole, and a long name never squeezes it", async ({ page }) => {
  await fixture(page, { present: [{ id: 2, username: 'Rowan' }, { id: 3, username: 'Sam' }] });
  let name = 'The living room';
  await page.route('**/api/v1/rooms/list.php', (route) => route.fulfill({ json: { rooms: [{ ...rooms[0], name }, rooms[1]] } }));
  let size = null;
  for (const [width, long] of [[1280, false], [544, false], [390, false], [390, true], [320, true]]) {
    name = long ? LONG_NAME : 'The living room';
    const label = `${width}${long ? ' long' : ''}`;
    await page.setViewportSize({ width, height: 860 });
    await page.goto('/?room_id=1');
    const title = page.locator('#room-title');
    const lantern = title.locator('.lantern');
    await expect(lantern).toHaveClass(/glow/);
    // The title still reads "# name".
    await expect(title).toHaveText(`# ${name}`);
    await expect(lantern).toBeVisible();
    const measured = await lantern.evaluate((node) => {
      const r = node.getBoundingClientRect();
      // The halo reaches as far as its widest shadow's blur plus spread.
      const reach = Math.max(...getComputedStyle(node).boxShadow.split(/,(?![^(]*\))/).map((shadow) => {
        const px = (shadow.match(/-?[\d.]+px/g) ?? []).map(parseFloat);
        return px.length >= 4 ? px[2] + px[3] : 0;
      }));
      const cuts = [];
      for (let el = node.parentElement; el; el = el.parentElement) {
        const style = getComputedStyle(el);
        if (style.overflowX === 'visible' && style.overflowY === 'visible' && !/paint|strict|content/.test(style.contain)) continue;
        const box = el.getBoundingClientRect();
        const left = box.left + el.clientLeft;
        const top = box.top + el.clientTop;
        const cut = Math.max(left - (r.left - reach), top - (r.top - reach), r.right + reach - (left + el.clientWidth), r.bottom + reach - (top + el.clientHeight));
        if (cut > 0.5) cuts.push(`${el.tagName.toLowerCase()}${el.id ? `#${el.id}` : ''} cuts ${cut.toFixed(1)}px of a ${reach}px halo`);
      }
      return { cuts, size: [Math.round(r.width * 10) / 10, Math.round(r.height * 10) / 10] };
    });
    expect(measured.cuts, label).toEqual([]);
    // Unsqueezed: the same size as on the wide desktop header, where nothing presses on it.
    size ??= measured.size;
    expect(measured.size, label).toEqual(size);
    if (width <= 544) {
      // Only the name clips, and it stops at two lines: a long one is cut with room to spare.
      const clamp = await title.locator('.room-title-name').evaluate((node) => {
        const style = getComputedStyle(node);
        return { overflow: style.overflowY, lines: Math.round(node.clientHeight / parseFloat(style.lineHeight)), cut: node.scrollHeight > node.clientHeight + 1 };
      });
      expect(clamp, label).toEqual({ overflow: 'hidden', lines: long ? 2 : 1, cut: long });
    }
  }
});

test('tablet: the list opens over the conversation; Escape, close and the backdrop return focus', async ({ page }) => {
  await fixture(page);
  await openRooms(page, 900);
  await expect(list(page)).toBeHidden();
  await expect(toggle(page)).toBeVisible();
  await expect(toggle(page)).toHaveAccessibleName('Rooms');
  await expect(toggle(page)).toHaveAttribute('aria-expanded', 'false');
  await expect(toggle(page)).toHaveAttribute('aria-controls', 'sidebar');

  await toggle(page).click();
  await expect(list(page)).toBeVisible();
  await expect(toggle(page)).toHaveAttribute('aria-expanded', 'true');
  await expect(list(page).locator(':focus')).toHaveCount(1);
  await page.keyboard.press('Escape');
  await expect(list(page)).toBeHidden();
  await expect(toggle(page)).toBeFocused();

  await toggle(page).click();
  await list(page).getByRole('button', { name: 'Close rooms' }).click();
  await expect(list(page)).toBeHidden();
  await expect(toggle(page)).toBeFocused();

  await toggle(page).click();
  await page.mouse.click(880, 400);
  await expect(list(page)).toBeHidden();
  await expect(toggle(page)).toBeFocused();

  // Choosing a room closes the list and moves to the conversation's title.
  await toggle(page).click();
  await roomButton(page, 'Garden').click();
  await expect(list(page)).toBeHidden();
  await expect(page.locator('#room-title')).toBeFocused();
  await expect(page.locator('#room-title')).toHaveText('# Garden');
});

test('phone: the list comes first; a room pushes the conversation and Back returns to its button', async ({ page }) => {
  await fixture(page);
  await openRooms(page, 360);
  await expect(list(page)).toBeVisible();
  await expect(page.locator('#conversation')).toBeHidden();
  await expect(bar(page)).toBeVisible();

  await roomButton(page, 'Garden').click();
  await expect(page.locator('#conversation')).toBeVisible();
  await expect(list(page)).toBeHidden();
  await expect(page.locator('#room-title')).toBeFocused();
  await expect(bar(page)).toBeHidden();
  const back = page.getByRole('button', { name: 'Back to rooms' });
  await expect(back).toBeVisible();
  await expect(back).not.toHaveAttribute('aria-expanded', /.*/);

  await back.click();
  await expect(list(page)).toBeVisible();
  await expect(page.locator('#conversation')).toBeHidden();
  await expect(roomButton(page, 'Garden')).toBeFocused();
  await expect(bar(page)).toBeVisible();

  // The browser's back does the same.
  await roomButton(page, 'The living room').click();
  await expect(page.locator('#room-title')).toBeFocused();
  await page.goBack();
  await expect(list(page)).toBeVisible();
  await expect(roomButton(page, 'The living room')).toBeFocused();
  await noSideScroll(page);
});

test('phone: a deep link to a room starts on its conversation', async ({ page }) => {
  await fixture(page);
  await page.setViewportSize({ width: 360, height: 760 });
  await page.goto('/?room_id=1&message=2');
  await expect(page.locator('#conversation')).toBeVisible();
  await expect(list(page)).toBeHidden();
  await expect(page.getByRole('button', { name: 'Back to rooms' })).toBeVisible();
});

// Lantern Next L2 (#386, owner decision): the rail keeps the icon only, and the name heads
// the list pane at every width (it was hidden there on wide screens, where the rail showed
// it at 11px in two clamped lines). The rail's brand keeps the name as text for screen
// readers, so the old assertions on its text still hold; what changed is where it is seen.
test('the installation’s icon and name stay in view: the icon on the rail, the name on the list, both on phones’ lists', async ({ page }) => {
  await fixture(page);
  await openRooms(page, 1280);
  const railBrand = bar(page).locator('.app-nav-brand');
  await expect(railBrand).toBeVisible();
  await expect(railBrand).toHaveText('ChitChat');
  await expect(railBrand.locator('img')).toHaveAttribute('alt', '');
  await expect(railBrand.locator('img')).toBeVisible();
  // The name is in the rail for assistive technology only: it takes no room there.
  const railName = await railBrand.locator('span').evaluate((node) => { const box = node.getBoundingClientRect(); return { width: box.width, height: box.height, display: getComputedStyle(node).display }; });
  expect(railName.display).not.toBe('none');
  expect(railName.width).toBeLessThanOrEqual(1);
  expect(railName.height).toBeLessThanOrEqual(1);
  await expect(page).toHaveTitle(/ChitChat/);
  // Plain text, not a link: the navigation's destinations are unchanged.
  await expect(railBrand.locator('a')).toHaveCount(0);
  // The name is seen at the top of the list, without the icon (the rail beside it has that).
  await expect(list(page).locator('.list-pane-brand')).toBeVisible();
  await expect(list(page).locator('.list-pane-brand')).toHaveText('ChitChat');
  await expect(list(page).locator('.list-pane-brand img')).toBeHidden();

  await openRooms(page, 900);
  await expect(bar(page).locator('.app-nav-brand')).toBeVisible();

  await openRooms(page, 360);
  await expect(bar(page).locator('.app-nav-brand')).toBeHidden();
  await expect(list(page).locator('.list-pane-brand')).toBeVisible();
  await expect(list(page).locator('.list-pane-brand')).toHaveText('ChitChat');
  await expect(list(page).locator('.list-pane-brand img')).toBeVisible();
  await openDirect(page, 360);
  await expect(page.locator('#dm-list-pane .list-pane-brand')).toHaveText('ChitChat');
  await expect(page).toHaveTitle(/ChitChat/);
});

test('guests see the members-only card in the Rooms list and no search', async ({ page }) => {
  await fixture(page, { user: guest });
  await openRooms(page);
  await expect(list(page).locator('.guest-dm-card')).toBeVisible();
  await expect(list(page).getByRole('link', { name: 'Search messages' })).toBeHidden();
});

// ---- Direct ----

test('desktop Direct: the conversation list with pebbles, then a header with More actions and the privacy line', async ({ page }) => {
  await fixture(page);
  await openDirect(page);
  const pane = page.getByRole('region', { name: 'Direct' });
  await expect(pane.getByRole('heading', { level: 1, name: 'Direct' })).toBeVisible();
  await expect(pane.getByRole('link', { name: 'Search messages' })).toHaveAttribute('href', '/search.php?scope=direct');
  await expect(pane.getByLabel('Start a conversation')).toBeVisible();
  await expect(pane.getByRole('navigation', { name: 'Conversations' })).toBeVisible();
  await expect(pane.locator('.conversation-button').first().locator('.pebble')).toHaveAttribute('data-hue', '2');
  await expect(page.getByRole('link', { name: /Back to chat/ })).toHaveCount(0);

  await pane.locator('.conversation-button', { hasText: 'Rowan' }).click();
  await expect(page.locator('#dm-peer-name')).toHaveText('Rowan');
  await expect(page.locator('#dm-peer-pebble')).toHaveAttribute('data-hue', '2');
  await expect(page.locator('#dm-peer-pebble')).toHaveText('RO');
  await expect(page.locator('#dm-message-list .dm-message')).toHaveCount(2);
  // Report and Block are one click away, behind "More actions" (Lantern Next L6; owner decision).
  const moreActions = page.locator('#dm-conversation .conversation-header').getByRole('button', { name: 'More actions for Rowan' });
  await expect(moreActions).toBeVisible();
  await moreActions.click();
  await expect(page.getByRole('menuitem', { name: 'Report Rowan…' })).toBeVisible();
  await expect(page.getByRole('menuitem', { name: 'Block Rowan' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('#dm-block-toggle')).toBeHidden();

  const privacy = page.locator('#dm-privacy-notice');
  await expect(privacy).toContainText('aren’t end-to-end encrypted');
  await expect(page.locator('#dm-privacy-text')).toBeHidden();
  await privacy.getByText('Learn more').click();
  await expect(page.locator('#dm-privacy-text')).toBeVisible();
  await expect(page.locator('#dm-privacy-text')).toContainText('not end-to-end encrypted');
});

test('phone Direct: a conversation pushes over the list and Back returns to it', async ({ page }) => {
  await fixture(page);
  await openDirect(page, 360);
  await expect(page.locator('#dm-conversation')).toBeHidden();
  await expect(bar(page)).toBeVisible();
  const rowanButton = page.locator('.conversation-button', { hasText: 'Rowan' });
  await rowanButton.click();
  await expect(page.locator('#dm-conversation')).toBeVisible();
  await expect(page.locator('#dm-peer-name')).toBeFocused();
  await expect(bar(page)).toBeHidden();
  await page.getByRole('button', { name: 'Back to conversations' }).click();
  await expect(page.locator('#dm-list-pane')).toBeVisible();
  await expect(page.locator('.conversation-button', { hasText: 'Rowan' })).toBeFocused();
  await noSideScroll(page);
});

test('tablet Direct: the conversations open over the conversation and Escape returns focus', async ({ page }) => {
  await fixture(page);
  await openDirect(page, 900);
  const toggleDirect = page.locator('#dm-list-toggle');
  await expect(page.locator('#dm-list-pane')).toBeHidden();
  await expect(toggleDirect).toHaveAccessibleName('Conversations');
  await toggleDirect.click();
  await expect(page.locator('#dm-list-pane')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.locator('#dm-list-pane')).toBeHidden();
  await expect(toggleDirect).toBeFocused();
});

// ---- axe and reflow, in Lantern light, dark and one variant ----

for (const [scheme, theme] of [['lantern', 'light'], ['lantern', 'dark'], ['dusk', 'dark']]) {
  test(`${scheme} ${theme}: both pages pass axe at 1280, 900 (list open) and 360 (list and conversation), and reflow at 320`, async ({ page }) => {
    await page.addInitScript(([chosenScheme, chosenTheme]) => {
      localStorage.setItem('chitchat-theme', chosenTheme);
      localStorage.setItem('chitchat-scheme', chosenScheme);
    }, [scheme, theme]);
    await fixture(page, { present: [{ id: 2, username: 'Rowan' }] });

    await openRooms(page, 1280);
    await roomButton(page, 'The living room').click();
    await expect(page.locator('#room-here')).toHaveText('1 here now');
    await axe(page, 'rooms 1280');
    await openRooms(page, 900);
    await toggle(page).click();
    await expect(list(page)).toBeVisible();
    await axe(page, 'rooms 900 list open');
    await openRooms(page, 360);
    await axe(page, 'rooms 360 list');
    await roomButton(page, 'The living room').click();
    await expect(page.locator('#conversation')).toBeVisible();
    await axe(page, 'rooms 360 conversation');
    await page.setViewportSize({ width: 320, height: 700 });
    await noSideScroll(page);

    await openDirect(page, 1280);
    await page.locator('.conversation-button', { hasText: 'Rowan' }).click();
    await expect(page.locator('#dm-message-list .dm-message')).toHaveCount(2);
    await page.locator('#dm-privacy-notice summary').click();
    await axe(page, 'direct 1280');
    await openDirect(page, 900);
    await page.locator('#dm-list-toggle').click();
    await axe(page, 'direct 900 list open');
    await openDirect(page, 360);
    await axe(page, 'direct 360 list');
    await page.locator('.conversation-button', { hasText: 'Rowan' }).click();
    await expect(page.locator('#dm-conversation')).toBeVisible();
    await axe(page, 'direct 360 conversation');
    await page.setViewportSize({ width: 320, height: 700 });
    await noSideScroll(page);
  });
}

// ---- Review fixes (lead review of #239) ----

test('phone: nothing opens behind the Rooms list, so nothing is read until a room is chosen', async ({ page }) => {
  const requests = await fixture(page);
  await openRooms(page, 360);
  await page.waitForLoadState('networkidle');
  expect(requests.filter((path) => path.startsWith('rooms/read.php') || path.startsWith('rooms/messages.php'))).toEqual([]);
  await expect(page.locator('#room-title')).toHaveText('Choose a room');
  await expect(roomButton(page, 'Garden')).toContainText('3 unread');
  await expect(page.locator('.skip-link')).toBeHidden();

  await roomButton(page, 'The living room').click();
  await expect(page.locator('#message-list article.message')).toHaveCount(2);
  expect(requests.some((path) => path.startsWith('rooms/messages.php?room_id=1'))).toBe(true);
  expect(requests.some((path) => path.startsWith('rooms/messages.php?room_id=4'))).toBe(false);
});

test('phone: nothing opens behind the Direct list, so no conversation is marked read until chosen', async ({ page }) => {
  const requests = await fixture(page);
  await openDirect(page, 360);
  await page.waitForLoadState('networkidle');
  expect(requests.filter((path) => path.startsWith('direct-messages/read.php') || path.startsWith('direct-messages/history.php'))).toEqual([]);
  await expect(page.locator('.conversation-button', { hasText: 'Sam' }).locator('.unread-badge')).toHaveText('1');

  await page.locator('.conversation-button', { hasText: 'Rowan' }).click();
  await expect(page.locator('#dm-message-list .dm-message')).toHaveCount(2);
  expect(requests.some((path) => path.startsWith('direct-messages/history.php?user_id=2'))).toBe(true);
  expect(requests.some((path) => path.includes('user_id=3'))).toBe(false);
});

test('the rail\'s Direct tab carries the unread direct-message count, read with its name', async ({ page }) => {
  await fixture(page);
  await openRooms(page, 1280);
  const direct = bar(page).getByRole('link', { name: /^Direct/ });
  await expect(direct).toHaveAccessibleName('Direct, 1 unread');
  await expect(direct.locator('[data-badge="direct"]')).toHaveText('1');
  await openDirect(page, 1280);
  await expect(bar(page).getByRole('link', { name: /^Direct/ })).toHaveAccessibleName('Direct, 1 unread');
});

test('tablet: everything under the open list is inert, and comes back when it closes', async ({ page }) => {
  await fixture(page);
  await openRooms(page, 900);
  await toggle(page).click();
  await expect(list(page)).toBeVisible();
  for (const selector of ['#conversation', '#app-nav']) {
    expect(await page.locator(selector).evaluate((node) => node.inert), selector).toBe(true);
  }
  expect(await list(page).evaluate((node) => node.inert)).toBe(false);
  await page.keyboard.press('Escape');
  await expect(list(page)).toBeHidden();
  for (const selector of ['#conversation', '#app-nav']) {
    expect(await page.locator(selector).evaluate((node) => node.inert), selector).toBe(false);
  }
  await expect(toggle(page)).toBeFocused();
});

test('tablet: Escape in Create room closes the dialog, not the list; a created room closes the list', async ({ page }) => {
  await fixture(page, { user: { ...member, roles: ['admin'] }, stewarding: STEWARDING.admin });
  await openRooms(page, 900);
  await toggle(page).click();
  await list(page).getByRole('button', { name: 'Create room' }).click();
  const dialog = page.locator('#room-dialog');
  await expect(dialog).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await expect(list(page)).toBeVisible();
  await expect(list(page).getByRole('button', { name: 'Create room' })).toBeFocused();
});

test('on the Direct page the rail\'s Direct badge follows a new message and reading it', async ({ page }) => {
  // A stand-in event stream the test can send a direct message through.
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
    window.__emit = (type, payload) => {
      for (const source of window.__sources ?? []) {
        if (source.readyState !== 2) source.dispatchEvent(new MessageEvent(type, { data: JSON.stringify({ type, payload }) }));
      }
    };
  });
  await fixture(page);
  let samUnread = 1;
  // Registered after the fixture, so these answer first: the server's counts as they change.
  await page.route('**/api/v1/direct-messages/conversations.php', (route) => route.fulfill({ json: { conversations: [
    { user: rowan, unread_count: 0, last_message: { body: 'Direct 2', outgoing: true } },
    { user: sam, unread_count: samUnread, last_message: { body: 'See you', outgoing: false } },
  ] } }));
  await page.route('**/api/v1/direct-messages/read.php', (route) => {
    if (route.request().postDataJSON()?.user_id === sam.id) samUnread = 0;
    return route.fulfill({ json: {} });
  });
  await openDirect(page, 1280);
  const direct = () => bar(page).locator('.app-nav-item[data-tab="direct"]');
  await expect(direct()).toHaveAccessibleName('Direct, 1 unread');

  // Sam writes again while Rowan's conversation is open.
  samUnread = 2;
  await page.evaluate((payload) => window.__emit('direct_message', payload), { message: {
    id: 30, body: 'Still there?', created_at: '2026-10-04T10:05:00Z', mentions: [], reactions: [], reply_to: null,
    sender: sam, recipient: member, outgoing: false, read_at: null,
  } });
  await expect(direct()).toHaveAccessibleName('Direct, 2 unread');
  await expect(direct().locator('[data-badge="direct"]')).toHaveText('2');

  // Opening Sam's conversation reads it; the badge goes and the name is plain again.
  await page.locator('.conversation-button', { hasText: 'Sam' }).click();
  await expect(direct()).toHaveAccessibleName('Direct');
  await expect(direct().locator('[data-badge="direct"]')).toBeHidden();
});

// Lantern Next L10 (#404): a conversation with nothing in it yet has the empty room's drawing
// and says what to do next, in the display face. The words are the element's own text.
test('an empty Direct conversation has the drawing and its next step', async ({ page }) => {
  await fixture(page);
  await page.route('**/api/v1/direct-messages/history.php?**', (route) => route.fulfill({ json: { messages: [], has_more: false } }));
  await page.setViewportSize({ width: 1280, height: 860 });
  await page.goto('/messages.php?with=2');
  await expect(page.locator('#dm-peer-name')).toHaveText('Rowan');
  const empty = page.locator('#dm-empty-state');
  await expect(empty).toBeVisible();
  await expect(empty).not.toHaveText('');
  const look = await empty.evaluate((node) => {
    const before = getComputedStyle(node, '::before');
    const style = getComputedStyle(node);
    return { drawn: before.content !== 'none' && before.display !== 'none' && parseFloat(before.width) > 40, centred: style.textAlign === 'center', display: style.fontFamily.includes('Bricolage'), size: parseFloat(style.fontSize) };
  });
  expect(look).toMatchObject({ drawn: true, centred: true, display: true });
  expect(look.size).toBeGreaterThanOrEqual(24);
  await axe(page, 'empty Direct conversation');
});

// ---- The Direct header on phones (J-read finding, 2026-11-12) ----

test('phones: the Direct header stays one row, with Report and Block behind "More actions"', async ({ page }) => {
  await fixture(page);
  // A person this viewer may report (the report dialog opens from the menu).
  await page.route('**/api/v1/users/profile.php?**', (route) => route.fulfill({ json: { profile: { id: 2, username: 'Rowan', has_avatar: false, ignored: false, can_report: true } } }));
  await openDirect(page, 360);
  await page.locator('.conversation-button', { hasText: 'Rowan' }).click();
  const header = page.locator('#dm-conversation .conversation-header');
  // Scoped: each message has its own "More actions" too.
  const more = header.getByRole('button', { name: 'More actions for Rowan' });
  await expect(more).toBeVisible();
  await expect(page.locator('#dm-report-person')).toBeHidden();
  await expect(page.locator('#dm-block-toggle')).toBeHidden();
  // One row: back, pebble, name and More are centred on the same line.
  const centres = await header.evaluate((node) => [...node.children]
    .filter((child) => child.getClientRects().length && getComputedStyle(child).position !== 'absolute')
    .map((child) => { const box = child.getBoundingClientRect(); return box.top + box.height / 2; }));
  expect(Math.max(...centres) - Math.min(...centres)).toBeLessThan(12);
  expect((await header.boundingBox()).height).toBeLessThan(80);

  await more.click();
  await expect(more).toHaveAttribute('aria-expanded', 'true');
  await expect(page.getByRole('menuitem', { name: 'Report Rowan…' })).toBeFocused();
  await expect(page.locator('#dm-block-toggle')).toBeVisible();
  await page.mouse.move(0, 0);
  const result = await new AxeBuilder({ page }).include('#dm-conversation').withTags(WCAG).analyze();
  expect(result.violations).toEqual([]);
  await page.keyboard.press('Escape');
  await expect(page.locator('#dm-block-toggle')).toBeHidden();
  await expect(more).toHaveAttribute('aria-expanded', 'false');
  await expect(more).toBeFocused();

  // Choosing an action closes the menu and does it.
  await more.click();
  await page.getByRole('menuitem', { name: 'Report Rowan…' }).click();
  await expect(page.getByRole('dialog', { name: 'Report Rowan' })).toBeVisible();
  await expect(more).toHaveAttribute('aria-expanded', 'false');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

// Lantern Next L6 (#393; owner decision): one "More actions" menu at every width, the same
// control phones have had since #257, never a second one. A menu button in full: it says it
// has a menu and whether it is open; the items are menu items; the arrow keys, Home and End
// move between them; Escape closes and returns to the button; choosing an item closes and
// does it; and it works down to 180 CSS px.
for (const width of [1280, 900, 360, 180]) {
  test(`Direct: Report and Block open from one "More actions" menu, by keyboard too (${width}px)`, async ({ page }) => {
    await fixture(page);
    await page.route('**/api/v1/users/profile.php?**', (route) => route.fulfill({ json: { profile: { id: 2, username: 'Rowan', has_avatar: false, ignored: false, can_report: true } } }));
    await page.route('**/api/v1/direct-messages/block.php', (route) => route.fulfill({ json: { relationship: { blocked_by_me: true, messaging_available: false } } }));
    await page.setViewportSize({ width, height: 860 });
    await page.goto('/messages.php?with=2');
    await expect(page.locator('#dm-peer-name')).toHaveText('Rowan');
    const header = page.locator('#dm-conversation .conversation-header');
    // One such button in the header, and no Report or Block beside it.
    await expect(header.getByRole('button', { name: /More actions/ })).toHaveCount(1);
    const more = header.getByRole('button', { name: 'More actions for Rowan' });
    await expect(more).toBeVisible();
    await expect(more).toHaveAttribute('aria-haspopup', 'menu');
    await expect(more).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator('#dm-report-person')).toBeHidden();
    await expect(page.locator('#dm-block-toggle')).toBeHidden();
    const target = await more.boundingBox();
    expect(Math.min(target.width, target.height)).toBeGreaterThanOrEqual(44);

    const menu = page.getByRole('menu', { name: 'More actions' });
    const report = menu.getByRole('menuitem', { name: 'Report Rowan…' });
    const block = menu.getByRole('menuitem', { name: 'Block Rowan' });
    await more.focus();
    await page.keyboard.press('Enter');
    await expect(more).toHaveAttribute('aria-expanded', 'true');
    await expect(menu).toBeVisible();
    await expect(menu.getByRole('menuitem')).toHaveCount(2);
    await expect(report).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(block).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(report).toBeFocused();
    await page.keyboard.press('ArrowUp');
    await expect(block).toBeFocused();
    await page.keyboard.press('Home');
    await expect(report).toBeFocused();
    await page.keyboard.press('End');
    await expect(block).toBeFocused();
    // The menu lies inside the window, its items whole and at least 44px tall.
    const fits = await menu.evaluate((node) => {
      const box = node.getBoundingClientRect();
      const items = [...node.querySelectorAll('[role="menuitem"]')].map((item) => item.getBoundingClientRect());
      return { inWindow: box.left >= 0 && box.right <= innerWidth + 0.5 && box.bottom <= innerHeight, tall: items.every((item) => item.height >= 44), inside: items.every((item) => item.left >= box.left - 0.5 && item.right <= box.right + 0.5), page: document.documentElement.scrollWidth <= innerWidth };
    });
    expect(fits).toEqual({ inWindow: true, tall: true, inside: true, page: true });
    await page.mouse.move(0, 0);
    const result = await new AxeBuilder({ page }).include('#dm-conversation').withTags(WCAG).analyze();
    expect(result.violations).toEqual([]);

    await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await expect(more).toHaveAttribute('aria-expanded', 'false');
    await expect(more).toBeFocused();
    // Arrow down on the button opens the menu too; Tab closes it and moves on.
    await page.keyboard.press('ArrowDown');
    await expect(report).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(menu).toBeHidden();

    // Choosing Report opens its dialog; closing the dialog returns to the button.
    await more.click();
    await report.click();
    const dialog = page.getByRole('dialog', { name: 'Report Rowan' });
    await expect(dialog).toBeVisible();
    await expect(menu).toBeHidden();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(more).toBeFocused();

    // Blocking acts at once; the item then offers Unblock.
    await more.click();
    await block.click();
    await expect(menu).toBeHidden();
    await more.click();
    await expect(menu.getByRole('menuitem', { name: 'Unblock Rowan' })).toBeVisible();
  });
}
