// The signed-in shell (S2, #168; markup in src/View/AppShell.php). The rail
// on wide screens and the bottom bar on phones are one navigation landmark.
// This module shows it once the session is known, decides who sees what, and
// fills the Activity badge. It adds no endpoint: the badge uses the same
// summary request the old bell used, and only on pages whose own scripts
// don't already report the count (they send `chitchat:activity-count`).

import { apiGet } from './api.js';
import { isGuestName } from './guest.js';
import { forgetShell, rememberShell } from './shell-state.js';

// Each start() supersedes an earlier one still waiting for the session.
let generation = 0;

const frame = document.querySelector('.app-frame');
const nav = document.getElementById('app-nav');

if (frame && nav) {
  window.addEventListener('chitchat:activity-count', (event) => renderActivity(event.detail?.count));
  // Direct messages (S2c): the Direct page reports exact counts; elsewhere a new DM refreshes them.
  window.addEventListener('chitchat:direct-count', (event) => renderBadge('direct', event.detail?.count));
  window.addEventListener('chitchat:realtime', (event) => {
    if (event.detail?.type === 'direct_message' && !directIsPage()) scheduleDirect();
  });
  // Signing in, out or starting a guest visit happens in place on the Rooms page.
  window.addEventListener('chitchat:session-changed', () => { void start(); });
  watchKeyboard();
  watchToastClearance();
  void start();
}

async function start() {
  const run = ++generation;
  let session;
  try {
    session = await apiGet('/api/v1/session.php');
  } catch {
    return;
  }
  if (run !== generation) return;
  const user = session?.user;
  if (!user) {
    nav.hidden = true;
    frame.classList.remove('has-nav');
    forgetShell();
    return;
  }

  const guest = user.guest === true || isGuestName(user.username);
  // Guests look around without an account: Direct and Activity are for members; You is short.
  for (const entry of nav.querySelectorAll('[data-members-only]')) entry.hidden = guest;
  nav.hidden = false;
  frame.classList.add('has-nav');
  remember({ guest });
  if (guest) {
    placeSteward(null);
    return;
  }

  if (frame.dataset.activitySource !== 'page') void refreshActivity();
  if (!directIsPage()) void refreshDirect();
  placeSteward(session.stewarding);
  showStewardNav(session.stewarding);
}

/** For the next page in this tab (shell-memory.js), and only while the navigation shows. */
function remember(part) {
  if (!nav.hidden) rememberShell(part);
}

async function refreshActivity() {
  try {
    const payload = await apiGet('/api/v1/account/notifications/list.php?limit=1');
    renderActivity(payload?.unread_count);
  } catch {
    // The badge stays empty; the Activity page itself shows any error.
  }
}

function renderActivity(count) {
  renderBadge('activity', count);
}

let directTimer = 0;

/** The Direct page counts its own conversations and reports them. */
function directIsPage() {
  return frame.dataset.tab === 'direct';
}

function scheduleDirect() {
  window.clearTimeout(directTimer);
  directTimer = window.setTimeout(() => void refreshDirect(), 300);
}

async function refreshDirect() {
  try {
    const payload = await apiGet('/api/v1/direct-messages/conversations.php');
    const conversations = Array.isArray(payload?.conversations) ? payload.conversations : [];
    renderBadge('direct', conversations.reduce((sum, item) => sum + (Number.isInteger(item?.unread_count) ? item.unread_count : 0), 0));
  } catch {
    // Without a count the tab simply shows no badge.
  }
}

/** A tab's unread badge, read as part of its name ("Direct, 3 unread"). */
function renderBadge(key, count) {
  const unread = Number.isInteger(count) && count > 0 ? count : 0;
  const link = nav.querySelector(`.app-nav-item[data-tab="${key}"]`);
  const badge = link?.querySelector(`[data-badge="${key}"]`);
  const spoken = link?.querySelector(`[data-badge-label="${key}"]`);
  if (!link || !badge) return;
  badge.textContent = unread > 99 ? '99+' : String(unread);
  badge.hidden = unread === 0;
  // Read after the visible label: "Activity, 3 unread" (no aria-label, so the name keeps the visible text).
  if (spoken) spoken.textContent = unread === 0 ? '' : `, ${unread} unread`;
  remember({ [key]: unread });
}

// session.php's `stewarding` (#456) is the server's rule for each Stewarding page
// (StewardAccess), so the rail, the You card and the Stewarding nav can't disagree.
function placeSteward(stewarding) {
  const destination = stewarding?.administration === true ? '/admin.php'
    : stewarding?.moderation === true ? '/moderation.php' : null;
  const holder = nav.querySelector('.app-nav-steward');
  const link = holder?.querySelector('a');
  if (holder && link) {
    holder.hidden = destination === null;
    if (destination) link.href = destination;
    remember({ steward: destination });
  }
  // On You, the same way in; it is the only one on phones, where the bar has no Stewarding.
  const card = document.getElementById('you-steward-card');
  const cardLink = document.getElementById('you-steward-link');
  if (card && cardLink) {
    card.classList.toggle('hidden', destination === null);
    if (destination) cardLink.href = destination;
  }
}

/**
 * The Stewarding pages' own navigation (StewardNav.php): the pages `stewarding`
 * allows, and always the current one. One item alone is noise, so the bar needs two.
 */
function showStewardNav(stewarding) {
  const bar = document.querySelector('.steward-nav');
  if (!bar || !stewarding) return;
  let shown = 0;
  for (const item of bar.querySelectorAll('[data-steward-page]')) {
    const allowed = stewarding[item.dataset.stewardPage] === true
      || item.querySelector('[aria-current="page"]') !== null;
    item.hidden = !allowed;
    if (allowed) shown += 1;
  }
  bar.hidden = shown < 2;
}

/**
 * Toasts sit at the bottom, above whatever is fixed there: the composer in a
 * conversation, the bottom bar on phones (Lantern Next L9). CSS can't know
 * the composer's height (it grows with its text), so it is measured into
 * --toast-clear, which app.css adds to the toast region's offset.
 */
function watchToastClearance() {
  const candidates = () => [nav, document.getElementById('composer-wrap'), document.getElementById('dm-composer')].filter(Boolean);
  const update = () => {
    let clear = 0;
    for (const node of candidates()) {
      const box = node.getBoundingClientRect();
      // Only what is shown and sits at the bottom of the window (the stage has a margin under it).
      if (box.width === 0 || box.height === 0 || box.bottom < window.innerHeight * 0.8 || box.height > window.innerHeight * 0.6) continue;
      clear = Math.max(clear, window.innerHeight - box.top);
    }
    document.documentElement.style.setProperty('--toast-clear', `${Math.round(clear)}px`);
  };
  if ('ResizeObserver' in window) {
    const observer = new ResizeObserver(update);
    for (const node of candidates()) observer.observe(node);
  }
  window.addEventListener('resize', update);
  update();
}

/**
 * The bottom bar leaves while the on-screen keyboard is up, so the composer
 * keeps its room. CSS covers a focused text field; this covers keyboards that
 * stay open without one (the visual viewport shrinks well below the window).
 */
function watchKeyboard() {
  const viewport = window.visualViewport;
  if (!viewport) return;
  const update = () => {
    frame.toggleAttribute('data-keyboard', viewport.height < window.innerHeight * 0.75);
  };
  viewport.addEventListener('resize', update);
  update();
}
