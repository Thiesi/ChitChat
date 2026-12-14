import { apiGet, apiPost, setCsrfToken } from './api.js';
import { confirmAction } from './confirm-dialog.js';
import { formatDateTime } from './datetime.js';

const elements = {};
let currentSettings = null;

window.addEventListener('DOMContentLoaded', () => {
  for (const id of [
    'settings-loading',
    'settings-shell',
    'settings-identity',
    'settings-error',
    'settings-form',
    'settings-save-error',
    'access-form',
    'access-error',
    'save-access',
    'registration-enabled',
    'guest-access-enabled',
    'uploads-need-trust',
    'android-app-promotion',
    'android-app-unavailable',
    'admin-mfa-required',
    'search-engines-form',
    'search-engines',
    'search-engines-unchosen-option',
    'search-engines-index-option',
    'search-engines-unchosen',
    'search-engines-origin',
    'search-engines-origin-missing',
    'search-engine-extra-paths',
    'search-engines-error',
    'room-retention',
    'dm-retention',
    'audit-retention',
    'deleted-attachment-retention',
    'orphan-grace',
    'event-retention',
    'login-retention',
    'deleted-room-grace',
    'username-reservation-field',
    'health-checks',
    'backup-max-age-field',
    'backup-max-age',
    'maintenance-max-age-field',
    'maintenance-max-age',
    'maintenance-max-age-hint',
    'maintenance-max-age-default',
    'username-reservation',
    'settings-updated',
    'save-settings',
    'toast-region',
    'application-name-form',
    'lockdown-form',
    'lockdown-state',
    'lockdown-enabled',
    'lockdown-message',
    'lockdown-sign-out',
    'app-name',
    'app-name-default',
    'registration-protection-form',
    'rp-max-attempts',
    'rp-max-attempts-default',
    'rp-window',
    'rp-window-default',
    'rp-min-fill',
    'rp-min-fill-default',
    'rp-pow-bits',
    'rp-pow-bits-default',
    'rp-effective',
  ]) {
    const element = document.getElementById(id);
    if (!element) throw new Error(`Missing operational settings element: ${id}`);
    elements[id] = element;
  }

  elements['settings-form'].addEventListener('submit', saveData);
  elements['access-form'].addEventListener('submit', saveAccess);
  elements['search-engines-form'].addEventListener('submit', (event) => {
    event.preventDefault();
    return save('search');
  });
  bindSectionLinks();
  bindHealthChecks();
  elements['registration-protection-form'].addEventListener('submit', saveRegistrationProtection);
  elements['application-name-form'].addEventListener('submit', saveApplicationName);
  elements['lockdown-form'].addEventListener('submit', saveLockdown);
  elements['lockdown-enabled'].addEventListener('change', syncLockdownForm);
  bootstrap().catch(handleFatal);
});

// The links to the four sections (#456 A4) move focus there as well as scrolling, so the
// next Tab continues inside the section (each has tabindex="-1"). They also mark the section
// in view with aria-current (#460), which isn't announced as it changes.
function bindSectionLinks() {
  const nav = document.querySelector('.settings-sections');
  const entries = [...document.querySelectorAll('.settings-sections a[href^="#"]')]
    .map((link) => ({ link, section: document.getElementById(link.getAttribute('href').slice(1)) }))
    .filter((entry) => entry.section);
  if (!nav || entries.length === 0) return;

  const mark = (current) => {
    for (const { link } of entries) {
      if (link === current) link.setAttribute('aria-current', 'true');
      else link.removeAttribute('aria-current');
    }
  };
  for (const { link, section } of entries) {
    link.addEventListener('click', () => {
      mark(link);
      window.requestAnimationFrame(() => section.focus({ preventScroll: true }));
    });
  }

  let queued = false;
  const update = () => {
    queued = false;
    // A section is in view once its top has passed under the pinned links (with some air).
    // At the end of the page it's the last one, even if a short last section never got there.
    const rem = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
    const threshold = Math.max(nav.getBoundingClientRect().bottom, 0) + 2 * rem;
    const root = document.documentElement;
    const atEnd = window.innerHeight + window.scrollY >= root.scrollHeight - 2;
    let index = 0;
    entries.forEach(({ section }, i) => {
      if (section.getBoundingClientRect().top <= threshold) index = i;
    });
    mark(entries[atEnd ? entries.length - 1 : index].link);
  };
  const schedule = () => {
    if (queued) return;
    queued = true;
    window.requestAnimationFrame(update);
  };
  window.addEventListener('scroll', schedule, { passive: true });
  window.addEventListener('resize', schedule);
  // Also once the page is shown and whenever cards appear or change height.
  if (typeof ResizeObserver === 'function') new ResizeObserver(schedule).observe(elements['settings-shell']);
  schedule();

  // scroll-padding keeps a focused field clear of the pinned links in Chromium and Firefox;
  // WebKit can leave it partly under them, so move it out once the browser has scrolled.
  document.addEventListener('focusin', (event) => {
    const target = event.target;
    if (!(target instanceof Element) || !target.closest('.settings-section') || target.matches('.settings-section')) return;
    window.requestAnimationFrame(() => {
      if (getComputedStyle(nav).position !== 'sticky') return;
      const bar = nav.getBoundingClientRect().bottom;
      const box = target.getBoundingClientRect();
      if (box.top < bar && box.bottom > 0) {
        const rem = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
        window.scrollBy(0, box.top - bar - 0.75 * rem);
      }
    });
  });
}

async function bootstrap() {
  const session = await apiGet('/api/v1/session.php');
  setCsrfToken(session.csrf_token);
  // The server's rule for this page (#456; StewardAccess), the same one the nav follows.
  if (!session.user || session.stewarding?.operational_settings !== true) {
    window.location.replace('/admin.php');
    return;
  }

  elements['settings-identity'].textContent = `Signed in as ${session.user.username}`;
  const response = await apiGet('/api/v1/admin/settings/get.php');
  renderSettings(response.settings);
  const lockdown = await apiGet('/api/v1/admin/settings/lockdown/get.php');
  renderLockdown(lockdown.lockdown);
  const name = await apiGet('/api/v1/admin/settings/application-name/get.php');
  renderApplicationName(name.application_name);
  const protection = await apiGet('/api/v1/admin/settings/registration-protection/get.php');
  renderRegistrationProtection(protection.registration_protection);
  elements['settings-loading'].classList.add('hidden');
  elements['settings-shell'].classList.remove('hidden');
}

// After a save only that save's fields are shown afresh (#456 A2): the other form may hold
// edits that aren't saved yet. On load both are.
function renderSettings(settings, parts = ['access', 'data', 'search']) {
  currentSettings = settings;
  elements['settings-updated'].textContent = `Last changed ${formatDateTime(settings.updated_at)}.`;
  if (parts.includes('access')) renderAccess(settings);
  if (parts.includes('data')) renderData(settings);
  if (parts.includes('search')) renderSearchEngines(settings);
}

// Search engines (#504). "Not chosen yet" is shown only until someone chooses; letting them
// index needs APP_ORIGIN on the server (search_engines_index_available). An older server
// without the setting hides the card.
function renderSearchEngines(settings) {
  const offered = 'search_engines' in settings;
  elements['search-engines-form'].hidden = !offered;
  if (!offered) return;
  const chosen = settings.search_engines;
  const indexAvailable = settings.search_engines_index_available === true;
  elements['search-engines-unchosen-option'].hidden = chosen !== null;
  elements['search-engines-unchosen'].hidden = chosen !== null;
  elements['search-engines-index-option'].disabled = !indexAvailable && chosen !== 'index';
  // A hint while indexing isn't chosen; a warning when it is chosen but can't work now.
  elements['search-engines-origin'].hidden = indexAvailable || chosen === 'index';
  elements['search-engines-origin-missing'].hidden = indexAvailable || chosen !== 'index';
  elements['search-engines'].value = chosen ?? '';
  elements['search-engine-extra-paths'].value = (settings.search_engine_extra_paths ?? []).join('\n');
}

/** The additional public pages as typed: one per line, blank lines dropped. */
export function extraPathsFromText(text) {
  return text.split(/\r?\n/).map((line) => line.trim()).filter((line) => line !== '');
}

function renderAccess(settings) {
  elements['registration-enabled'].value = settings.registration_enabled ? '1' : '0';
  elements['guest-access-enabled'].value = settings.guest_access_enabled ? '1' : '0';
  elements['uploads-need-trust'].value = settings.uploads_need_trust ? '1' : '0';
  elements['admin-mfa-required'].value = settings.mfa_required_for_admin_roles ? '1' : '0';
  elements['android-app-promotion'].value = settings.android_app_promotion ? '1' : '0';
  syncAndroidAppPromotion();
}

function renderData(settings) {
  elements['room-retention'].value = String(settings.room_message_retention_days);
  elements['dm-retention'].value = String(settings.direct_message_retention_days);
  elements['audit-retention'].value = String(settings.audit_retention_days);
  elements['deleted-attachment-retention'].value = String(settings.deleted_attachment_retention_days);
  elements['orphan-grace'].value = String(settings.orphan_attachment_grace_hours);
  elements['event-retention'].value = String(settings.realtime_event_retention_hours);
  elements['login-retention'].value = String(settings.login_attempt_retention_days);
  elements['deleted-room-grace'].value = String(settings.deleted_room_grace_days ?? 30);
  // Required username changes (#164): shown when the server has the setting.
  const reservation = Number.isInteger(settings.username_reservation_days);
  elements['username-reservation-field'].hidden = !reservation;
  elements['username-reservation'].required = reservation;
  elements['username-reservation'].value = reservation ? String(settings.username_reservation_days) : '';
  renderHealthChecks(settings);
}

// ChitChat for Android (#417): it can be switched on only once the server knows the Play
// listing (android_app_available); until then the select stays disabled with its note.
function androidAppAvailable() {
  return currentSettings?.android_app_available === true;
}

function syncAndroidAppPromotion() {
  elements['android-app-promotion'].disabled = !androidAppAvailable();
  elements['android-app-unavailable'].hidden = androidAppAvailable();
}

// Health checks (#310, #312), when the server has them. The maintenance age is sent only
// when the administrator changed it, or null to go back to the server default: posting the
// loaded value while it comes from MAINTENANCE_MAX_AGE_HOURS would freeze that fallback.
let maintenanceAgeChange = 'unchanged'; // 'unchanged' | 'set' | 'clear'

function renderHealthChecks(settings) {
  const backup = Number.isInteger(settings.backup_max_age_hours);
  const maintenance = Number.isInteger(settings.maintenance_max_age_hours);
  elements['health-checks'].hidden = !backup && !maintenance;
  elements['backup-max-age-field'].hidden = !backup;
  elements['backup-max-age'].required = backup;
  elements['backup-max-age'].value = backup ? String(settings.backup_max_age_hours) : '';
  elements['maintenance-max-age-field'].hidden = !maintenance;
  elements['maintenance-max-age'].value = maintenance ? String(settings.maintenance_max_age_hours) : '';
  const fromServer = settings.maintenance_max_age_source !== 'setting';
  elements['maintenance-max-age-hint'].textContent = fromServer ? 'from the server environment, until you change it' : 'set here, instead of the server environment';
  elements['maintenance-max-age-default'].hidden = fromServer;
  maintenanceAgeChange = 'unchanged';
}

function bindHealthChecks() {
  elements['maintenance-max-age'].addEventListener('input', () => { maintenanceAgeChange = 'set'; });
  elements['maintenance-max-age-default'].addEventListener('click', () => {
    maintenanceAgeChange = 'clear';
    elements['maintenance-max-age'].value = '';
    elements['maintenance-max-age-hint'].textContent = 'back to the server default when you save';
  });
}

// Access and Data and maintenance save separately (#456 A2) to the one endpoint, whose
// fields are mostly required. Each save sends the last saved settings (currentSettings)
// with only its own fields replaced, so saving Access never sends half-typed retention
// numbers, and the reverse. Step-up and the audit entry are the endpoint's, as before.

/** The required fields as last saved: what a save sends for the fields that aren't its own. */
export function savedFields(current) {
  return {
    registration_enabled: current.registration_enabled,
    mfa_required_for_admin_roles: current.mfa_required_for_admin_roles,
    room_message_retention_days: current.room_message_retention_days,
    direct_message_retention_days: current.direct_message_retention_days,
    audit_retention_days: current.audit_retention_days,
    deleted_attachment_retention_days: current.deleted_attachment_retention_days,
    orphan_attachment_grace_hours: current.orphan_attachment_grace_hours,
    realtime_event_retention_hours: current.realtime_event_retention_hours,
    login_attempt_retention_days: current.login_attempt_retention_days,
  };
}

function accessPayload() {
  const payload = {
    ...savedFields(currentSettings),
    registration_enabled: elements['registration-enabled'].value === '1',
    guest_access_enabled: elements['guest-access-enabled'].value === '1',
    mfa_required_for_admin_roles: elements['admin-mfa-required'].value === '1',
    uploads_need_trust: elements['uploads-need-trust'].value === '1',
  };
  // Sent only when it can be switched on; otherwise the saved value stays as it is.
  if (androidAppAvailable()) {
    payload.android_app_promotion = elements['android-app-promotion'].value === '1';
  }
  return payload;
}

function dataPayload() {
  const payload = {
    ...savedFields(currentSettings),
    room_message_retention_days: numberValue('room-retention'),
    direct_message_retention_days: numberValue('dm-retention'),
    audit_retention_days: numberValue('audit-retention'),
    deleted_attachment_retention_days: numberValue('deleted-attachment-retention'),
    orphan_attachment_grace_hours: numberValue('orphan-grace'),
    realtime_event_retention_hours: numberValue('event-retention'),
    login_attempt_retention_days: numberValue('login-retention'),
    deleted_room_grace_days: numberValue('deleted-room-grace'),
  };
  // Optional on the API: sent only when the server offers it (an older one would refuse an unknown field).
  if (Number.isInteger(currentSettings?.username_reservation_days)) {
    payload.username_reservation_days = numberValue('username-reservation');
  }
  if (Number.isInteger(currentSettings?.backup_max_age_hours)) {
    payload.backup_max_age_hours = numberValue('backup-max-age');
  }
  if (maintenanceAgeChange === 'clear') payload.maintenance_max_age_hours = null;
  else if (maintenanceAgeChange === 'set' && elements['maintenance-max-age'].value !== '') {
    payload.maintenance_max_age_hours = numberValue('maintenance-max-age');
  }
  return payload;
}

function searchEnginesPayload() {
  const payload = {
    ...savedFields(currentSettings),
    search_engine_extra_paths: extraPathsFromText(elements['search-engine-extra-paths'].value),
  };
  // Only a changed choice is sent: "Not chosen yet" isn't something to save, and resending a
  // saved "index" while APP_ORIGIN is missing would refuse the list along with it.
  const choice = elements['search-engines'].value;
  if (choice !== '' && choice !== currentSettings?.search_engines) payload.search_engines = choice;
  return payload;
}

const SAVES = {
  search: {
    form: 'search-engines-form', error: 'search-engines-error', payload: searchEnginesPayload,
    title: 'Save search engines?', confirmLabel: 'Save search engines', saved: 'Search engines saved.',
  },
  access: {
    form: 'access-form', error: 'access-error', payload: accessPayload,
    title: 'Save access?', confirmLabel: 'Save access', saved: 'Access saved.',
  },
  data: {
    form: 'settings-form', error: 'settings-save-error', payload: dataPayload,
    title: 'Save data and maintenance?', confirmLabel: 'Save data and maintenance', saved: 'Data and maintenance saved.',
  },
};

function saveAccess(event) {
  event.preventDefault();
  return save('access');
}

function saveData(event) {
  event.preventDefault();
  return save('data');
}

async function save(part) {
  const { form, error, payload: build, title, confirmLabel, saved } = SAVES[part];
  elements[error].textContent = '';
  elements['settings-error'].textContent = '';
  const payload = build();

  // S6b: one save, one question. Each consequence of this save that applies is its own
  // line; none that doesn't apply is shown.
  const consequences = saveConsequences(currentSettings, payload, part);
  if (consequences.length > 0 && !(await confirmAction({
    title,
    text: 'Saving this:',
    items: consequences,
    confirmLabel,
    announce: null,
  }))) {
    return;
  }

  setBusy(elements[form], true);
  try {
    const response = await apiPost('/api/v1/admin/settings/update.php', payload);
    renderSettings(response.settings, [part]);
    toast(saved);
  } catch (failure) {
    elements[error].textContent = errorMessage(failure);
  } finally {
    setBusy(elements[form], false);
  }
}

/**
 * What this save would do that needs saying first, as separate lines: only for the
 * fields the save changes (`part`: 'access' or 'data').
 */
export function saveConsequences(current, payload, part) {
  const lines = [];
  if (part === 'access' && current?.guest_access_enabled && !payload.guest_access_enabled) {
    lines.push('Switching guest access off ends every guest visit at once.');
  }
  if (part === 'search' && payload.search_engines === 'index' && current?.search_engines !== 'index') {
    lines.push('Search engines may then index the sign-in page and the published documents. robots.txt and a sitemap list them, and keep everything else out.');
  }
  if (part === 'search' && payload.search_engines === 'keep_out' && current?.search_engines !== 'keep_out') {
    lines.push('Every page then asks search engines not to index it. Pages already in search results drop out as search engines visit them again.');
  }
  if (part === 'access' && current?.uploads_need_trust === false && payload.uploads_need_trust === true) {
    lines.push('Accounts that exist now keep uploading, unless a steward has already decided otherwise or their sign-in provider has withheld its upload grant. Accounts created from now on can upload only once a steward trusts them, or their sign-in provider grants it.');
  }
  const destructive = part === 'data' && [
    payload.room_message_retention_days,
    payload.direct_message_retention_days,
    payload.audit_retention_days,
    payload.deleted_attachment_retention_days,
  ].some((value) => value > 0);
  if (destructive) lines.push('Nonzero retention values permanently delete older data when maintenance runs.');
  if (part === 'access' && payload.mfa_required_for_admin_roles && !current?.mfa_required_for_admin_roles) {
    lines.push('Passkey-based MFA becomes required for every administrative role. Existing administrators must already be enrolled, and future role grants will be refused until the target account enrolls.');
  }
  return lines;
}

function renderApplicationName(name) {
  elements['app-name'].value = name.override ?? '';
  elements['app-name'].placeholder = name.default;
  elements['app-name-default'].textContent = `server default ${name.default}`;
  // #429: whether the sign-in pages say "on ChitChat" under the name; older servers don't offer it.
  const offered = typeof name.show_platform_line === 'boolean';
  document.getElementById('app-name-platform-field')?.classList.toggle('hidden', !offered);
  const box = document.getElementById('app-name-platform');
  if (box && offered) box.checked = name.show_platform_line;
}

function renderLockdown(lockdown) {
  elements['lockdown-enabled'].value = lockdown.enabled ? '1' : '0';
  elements['lockdown-message'].value = lockdown.custom_message ?? '';
  elements['lockdown-message'].placeholder = 'Sign-ins are paused for maintenance. Please try again later.';
  elements['lockdown-sign-out'].checked = false;
  elements['lockdown-state'].textContent = lockdown.enabled
    ? `Lockdown is ON${lockdown.since ? ` since ${formatDateTime(lockdown.since)}` : ''}.`
    : 'Lockdown is off. Everyone can sign in.';
  elements['lockdown-state'].classList.toggle('lockdown-on', lockdown.enabled);
  syncLockdownForm();
}

// Signing others out only makes sense when switching lockdown on.
function syncLockdownForm() {
  const on = elements['lockdown-enabled'].value === '1';
  elements['lockdown-sign-out'].disabled = !on;
  if (!on) elements['lockdown-sign-out'].checked = false;
}

async function saveLockdown(event) {
  event.preventDefault();
  elements['settings-error'].textContent = '';
  const enabled = elements['lockdown-enabled'].value === '1';
  const signOut = elements['lockdown-sign-out'].checked;
  if (signOut && !(await confirmAction({
    title: 'Sign out everyone except Super-Administrators?',
    text: 'They see your message and can’t sign in again until lockdown ends.',
    confirmLabel: 'Sign everyone out',
    announce: null,
  }))) {
    return;
  }
  const message = elements['lockdown-message'].value.trim();

  setFormBusy(elements['lockdown-form'], true);
  try {
    const response = await apiPost('/api/v1/admin/settings/lockdown/update.php', {
      enabled,
      message: message === '' ? null : message,
      sign_out_others: signOut,
    });
    renderLockdown(response.lockdown);
    const signedOut = response.lockdown.signed_out > 0 ? ` ${response.lockdown.signed_out} accounts were signed out.` : '';
    toast(enabled ? `Lockdown is on.${signedOut}` : 'Lockdown is off. Everyone can sign in again.');
  } catch (error) {
    elements['settings-error'].textContent = errorMessage(error);
  } finally {
    setFormBusy(elements['lockdown-form'], false);
  }
}

async function saveApplicationName(event) {
  event.preventDefault();
  elements['settings-error'].textContent = '';
  const value = elements['app-name'].value.trim();

  setFormBusy(elements['application-name-form'], true);
  try {
    const platformField = document.getElementById('app-name-platform-field');
    const response = await apiPost('/api/v1/admin/settings/application-name/update.php', {
      application_name: value === '' ? null : value,
      ...(platformField && !platformField.classList.contains('hidden')
        ? { show_platform_line: document.getElementById('app-name-platform').checked }
        : {}),
    });
    renderApplicationName(response.application_name);
    toast('Application name saved. Pages show it the next time they load.');
    // The icon card follows the name (Your initial, #226) and says when it couldn't.
    window.dispatchEvent(new CustomEvent('chitchat:application-name-saved', { detail: response.application_name }));
  } catch (error) {
    elements['settings-error'].textContent = errorMessage(error);
  } finally {
    setFormBusy(elements['application-name-form'], false);
  }
}

// Each field is an optional override; an empty field uses the server default.
const protectionFields = [
  ['rate_limit_max_attempts', 'rp-max-attempts'],
  ['rate_limit_window_seconds', 'rp-window'],
  ['min_fill_seconds', 'rp-min-fill'],
  ['proof_of_work_bits', 'rp-pow-bits'],
];

function renderRegistrationProtection(protection) {
  for (const [name, id] of protectionFields) {
    const override = protection.overrides[name];
    elements[id].value = override === null ? '' : String(override);
    elements[id].placeholder = String(protection.defaults[name]);
    elements[`${id}-default`].textContent = `server default ${protection.defaults[name]}`;
  }
  const effective = protection.effective;
  elements['rp-effective'].textContent = `In effect: ${effective.rate_limit_max_attempts} attempts per IP every `
    + `${effective.rate_limit_window_seconds} seconds, ${effective.min_fill_seconds}-second minimum fill time, `
    + `${effective.proof_of_work_bits}-bit proof of work.`;
}

async function saveRegistrationProtection(event) {
  event.preventDefault();
  elements['settings-error'].textContent = '';
  const payload = {};
  for (const [name, id] of protectionFields) {
    const raw = elements[id].value.trim();
    payload[name] = raw === '' ? null : Number.parseInt(raw, 10);
  }

  setFormBusy(elements['registration-protection-form'], true);
  try {
    const response = await apiPost('/api/v1/admin/settings/registration-protection/update.php', payload);
    renderRegistrationProtection(response.registration_protection);
    toast('Registration protection saved.');
  } catch (error) {
    elements['settings-error'].textContent = errorMessage(error);
  } finally {
    setFormBusy(elements['registration-protection-form'], false);
  }
}

function numberValue(id) {
  const value = Number.parseInt(elements[id].value, 10);
  return Number.isInteger(value) ? value : -1;
}

function setBusy(form, busy) {
  setFormBusy(form, busy);
  // Re-enabling every control mustn't enable ChitChat for Android before it's available.
  if (!busy) syncAndroidAppPromotion();
}

function setFormBusy(form, busy) {
  for (const control of form.querySelectorAll('button, input, select')) {
    control.disabled = busy;
  }
}


function toast(message) {
  const item = document.createElement('div');
  item.className = 'toast';
  item.textContent = message;
  elements['toast-region'].append(item);
  window.setTimeout(() => item.remove(), 5000);
}

function errorMessage(error) {
  return error instanceof Error ? error.message : 'The settings request failed.';
}

function handleFatal(error) {
  elements['settings-loading'].textContent = errorMessage(error);
  elements['settings-error'].textContent = errorMessage(error);
}
