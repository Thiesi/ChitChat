import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { forcedColorsAxe } from './support/forced-colors.js';

// #485: the page footer on phones. A line breaks only between items, a separator stays
// with the item before it and never starts a line, and "Powered by [mark] ChitChat" is one
// piece. Narrower than 48rem, ChitChat's own line is three: the documents, the feedback
// link and the attribution, with no separator at the end of any. 48rem and wider, one line
// as before. Presentation only: the sign-in page against intercepted APIs.
//
// The test server has no database, so it renders no documents. The spec puts in the markup
// PoweredBy renders for them (PolicyLinksTest checks it exactly), and the fictional Harbour
// theme's footer line from the golden file ThemeChromeTest checks.
const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];
const GOLDEN = readFileSync(new URL('./fixtures/theme-harbour-chrome.html', import.meta.url), 'utf8');
const FOOTER_LINE = GOLDEN.match(/<template data-part="footer-line">(.*)<\/template>/)[1];
const PROJECT = 'https://github.com/Thiesi/ChitChat/issues/new?template=accessibility.yml';
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
const SEPARATOR = '<span class="footer-separator" aria-hidden="true">&nbsp;·</span>';
const external = (label) => `${label}<span aria-hidden="true"> ↗</span><span class="visually-hidden"> (opens another site)</span>`;
// Community rules hosted here, the privacy policy and the legal notice elsewhere.
const DOCUMENTS = '<span class="footer-documents">'
  + `<span class="footer-item"><a href="https://chat.example/rules.php">Community rules</a>${SEPARATOR}</span> `
  + `<span class="footer-item"><a href="https://example.org/privacy" rel="noopener">${external('Privacy')}</a>${SEPARATOR}</span> `
  + `<span class="footer-item"><a href="https://example.org/imprint" rel="noopener">${external('Legal notice')}</a>${SEPARATOR}</span>`
  + '</span> ';

async function signIn(page, { width, documents = true, themeLine = false, feedback = { url: PROJECT } }) {
  await page.setViewportSize({ width, height: 900 });
  await page.route('**/installation-icon.php*', (route) => route.fulfill({ contentType: 'image/png', body: PNG }));
  await page.route('**/api/v1/**', (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1/', '');
    const responses = {
      'session.php': { user: null, csrf_token: 'fixture', registration_enabled: true, sign_in_providers: [], guest_access: false, accessibility_feedback: feedback },
    };
    return route.fulfill({ json: responses[path] ?? {} });
  });
  await page.route('**/*', async (route) => {
    if (route.request().resourceType() !== 'document') return route.fallback();
    const response = await route.fetch();
    const html = (await response.text()).replace('<p class="powered-by">', (tag) => tag + (themeLine ? FOOTER_LINE : '') + (documents ? DOCUMENTS : ''));
    return route.fulfill({ response, body: html });
  });
  await page.goto('/');
  await expect(page.locator('#auth-shell')).toBeVisible();
  const footer = page.locator('#auth-shell .powered-by');
  if (feedback) await expect(footer.locator('.footer-feedback')).toBeVisible();
  return footer;
}

/**
 * The footer's lines, as the browser laid them out: for each line, its text (separators
 * included) from left to right. Text nodes are measured per character, so a break inside an
 * item shows too.
 */
function lines(footer, selector = ':scope') {
  return footer.evaluate((paragraph, scope) => {
    const root = scope === ':scope' ? paragraph : paragraph.querySelector(scope);
    const glyphs = [];
    const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
      if (node.parentElement.closest('.visually-hidden, [hidden]')) continue;
      if (getComputedStyle(node.parentElement).display === 'none' || node.parentElement.closest('.footer-separator') && getComputedStyle(node.parentElement.closest('.footer-separator')).display === 'none') continue;
      for (let i = 0; i < node.length; i += 1) {
        const range = document.createRange();
        range.setStart(node, i);
        range.setEnd(node, i + 1);
        const rect = range.getClientRects()[0];
        if (rect && rect.width > 0) glyphs.push({ char: node.data[i], top: Math.round(rect.top + rect.height / 2), left: rect.left });
      }
    }
    // A mark drawn before the attribution's link counts as part of its line.
    const rows = [];
    for (const glyph of glyphs) {
      const row = rows.find((candidate) => Math.abs(candidate.top - glyph.top) < 6);
      if (row) row.glyphs.push(glyph); else rows.push({ top: glyph.top, glyphs: [glyph] });
    }
    return rows.sort((a, b) => a.top - b.top).map((row) => row.glyphs.sort((a, b) => a.left - b.left).map((g) => g.char).join('').replace(/\s+/g, ' ').trim());
  }, selector);
}

const ownPart = (footer) => footer.evaluate((paragraph) => {
  const theme = paragraph.querySelector('.theme-footer');
  return theme ? theme.getBoundingClientRect().bottom : paragraph.getBoundingClientRect().top;
});

for (const width of [320, 390]) {
  for (const themeLine of [false, true]) {
    test(`${width} px${themeLine ? ', with the Harbour footer line' : ''}: three lines, none starting or ending with “·”, and the attribution in one piece`, async ({ page }) => {
      const footer = await signIn(page, { width, themeLine });
      const own = await lines(footer, '.footer-documents');
      const feedback = await lines(footer, '.footer-feedback');
      const attribution = await lines(footer, '.footer-attribution');

      for (const line of [...own, ...feedback, ...attribution]) {
        expect(line, `“${line}”`).not.toMatch(/^·|·$/);
      }
      expect(own.join(' ')).toBe('Community rules · Privacy ↗ · Legal notice ↗');
      expect(feedback.join(' ')).toBe('Report an accessibility problem (opens GitHub)');
      expect(attribution).toEqual(['Powered by ChitChat']);

      // Each of the three starts below the one before it.
      const top = (selector) => footer.locator(selector).evaluate((node) => node.getBoundingClientRect());
      const [documents, link, powered] = [await top('.footer-documents'), await top('.footer-feedback'), await top('.footer-attribution')];
      expect(link.top).toBeGreaterThanOrEqual(documents.bottom - 1);
      expect(powered.top).toBeGreaterThanOrEqual(link.bottom - 1);
      expect(documents.top).toBeGreaterThanOrEqual((await ownPart(footer)) - 1);
      // The mark, "Powered by" and "ChitChat" share one line.
      const mark = await footer.locator('.footer-attribution > a').evaluate((node) => {
        const before = getComputedStyle(node, '::before');
        return { shown: before.content !== 'none' && parseFloat(before.width) > 0, lines: node.parentElement.getClientRects().length };
      });
      expect(mark).toEqual({ shown: true, lines: 1 });

      if (themeLine) {
        // A theme line may end in "·" (its links can't know where their line ends), but never start with one.
        for (const line of await lines(footer, '.theme-footer')) expect(line, `“${line}”`).not.toMatch(/^·/);
      }
      // Nothing is wider than the page.
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    });
  }
}

test('320 px: a long theme note wraps inside itself, and its separator stays at its end', async ({ page }) => {
  const footer = await signIn(page, { width: 320, themeLine: true, documents: false });
  await footer.locator('.theme-footer .footer-item').nth(1).evaluate((item) => {
    item.firstChild.data = 'Pier 2 · Blue quay · Open every day from early in the morning until late at night';
  });
  const theme = await lines(footer, '.theme-footer');
  for (const line of theme) expect(line, `“${line}”`).not.toMatch(/^·/);
  expect(theme.some((line) => line.endsWith('late at night ·'))).toBe(true);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
});

test('320 px, no documents and no feedback link: the attribution alone, in one piece', async ({ page }) => {
  const footer = await signIn(page, { width: 320, documents: false, feedback: null });
  await expect(footer.locator('.footer-feedback')).toBeHidden();
  expect(await lines(footer)).toEqual(['Powered by ChitChat']);
});

test('1280 px: one line as before, with every separator between items', async ({ page }) => {
  const footer = await signIn(page, { width: 1280 });
  expect(await lines(footer)).toEqual(['Community rules · Privacy ↗ · Legal notice ↗ · Report an accessibility problem (opens GitHub) · Powered by ChitChat']);
});

test('1280 px with the Harbour footer line: the theme line, then ChitChat’s line', async ({ page }) => {
  const footer = await signIn(page, { width: 1280, themeLine: true });
  expect(await lines(footer)).toEqual([
    'Part of Harbour Collective · Pier 2 · Blue quay · Impressum · Datenschutz',
    'Community rules · Privacy ↗ · Legal notice ↗ · Report an accessibility problem (opens GitHub) · Powered by ChitChat',
  ]);
});

test('screen readers: the separators stay hidden and the words stay apart', async ({ page }) => {
  const footer = await signIn(page, { width: 390 });
  for (const separator of await footer.locator('.footer-separator').all()) await expect(separator).toHaveAttribute('aria-hidden', 'true');
  const text = await footer.evaluate((paragraph) => {
    const clone = paragraph.cloneNode(true);
    for (const hidden of clone.querySelectorAll('[aria-hidden="true"]')) hidden.remove();
    return clone.textContent.replace(/\s+/g, ' ').trim();
  });
  expect(text).toBe('Community rules Privacy (opens another site) Legal notice (opens another site) Report an accessibility problem (opens GitHub), in a new tab Powered by ChitChat');
});

for (const width of [390, 1280]) {
  test(`axe at ${width} px, and in forced colours the mark still shows in the link colour`, async ({ page, browserName }) => {
    const footer = await signIn(page, { width, themeLine: true });
    expect((await new AxeBuilder({ page }).include('#auth-shell .powered-by').withTags(WCAG).analyze()).violations).toEqual([]);
    test.skip(browserName !== 'chromium', 'Forced colours are emulated in Chromium.');
    await page.emulateMedia({ forcedColors: 'active' });
    expect(await forcedColorsAxe(page)).toEqual([]);
    const mark = await footer.locator('.footer-attribution > a').evaluate((node) => {
      const before = getComputedStyle(node, '::before');
      return { adjust: before.forcedColorAdjust, fill: before.backgroundColor, link: getComputedStyle(node).color };
    });
    expect(mark.adjust).toBe('none');
    expect(mark.fill).toBe(mark.link);
  });
}
