// Community rules in the browser (#160): agreeing when an account or guest
// visit starts, and pausing writing (never reading) after a material change
// until the person agrees again. Server shapes live in policies.js.
import { ApiError, apiGet } from './api.js';
import {
  POLICY_NOT_FOUND,
  RULES_ACCEPTANCE_REQUIRED,
  RULES_VERSION_OUTDATED,
  acceptRules,
  acceptanceField,
  fetchRules,
  readPolicies,
  readRulesStatus,
} from './policies.js';

const DIALOG_SHOWN_KEY = 'chitchat-rules-dialog-shown';

let policies = { rules: null, privacy: null, legalNotice: null, terms: null };
let signedIn = null;
let gated = false;
let dialog = null;

// ---- Signed out: registration and guest visits ----

/** Shows or hides the registration agreement and the guest note for this installation's documents. */
export function renderSignedOutAgreements(session) {
  policies = readPolicies(session);
  const block = document.getElementById('register-agreement');
  const checkbox = document.getElementById('register-rules-accept');
  const { rules, terms, privacy } = policies;
  if (block && checkbox) {
    block.classList.toggle('hidden', !rules && !terms && !privacy);
    document.getElementById('register-rules-field')?.classList.toggle('hidden', !rules);
    // The owner's wording names the terms only when there are terms (#429); the
    // terms have no acceptance of their own, so the box still records the rules.
    for (const text of block.querySelectorAll('[data-agreement-rules]')) text.classList.toggle('hidden', Boolean(terms));
    for (const text of block.querySelectorAll('[data-agreement-rules-terms]')) text.classList.toggle('hidden', !terms);
    checkbox.required = Boolean(rules);
    checkbox.checked = false;
    checkbox.setCustomValidity('');
    // Terms without rules: no box to tick, one sentence carries the terms (and privacy) links.
    const termsOnly = Boolean(terms) && !rules;
    // The links line goes with the box, so only with rules, in the footer's order: rules · terms · privacy.
    // Without rules a sentence of its own carries the links (the terms, or the privacy policy alone), so
    // each link shows once and the empty line takes no row in the agreement.
    document.getElementById('register-links')?.classList.toggle('hidden', !rules);
    setLink('register-rules-link', rules?.url);
    setLink('register-terms-link', rules ? terms?.url : null);
    setLink('register-privacy-link', rules ? privacy?.url : null);
    document.getElementById('register-terms-separator')?.classList.toggle('hidden', !rules || !terms);
    document.getElementById('register-links-separator')?.classList.toggle('hidden', !rules || !privacy);
    document.getElementById('register-privacy-only')?.classList.toggle('hidden', Boolean(rules) || Boolean(terms) || !privacy);
    setLink('register-privacy-only-link', privacy?.url);
    document.getElementById('register-terms-only')?.classList.toggle('hidden', !termsOnly);
    setLink('register-terms-only-link', termsOnly ? terms.url : null);
    document.getElementById('register-terms-privacy')?.classList.toggle('hidden', !termsOnly || !privacy);
    setLink('register-terms-privacy-link', termsOnly ? privacy?.url : null);
  }
  // "By looking around, you agree to the community rules [and the terms of service]."
  for (const note of document.querySelectorAll('[data-guest-rules]')) {
    note.classList.toggle('hidden', !rules && !terms);
    const rulesLink = note.querySelector('[data-guest-rules-link]');
    const termsLink = note.querySelector('[data-guest-terms-link]');
    rulesLink?.classList.toggle('hidden', !rules);
    if (rulesLink && rules) rulesLink.href = rules.url;
    termsLink?.classList.toggle('hidden', !terms);
    if (termsLink && terms) termsLink.href = terms.url;
    note.querySelector('[data-guest-and]')?.classList.toggle('hidden', !rules || !terms);
  }
}

function setLink(id, url) {
  const link = document.getElementById(id);
  if (!link) return;
  link.classList.toggle('hidden', !url);
  if (url) link.href = url;
}

/**
 * The agreement fields for register.php, OIDC sign-up and guest start.
 * Throws a readable error when the rules exist and the box isn't ticked.
 */
export function registrationAgreement() {
  if (!policies.rules) return {};
  const checkbox = document.getElementById('register-rules-accept');
  if (checkbox && !checkbox.checked) {
    checkbox.focus();
    throw new Error('Please agree to the community rules to create your account.');
  }
  return acceptanceField(policies.rules.version);
}

/** A guest visit agrees by pressing "Look around as a guest" next to the note. */
export function guestAgreement() {
  return policies.rules ? acceptanceField(policies.rules.version) : {};
}

/**
 * Turns a refused registration or guest start into plain words when the
 * rules were the reason. Refreshes the rules so the next attempt is current.
 * Returns null for any other error.
 */
export async function agreementErrorMessage(error, { guest = false } = {}) {
  if (!(error instanceof ApiError)) return null;
  if (error.code !== RULES_VERSION_OUTDATED && error.code !== RULES_ACCEPTANCE_REQUIRED) return null;
  try {
    renderSignedOutAgreements(await apiGet('/api/v1/session.php'));
  } catch {
    // Keep the old links; the next attempt reports again.
  }
  // The form is still busy (disabled) here; focus once it is enabled again.
  if (!guest) window.setTimeout(() => document.getElementById('register-rules-accept')?.focus(), 0);
  if (guest) return 'The community rules were just updated. Have a look before you continue.';
  return error.code === RULES_VERSION_OUTDATED
    ? 'The community rules were just updated. Please read them again before creating your account.'
    : 'Please agree to the community rules to create your account.';
}

// The rules box says why inline (S3 review): the browser's own bubble is
// suppressed, because Firefox keeps it up after the box is ticked and it can
// cover "Create account". The error is tied to the box and spoken once.
const RULES_REQUIRED = 'Please agree to the community rules to create your account.';

window.addEventListener('DOMContentLoaded', () => {
  const checkbox = document.getElementById('register-rules-accept');
  const error = document.getElementById('register-rules-error');
  if (!checkbox) return;
  const clear = () => {
    checkbox.setCustomValidity('');
    if (error) {
      error.textContent = '';
      error.classList.add('hidden');
    }
  };
  checkbox.addEventListener('invalid', (event) => {
    if (checkbox.checked) return;
    event.preventDefault();
    checkbox.setCustomValidity(RULES_REQUIRED);
    if (error) {
      error.classList.remove('hidden');
      error.textContent = RULES_REQUIRED;
    }
    checkbox.focus();
  });
  checkbox.addEventListener('input', clear);
  checkbox.addEventListener('change', clear);
});

// ---- Signed in: pausing writes after a material change ----

/**
 * Starts the writing pause for a signed-in member or guest whose accepted
 * version is behind. The dialog opens once per browser session; the banner
 * and the composer notice stay until they agree.
 */
export function startRulesGate(user) {
  signedIn = user ?? null;
  const status = readRulesStatus(user);
  setGated(status.required);
  if (status.required && !dialogShownThisSession()) void openRulesDialog();
}

export function stopRulesGate() {
  signedIn = null;
  setGated(false);
  dialog?.close();
}

window.addEventListener('chitchat:rules-required', () => {
  if (!signedIn) return;
  setGated(true);
  void openRulesDialog();
});

document.addEventListener('click', (event) => {
  if (event.target instanceof Element && event.target.closest('[data-rules-review]')) {
    event.preventDefault();
    void openRulesDialog();
  }
});

function setGated(value) {
  gated = value;
  document.documentElement.classList.toggle('rules-gated', value);
  for (const node of document.querySelectorAll('[data-rules-gate]')) node.classList.toggle('hidden', !value);
}

function dialogShownThisSession() {
  try {
    return window.sessionStorage.getItem(DIALOG_SHOWN_KEY) === '1';
  } catch {
    return false;
  }
}

function rememberDialogShown() {
  try {
    window.sessionStorage.setItem(DIALOG_SHOWN_KEY, '1');
  } catch {
    // Without storage it may open again on the next page; harmless.
  }
}

function buildDialog() {
  const root = document.createElement('dialog');
  root.className = 'room-dialog rules-dialog';
  root.setAttribute('aria-labelledby', 'rules-dialog-title');
  root.innerHTML = `
    <div class="form-stack">
      <header class="dialog-header"><h2 id="rules-dialog-title" tabindex="-1"></h2></header>
      <p class="rules-change-summary hidden"></p>
      <p class="rules-note hidden" role="status"></p>
      <div class="rules-body" tabindex="0" aria-label="Community rules"></div>
      <p class="rules-external hidden"><a target="_blank" rel="noopener">Read the community rules<span class="visually-hidden"> (opens another site)</span><span aria-hidden="true"> ↗</span></a></p>
      <p class="rules-explanation">Agree to keep writing. You can still read either way.</p>
      <p class="error-text" role="alert"></p>
      <div class="action-row">
        <button class="secondary-button" type="button" data-rules-later>Not now</button>
        <button class="primary-button" type="button" data-rules-accept>I agree</button>
      </div>
      <p class="rules-leave account-muted hidden">Don't agree? You can <a href="/account.php#account-closure-heading">close your account</a> in Account.</p>
    </div>`;
  root.querySelector('[data-rules-later]').addEventListener('click', () => root.close());
  root.querySelector('[data-rules-accept]').addEventListener('click', () => void agree());
  document.body.append(root);
  return root;
}

let current = null;

async function openRulesDialog() {
  dialog ??= buildDialog();
  rememberDialogShown();
  const title = dialog.querySelector('#rules-dialog-title');
  const firstTime = readRulesStatus(signedIn).acceptedVersion === null;
  title.textContent = firstTime ? 'Please agree to the community rules' : 'The community rules have changed';
  dialog.querySelector('.rules-leave').classList.toggle('hidden', signedIn?.guest === true);
  if (!dialog.open) dialog.showModal();
  title.focus();
  await loadRules();
}

async function loadRules({ updatedAgain = false } = {}) {
  const body = dialog.querySelector('.rules-body');
  const external = dialog.querySelector('.rules-external');
  const summary = dialog.querySelector('.rules-change-summary');
  const note = dialog.querySelector('.rules-note');
  const accept = dialog.querySelector('[data-rules-accept]');
  const error = dialog.querySelector('.error-text');
  error.textContent = '';
  accept.disabled = true;
  body.classList.remove('hidden');
  body.removeAttribute('lang');
  body.replaceChildren(Object.assign(document.createElement('p'), {
    className: 'account-muted',
    textContent: 'Loading the community rules…',
  }));
  external.classList.add('hidden');
  note.classList.toggle('hidden', !updatedAgain);
  note.textContent = updatedAgain ? 'The rules were updated again just now.' : '';
  try {
    current = await fetchRules();
  } catch (failure) {
    current = null;
    // The rules were removed meanwhile: there is nothing left to agree to.
    if (failure instanceof ApiError && failure.code === POLICY_NOT_FOUND) {
      rulesWithdrawn();
      return;
    }
    body.replaceChildren(Object.assign(document.createElement('p'), {
      textContent: 'The rules couldn’t be loaded. Close this and try again in a moment.',
    }));
    return;
  }
  summary.classList.toggle('hidden', !current.changeSummary);
  summary.textContent = current.changeSummary ? `What changed: “${current.changeSummary}”` : '';
  if (current.source === 'external' || !current.html) {
    body.classList.add('hidden');
    external.classList.remove('hidden');
    external.querySelector('a').href = current.url ?? policies.rules?.url ?? '#';
  } else {
    // Server-rendered with raw HTML escaped and unsafe links dropped (#160).
    // The text keeps its own language, and a translation follows in its own (#429).
    body.lang = current.lang;
    body.innerHTML = current.html + translationSection(current.translation, current.lang);
    for (const link of body.querySelectorAll('a[href]')) {
      link.target = '_blank';
      link.rel = 'noopener';
    }
  }
  accept.disabled = !current.version;
}

/** A translation's heading, in the translation's own language. */
const TRANSLATION_LABELS = { de: 'Deutsche Fassung', en: 'English version' };

/**
 * The translation after the binding text, as on the public page. Its HTML is
 * server-rendered like the text, with headings one level lower; the language
 * comes from a fixed list, so nothing here is unescaped user input.
 */
function translationSection(translation, documentLang) {
  if (!translation?.html || !TRANSLATION_LABELS[translation.lang] || translation.lang === documentLang) return '';
  return `<section class="policy-translation" lang="${translation.lang}">`
    + `<h2>${TRANSLATION_LABELS[translation.lang]}</h2><div class="policy-content">${translation.html}</div></section>`;
}

async function agree() {
  if (!current?.version) return;
  const accept = dialog.querySelector('[data-rules-accept]');
  const error = dialog.querySelector('.error-text');
  accept.disabled = true;
  error.textContent = '';
  try {
    await acceptRules(current.version);
    if (signedIn) {
      signedIn = { ...signedIn, rules: { ...(signedIn.rules ?? {}), accepted_version: current.version, acceptance_required: false } };
    }
    setGated(false);
    dialog.close();
    announce('Thanks. You can write again.');
    window.dispatchEvent(new CustomEvent('chitchat:rules-accepted', { detail: { version: current.version } }));
  } catch (failure) {
    if (failure instanceof ApiError && failure.code === RULES_VERSION_OUTDATED) {
      await loadRules({ updatedAgain: true });
      return;
    }
    error.textContent = failure instanceof Error ? failure.message : 'That didn’t work. Try again.';
    accept.disabled = false;
  }
}

function rulesWithdrawn() {
  if (signedIn) {
    signedIn = { ...signedIn, rules: { ...(signedIn.rules ?? {}), acceptance_required: false } };
  }
  setGated(false);
  dialog?.close();
  announce('The community rules were removed. You can write again.');
  window.dispatchEvent(new CustomEvent('chitchat:rules-accepted', { detail: { version: null } }));
}

function announce(message) {
  let region = document.getElementById('rules-announcer');
  if (!region) {
    region = document.createElement('div');
    region.id = 'rules-announcer';
    region.className = 'visually-hidden';
    region.setAttribute('role', 'status');
    document.body.append(region);
  }
  region.textContent = '';
  window.setTimeout(() => { region.textContent = message; }, 50);
}

/** Whether writing is paused right now (for features that want to skip a doomed request). */
export function writingPaused() {
  return gated;
}
