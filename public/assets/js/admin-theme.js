// Operational settings → "Installation theme" (#462 PR 5). Shows the active theme as the
// server describes it, uploads a package (Upload and apply, or Replace…), removes it, and links
// its download. Every word that comes from a theme package (name, version, about, font
// families, the mark's text, problem keys and messages, the chosen file's name) is set with
// textContent only, never as HTML. Swatch colours go through setProperty after a hex check.
// A successful change reloads the page, so it wears the new look with its header and footer,
// and a one-shot notice says what happened.
import { ApiError, apiGet, apiPost, apiUpload, isPageLeft } from './api.js';
import { formatDateTime } from './datetime.js';
import { confirmAction } from './confirm-dialog.js';
import { withPrivilegedStepUp } from './step-up.js';

const BASE = '/api/v1/admin/settings/theme/';
const NOTICE_KEY = 'chitchat-theme-notice';
// Maps, not plain objects: a key such as "constructor" must find nothing.
const NOTICES = new Map([['applied', 'Theme applied.'], ['removed', 'Back to Lantern.'], ['cleared', 'The stored theme is removed.']]);
const HEX = /^#[0-9a-f]{6}$/;
const ROLE_NAMES = new Map([['ground', 'Ground'], ['surface', 'Surface'], ['text', 'Text'], ['signature', 'Signature'], ['live', 'Live'], ['mention', 'Mention']]);
// The type roles a font can serve, in the words the card uses.
const FONT_ROLES = [['display', 'Headings and buttons'], ['body', 'Text'], ['machine', 'Labels and times']];

const $ = (id) => document.getElementById(id);
let busy = false;
// The notice from the change that reloaded the page. Written into the live region only once
// the card shows, a frame later, so screen readers announce it (the visual lead's review).
let pendingNotice = null;

window.addEventListener('DOMContentLoaded', () => {
  const card = $('theme-settings');
  if (!card) return;
  $('theme-upload').addEventListener('submit', (event) => {
    event.preventDefault();
    const file = $('theme-file').files?.[0];
    if (!file) {
      showProblems(null, [], 'Choose a theme package first.');
      $('theme-file').focus();
      return;
    }
    void upload(file);
  });
  $('theme-replace').addEventListener('click', () => $('theme-replace-file').click());
  $('theme-replace-file').addEventListener('change', () => {
    const file = $('theme-replace-file').files?.[0];
    if (file) void upload(file);
  });
  $('theme-remove').addEventListener('click', () => void remove());
  $('theme-retry').addEventListener('click', () => void load());
  pendingNotice = takeNotice();
  void load();
});

async function load() {
  const card = $('theme-settings');
  $('theme-load-error').classList.add('hidden');
  let response;
  try {
    response = await apiGet(`${BASE}get.php`);
  } catch (error) {
    if (isPageLeft(error)) return;
    // 403/404 mean "not for you" or "not on this server": no card. "No theme" is a 200 with
    // installation_theme null, never a 404; if that ever changes, this must change with it.
    if (error instanceof ApiError && (error.status === 404 || error.status === 403)) {
      card.hidden = true;
      return;
    }
    card.hidden = false;
    for (const id of ['theme-none', 'theme-active', 'theme-unreadable', 'theme-unavailable', 'theme-upload', 'theme-actions']) $(id).classList.add('hidden');
    $('theme-load-error').classList.remove('hidden');
    return;
  }
  card.hidden = false;
  show(response?.installation_theme ?? null, response?.upload_policy ?? null, response?.stored_theme_unreadable === true);
  if (pendingNotice !== null) {
    const notice = pendingNotice;
    pendingNotice = null;
    window.requestAnimationFrame(() => { $('theme-status').textContent = notice; });
  }
}

// unreadable: a theme is stored but this server can't read it back (get.php's
// stored_theme_unreadable). Everyone sees Lantern; the card says so and offers Remove theme
// beside the upload, but nothing it can't show (Replace…, Download package).
function show(theme, policy, unreadable = false) {
  const active = theme && typeof theme === 'object' && typeof theme.name === 'string';
  const enabled = policy?.enabled === true;
  const stuck = !active && unreadable;
  $('theme-none').classList.toggle('hidden', Boolean(active));
  $('theme-active').classList.toggle('hidden', !active);
  $('theme-unreadable').classList.toggle('hidden', !stuck);
  $('theme-upload').classList.toggle('hidden', Boolean(active) || !enabled);
  $('theme-actions').classList.toggle('hidden', !active && !stuck);
  $('theme-replace').classList.toggle('hidden', !active || !enabled);
  $('theme-download').classList.toggle('hidden', !active);
  const unavailable = $('theme-unavailable');
  unavailable.classList.toggle('hidden', enabled);
  if (!enabled) unavailable.replaceChildren(unavailableText(policy?.reason));
  if (active) showTheme(theme);
}

function unavailableText(reason) {
  const paragraph = document.createElement('p');
  const lead = document.createElement('strong');
  if (reason === 'upload_limit') {
    lead.textContent = 'Uploading a theme isn’t available on this server.';
    paragraph.append(lead, ' Its PHP upload limits don’t leave room for a package. Ask whoever runs the server to set upload_max_filesize to at least 4M and post_max_size to at least 5M; nothing else changes.');
  } else {
    lead.textContent = 'Uploading a theme isn’t available on this server.';
    paragraph.append(lead, ' It needs the PHP extensions zip, intl and GD (with WebP). Ask whoever runs the server to add them; nothing else changes.');
  }
  return paragraph;
}

function showTheme(theme) {
  $('theme-name').textContent = theme.name;
  $('theme-version').textContent = typeof theme.version === 'string' ? theme.version : '';
  const when = typeof theme.uploaded_at === 'string' ? formatDateTime(theme.uploaded_at, { dateStyle: 'medium', timeStyle: null }) : '';
  const who = typeof theme.uploaded_by?.username === 'string' ? theme.uploaded_by.username : '';
  $('theme-uploaded').textContent = when && who ? `Uploaded on ${when} by ${who}.` : (when ? `Uploaded on ${when}.` : '');
  const about = $('theme-about');
  about.textContent = typeof theme.about === 'string' ? theme.about : '';
  about.classList.toggle('hidden', about.textContent === '');

  $('theme-swatch-mode').textContent = theme.swatch_mode === 'light' ? '(light)' : '(dark)';
  const swatches = [];
  for (const swatch of Array.isArray(theme.swatches) ? theme.swatches : []) {
    const value = typeof swatch?.value === 'string' ? swatch.value.toLowerCase() : '';
    const name = ROLE_NAMES.get(swatch?.role);
    if (!name || !HEX.test(value)) continue;
    const item = document.createElement('li');
    const chip = document.createElement('span');
    chip.className = 'theme-chip';
    chip.setAttribute('aria-hidden', 'true');
    chip.style.setProperty('--theme-chip', value);
    const label = document.createElement('span');
    const code = document.createElement('span');
    code.className = 'theme-code';
    code.textContent = value;
    label.append(`${name} `, code);
    item.append(chip, label);
    swatches.push(item);
  }
  $('theme-swatches').replaceChildren(...swatches);

  const fonts = Array.isArray(theme.fonts) ? theme.fonts : [];
  const rows = [];
  for (const [role, words] of FONT_ROLES) {
    const font = fonts.find((entry) => entry?.number === theme.font_roles?.[role]);
    if (!font || typeof font.family !== 'string') continue;
    const row = document.createElement('div');
    const term = document.createElement('dt');
    term.textContent = words;
    const value = document.createElement('dd');
    value.append(`${font.family} · `);
    if (typeof font.license_url === 'string' && font.license_url.startsWith('/installation-theme-license.php?')) {
      const link = document.createElement('a');
      link.href = font.license_url;
      link.textContent = `${font.family} licence`;
      value.append(link);
    }
    row.append(term, value);
    rows.push(row);
  }
  $('theme-fonts').replaceChildren(...rows);
  $('theme-fonts-part').classList.toggle('hidden', rows.length === 0);

  const adds = [];
  const modes = Array.isArray(theme.modes) ? theme.modes : [];
  if (modes.length === 1 && (modes[0] === 'dark' || modes[0] === 'light')) {
    const item = document.createElement('li');
    const lead = document.createElement('strong');
    lead.textContent = modes[0] === 'dark' ? 'Dark only.' : 'Light only.';
    item.append(lead, ` People who use this look always see it ${modes[0]}. The built-in schemes keep their own light and dark.`);
    adds.push(item);
  }
  if (theme.header && typeof theme.header === 'object') {
    const item = document.createElement('li');
    item.append('Adds a site header');
    if (typeof theme.header.mark_url === 'string' && theme.header.mark_url.startsWith('/installation-theme-mark.php?')) {
      const mark = document.createElement('img');
      mark.className = 'theme-mark-thumb';
      mark.src = theme.header.mark_url;
      mark.alt = typeof theme.header.alt === 'string' ? theme.header.alt : '';
      item.append(': ', mark);
    }
    adds.push(item);
  }
  if (theme.footer === true) {
    const item = document.createElement('li');
    item.textContent = 'Adds a footer line';
    adds.push(item);
  }
  $('theme-adds').replaceChildren(...adds);
  $('theme-adds-part').classList.toggle('hidden', adds.length === 0);
}

async function upload(file) {
  if (busy) return;
  busy = true;
  setBusy(true);
  clearProblems();
  $('theme-status').textContent = 'Checking the package…';
  try {
    await withPrivilegedStepUp(() => {
      const form = new FormData();
      form.append('package', file);
      return apiUpload(`${BASE}upload.php`, form);
    });
    reloadWith('applied');
  } catch (error) {
    $('theme-status').textContent = '';
    if (isPageLeft(error)) return;
    if (error instanceof ApiError && error.code === 'theme_package_refused' && error.problems.length > 0) {
      showProblems(file.name, error.problems);
    } else {
      showProblems(null, [], error instanceof Error && error.message ? error.message : 'The theme couldn’t be uploaded. Try again.');
    }
  } finally {
    busy = false;
    setBusy(false);
    $('theme-file').value = '';
    $('theme-replace-file').value = '';
  }
}

async function remove() {
  if (busy) return;
  // An unreadable stored theme: pages already show Lantern, so removing it changes nothing they see.
  const unreadable = !$('theme-unreadable').classList.contains('hidden');
  if (!(await confirmAction({
    title: 'Remove the theme?',
    text: unreadable
      ? 'It’s deleted from this server. Everyone already sees Lantern, so nothing changes for them.'
      : 'Everyone sees ChitChat’s built-in look again.',
    confirmLabel: 'Remove theme',
    announce: null,
  }))) return;
  busy = true;
  setBusy(true);
  clearProblems();
  $('theme-status').textContent = 'Removing…';
  try {
    await withPrivilegedStepUp(() => apiPost(`${BASE}remove.php`, {}));
    reloadWith(unreadable ? 'cleared' : 'removed');
  } catch (error) {
    $('theme-status').textContent = '';
    if (isPageLeft(error)) return;
    showProblems(null, [], error instanceof Error && error.message ? error.message : 'The theme couldn’t be removed. Try again.', 'actions');
  } finally {
    busy = false;
    setBusy(false);
  }
}

function setBusy(on) {
  for (const id of ['theme-upload-button', 'theme-replace', 'theme-remove']) $(id).disabled = on;
}

// A refusal, or another failure: right above the button it answers.
function showProblems(fileName, problems, message = '', near = null) {
  const box = $('theme-problems');
  // Above the upload button while the upload form is the answer, otherwise above the actions.
  const uploadShown = !$('theme-upload').classList.contains('hidden') && $('theme-active').classList.contains('hidden');
  (uploadShown && near !== 'actions' ? $('theme-upload-button') : $('theme-actions')).before(box);
  const lead = $('theme-problems-lead');
  const items = [];
  for (const problem of problems) {
    if (typeof problem?.key !== 'string' || typeof problem?.message !== 'string') continue;
    const item = document.createElement('li');
    const key = document.createElement('span');
    key.className = 'theme-code';
    key.textContent = problem.key;
    item.append(key, `: ${problem.message}`);
    items.push(item);
  }
  if (items.length > 0) {
    const count = problemCount(problems);
    const what = count === 1 ? 'this problem' : `these ${count} problems`;
    lead.textContent = fileName ? `${fileName} wasn’t applied. Fix ${what} and upload it again:` : `The package wasn’t applied. Fix ${what} and upload it again:`;
  } else {
    lead.textContent = message;
  }
  $('theme-problem-list').replaceChildren(...items);
  $('theme-problem-list').classList.toggle('hidden', items.length === 0);
  box.classList.remove('hidden');
  $('theme-file').setAttribute('aria-describedby', 'theme-file-help theme-problems');
}

// The server lists at most 50 problems, then "and N more problems".
function problemCount(problems) {
  const last = problems[problems.length - 1];
  const more = last?.key === 'theme package' ? /^and (\d+) more problems?$/.exec(String(last.message)) : null;
  return more ? problems.length - 1 + Number(more[1]) : problems.length;
}

function clearProblems() {
  $('theme-problems').classList.add('hidden');
  $('theme-problems-lead').textContent = '';
  $('theme-problem-list').replaceChildren();
  $('theme-file').setAttribute('aria-describedby', 'theme-file-help');
}

function reloadWith(notice) {
  try {
    window.sessionStorage.setItem(NOTICE_KEY, notice);
  } catch {
    // Without storage the page still reloads into the new look; only the notice is lost.
  }
  window.location.reload();
}

function takeNotice() {
  let notice = null;
  try {
    notice = window.sessionStorage.getItem(NOTICE_KEY);
    window.sessionStorage.removeItem(NOTICE_KEY);
  } catch {
    return null;
  }
  return NOTICES.has(notice) ? NOTICES.get(notice) : null;
}
