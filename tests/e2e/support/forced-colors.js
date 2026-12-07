import AxeBuilder from '@axe-core/playwright';

const WCAG = ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'];

/*
 * axe for a page in forced colours (emulated). Every rule runs except color-contrast:
 * under Chromium's emulation axe takes the authored foreground and the forced Canvas
 * behind it, so a page with Lantern dark stored "fails" with black-on-white rendering
 * (#467). Contrast in forced colours belongs to the user's own theme anyway. What a
 * page owes there it checks directly: edges drawn as borders or outlines, not shadows;
 * focus visible; states told apart by shape or words, not colour; no stray
 * `forced-color-adjust: none`. Returns the violations as "rule target…" lines.
 */
export async function forcedColorsAxe(page) {
  const result = await new AxeBuilder({ page }).withTags(WCAG).disableRules(['color-contrast']).analyze();
  return result.violations.map((violation) => `${violation.id} ${violation.nodes.map((node) => node.target).join(' ')}`);
}

/** Store Lantern dark before the page loads: the case that trips color-contrast above. */
export async function storeDark(page) {
  await page.addInitScript(() => localStorage.setItem('chitchat-theme', 'dark'));
}
