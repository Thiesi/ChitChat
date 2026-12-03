import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';

// The installation's own description on the sign-in page (#429), presentation
// only: the real index.php, with the description the server renders
// (tests/e2e/fixtures/sign-in-description.php) put where index.php puts it,
// since the mocked server has no database.

// About 1000 characters of German, in three paragraphs, one with a kept line break.
const GERMAN = [
  'TalkSquare ist ein kleiner, werbefreier Treffpunkt für Gespräche in offenen Räumen und direkte Nachrichten. Betrieben wird er von einer Handvoll Ehrenamtlicher, die ihn in ihrer Freizeit pflegen.',
  'Wir speichern nur, was für den Betrieb nötig ist, und geben nichts an Dritte weiter.\nKonten lassen sich jederzeit selbst schließen; die Daten werden dann gelöscht.',
  'Wer mitmachen möchte, liest bitte zuerst die Gemeinschaftsregeln und die Nutzungsbedingungen. Fragen beantworten die Moderatorinnen und Moderatoren in den Räumen gern. Neue Räume schlagen Mitglieder vor, und die Gemeinschaft entscheidet gemeinsam darüber, welche Themen einen eigenen Ort bekommen. So bleibt TalkSquare überschaubar, freundlich und für alle offen, die respektvoll miteinander reden wollen.',
  'Technisch läuft TalkSquare auf ChitChat, einer freien Software. Der Server steht in Deutschland, Sicherungen werden verschlüsselt aufbewahrt, und Wartungsarbeiten kündigen wir vorher im Raum „Neuigkeiten“ an.',
].join('\n\n');

/** The settings-driven parts as the server renders them (tests/e2e/fixtures/sign-in-description.php). */
function rendered({ text = GERMAN, lang = 'de', lockup = null } = {}) {
  return JSON.parse(execFileSync(process.env.PHP_BINARY ?? 'php', ['tests/e2e/fixtures/sign-in-description.php'], {
    input: JSON.stringify({ text, lang, app: lockup?.name ?? 'ChitChat', lockup }),
    windowsHide: true,
  }).toString());
}

/**
 * The real sign-in page, with the description (and, for a renamed installation, the
 * lockup) put exactly where index.php renders them.
 */
async function fixture(page, { withDescription, lockup = null, decoration = null }) {
  const parts = rendered({ lockup });
  const section = withDescription ? parts.description : '';
  await page.route(/\/(\?.*)?$/, async (route) => {
    const response = await route.fetch();
    let html = await response.text();
    // A sibling right after .auth-card.
    const placed = html.replace(/(<p id="auth-error"[^>]*><\/p>\s*<\/section>)/, `$1${section}`);
    if (withDescription && placed === html) throw new Error('The sign-in page markup changed; place the description again.');
    html = placed;
    if (lockup) {
      const swapped = html.replace(/<div class="lockup">[\s\S]*?<\/h1>(?:<p class="lockup-sub">on ChitChat<\/p>)?<\/div><\/div>/, parts.lockup);
      if (swapped === html) throw new Error('The lockup markup changed; place it again.');
      html = swapped;
    }
    await route.fulfill({ response, body: html });
  });
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    if (path === 'session.php') {
      return route.fulfill({ json: {
        user: null, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], guest_access: false,
        policies: { rules: null, privacy: null, legal_notice: null }, sign_in_decoration: decoration,
        sign_in_description: withDescription ? GERMAN : null, sign_in_description_lang: withDescription ? 'de' : null,
      } });
    }
    return route.fulfill({ json: {} });
  });
}

async function accessible(page) {
  const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa']).analyze();
  expect(result.violations.map(({ id, nodes }) => ({ id, targets: nodes.map(({ target }) => target) }))).toEqual([]);
}

async function settle(page) {
  await page.evaluate(() => new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve))));
}

async function cardTop(page, withDescription, width) {
  await fixture(page, { withDescription });
  await page.setViewportSize({ width, height: 800 });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  await settle(page);
  return (await page.locator('.auth-card').boundingBox()).y;
}

for (const theme of ['light', 'dark']) {
  test(`${theme}: on a desktop the description sits under the lockup and the art gives way`, async ({ page }, testInfo) => {
    await page.addInitScript((choice) => localStorage.setItem('chitchat-theme', choice), theme);
    await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
    await fixture(page, { withDescription: true });
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/');
    const own = page.locator('.auth-description');
    await expect(own).toBeVisible();
    await expect(own.getByRole('heading', { level: 2, name: 'About ChitChat' })).toBeVisible();
    await expect(own.locator('.auth-description-text')).toHaveAttribute('lang', 'de');
    await expect(own.locator('p')).toHaveCount(4);
    await expect(own.locator('br')).toHaveCount(1);
    await expect(page.locator('.auth-art')).toBeHidden();
    await settle(page);
    const [text, card] = await Promise.all([own.boundingBox(), page.locator('.auth-card').boundingBox()]);
    expect(text.x + text.width).toBeLessThanOrEqual(card.x);
    await accessible(page);
    await page.screenshot({ path: testInfo.outputPath(`sign-in-description-desktop-${theme}.png`), fullPage: true });
  });
}

for (const width of [360, 390]) {
  test(`at ${width} the description never pushes the form down, and follows it`, async ({ page }, testInfo) => {
    const without = await cardTop(page, false, width);
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    const withIt = await cardTop(page, true, width);
    // A page shorter than the screen is centred; with the description it is taller and starts at the top,
    // so the form may rise a little, never fall.
    expect(withIt).toBeLessThanOrEqual(without);
    const [text, card] = await Promise.all([page.locator('.auth-description').boundingBox(), page.locator('.auth-card').boundingBox()]);
    expect(text.y).toBeGreaterThanOrEqual(card.y + card.height);
    const widths = await page.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
    expect(widths[0]).toBeLessThanOrEqual(widths[1]);
    await accessible(page);
    await page.screenshot({ path: testInfo.outputPath(`sign-in-description-${width}.png`), fullPage: true });
  });
}

test('without a description the sign-in page has none of it', async ({ page }) => {
  await fixture(page, { withDescription: false });
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  await expect(page.locator('.auth-description')).toHaveCount(0);
  await expect(page.locator('.auth-art')).toBeVisible();
});

// ---- #429: a renamed installation may hide "on ChitChat" under its name ----

const renamed = (platformLine) => ({ name: 'TalkSquare', platform_line: platformLine });

for (const [label, decoration] of [['no decoration', null], ['the winter decoration', 'winter']]) {
  test(`a renamed installation with the line hidden, stacked, with ${label}`, async ({ page }, testInfo) => {
    await fixture(page, { withDescription: false, lockup: renamed(false), decoration });
    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto('/');
    await expect(page.getByRole('heading', { level: 1, name: 'TalkSquare' })).toBeVisible();
    await expect(page.locator('.lockup-sub')).toHaveCount(0);
    // The attribution is not the lockup line and stays.
    await expect(page.locator('.powered-by').first()).toContainText('Powered by ChitChat');
    await accessible(page);
    await page.screenshot({ path: testInfo.outputPath(`lockup-hidden-${decoration ?? 'plain'}.png`), fullPage: true });
  });
}

test('the line is shown by default for a renamed installation', async ({ page }) => {
  await fixture(page, { withDescription: false, lockup: renamed(true) });
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto('/');
  await expect(page.locator('.lockup-sub')).toHaveText('on ChitChat');
});

for (const width of [390, 320]) {
  test(`a renamed installation with the line hidden and a description, horizontal at ${width}`, async ({ page }, testInfo) => {
    await fixture(page, { withDescription: true, lockup: renamed(false) });
    await page.setViewportSize({ width, height: 800 });
    await page.goto('/');
    await expect(page.getByRole('heading', { level: 1, name: 'TalkSquare' })).toBeVisible();
    await expect(page.locator('.lockup-sub')).toHaveCount(0);
    await expect(page.locator('.auth-description').getByRole('heading', { name: 'About TalkSquare' })).toBeVisible();
    await settle(page);
    const widths = await page.evaluate(() => [document.documentElement.scrollWidth, window.innerWidth]);
    expect(widths[0]).toBeLessThanOrEqual(widths[1]);
    await accessible(page);
    await page.screenshot({ path: testInfo.outputPath(`lockup-hidden-${width}.png`), fullPage: true });
  });
}
