import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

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

test('without upload trust there is no Attach file control; the event brings it back', async ({ page }) => {
  const state = await fixture(page, { allowed: false });
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/');
  await expect(page.locator('#composer-input')).toBeEditable();
  await expect(attach(page)).toBeHidden();
  await expect(page.locator('html')).toHaveAttribute('data-uploads-blocked', '');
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
