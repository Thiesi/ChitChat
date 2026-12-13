import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { STEWARDING } from './support/stewarding.js';

// #496: while an installation's uploads need trust, an account without it sees no
// "Attach file" control; uploads_allowed_changed brings it back without a reload, and
// a refused upload (403 upload_trust_required) hides it again. Presentation only: the
// real page against intercepted APIs.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const viewer = { id: 1, username: 'Jamie', roles: ['user'], session_version: 1 };
const rooms = [{
  id: 1, name: 'The living room', unread_count: 0, key: 'room-0', visibility: 'public', member_role: 'member',
  minimum_age: 0, inactivity_timeout_seconds: 0, info_line: 'Everyday talk.', guest_access: 'none',
}];
const attachments = {
  max_bytes: 2097152, allowed_mime_types: ['text/plain'], previewable_mime_types: [],
  rate_limits: { room: { maximum_attempts: 10, window_seconds: 3600 }, direct_message: { maximum_attempts: 10, window_seconds: 3600 } },
};

async function fixture(page, { allowed, upload = null }) {
  const state = { allowed, sessionRequests: 0, releaseStream: null };
  const streamReleased = new Promise((resolve) => { state.releaseStream = resolve; });
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    if (path === 'events/stream.php') {
      await streamReleased;
      const event = { id: 7, type: 'uploads_allowed_changed', room_id: null, actor_user_id: null,
        payload: { uploads_allowed: true }, created_at: '2026-12-13T10:00:00Z' };
      return route.fulfill({ contentType: 'text/event-stream',
        body: `retry: 600000\n\nid: 7\nevent: uploads_allowed_changed\ndata: ${JSON.stringify(event)}\n\n` }).catch(() => {});
    }
    if (path === 'avatars/show.php') return route.fulfill({ status: 404, body: '' });
    if (path === 'attachments/upload.php' && upload) return route.fulfill(upload);
    if (path === 'session.php') state.sessionRequests += 1;
    const responses = {
      'session.php': { user: viewer, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [],
        attachments, uploads_allowed: state.allowed },
      'rooms/list.php': { rooms },
      'rooms/messages.php': { messages: [] },
      'rooms/message-mutations.php': { messages: [] },
      'attachments/metadata.php': { attachments: [] },
      'presence/heartbeat.php': { presence: { room_id: 1, expired: false } },
      'rooms/presence.php': { users: [] },
      'rooms/mentionable-users.php': { users: [] },
      'rooms/pings.php': { pings: [] },
      'rooms/read.php': { last_read_message_id: 0 },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
      'direct-messages/conversations.php': { conversations: [] },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
  return state;
}

const attach = (page) => page.locator('label[for="attachment-input"]');
// In pixels; WebKit reports 2.9rem as 46.400002px.
const paddingLeft = (page) => page.locator('#composer-input').evaluate((field) => parseFloat(getComputedStyle(field).paddingLeft));

test('without upload trust there is no Attach file control; the event brings it back', async ({ page }) => {
  const state = await fixture(page, { allowed: false });
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/');
  await expect(page.locator('#composer-input')).toBeEditable();
  await expect(attach(page)).toBeHidden();
  await expect(page.locator('html')).toHaveAttribute('data-uploads-blocked', '');
  // Without the paperclip, the field keeps no room for it (as for guests).
  expect(await paddingLeft(page)).toBeCloseTo(16, 2);
  // The composer still works, and the page stays accessible without the control.
  await page.mouse.move(0, 0);
  const result = await new AxeBuilder({ page }).include('#composer-form').withTags(WCAG).analyze();
  expect(result.violations).toEqual([]);
  const before = state.sessionRequests;

  // A steward trusts the account: the targeted event, and the session now says so.
  state.allowed = true;
  state.releaseStream();
  await expect(attach(page)).toBeVisible();
  await expect(page.locator('html')).not.toHaveAttribute('data-uploads-blocked', '');
  expect(state.sessionRequests).toBe(before + 1);
  expect(await paddingLeft(page)).toBeCloseTo(46.4, 2);
});

test('below 20rem the blocked composer keeps the narrow layout\'s padding', async ({ page }) => {
  await fixture(page, { allowed: false });
  await page.setViewportSize({ width: 300, height: 700 });
  await page.goto('/');
  await expect(page.locator('html')).toHaveAttribute('data-uploads-blocked', '');
  expect(await paddingLeft(page)).toBeCloseTo(12, 2);
});

test('You: while blocked, the picture card says why instead of the upload limits', async ({ page }) => {
  for (const allowed of [false, true]) {
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await page.route('**/api/v1/**', async (route) => {
      const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
      if (path === 'events/stream.php') return route.fulfill({ contentType: 'text/event-stream', body: 'retry: 600000\n\n' });
      if (path === 'avatars/show.php') return route.fulfill({ status: 404, body: '' });
      const responses = {
        'session.php': { user: viewer, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], uploads_allowed: allowed,
          capabilities: { totp: true, signed_in_sessions: true } },
        'users/profile.php': { profile: { id: 1, username: 'Jamie', member_since: '2025-03-14T09:00:00Z', has_avatar: false }, avatars_available: true },
        'account/mfa/status.php': { mfa: { enabled: false, available: true, credentials: [], recovery_codes_remaining: 0, usable_methods: [], totp: { enabled: false, available: true, created_at: null, last_used_at: null } } },
        'account/identities/list.php': { providers: [], identities: [], has_password: true },
        'account/sessions/list.php': { sessions: [], maximum_sessions: 50 },
        'rooms/list.php': { rooms: [] },
        'account/notifications/list.php': { notifications: [], unread_count: 0 },
        'direct-messages/conversations.php': { conversations: [] },
      };
      await route.fulfill({ json: responses[path] ?? {} });
    });
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/account.php');
    await expect(page.locator('#account-loading')).toBeHidden();
    const card = page.locator('.avatar-settings-text > p').first();
    await expect(card).toContainText('Shown instead of your initials');
    const reason = 'Uploading a picture needs a trusted account on this server.';
    if (allowed) {
      await expect(card).toContainText('JPEG, PNG or WebP, up to 5 MB.');
      await expect(card).not.toContainText(reason, { useInnerText: true });
      await expect(page.locator('label[for="avatar-file"]')).toBeVisible();
    } else {
      await expect(card).toHaveText(/profile card\. Uploading a picture needs a trusted account on this server\.$/, { useInnerText: true });
      await expect(page.locator('label[for="avatar-file"]')).toBeHidden();
      await page.mouse.move(0, 0);
      const result = await new AxeBuilder({ page }).include('.avatar-settings').withTags(WCAG).analyze();
      expect(result.violations).toEqual([]);
    }
  }
});

test('Manage › Uploads: "also" only next to a steward\'s trust, and the heading sits with its text', async ({ page }) => {
  const admin = { id: 1, username: 'Jamie', roles: ['admin'], session_version: 1 };
  const row = (id, username, steward) => ({ id, username, roles: [], created_at: '2026-03-01T10:00:00Z', last_login_at: null,
    active_ban: null, upload_trust: { steward, provider: true } });
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    if (path === 'avatars/show.php') return route.fulfill({ status: 404, body: '' });
    const responses = {
      'session.php': { user: admin, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], privacy: {}, stewarding: STEWARDING.admin },
      'rooms/list.php': { rooms: [] },
      'admin/users.php': { users: [row(2, 'Rowan', false), row(3, 'Priya', true)] },
      'admin/audit.php': { entries: [] },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
      'direct-messages/conversations.php': { conversations: [] },
    };
    await route.fulfill({ json: responses[path] ?? {} });
  });
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/admin.php');
  await expect(page.locator('#admin-shell')).toBeVisible();
  for (const [name, text] of [
    ['Rowan', 'No steward trusts this account to upload. Its sign-in provider grants uploads.'],
    ['Priya', 'A steward trusts this account to upload. Its sign-in provider also grants uploads.'],
  ]) {
    await page.locator('#user-list .admin-list-item', { hasText: name }).getByRole('button', { name: 'Manage' }).click();
    const manage = page.getByRole('dialog', { name: `Manage ${name}` });
    await expect(manage.locator('#upload-trust-status')).toHaveText(text);
    const margins = await manage.locator('section[aria-labelledby="upload-trust-heading"]').evaluate((section) =>
      [...section.querySelectorAll(':scope > h3, :scope > p')].map((node) => getComputedStyle(node).marginTop + ' ' + getComputedStyle(node).marginBottom));
    expect(margins).toEqual(['0px 0px', '0px 0px']);
    await page.keyboard.press('Escape');
    await expect(manage).toBeHidden();
  }
});

test('a refused upload hides the control and keeps the draft', async ({ page }) => {
  const state = await fixture(page, {
    allowed: true,
    upload: { status: 403, json: { error: { code: 'upload_trust_required', message: 'Uploading files needs a trusted account on this server.' } } },
  });
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/');
  await expect(attach(page)).toBeVisible();
  // Trust went away meanwhile; the server says so at the next upload.
  state.allowed = false;
  await page.locator('#attachment-input').setInputFiles({ name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('hello') });
  await page.locator('#composer-input').fill('Here are my notes');
  await page.locator('#composer-input').press('Enter');
  await expect(page.locator('.toast', { hasText: 'Uploading files needs a trusted account on this server.' })).toBeVisible();
  await expect(attach(page)).toBeHidden();
  await expect(page.locator('#composer-input')).toHaveValue('Here are my notes');
});
