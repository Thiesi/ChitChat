import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { STEWARDING } from './support/stewarding.js';

// The Stewarding navigation (#456; StewardNav.php, shell.js): the pages
// session.php's `stewarding` allows, always the current one, and no bar for a
// single item. Presentation only: the real pages against intercepted APIs.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const ALL = ['Administration', 'Moderation queue', 'DM inspection', 'Revision review', 'System status', 'Operational settings'];
const person = (roles) => ({ id: 1, username: 'Jamie', roles, session_version: 1 });
const SYSTEM_STATUS = {
  generated_at: '2026-11-12T10:00:00Z',
  application: { name: 'ChitChat', version: '3.18.0', environment: 'production' },
  database: { name: 'chitchat', size_bytes: 52428800, query_latency_ms: 0.412, lock_manager_waits: 0, lock_manager_waits_scope: 'all_roles' },
  realtime: { active_sse_connections: 4, active_sse_users: 3, active_presence_leases: 3, active_presence_users: 3, retained_events: 1200 },
  attachments: { active_files: 18, deleted_files: 2, tracked_bytes: 7340032, storage_available: true, disk_free_bytes: 10737418240, disk_total_bytes: 21474836480, disk_used_percent: 50 },
  security: { failed_logins_24h: 1, rate_limit_rows: 6, rate_limit_policies: {}, rate_limit_decisions: [] },
  maintenance: {
    overdue: false, maximum_age_hours: 26, latest_success_age_seconds: 3600,
    latest_run: { status: 'succeeded', dry_run: false, finished_at: '2026-11-12T09:00:00Z', duration_ms: 812, result: null, error_message: null },
    latest_successful_destructive_run: { finished_at: '2026-11-12T09:00:00Z' },
  },
  metrics: { enabled: false },
};

async function fixture(page, { roles = [], stewarding }) {
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    if (path === 'events/stream.php') return route.fulfill({ contentType: 'text/event-stream', body: 'retry: 600000\n\n' });
    const responses = {
      'session.php': { user: person(roles), csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], stewarding },
      'admin/system-status.php': SYSTEM_STATUS,
      'moderation/cases.php': { cases: [], has_more: false, next_before_id: null },
      'account/notifications/list.php': { notifications: [], unread_count: 0 },
      'direct-messages/conversations.php': { conversations: [] },
    };
    if (!(path in responses)) throw new Error(`Missing fixture: ${path}`);
    return route.fulfill({ json: responses[path] });
  });
}

const bar = (page) => page.getByRole('navigation', { name: 'Stewarding' });

async function open(page, path, shell) {
  await page.goto(path);
  await expect(page.locator(shell)).toBeVisible();
}

const CASES = [
  {
    name: 'a Super-Administrator with both privacy reviews on sees all six',
    roles: ['super_admin'],
    stewarding: STEWARDING.with(STEWARDING.superAdmin, { direct_message_inspection: true, revision_review: true }),
    links: ALL,
  },
  {
    name: 'an Administrator sees three: no settings, no privacy reviews while they are off',
    roles: ['admin'],
    stewarding: STEWARDING.admin,
    links: ['Administration', 'Moderation queue', 'System status'],
  },
  {
    name: 'a room owner sees Administration and the queue',
    roles: [],
    stewarding: STEWARDING.roomOwner,
    links: ['Administration', 'Moderation queue'],
  },
];

for (const { name, roles, stewarding, links } of CASES) {
  test(`${name}, and the queue is marked as the current page`, async ({ page }) => {
    await fixture(page, { roles, stewarding });
    await open(page, '/moderation.php', '#moderation-shell');
    await expect(bar(page)).toBeVisible();
    await expect(bar(page).getByRole('link')).toHaveText(links);
    await expect(bar(page).getByRole('link', { name: 'Moderation queue' })).toHaveAttribute('aria-current', 'page');
    await expect(bar(page).locator('[aria-current]')).toHaveCount(1);
  });
}

test('a queue-only moderator gets no bar: one item is noise', async ({ page }) => {
  for (const [roles, stewarding] of [[[], STEWARDING.roomModerator], [['global_moderator'], STEWARDING.globalModerator]]) {
    await fixture(page, { roles, stewarding });
    await open(page, '/moderation.php', '#moderation-shell');
    await expect(bar(page)).toBeHidden();
    await page.unrouteAll({ behavior: 'ignoreErrors' });
  }
});

test('on the queue the header card keeps 0.5rem under the bar, and its usual place without one', async ({ page }) => {
  const gap = () => page.evaluate(() => {
    const header = document.querySelector('.moderation-header');
    return { top: getComputedStyle(header).marginTop, gap: header.getBoundingClientRect().top - document.querySelector('.steward-nav ul').getBoundingClientRect().bottom };
  });
  await fixture(page, { roles: [], stewarding: STEWARDING.roomOwner });
  await open(page, '/moderation.php', '#moderation-shell');
  await expect(bar(page)).toBeVisible();
  expect((await gap()).gap).toBeGreaterThanOrEqual(8);
  await page.unrouteAll({ behavior: 'ignoreErrors' });
  await fixture(page, { roles: [], stewarding: STEWARDING.roomModerator });
  await open(page, '/moderation.php', '#moderation-shell');
  await expect(bar(page)).toBeHidden();
  expect((await gap()).top).toBe('0px');
});

test('System status is current on its page, and the links lead to the pages they name', async ({ page }) => {
  await fixture(page, { roles: ['admin'], stewarding: STEWARDING.admin });
  await open(page, '/admin-status.php', '#status-shell');
  await expect(bar(page).getByRole('link')).toHaveText(['Administration', 'Moderation queue', 'System status']);
  await expect(bar(page).getByRole('link', { name: 'System status' })).toHaveAttribute('aria-current', 'page');
  const hrefs = await bar(page).getByRole('link').evaluateAll((links) => links.map((link) => link.getAttribute('href')));
  expect(hrefs).toEqual(['/admin.php', '/moderation.php', '/admin-status.php']);
  await bar(page).getByRole('link', { name: 'Moderation queue' }).click();
  await expect(page.locator('#moderation-shell')).toBeVisible();
  await expect(bar(page).getByRole('link', { name: 'Moderation queue' })).toHaveAttribute('aria-current', 'page');
});

test('an Administrator gets no Operational settings link: the server says no to that page', async ({ page }) => {
  await fixture(page, { roles: ['admin'], stewarding: STEWARDING.admin });
  await open(page, '/admin-status.php', '#status-shell');
  await expect(bar(page).getByRole('link', { name: 'Operational settings' })).toHaveCount(0);
});

for (const theme of ['light', 'dark']) {
  test(`${theme}: the bar with two, four and six items passes axe at 1280 and 360 px, wraps, and reflows at 320`, async ({ page }) => {
    await page.addInitScript((choice) => localStorage.setItem('chitchat-theme', choice), theme);
    for (const { stewarding, roles, count } of [
      { roles: [], stewarding: STEWARDING.roomOwner, count: 2 },
      { roles: ['super_admin'], stewarding: STEWARDING.superAdmin, count: 4 },
      { roles: ['super_admin'], stewarding: STEWARDING.with(STEWARDING.superAdmin, { direct_message_inspection: true, revision_review: true }), count: 6 },
    ]) {
      await fixture(page, { roles, stewarding });
      for (const width of [1280, 360]) {
        await page.setViewportSize({ width, height: 800 });
        await open(page, '/moderation.php', '#moderation-shell');
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(bar(page).getByRole('link')).toHaveCount(count);
        await page.mouse.move(0, 0);
        const result = await new AxeBuilder({ page }).include('.steward-nav').withTags(WCAG).analyze();
        expect(result.violations, `${count} items at ${width}`).toEqual([]);
        // Each link is at least the 44 px target on every width.
        const heights = await bar(page).getByRole('link').evaluateAll((links) => links.map((link) => link.getBoundingClientRect().height));
        expect(Math.min(...heights)).toBeGreaterThanOrEqual(44);
      }
      await page.setViewportSize({ width: 320, height: 800 });
      await open(page, '/moderation.php', '#moderation-shell');
      // The bar wraps instead of scrolling sideways.
      const overflow = await bar(page).evaluate((element) => element.scrollWidth - element.clientWidth);
      expect(overflow, `${count} items at 320`).toBeLessThanOrEqual(0);
      await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
  });
}

test('forced colours: the current page is marked by more than colour, and axe passes', async ({ page, browserName }) => {
  // WebKit's emulation only flips the media query; the system colours aren't applied.
  test.skip(browserName === 'webkit', 'WebKit forced-colours emulation changes the media query only.');
  await page.emulateMedia({ forcedColors: 'active' });
  await fixture(page, { roles: ['super_admin'], stewarding: STEWARDING.superAdmin });
  await open(page, '/moderation.php', '#moderation-shell');
  const current = bar(page).getByRole('link', { name: 'Moderation queue' });
  const other = bar(page).getByRole('link', { name: 'Administration' });
  const width = (locator) => locator.evaluate((link) => getComputedStyle(link).borderTopWidth);
  expect(await width(current)).toBe('2px');
  expect(await width(other)).toBe('1px');
  const result = await new AxeBuilder({ page }).include('.steward-nav').withTags(WCAG).analyze();
  expect(result.violations).toEqual([]);
});
