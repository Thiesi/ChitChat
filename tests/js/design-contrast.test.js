import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { IDENTITY_HUES, IDENTITY_INK } from '../../public/assets/js/identity-hue.js';

// Contrast floors for every colour scheme (Lantern acceptance A-01, A-02,
// A-10, as adopted for the web in the phase-2 direction on #163). Reads the
// shipped token file the way the cascade applies it: Lantern is the :root
// base, and a scheme inherits Lantern's value for every role it doesn't set,
// in the same theme.
const SOURCE = new URL('../../public/assets/css/tokens.css', import.meta.url);

const TEXT = 4.5;      // A-01: text and icons that carry meaning
const BOUNDARY = 3;    // A-02: component boundaries and meaningful non-text marks
const IDENTITY = 8.4;  // ink on every identity hue

// [foreground, background, minimum, why], from the list the PHP theme validator reads too (#462).
const PAIR_FILE = new URL('../../resources/design-contrast-pairs.json', import.meta.url);
const LIST = JSON.parse(readFileSync(PAIR_FILE, 'utf8'));
const PAIRS = LIST.pairs.map(({ fg, bg, min, why }) => [fg, bg, min, why]);

// Persimmon *fill* on paper is about 2.9:1, so it may never be the only cue
// (labels on buttons, numbers on badges, bold on the active tab). That is a
// review rule, not a ratio; this test documents it instead of asserting 3:1.
const KNOWN_FILL_EXCEPTION = ['signature', 'ground', 'light'];

// Maps the token file's selectors to "scheme/theme". Dark is the base theme.
function schemeKey(selector) {
  const scheme = selector.match(/\[data-scheme="([a-z-]+)"\]/)?.[1] ?? 'lantern';
  const theme = /\[data-theme="light"\]/.test(selector) && !/:not\(\[data-theme="light"\]\)/.test(selector) ? 'light' : 'dark';
  return `${scheme}/${theme}`;
}

function parseSchemes(css) {
  const schemes = new Map();
  const block = /(:root[^{]*)\{([^}]*)\}/g;
  for (const [, selector, body] of css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(block)) {
    if (/\s[a-z]/.test(selector.trim())) continue; // descendant rules, not token blocks
    const tokens = {};
    for (const [, name, value] of body.matchAll(/--([a-z-]+)\s*:\s*(#[0-9a-fA-F]{6})\s*;/g)) tokens[name] = value;
    if (Object.keys(tokens).length) schemes.set(schemeKey(selector.trim()), tokens);
  }
  return schemes;
}

// The #462 slots are aliases in the shared :root block (--live: var(--presence)), so each
// scheme resolves them to its own value. --accent-stripe is transparent: left unset.
function parseAliases(css) {
  const aliases = {};
  const block = /(:root[^{]*)\{([^}]*)\}/g;
  for (const [, selector, body] of css.replace(/\/\*[\s\S]*?\*\//g, '').matchAll(block)) {
    if (selector.trim() !== ':root') continue;
    for (const [, name, target] of body.matchAll(/--([a-z-]+)\s*:\s*var\(--([a-z-]+)\)\s*;/g)) aliases[name] = target;
  }
  return aliases;
}

function resolved(schemes) {
  const result = new Map();
  const names = new Set([...schemes.keys()].map((key) => key.split('/')[0]));
  for (const scheme of names) {
    for (const theme of ['light', 'dark']) {
      const base = schemes.get(`lantern/${theme}`) ?? {};
      const tokens = { ...base, ...(schemes.get(`${scheme}/${theme}`) ?? {}) };
      for (const name of ['live', 'mention', 'mention-text', 'mention-wash']) tokens[name] ??= tokens[ALIASES[name]];
      result.set(`${scheme}/${theme}`, tokens);
    }
  }
  return result;
}

function luminance(hex) {
  const [r, g, b] = [1, 3, 5].map((offset) => {
    const channel = parseInt(hex.slice(offset, offset + 2), 16) / 255;
    return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrast(a, b) {
  const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (light + 0.05) / (dark + 0.05);
}

const ALIASES = parseAliases(readFileSync(SOURCE, 'utf8'));
const schemes = resolved(parseSchemes(readFileSync(SOURCE, 'utf8')));

test('the contrast formula matches WCAG reference values', () => {
  assert.equal(contrast('#000000', '#FFFFFF').toFixed(1), '21.0');
  assert.equal(contrast('#777777', '#FFFFFF').toFixed(2), '4.48');
  assert.equal(contrast('#14111C', '#F06A3B').toFixed(1), '6.1');
});

test('Lantern defines every role in both themes', () => {
  const roles = PAIRS.flatMap(([fg, bg]) => [fg, bg]).concat(['line', 'presence', 'steward'])
    .filter((name) => !(name in LIST.fixed) && !(name in LIST.derived) && name !== 'accent-stripe');
  for (const theme of ['light', 'dark']) {
    const tokens = schemes.get(`lantern/${theme}`);
    for (const role of new Set(roles)) assert.match(tokens[role] ?? '', /^#[0-9a-fA-F]{6}$/, `lantern/${theme} --${role}`);
  }
});

test('every scheme the picker offers has its token blocks', () => {
  for (const scheme of ['lantern', 'lounge', 'dusk', 'ember', 'rose', 'contrast']) {
    assert.ok(schemes.has(`${scheme}/light`) && schemes.has(`${scheme}/dark`), scheme);
  }
  assert.ok(schemes.has('midnight/dark'), 'midnight');
});

// color-mix(in srgb, …) mixes the encoded channels.
function mix(a, b, share) {
  const channel = (hex, offset) => parseInt(hex.slice(offset, offset + 2), 16);
  return `#${[1, 3, 5].map((offset) => Math.round(channel(a, offset) * share + channel(b, offset) * (1 - share)).toString(16).padStart(2, '0')).join('')}`;
}

// A colour in the shared list: a role, a fixed value or a derived value, in one mode.
function colour(name, tokens, mode) {
  if (LIST.fixed[name]) return LIST.fixed[name];
  const derived = LIST.derived[name];
  if (derived === undefined) return tokens[name];
  if (derived.mix) {
    const [a, b, share] = derived.mix;
    return mix(colour(a, tokens, mode), colour(b, tokens, mode), share);
  }
  return colour(derived[mode], tokens, mode);
}

// Gaps in the built-in schemes, with the measured ratio. Installation themes get no
// exceptions; these lists are for ChitChat's own schemes and may only shrink: a new gap
// fails, a fixed gap that is still listed fails, and a listed ratio that changes fails.

// To fix (#474).
const SCHEME_GAPS_TO_FIX = [
  // High contrast light: the "@" badge's ink on --mention. An accessibility bug, fixed first.
  ['contrast/light', 'hue-ink', 'mention', '2.41'],
  // Ember and Rose light: mention text on its wash (low priority; not rendered as such today).
  ['ember/light', 'mention-text', 'mention-wash', '4.45'],
  ['rose/light', 'mention-text', 'mention-wash', '4.43'],
];

// Accepted (the visual presentation lead, #474): in the light schemes --live is the honey ring
// halo (and a lamp, under a theme's presence style). It always sits next to "N here now", so
// the words carry the state and the mark is decorative.
const SCHEME_GAPS_ACCEPTED = [
  ['lantern/light', 'live', 'ground', '1.55'], ['lantern/light', 'live', 'surface', '1.76'],
  ['lounge/light', 'live', 'ground', '1.51'], ['lounge/light', 'live', 'surface', '1.73'],
  ['dusk/light', 'live', 'ground', '1.54'], ['dusk/light', 'live', 'surface', '1.70'],
  ['ember/light', 'live', 'ground', '1.54'], ['ember/light', 'live', 'surface', '1.69'],
  ['rose/light', 'live', 'ground', '1.54'], ['rose/light', 'live', 'surface', '1.70'],
  ['midnight/light', 'live', 'ground', '1.55'], ['midnight/light', 'live', 'surface', '1.76'],
];

test('every scheme and theme meets every pair in the shared list, apart from the listed gaps', () => {
  const failures = [];
  const gaps = new Map([...SCHEME_GAPS_TO_FIX, ...SCHEME_GAPS_ACCEPTED].map(([key, fg, bg, ratio]) => [`${key}: ${fg} on ${bg}`, ratio]));
  const seen = new Set();
  for (const [key, tokens] of schemes) {
    const mode = key.split('/')[1];
    for (const { fg, bg, min, why, modes, optional } of LIST.pairs) {
      if (modes && !modes.includes(mode)) continue;
      const [a, b] = [colour(fg, tokens, mode), colour(bg, tokens, mode)];
      if (optional && (a === undefined || b === undefined)) continue;
      const ratio = contrast(a, b);
      if (ratio >= min) continue;
      const pair = `${key}: ${fg} on ${bg}`;
      if (gaps.get(pair) === ratio.toFixed(2)) seen.add(pair);
      else failures.push(`${pair} is ${ratio.toFixed(2)}:1, needs ${min}:1 (${why})`);
    }
  }
  assert.deepEqual(failures, []);
  // A gap that has been fixed (or whose ratio changed) comes off the list.
  assert.deepEqual([...gaps.keys()].filter((pair) => !seen.has(pair)), []);
});

test('every colour the list names is a role, a fixed value or a derivation', () => {
  const roles = new Set(Object.keys(schemes.get('lantern/dark')).concat(['accent-stripe']));
  const known = (name) => roles.has(name) || name in LIST.fixed || name in LIST.derived;
  for (const { fg, bg } of LIST.pairs) assert.ok(known(fg) && known(bg), `${fg} on ${bg}`);
  for (const [name, derived] of Object.entries(LIST.derived)) {
    const parts = derived.mix ? derived.mix.slice(0, 2) : [derived.light, derived.dark];
    for (const part of parts) assert.ok(known(part), `${name}: ${part}`);
  }
});

test('the derived roles in tokens.css are the ones the shared list computes', () => {
  const css = readFileSync(SOURCE, 'utf8');
  assert.ok(css.includes('--steward-hover: color-mix(in srgb, var(--steward) 80%, var(--text));'), '--steward-hover');
  assert.ok(css.includes('--steward-wash: color-mix(in srgb, var(--steward) 14%, var(--surface));'), '--steward-wash');
  assert.match(css, /:root \{\s*--on-steward: var\(--ground\);/, 'dark --on-steward');
  assert.ok(css.includes(':root[data-theme="light"] { --on-steward: var(--surface); }'), 'light --on-steward');
  for (const [name, target] of [['live', 'presence'], ['mention', 'presence'], ['mention-text', 'presence-text'], ['mention-wash', 'presence-wash']]) {
    assert.equal(ALIASES[name], target, `--${name}`);
  }
  assert.ok(css.includes('--accent-stripe: transparent;'), '--accent-stripe');
  // The badge's ink is fixed, not a theme role: the list's value is the identity ink.
  assert.equal(LIST.fixed['hue-ink'], IDENTITY_INK.toLowerCase());
  assert.match(css, new RegExp(`--hue-ink: ${IDENTITY_INK};`, 'i'), '--hue-ink');
  assert.ok(css.includes('--signature-wash: color-mix(in srgb, var(--signature) 18%, var(--surface));'), '--signature-wash');
  for (const file of ['app.css', 'panes.css', 'you.css']) {
    const sheet = readFileSync(new URL(`../../public/assets/css/${file}`, import.meta.url), 'utf8');
    assert.ok(sheet.includes('background: var(--selected);'), `${file}: the selected row’s fill`);
  }
  assert.match(css, /:root \{[^}]*--selected: var\(--raised\);/, 'dark --selected');
  assert.match(css, /:root\[data-theme="light"\] \{[^}]*--selected: var\(--surface\);/, 'light --selected');
  // The stage is --surface, whose text pairs are held above; Midnight keeps it true black.
  assert.ok(css.includes('--stage: var(--surface);'), '--stage');
  assert.ok(css.includes(':root[data-scheme="midnight"]:not([data-theme="light"]) { --stage: var(--ground); }'), 'Midnight’s stage');
  assert.match(css, /:root \{[^}]*--toast: var\(--raised\);\s*--on-toast: var\(--text\);/, 'dark toast');
  assert.match(css, /:root\[data-theme="light"\] \{[^}]*--toast: var\(--text\);\s*--on-toast: var\(--ground\);/, 'light toast');
});

test('the persimmon fill exception is real, so it stays a reviewed rule', () => {
  const [fill, ground, theme] = KNOWN_FILL_EXCEPTION;
  const tokens = schemes.get(`lantern/${theme}`);
  // If this ever reaches 3:1, the exception (and its review rule) can go.
  assert.ok(contrast(tokens[fill], tokens[ground]) < BOUNDARY);
});
