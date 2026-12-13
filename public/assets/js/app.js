import { ApiError, apiGet, apiPost, isPageLeft, logError, setCsrfToken } from './api.js';
import { MESSAGE_NOT_SENT, errorText, failedSending } from './unavailable.js';
import { announce, announceIncoming, markKnown, resetAnnouncements } from './announcer.js';
import { controlItem, dayItem, dayKey, moreButton, newMessagesItem, reactButton, reconcile, runPositions, signatureOf } from './transcript.js';
import { identityHueIndex } from './identity-hue.js';
import { lantern, renderRoomList as drawRoomList, unreadRoomMentions } from './room-list.js';
import { attachTranscriptKeys } from './transcript-keys.js';
import { countLiveMessage } from './unread-count.js';
import { LONG_OUTAGE_NOTICE, RECOVERED_NOTICE, keepEventStream, sessionProbe } from './realtime-stream.js';
import { createConnectionStatus } from './connection-status.js';
import { createPresenceClient } from './presence.js';
import { renderMessageBody, buildReplyPreview, buildReactionBar } from './message-content.js';
import { attachMentionAutocomplete } from './mention-autocomplete.js';
import { attachEmojiPicker } from './emoji-picker.js';
import { createRegistrationChallenge } from './registration-challenge.js';
import { attachPhoto, avatarTone, initials } from './avatar.js';
import { REVOKED_NOTICE, takeSignedOutNotice } from './signed-out-notice.js';
import { nameButton, setModerationRoom } from './name-menu.js';
import { attachNameCompletion } from './name-completion.js';
import { createTypingIndicator, createTypingSignal } from './typing.js';
import { withProviderIcon } from './provider-icons.js';
import { COMMANDS, SHRUG, attachCommandSuggestions, parseSlashCommand, showCommandHelp, splitTarget } from './slash-commands.js';
import { alertUser } from './attention.js';
import { formatDateTime } from './datetime.js';
import { guestBadge, isGuestName, markGuestAvatar } from './guest.js';
import { renderNewLook } from './new-look.js';
import { agreementErrorMessage, guestAgreement, registrationAgreement, renderSignedOutAgreements, startRulesGate } from './rules.js';
import { openResetIfRequested, showKeyStepInCard } from './password-reset.js';
import { issuedKey } from './recovery.js';
import { renderRecoveryNudge, setRecoveryNudgeUser } from './recovery-nudge.js';
import { phoneListShowing } from './pane-stack.js';
import { confirmAction } from './confirm-dialog.js';
import { renderSeason } from './sign-in-season.js';
import { renamedUser, renameInMessages, renameInPings } from './renames.js';
import { startUsernameGate, stopUsernameGate } from './username-gate.js';
import { autosize } from './autosize.js';
import { refocusComposer } from './refocus.js';
import { applyUploadsAllowed, refreshUploadsAllowed } from './uploads-allowed.js';

const registrationChallenge = createRegistrationChallenge();
const guestChallenge = createRegistrationChallenge('/api/v1/guest/challenge.php');
const GUEST_BANNER_KEY = 'chitchat.guestBannerDismissed';
const GUEST_COMMANDS = ['me', 'shrug', 'help'];

const state = {
  user: null,
  rooms: [],
  currentRoom: null,
  readMarker: null,
  newWhileAway: 0,
  // People this account ignores in rooms, and their messages shown anyway.
  ignored: new Set(),
  revealed: new Set(),
  messages: [],
  messageIds: new Set(),
  oldestMessageId: null,
  stream: null,
  settledResume: false,
  replyTo: null,
  roomMembers: [],
  pings: [],
  // Whether the sign-in page offers "Look around as a guest".
  guestAccess: false,
  // Unread room mentions from the notification list (navigation.js fetches it for the Activity badge).
  mentions: [],
  // Phones: whether "Find rooms" has opened Other rooms.
  othersOpen: false,
};

const phoneWidth = window.matchMedia('(max-width: 47.99rem)');

const elements = {};
let presence = null;
let mentionAutocomplete = null;
let transcriptKeys = null;
let commandSuggestions = null;
let roomTyping = null;
let typingSignal = null;

window.addEventListener('DOMContentLoaded', () => {
  bindElements();
  bindEvents();
  // navigation.js reads the notification list for the Activity badge and passes the unread mentions on.
  window.addEventListener('chitchat:notifications', (event) => {
    state.mentions = unreadRoomMentions(event.detail?.notifications);
    if (!state.user) return;
    renderRoomList();
    if (document.visibilityState === 'visible') void readCurrentRoomMentions();
  });
  phoneWidth.addEventListener('change', () => { if (state.user) renderRoomList(); });
  presence = createPresenceClient({
    getCurrentRoom: () => state.currentRoom,
    getCurrentUserId: () => state.user?.id ?? null,
    canOccupy: canUsePresence,
    onExpired: handlePresenceExpired,
    onUnauthorized: () => forceSignedOut(sessionEndedMessage()),
    toast,
  });
  bootstrap().catch(handleFatalError);
});

function bindElements() {
  for (const id of [
    'app-loading',
    'auth-shell',
    'login-tab',
    'register-tab',
    'register-provider-note',
    'register-provider-text',
    'register-provider-cancel',
    'register-password-field',
    'login-form',
    'login-username',
    'login-password',
    'register-form',
    'register-username',
    'register-password',
    'register-birth-date',
    'register-website',
    'auth-error',
    'chat-shell',
    'connection-status',
    'room-list',
    'current-user',
    'new-room-button',
    'room-title',
    'room-info',
    'join-button',
    'empty-state',
    'message-list',
    'load-older-button',
    'jump-latest',
    'typing-indicator',
    'composer-wrap',
    'composer-form',
    'muted-notice',
    'composer-input',
    'emoji-button',
    'send-button',
    'toast-region',
    'room-dialog',
    'room-create-form',
    'room-key',
    'room-name',
    'room-info-line',
    'room-visibility',
    'room-minimum-age',
    'room-inactivity-timeout',
    'room-dialog-error',
    'room-dialog-cancel',
    'reply-banner',
    'reply-banner-text',
    'reply-banner-cancel',
    'guest-banner',
    'guest-banner-dismiss',
    'guest-readonly-notice',
    'room-guest-access',
  ]) {
    const element = document.getElementById(id);
    if (!element) {
      throw new Error(`Missing required interface element: ${id}`);
    }
    elements[id] = element;
  }
}

function bindEvents() {
  // One row when empty, taller as the text wraps (#256).
  autosize(elements['composer-input']);
  elements['login-tab'].addEventListener('click', () => showAuthMode('login'));
  elements['register-tab'].addEventListener('click', () => showAuthMode('register'));
  elements['register-provider-cancel'].addEventListener('click', cancelProviderSignUp);
  elements['login-form'].addEventListener('submit', submitLogin);
  elements['register-form'].addEventListener('submit', submitRegistration);
  // The challenge's issue time starts the server's minimum-fill clock, so it is
  // fetched as soon as the form is shown or used, however it was reached.
  elements['register-form'].addEventListener('focusin', () => {
    registrationChallenge.prepare().catch(() => {});
  });
  elements['join-button'].addEventListener('click', joinCurrentRoom);
  document.getElementById('room-leave-button')?.addEventListener('click', leaveCurrentRoom);
  elements['composer-form'].addEventListener('submit', submitMessage);
  elements['composer-input'].addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && !event.shiftKey) {
      if (mentionAutocomplete?.isOpen() || commandSuggestions?.isOpen()) return;
      event.preventDefault();
      elements['composer-form'].requestSubmit();
    }
  });
  roomTyping = createTypingIndicator(elements['typing-indicator']);
  typingSignal = createTypingSignal(() => apiPost('/api/v1/typing.php', { room_id: state.currentRoom.id }));
  elements['composer-input'].addEventListener('input', () => {
    if (state.shareTyping && state.currentRoom?.member_role) typingSignal.input(elements['composer-input'].value);
  });
  // Before name completion, so Tab picks a command rather than a name.
  commandSuggestions = attachCommandSuggestions(elements['composer-input'], availableCommands);
  mentionAutocomplete = attachMentionAutocomplete(elements['composer-input'], searchRoomMentions);
  attachNameCompletion(elements['composer-input'], completionCandidates);
  attachEmojiPicker(elements['emoji-button'], elements['composer-input']);
  elements['load-older-button'].addEventListener('click', loadOlderMessages);
  transcriptKeys = attachTranscriptKeys(elements['message-list'], {
    composer: elements['composer-input'],
    loadOlder: loadOlderMessages,
    canLoadOlder: () => !elements['load-older-button'].classList.contains('hidden'),
    selfName: () => state.user?.username ?? null,
  });
  elements['jump-latest'].addEventListener('click', jumpToLatest);
  elements['message-list'].addEventListener('scroll', onMessageListScroll, { passive: true });
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && isNearBottom()) scheduleMarkRead();
  });
  window.addEventListener('chitchat:ignore-changed', (event) => {
    const { userId, ignored } = event.detail ?? {};
    if (!Number.isInteger(userId)) return;
    if (ignored) state.ignored.add(userId);
    else state.ignored.delete(userId);
    renderMessages();
  });
  elements['reply-banner-cancel'].addEventListener('click', clearReplyTo);
  elements['new-room-button'].addEventListener('click', openRoomDialog);
  elements['room-dialog-cancel'].addEventListener('click', () => elements['room-dialog'].close());
  elements['room-create-form'].addEventListener('submit', createRoom);
  for (const field of [elements['room-visibility'], elements['room-minimum-age']]) {
    field.addEventListener('input', syncRoomGuestAccess);
  }
  for (const button of document.querySelectorAll('[data-guest-start]')) {
    button.addEventListener('click', startGuest);
  }
  elements['guest-banner-dismiss'].addEventListener('click', () => {
    elements['guest-banner'].classList.add('hidden');
    try {
      window.sessionStorage.setItem(GUEST_BANNER_KEY, '1');
    } catch {
      // Without storage the banner returns on the next page load.
    }
  });
}

async function bootstrap() {
  const session = await apiGet('/api/v1/session.php');
  setCsrfToken(session.csrf_token);
  state.ignored = new Set(Array.isArray(session.ignored_user_ids) ? session.ignored_user_ids : []);
  state.shareTyping = session.share_typing !== false;
  state.settledResume = session.capabilities?.realtime_settled_resume === true;
  renderLockdown(session.lockdown);
  renderSignInProviders(session.sign_in_providers);
  renderSignedOutAgreements(session);
  // The installation's seasonal decoration on the sign-in screen (#242), when one is chosen.
  renderSeason(session.sign_in_decoration);
  state.guestAccess = session.guest_access === true;
  elements['app-loading'].classList.add('hidden');

  // "Create an account" ends a guest visit and opens registration.
  const wantsRegistration = consumeRegisterParameter();
  if (session.user?.guest && wantsRegistration) {
    await leaveGuestVisit();
    showSignedOutPage('register');
    toast('Your guest visit has ended. Create your account below.');
    return;
  }

  if (session.user) {
    openResetIfRequested({ signedIn: true });
    await enterApplication(session.user, session);
  } else {
    renderGuestEntry();
    showAuthMode(session.pending_sign_up || wantsRegistration ? 'register' : 'login');
    setProviderSignUp(session.pending_sign_up ?? null);
    showSignInErrorFromRedirect();
    elements['auth-shell'].classList.remove('hidden');
    // Signed out on You (or from another device): one line saying so.
    showSignedOutMessage();
    openResetIfRequested();
    if (session.pending_sign_up) elements['register-username'].focus();
  }
}

async function enterApplication(user, session = null) {
  state.user = user;
  const guest = user.guest === true;
  // Upload controls follow uploads_allowed (#496): from the page's session, or asked for after signing in.
  if (session) applyUploadsAllowed(session);
  else if (!guest) void refreshUploadsAllowed().catch(() => {});
  window.chitchatTheme?.setGuest(guest);
  elements['chat-shell'].classList.toggle('guest-mode', guest);
  elements['auth-shell'].classList.add('hidden');
  elements['chat-shell'].classList.remove('hidden');
  // Other modules read who is signed in from here; You shows it to people (S2b).
  elements['current-user'].textContent = user.username;
  renderGuestBanner();
  renderNewLook(user);
  startRulesGate(user);
  startUsernameGate(user);
  setRecoveryNudgeUser(user.id);
  renderRecoveryNudge(user, { lockdown: document.getElementById('chat-lockdown')?.classList.contains('hidden') === false });
  elements['new-room-button'].classList.toggle('hidden', !canCreateRooms(user));
  clearAuthError();
  presence.start();
  startEventStream();
  await loadRooms();
}

const GREETINGS = { login: 'Welcome back', register: 'Make yourself at home' };
const GUEST_ENDED_NOTICE = 'Your guest visit has ended.';
// Whether the account just signed out was a guest (#328): a late 401 arrives after
// state.user is cleared, and must still say the visit ended, not "another device".
let signedOutGuest = false;

function showAuthMode(mode) {
  const login = mode === 'login';
  const greeting = document.getElementById('auth-greeting');
  if (greeting) greeting.textContent = GREETINGS[login ? 'login' : 'register'];
  elements['login-tab'].setAttribute('aria-selected', String(login));
  elements['register-tab'].setAttribute('aria-selected', String(!login));
  elements['login-form'].classList.toggle('hidden', !login);
  elements['register-form'].classList.toggle('hidden', login);
  clearAuthError();
  if (!login) registrationChallenge.prepare().catch(() => {});
}

async function submitLogin(event) {
  event.preventDefault();
  setFormBusy(elements['login-form'], true);
  clearAuthError();

  try {
    const response = await apiPost('/api/v1/login.php', {
      username: elements['login-username'].value,
      password: elements['login-password'].value,
    });
    elements['login-form'].reset();
    await enterApplication(response.user);
  } catch (error) {
    showAuthError(error);
  } finally {
    setFormBusy(elements['login-form'], false);
  }
}

async function submitRegistration(event) {
  event.preventDefault();
  setFormBusy(elements['register-form'], true);
  clearAuthError();

  try {
    const agreement = registrationAgreement();
    const proof = await registrationChallenge.solution();
    const details = {
      ...agreement,
      username: elements['register-username'].value,
      birth_date: elements['register-birth-date'].value || null,
      website: elements['register-website'].value,
      challenge_nonce: proof?.nonce ?? null,
      challenge_solution: proof?.solution ?? null,
    };
    // After Google or Twitch confirmed who this is, no password is needed.
    const response = state.providerSignUp
      ? await apiPost('/api/v1/oidc/register.php', details)
      : await apiPost('/api/v1/register.php', { ...details, password: elements['register-password'].value });
    registrationChallenge.reset();
    elements['register-form'].reset();
    setProviderSignUp(null);
    // A password account gets its recovery key once, before the chat opens (#155).
    const key = issuedKey(response);
    if (key && showKeyStepInCard({
      eyebrow: 'One more thing',
      title: 'Save your recovery key',
      intro: 'If you ever forget your password, this key lets you set a new one yourself. We can show it only this once.',
      key,
      username: response.user?.username ?? '',
      continueLabel: `Continue to ${document.querySelector('meta[name="application-name"]')?.content || 'ChitChat'}`,
      onContinue: () => void enterApplication(response.user),
    })) return;
    await enterApplication(response.user);
  } catch (error) {
    // Every submission consumes the challenge, so prepare a fresh one.
    registrationChallenge.reset();
    registrationChallenge.prepare().catch(() => {});
    const rulesMessage = await agreementErrorMessage(error);
    if (rulesMessage) elements['auth-error'].textContent = rulesMessage;
    else showAuthError(error);
  } finally {
    setFormBusy(elements['register-form'], false);
  }
}

// ---- Guests ----

/** "Look around as a guest": solve the puzzle, start a guest session, and go in. */
async function startGuest(event) {
  const buttons = [...document.querySelectorAll('[data-guest-start]')];
  for (const button of buttons) button.disabled = true;
  clearAuthError();
  try {
    const proof = await guestChallenge.solution();
    const response = await apiPost('/api/v1/guest/start.php', {
      ...guestAgreement(),
      challenge_nonce: proof?.nonce ?? null,
      challenge_solution: proof?.solution ?? null,
    });
    await enterApplication(response.user);
  } catch (error) {
    const rulesMessage = await agreementErrorMessage(error, { guest: true });
    if (rulesMessage) elements['auth-error'].textContent = rulesMessage;
    else showAuthError(error);
    event?.target?.focus?.();
  } finally {
    // Each attempt uses up its puzzle.
    guestChallenge.reset();
    for (const button of buttons) button.disabled = false;
  }
}

function renderGuestEntry() {
  for (const entry of document.querySelectorAll('[data-guest-entry]')) {
    entry.classList.toggle('hidden', !state.guestAccess);
  }
}

function renderGuestBanner() {
  let dismissed = false;
  try {
    dismissed = window.sessionStorage.getItem(GUEST_BANNER_KEY) === '1';
  } catch {
    dismissed = false;
  }
  const guest = state.user?.guest === true;
  elements['guest-banner'].querySelector('[data-guest-name]').textContent = guest ? state.user.username : '';
  elements['guest-banner'].classList.toggle('hidden', !guest || dismissed);
}

async function leaveGuestVisit() {
  try {
    await apiPost('/api/v1/logout.php');
  } catch {
    // The visit ends on its own when it idles out.
  }
  window.chitchatTheme?.setGuest(false);
  try {
    window.sessionStorage.removeItem(GUEST_BANNER_KEY);
  } catch {
    // Nothing to forget.
  }
  const session = await apiGet('/api/v1/session.php');
  setCsrfToken(session.csrf_token);
  state.guestAccess = session.guest_access === true;
  renderSignedOutAgreements(session);
}

function consumeRegisterParameter() {
  const parameters = new URLSearchParams(window.location.search);
  if (!parameters.has('register')) return false;
  parameters.delete('register');
  const query = parameters.toString();
  window.history.replaceState(null, '', `${window.location.pathname}${query ? `?${query}` : ''}`);
  return true;
}

function showSignedOutPage(mode) {
  renderGuestEntry();
  showAuthMode(mode);
  elements['auth-shell'].classList.remove('hidden');
  showSignedOutMessage();
  if (mode === 'register') elements['register-username'].focus();
}

/** Signing out on You (sign-out.js) leaves one line for the sign-in screen. */
function showSignedOutMessage() {
  showAuthNotice(takeSignedOutNotice());
}

/**
 * One line on the sign-in card (S3): signed out, from here or another device
 * (#205). The server says session_revoked only once; requests still in flight
 * come back as plain 401s. So a line already showing is replaced only by a
 * weightier one: another device first, then the end of a guest visit, then
 * the generic "session has ended". The strip is filled while the shell may
 * still be hidden, so the line is also spoken through the page announcer.
 */
function showAuthNotice(message, { keepWeightier = false } = {}) {
  const notice = document.getElementById('auth-notice');
  if (!notice) return;
  const current = notice.classList.contains('hidden') ? '' : notice.textContent;
  if (keepWeightier && current && noticeWeight(current) >= noticeWeight(message ?? '')) return;
  notice.textContent = message ?? '';
  notice.classList.toggle('hidden', !message);
  if (message) announce(message);
}

function noticeWeight(message) {
  if (message === REVOKED_NOTICE) return 3;
  if (message === GUEST_ENDED_NOTICE) return 2;
  return message ? 1 : 0;
}

/** A guest posts only where the room lets guests write. */
function guestReadOnly(room) {
  return state.user?.guest === true && room?.guest_access !== 'write';
}


async function loadRooms(preferredRoomId = null) {
  try {
    const response = await apiGet('/api/v1/rooms/list.php');
    state.rooms = Array.isArray(response.rooms) ? response.rooms : [];
    renderRoomList();

    const desiredId = preferredRoomId ?? state.currentRoom?.id ?? null;
    // On the phone list screen nothing opens until a room is chosen.
    const initial = phoneListShowing() ? null : chooseInitialRoom();
    const desired = desiredId === null
      ? initial
      : state.rooms.find((room) => room.id === desiredId) ?? initial;

    if (desired) {
      await selectRoom(desired);
    } else {
      state.currentRoom = null;
      renderNoRoom();
      await presence.enterCurrentRoom(true);
    }
  } catch (error) {
    handleApiFailure(error);
  }
}

// A rooms_changed event only says "your room list may differ now"; bursts
// (several invitations, a rename right after creation) collapse into one fetch.
let roomListRefreshTimer = null;

function scheduleRoomListRefresh() {
  window.clearTimeout(roomListRefreshTimer);
  roomListRefreshTimer = window.setTimeout(() => {
    refreshRoomList().catch(handleApiFailure);
  }, 250);
}

async function refreshRoomList() {
  const response = await apiGet('/api/v1/rooms/list.php');
  state.rooms = Array.isArray(response.rooms) ? response.rooms : [];
  const current = state.currentRoom;
  if (!current) {
    renderRoomList();
    if (state.rooms.length > 0) {
      await loadRooms();
    }
    return;
  }

  const fresh = state.rooms.find((room) => room.id === current.id);
  if (!fresh) {
    // The open room was deleted or is no longer visible to this account.
    toast(`#${current.name} is no longer available.`);
    state.currentRoom = null;
    await loadRooms();
    return;
  }
  if (canReadHistory(fresh) !== canReadHistory(current)) {
    await selectRoom(fresh);
    return;
  }
  state.currentRoom = fresh;
  renderRoomList();
  renderRoomHeader();
}

function chooseInitialRoom() {
  return state.rooms.find((room) => room.member_role !== null) ?? state.rooms[0] ?? null;
}

function renderRoomList() {
  drawRoomList(elements['room-list'], {
    rooms: state.rooms,
    currentRoomId: state.currentRoom?.id ?? null,
    // The open room's mentions are being read; they don't call from the list.
    mentions: state.mentions.filter((mention) => mention.roomId !== state.currentRoom?.id),
    canCreate: canCreateRooms(state.user),
    compact: phoneWidth.matches,
    othersOpen: state.othersOpen,
    readOnly: guestReadOnly,
    onOpen: (room, event, link) => {
      // panes.js: close the tablet overlay, or push the conversation on phones.
      // A scripted click (a deep link) opens it without moving focus.
      window.dispatchEvent(new CustomEvent('chitchat:room-chosen', { detail: { opener: link, user: event.isTrusted } }));
      selectRoom(room);
    },
    onJoin: (room, button) => { void joinRoom(room, button); },
    onOpenMention: (mention) => { void openMention(mention); },
    onToggleOthers: (open) => {
      state.othersOpen = open;
      renderRoomList();
      if (open) elements['room-list'].querySelector('#room-group-others .room-button')?.focus();
    },
  });
}

/** The pinned mention's Open: marked read, then the exact message (the deep link already handles it). */
async function openMention(mention) {
  try {
    await apiPost('/api/v1/account/notifications/read.php', { ids: [mention.id] });
  } catch {
    // The link still opens; the mention stays unread until it's marked.
  }
  window.location.assign(mention.link);
}

/** Mentions in the room being read are read too: its "@" and the card go. */
async function readCurrentRoomMentions() {
  const roomId = state.currentRoom?.id;
  const ids = state.mentions.filter((mention) => mention.roomId === roomId).map((mention) => mention.id);
  if (!roomId || ids.length === 0 || !state.currentRoom.member_role) return;
  state.mentions = state.mentions.filter((mention) => mention.roomId !== roomId);
  try {
    await apiPost('/api/v1/account/notifications/read.php', { ids });
    window.dispatchEvent(new CustomEvent('chitchat:notifications-changed'));
  } catch {
    // The next refresh brings them back; nothing is lost.
  }
}

// Each choice of a room supersedes any still loading (#402). The same room can be chosen
// more than once while the page settles (sign-in's own choice, a room-list refresh, a
// click), and each would otherwise clear the transcript and redraw it when its load lands,
// under a reader's pointer and scroll position.
let roomSelection = 0;

async function selectRoom(chosen) {
  let room = chosen;
  const selection = ++roomSelection;
  // The previous room's "N here now" and glow never carry over; presence for this room fills them in.
  const here = document.getElementById('room-here');
  if (here && state.currentRoom?.id !== chosen?.id) {
    here.hidden = true;
    here.textContent = '';
  }
  if (state.user?.guest && room.member_role === null) {
    try {
      room = (await apiPost('/api/v1/rooms/join.php', { room_id: room.id })).room ?? room;
      const index = state.rooms.findIndex((candidate) => candidate.id === room.id);
      if (index !== -1) state.rooms[index] = { ...state.rooms[index], ...room };
    } catch (error) {
      handleApiFailure(error);
    }
  }
  if (selection !== roomSelection) return;
  state.currentRoom = room;
  resetAnnouncements();
  transcriptKeys?.reset();
  setModerationRoom(room.id, room.name);
  roomTyping?.clear();
  // Where this visit's "New messages" divider goes; it stays put while here.
  state.readMarker = Number.isInteger(room.last_read_message_id) && (room.unread_count ?? 0) > 0
    ? room.last_read_message_id
    : null;
  state.newWhileAway = 0;
  elements['jump-latest'].classList.add('hidden');
  state.roomMembers = [];
  state.pings = [];
  delete elements['message-list'].dataset.highlightMessageId;
  state.messages = [];
  state.messageIds = new Set();
  state.oldestMessageId = null;
  clearReplyTo();
  renderRoomList();
  renderRoomHeader();
  renderMessages();
  await presence.enterCurrentRoom(true);
  if (selection !== roomSelection) return;

  if (!canReadHistory(room)) {
    showEmptyState('Join this private room to view its history.');
    return;
  }

  await loadMessages({ replace: true, pings: fetchPings(room), selection });
  if (state.currentRoom?.id !== room.id || selection !== roomSelection) return;
  // Open at the first unread message when there is one, else at the end.
  const divider = elements['message-list'].querySelector('.new-messages-divider');
  if (divider) elements['message-list'].scrollTop = Math.max(0, divider.offsetTop - 16);
  const unread = room.unread_count ?? 0;
  if (unread > 0) announce(`${room.name}. ${unread} new ${unread === 1 ? 'message' : 'messages'}.`);
  updateJumpButton();
  scheduleMarkRead();
  void readCurrentRoomMentions();
  void loadRoomMembers(room);
}

// Pings this account sent or received here are shown as private notices in
// the timeline. They load alongside the messages so the room renders once.
async function fetchPings(room) {
  try {
    const response = await apiGet(`/api/v1/rooms/pings.php?room_id=${encodeURIComponent(room.id)}`);
    return Array.isArray(response.pings) ? response.pings : [];
  } catch {
    // The conversation stays usable without its ping notices.
    return [];
  }
}

function addPing(ping) {
  if (!ping || ping.room_id !== state.currentRoom?.id || state.pings.some((known) => known.id === ping.id)) return;
  state.pings.push(ping);
  renderMessages({ scrollToEnd: true });
}

/** Messages and visible pings in time order. Pings older than the loaded history stay hidden until it loads. */
function timeline() {
  const oldest = state.messages[0] ? Date.parse(state.messages[0].created_at) : null;
  const complete = elements['load-older-button'].classList.contains('hidden');
  const pings = state.pings.filter((ping) => (complete || oldest === null || Date.parse(ping.created_at) >= oldest)
    && !isIgnored(ping.sender?.id));
  return [
    ...state.messages.map((message) => ({ kind: 'message', at: Date.parse(message.created_at), item: message })),
    ...pings.map((ping) => ({ kind: 'ping', at: Date.parse(ping.created_at), item: ping })),
  ].sort((left, right) => (left.at - right.at) || (left.kind === 'message' ? -1 : 1));
}

function buildPingElement(ping) {
  const article = document.createElement('article');
  article.className = 'message ping-notice';
  article.dataset.pingId = String(ping.id);
  article.classList.toggle(
    'search-result-target',
    elements['message-list'].dataset.highlightPingId === article.dataset.pingId,
  );

  const icon = document.createElement('span');
  icon.className = 'message-avatar ping-icon';
  icon.setAttribute('aria-hidden', 'true');
  icon.textContent = '🔔';

  const body = document.createElement('p');
  body.className = 'message-body';
  if (ping.sender.id === state.user?.id) {
    body.append('You pinged ', nameButton(ping.target));
  } else {
    body.append(nameButton(ping.sender), ' pinged you');
  }
  if (ping.message) {
    body.append(': ');
    const text = document.createElement('span');
    text.className = 'ping-text';
    text.textContent = ping.message;
    body.append(text);
  }

  const time = document.createElement('time');
  time.className = 'message-time';
  time.dateTime = ping.created_at;
  time.textContent = formatPageDateTime(ping.created_at);
  const meta = document.createElement('div');
  meta.className = 'message-header';
  const label = document.createElement('span');
  label.className = 'ping-label';
  label.textContent = 'Ping · only you two see this';
  meta.append(label, time);

  article.append(icon, meta, body);
  return article;
}

// Tab completion needs names synchronously, so the room's members are
// fetched once per room and kept alongside recent speakers and who is online.
async function loadRoomMembers(room) {
  // Guests do not mention anyone, so they need no list to complete from.
  if (state.user?.guest) return;
  try {
    const parameters = new URLSearchParams({ room_id: String(room.id), search: '', limit: '25' });
    const response = await apiGet(`/api/v1/rooms/mentionable-users.php?${parameters.toString()}`);
    if (state.currentRoom?.id === room.id) {
      state.roomMembers = Array.isArray(response.users) ? response.users : [];
    }
  } catch {
    // Completion still works from recent speakers and who is online.
  }
}

/** Names to complete, best first: recent speakers, then who is online, then other members. */
function completionCandidates() {
  if (state.user?.guest) return [];
  const own = state.user?.id;
  const names = [];
  for (let index = state.messages.length - 1; index >= 0; index -= 1) {
    const message = state.messages[index];
    if (message.sender_id !== own && typeof message.username === 'string') names.push(message.username);
  }
  for (const user of presence?.users() ?? []) {
    if (user.id !== own) names.push(user.username);
  }
  for (const user of state.roomMembers) {
    if (user.id !== own) names.push(user.username);
  }
  return names;
}

function renderRoomHeader() {
  const room = state.currentRoom;
  if (!room) {
    renderNoRoom();
    return;
  }

  const roomLantern = lantern(room);
  // Presence may already be known (presence.js); keep its glow on the new lantern.
  roomLantern.classList.toggle('glow', document.getElementById('room-here')?.hidden === false);
  // The name has its own element so a narrow header can clamp it without clipping the
  // lantern's halo; the title's text stays "# name".
  const name = document.createElement('span');
  name.className = 'room-title-name';
  name.textContent = ` ${room.name}`;
  elements['room-title'].replaceChildren(roomLantern, name);
  setHeaderSearch(room);
  renderLeave(room);
  const details = [];
  if (room.info_line) {
    details.push(room.info_line);
  }
  details.push(room.visibility);
  if (room.minimum_age > 0) {
    details.push(`${room.minimum_age}+`);
  }
  if (room.inactivity_timeout_seconds > 0) {
    details.push(`inactive after ${formatDuration(room.inactivity_timeout_seconds)}`);
  }
  elements['room-info'].textContent = details.join(' · ');

  const isMember = room.member_role !== null;
  elements['join-button'].classList.toggle('hidden', isMember);
  elements['join-button'].textContent = room.invited ? 'Accept invitation' : 'Join room';
  elements['composer-wrap'].classList.toggle('hidden', !isMember);
  // A muted person reads along; the message box says why and until when.
  const mute = isMember ? room.muted ?? null : null;
  // So does a guest in a room guests may only read, with a way to sign up.
  const readOnly = isMember && guestReadOnly(room);
  elements['composer-form'].classList.toggle('hidden', Boolean(mute) || readOnly);
  elements['composer-input'].disabled = !isMember || Boolean(mute) || readOnly;
  elements['guest-readonly-notice'].classList.toggle('hidden', !readOnly || Boolean(mute));
  document.querySelector('.composer-help.guest-only')?.classList.toggle('hidden', readOnly);
  renderMuteNotice(room, mute);
}

let muteTimer = null;
function renderMuteNotice(room, mute) {
  const notice = elements['muted-notice'];
  window.clearTimeout(muteTimer);
  notice.classList.toggle('hidden', !mute);
  if (!mute) {
    notice.replaceChildren();
    return;
  }
  const headline = document.createElement('strong');
  const where = mute.scope === 'everywhere' ? '' : ` in #${room.name}`;
  headline.textContent = `You are muted${where} ${mute.expires_at ? `until ${formatDateTime(mute.expires_at)}` : 'until a moderator lifts it'}.`;
  const detail = document.createElement('span');
  detail.textContent = [
    mute.reason ? `Reason: “${mute.reason}”.` : '',
    'You can still read along.',
    mute.scope === 'everywhere' ? 'This applies to every room and to direct messages.' : 'Other rooms are not affected.',
  ].filter(Boolean).join(' ');
  notice.replaceChildren(headline, detail);
  // When it runs out, fetch the room list again so the message box returns.
  if (mute.expires_at) {
    const wait = Date.parse(mute.expires_at) - Date.now() + 1_000;
    if (wait > 0 && wait < 2_147_000_000) muteTimer = window.setTimeout(() => refreshRoomList().catch(() => {}), wait);
  }
}

/** A room opened by the page (created, joined): panes.js closes the overlay or pushes the conversation. */
function announceRoomOpened(roomId) {
  const opener = elements['room-list'].querySelector(`[data-room-id="${roomId}"]`);
  window.dispatchEvent(new CustomEvent('chitchat:room-chosen', { detail: { opener, user: true } }));
}

// ---- Leaving the open room (#299, S7) ----

const ownerCannotLeave = (room) => `You own # ${room.name}, so you can’t leave it yet. Make someone else the owner first: open their name and choose Make owner…`;

/** The panel's Leave button, for members of the open room; the owner sees why they can't. */
function renderLeave(room) {
  const box = document.getElementById('room-leave');
  const button = document.getElementById('room-leave-button');
  const note = document.getElementById('room-leave-note');
  if (!box || !button || !note) return;
  box.hidden = !room || room.member_role === null || room.member_role === undefined;
  if (box.hidden) return;
  // The panel is the room's own; the dialog names it (S7h copy).
  button.textContent = 'Leave room…';
  button.dataset.roomId = String(room.id);
  // The note stays for the room it was written about, and goes when another room opens.
  if (note.dataset.roomId !== String(room.id)) {
    note.textContent = '';
    delete note.dataset.roomId;
  }
}

function sayAboutLeaving(room, text) {
  const note = document.getElementById('room-leave-note');
  if (!note) return;
  note.textContent = text;
  note.dataset.roomId = String(room.id);
}

async function leaveCurrentRoom() {
  const room = state.currentRoom;
  if (!room || room.member_role === null) return;
  if (room.member_role === 'owner') {
    sayAboutLeaving(room, ownerCannotLeave(room));
    return;
  }
  const confirmed = await confirmAction({
    title: `Leave ${room.name}?`,
    text: room.visibility === 'public'
      ? 'You stop getting its messages. You can join again from the room list any time.'
      : 'You stop getting its messages. Getting back in needs a new invitation.',
    confirmLabel: 'Leave room',
    announce: null,
  });
  if (!confirmed || state.currentRoom?.id !== room.id) return;
  const button = document.getElementById('room-leave-button');
  if (button) button.disabled = true;
  try {
    await apiPost('/api/v1/rooms/leave.php', { room_id: room.id });
    toast(`You left # ${room.name}.`);
    // Out of the list (or back among the rooms to join), and the next room of yours opens.
    state.currentRoom = null;
    await loadRooms();
  } catch (error) {
    if (isPageLeft(error)) return;
    if (error instanceof ApiError && error.code === 'owner_cannot_leave') {
      sayAboutLeaving(room, ownerCannotLeave(room));
      // The list catches up with the ownership it didn't know about.
      scheduleRoomListRefresh();
    } else if (error instanceof ApiError && error.code === 'not_a_member') {
      toast(`You’re no longer a member of # ${room.name}.`);
      scheduleRoomListRefresh();
    } else {
      handleApiFailure(error);
    }
  } finally {
    if (button) button.disabled = false;
  }
}

/** The conversation header's search button searches this room (#318); the list's searches everything. */
function setHeaderSearch(room) {
  const link = document.querySelector('.header-search');
  if (!link) return;
  const label = room ? `Search # ${room.name}` : 'Search messages';
  link.href = room ? `/search.php?room_id=${encodeURIComponent(room.id)}` : '/search.php';
  link.setAttribute('aria-label', label);
  link.title = label;
}

/** An empty room says what to do next (S7): say hello, or join first; just the fact when you can't write. */
function emptyRoomText(room) {
  if (room.member_role === null || room.member_role === undefined) return 'No messages yet. Join the room to start the conversation.';
  if (room.muted || guestReadOnly(room)) return 'No messages yet.';
  return 'No messages yet. Say hello to start the conversation.';
}

function renderNoRoom() {
  setHeaderSearch(null);
  renderLeave(null);
  elements['room-title'].textContent = 'Choose a room';
  elements['room-info'].textContent = 'Select a room from the list.';
  elements['join-button'].classList.add('hidden');
  elements['composer-wrap'].classList.add('hidden');
  state.messages = [];
  state.messageIds = new Set();
  renderMessages();
  presence?.clear();
  showEmptyState(
    canCreateRooms(state.user)
      ? 'Create a room to begin chatting.'
      : 'No room is currently selected.',
  );
}

async function joinCurrentRoom() {
  if (state.currentRoom) await joinRoom(state.currentRoom, elements['join-button']);
}

/** Joins a room (the header's Join, or Join on an Other rooms row or invitation) and opens it. */
async function joinRoom(room, button) {
  button.disabled = true;
  try {
    const response = await apiPost('/api/v1/rooms/join.php', { room_id: room.id });
    replaceRoom(response.room);
    await selectRoom(response.room);
    announceRoomOpened(response.room.id);
    toast(`Joined #${response.room.name}.`);
  } catch (error) {
    handleApiFailure(error);
  } finally {
    if (button.isConnected) button.disabled = false;
  }
}

async function loadMessages({ replace = false, beforeId = null, pings = null, selection = null } = {}) {
  // A load for a choice of room that a later choice has replaced draws nothing (#402).
  const superseded = () => selection !== null && selection !== roomSelection;
  const room = state.currentRoom;
  if (!room) {
    return;
  }

  elements['load-older-button'].disabled = true;
  const older = beforeId !== null;
  if (older) {
    elements['message-list'].setAttribute('aria-busy', 'true');
    announce('Loading older messages…');
  }
  try {
    const parameters = new URLSearchParams({
      room_id: String(room.id),
      limit: '100',
    });
    if (beforeId !== null) {
      parameters.set('before_id', String(beforeId));
    }

    const response = await apiGet(`/api/v1/rooms/messages.php?${parameters.toString()}`);
    if (state.currentRoom?.id !== room.id || superseded()) {
      return;
    }

    const incoming = Array.isArray(response.messages) ? response.messages : [];
    if (pings) {
      const loaded = await pings;
      if (state.currentRoom?.id !== room.id || superseded()) return;
      state.pings = loaded;
    }
    if (replace) {
      state.messages = [];
      state.messageIds = new Set();
    }

    const newMessages = incoming.filter((message) => !state.messageIds.has(message.id));
    for (const message of newMessages) {
      state.messageIds.add(message.id);
    }

    state.messages = beforeId === null
      ? [...state.messages, ...newMessages]
      : [...newMessages, ...state.messages];
    state.messages.sort((left, right) => left.id - right.id);
    state.oldestMessageId = state.messages[0]?.id ?? null;
    elements['load-older-button'].classList.toggle('hidden', incoming.length < 100);
    renderMessages({ scrollToEnd: replace && beforeId === null, prepended: beforeId !== null });
    markKnown(newMessages.map((message) => `room:${message.id}`));
    if (older) {
      announce(newMessages.length > 0
        ? `${newMessages.length} older ${newMessages.length === 1 ? 'message' : 'messages'} loaded.`
        : 'No older messages.');
    }
  } catch (error) {
    if (error instanceof ApiError && ['age_requirement_not_met', 'birth_date_required'].includes(error.code)) {
      showEmptyState(error.message);
      elements['load-older-button'].classList.add('hidden');
      return;
    }
    handleApiFailure(error);
  } finally {
    elements['load-older-button'].disabled = false;
    if (older) elements['message-list'].setAttribute('aria-busy', 'false');
  }
}

// One older-history request at a time per room: ArrowUp autorepeat or a
// double click would otherwise ask twice for the same before_id, and the
// second answer would announce "No older messages."
let olderLoad = null;
function loadOlderMessages() {
  const roomId = state.currentRoom?.id;
  if (olderLoad && olderLoad.roomId === roomId) return olderLoad.promise;
  if (state.oldestMessageId === null) return Promise.resolve();
  const entry = { roomId, promise: null };
  entry.promise = loadMessages({ beforeId: state.oldestMessageId }).finally(() => {
    if (olderLoad === entry) olderLoad = null;
  });
  olderLoad = entry;
  return entry.promise;
}

function renderMessages({ scrollToEnd = false, prepended = false } = {}) {
  const list = elements['message-list'];
  // The list scrolls on its own and rebuilding it resets scrollTop, so keep the
  // reader's place: same offset for in-place updates, same messages in view
  // when older history is prepended above them.
  const previousTop = list.scrollTop;
  const previousHeight = list.scrollHeight;
  const focus = focusedListItem(list);

  const entries = timeline();
  if (entries.length === 0) {
    showEmptyState(state.currentRoom ? emptyRoomText(state.currentRoom) : 'Choose a room to begin.');
    return;
  }

  elements['empty-state'].classList.add('hidden');
  const items = [];
  if (!elements['load-older-button'].classList.contains('hidden')) {
    items.push(controlItem('load-older', elements['load-older-button']));
  }

  // Only what changed is touched (transcript.js), so focus, decorations and
  // the screen reader's place survive arrivals, edits and reactions.
  // Consecutive messages from one person form a run: one name above, one
  // pebble and one chit at its end (the approved transcript, S1c).
  const firstUnreadId = firstUnreadMessageId(entries);
  const runs = runPositions(entries.filter((entry) => entry.kind === 'message').map((entry) => entry.item), {
    id: (message) => message.id,
    sender: (message) => message.sender_id,
    date: (message) => message.created_at,
    groupable: (message) => message.type !== 'system' && !(isIgnored(message.sender_id) && !state.revealed.has(message.id)),
    breakBefore: (message) => message.id === firstUnreadId,
  });
  let dividerPlaced = false;
  let lastDay = null;
  for (const entry of entries) {
    const day = dayKey(entry.item.created_at);
    if (day !== lastDay) {
      items.push(dayItem(entry.item.created_at));
      lastDay = day;
    }
    if (
      !dividerPlaced
      && state.readMarker !== null
      && entry.kind !== 'ping'
      && entry.item.id > state.readMarker
      && entry.item.sender_id !== state.user?.id
      && !isIgnored(entry.item.sender_id)
    ) {
      items.push(newMessagesItem());
      dividerPlaced = true;
    }
    items.push(entry.kind === 'ping' ? pingItem(entry.item) : messageItem(entry.item, runs.get(entry.item.id) ?? 'single'));
  }
  reconcile(list, items);
  applyHighlight(list);
  restoreFocus(list, focus);
  transcriptKeys?.sync();

  if (scrollToEnd) {
    list.scrollTop = list.scrollHeight;
  } else if (prepended) {
    list.scrollTop = previousTop + (list.scrollHeight - previousHeight);
  } else {
    list.scrollTop = previousTop;
  }
}

// Rebuilding the list would drop keyboard focus (for example on a name or a
// Reply button) whenever a message arrives; remember it and put it back.
function focusedListItem(list) {
  const active = document.activeElement;
  if (!(active instanceof HTMLElement) || !list.contains(active)) return null;
  const article = active.closest('article');
  if (!article) return null;
  const key = article.dataset.messageId ? `[data-message-id="${article.dataset.messageId}"]`
    : article.dataset.pingId ? `[data-ping-id="${article.dataset.pingId}"]` : null;
  if (!key) return null;
  const focusable = [...article.querySelectorAll('button, a[href], [tabindex]')];
  return { key, index: focusable.indexOf(active), self: active === article };
}

function restoreFocus(list, focus) {
  if (!focus) return;
  const article = list.querySelector(`article${focus.key}`);
  if (!article) return;
  const target = focus.self ? article : [...article.querySelectorAll('button, a[href], [tabindex]')][focus.index];
  target?.focus({ preventScroll: true });
}

// Runs break at the first unread message, where "New messages" goes.
function firstUnreadMessageId(entries) {
  if (state.readMarker === null) return null;
  const first = entries.find((entry) => entry.kind === 'message' && entry.item.id > state.readMarker
    && entry.item.sender_id !== state.user?.id && !isIgnored(entry.item.sender_id));
  return first?.item.id ?? null;
}

function messageItem(message, run = 'single') {
  const { reactions, ...rest } = message;
  const collapsed = isIgnored(message.sender_id) && !state.revealed.has(message.id);
  const guest = guestReadOnly(state.currentRoom);
  const hasReactions = message.type !== 'system' && !collapsed && !message.deleted;
  return {
    key: `m:${message.id}`,
    signature: signatureOf([
      rest, collapsed, guest, canReplyInCurrentRoom(), state.user?.id ?? null, formatPageDateTime(message.created_at), run,
    ]),
    reactions: hasReactions ? signatureOf([reactions ?? [], guest]) : '',
    build: () => buildMessageElement(message, run),
    patchReactions: (article) => {
      article.querySelector('.reaction-bar')?.replaceWith(reactionBarFor(message));
    },
  };
}

function pingItem(ping) {
  return {
    key: `ping:${ping.id}`,
    signature: signatureOf([ping, state.user?.id ?? null, formatPageDateTime(ping.created_at)]),
    build: () => buildPingElement(ping),
  };
}

// A reply or search highlight is a class on the kept node, not a rebuild.
function applyHighlight(list) {
  for (const article of list.querySelectorAll('article')) {
    const target = (article.dataset.messageId && article.dataset.messageId === list.dataset.highlightMessageId)
      || (article.dataset.pingId && article.dataset.pingId === list.dataset.highlightPingId);
    article.classList.toggle('search-result-target', Boolean(target));
  }
}

function isIgnored(userId) {
  return Number.isInteger(userId) && userId !== state.user?.id && state.ignored.has(userId);
}

// A message from someone this account ignores: one quiet line, which can be
// opened for the moment (to follow a conversation that quotes it, say).
function buildIgnoredElement(message) {
  const article = document.createElement('article');
  article.className = 'message ignored-message';
  article.dataset.messageId = String(message.id);
  const text = document.createElement('span');
  text.textContent = `Message from ${message.username ?? 'someone'}, whom you ignore.`;
  const show = document.createElement('button');
  show.type = 'button';
  show.className = 'link-button';
  show.textContent = 'Show';
  show.setAttribute('aria-label', `Show the message from ${message.username ?? 'someone'}`);
  show.addEventListener('click', () => {
    state.revealed.add(message.id);
    renderMessages();
    elements['message-list'].querySelector(`[data-message-id="${message.id}"]`)?.focus();
  });
  article.append(text, show);
  return article;
}

// A neutral notice from nobody in particular, such as "Alex was muted in this room for 1 hour."
function buildNoticeElement(message) {
  const article = document.createElement('article');
  article.className = 'message room-notice';
  article.dataset.messageId = String(message.id);
  const text = document.createElement('p');
  text.textContent = message.body ?? '';
  article.append(text);
  return article;
}

function buildMessageElement(message, run = 'single') {
  if (message.type === 'system') {
    return buildNoticeElement(message);
  }
  if (isIgnored(message.sender_id) && !state.revealed.has(message.id)) {
    return buildIgnoredElement(message);
  }
  const article = document.createElement('article');
  article.className = 'message';
  article.classList.toggle('emote', message.type === 'emote');
  article.classList.toggle('deleted', Boolean(message.deleted));
  article.dataset.messageId = String(message.id);
  article.dataset.run = run;
  article.dataset.author = message.username ?? 'Someone';
  article.classList.toggle('mine', Number.isInteger(message.sender_id) && message.sender_id === state.user?.id);
  // Re-apply a reply/search highlight, since renderMessages() rebuilds every node.
  article.classList.toggle(
    'search-result-target',
    elements['message-list'].dataset.highlightMessageId === article.dataset.messageId,
  );

  const header = document.createElement('div');
  header.className = 'message-header';

  let author;
  const fromGuest = isGuestName(message.username);
  if (Number.isInteger(message.sender_id) && typeof message.username === 'string') {
    author = nameButton({ id: message.sender_id, username: message.username }, 'message-author');
  } else {
    author = document.createElement('span');
    author.className = 'message-author';
    author.textContent = message.username ?? 'System';
  }

  // Decorative initials make speakers easier to scan without duplicating
  // their accessible names or introducing a separate avatar/profile feature.
  const avatar = document.createElement('span');
  avatar.className = 'message-avatar';
  avatar.setAttribute('aria-hidden', 'true');
  avatar.textContent = initials(message.username ?? 'System');
  avatar.dataset.tone = String(avatarTone(message.sender_id ?? message.username));
  // People are pebbles in their identity hue, the same as in ChitChat Mobile.
  const hue = identityHueIndex(message.sender_id);
  if (hue !== null) avatar.dataset.hue = String(hue);
  if (fromGuest) {
    markGuestAvatar(avatar);
  } else if (Number.isInteger(message.sender_id)) {
    avatar.dataset.avatarUser = String(message.sender_id);
    attachPhoto(avatar, message.sender_id);
  }
  article.append(avatar);

  const time = document.createElement('time');
  time.className = 'message-time';
  time.dateTime = message.created_at;
  // The day heading carries the date; the bubble shows the time, the title the full moment.
  time.textContent = formatDateTime(message.created_at, { dateStyle: null, timeStyle: 'short' });
  time.title = formatPageDateTime(message.created_at);

  header.append(author);
  if (fromGuest) header.append(guestBadge());
  // Bubbles hold words (Lantern Next L4): the run's time is drawn once, beside the name
  // that starts someone else's run. This copy is for the eye only; every message keeps
  // its own <time datetime> in its bubble, for screen readers, hover and keyboard focus.
  const runTime = document.createElement('span');
  runTime.className = 'message-run-time';
  runTime.setAttribute('aria-hidden', 'true');
  runTime.textContent = time.textContent;
  header.append(runTime);

  if (canReplyInCurrentRoom() && !message.deleted) {
    const replyButton = document.createElement('button');
    replyButton.type = 'button';
    replyButton.className = 'message-reply-button';
    replyButton.textContent = 'Reply';
    replyButton.addEventListener('click', () => setReplyTo(message));
    header.append(replyButton);
  }

  const body = document.createElement('div');
  body.className = 'message-body';
  if (message.deleted) {
    body.textContent = 'Message deleted by a moderator.';
  } else if (message.type === 'emote') {
    body.append(document.createTextNode(`* ${message.username ?? 'Someone'} `));
    const action = document.createElement('span');
    renderMessageBody(action, message.body ?? '', message.mentions, { nameButtons: true, inline: true });
    body.append(action);
  } else {
    renderMessageBody(body, message.body ?? '', message.mentions, { nameButtons: true });
  }

  // React · Reply · … More: the toolbar from the approved mockup.
  if (!message.deleted && !guestReadOnly(state.currentRoom)) header.prepend(reactButton());
  header.append(moreButton());
  article.append(header);
  const bubble = document.createElement('div');
  bubble.className = 'message-bubble';
  const preview = buildReplyPreview(message.reply_to);
  if (preview) {
    preview.addEventListener('click', () => focusReplyTarget(message.reply_to));
    bubble.append(preview);
  }
  bubble.append(body, time);
  article.append(bubble);
  if (!message.deleted) article.append(reactionBarFor(message));
  return article;
}

function reactionBarFor(message) {
  const reactions = buildReactionBar(message.reactions, state.user?.id, (emoji, reactedByMe) => {
    toggleReaction(message.id, emoji, reactedByMe);
  });
  // Reacting is joining in: a guest who may only read sees reactions but adds none.
  if (guestReadOnly(state.currentRoom)) {
    reactions.querySelector('.reaction-add-button')?.remove();
    reactions.querySelector('.reaction-picker')?.remove();
    for (const button of reactions.querySelectorAll('button')) button.disabled = true;
  }
  return reactions;
}

async function toggleReaction(messageId, emoji, reactedByMe) {
  try {
    const endpoint = reactedByMe ? '/api/v1/rooms/unreact.php' : '/api/v1/rooms/react.php';
    const response = await apiPost(endpoint, { message_id: messageId, emoji });
    updateMessageReactions(messageId, response.reactions);
  } catch (error) {
    handleApiFailure(error);
  }
}

function updateMessageReactions(messageId, reactions) {
  const message = state.messages.find((candidate) => candidate.id === messageId);
  if (!message) {
    return;
  }
  message.reactions = Array.isArray(reactions) ? reactions : [];
  renderMessages();
}

function canReplyInCurrentRoom() {
  return Boolean(state.currentRoom) && !state.currentRoom.muted && !guestReadOnly(state.currentRoom)
    && !elements['composer-wrap'].classList.contains('hidden');
}

async function searchRoomMentions(prefix) {
  const room = state.currentRoom;
  // A guest's @names notify nobody, so nobody is suggested.
  if (!room || state.user?.guest) return [];
  const lower = prefix.toLowerCase();
  const broadcastKeywords = ['room', 'here']
    .filter((keyword) => keyword.startsWith(lower))
    .map((keyword) => ({ id: null, username: keyword }));

  const parameters = new URLSearchParams({ room_id: String(room.id), search: prefix, limit: '8' });
  const response = await apiGet(`/api/v1/rooms/mentionable-users.php?${parameters.toString()}`);
  const users = Array.isArray(response.users) ? response.users : [];

  return [...broadcastKeywords, ...users].slice(0, 8);
}

function setReplyTo(message) {
  state.replyTo = {
    id: message.id,
    username: message.username,
    body: message.body,
    deleted: message.deleted,
  };
  renderReplyBanner();
  elements['composer-input'].focus();
}

function clearReplyTo() {
  if (state.replyTo === null) return;
  state.replyTo = null;
  renderReplyBanner();
}

function renderReplyBanner() {
  const reply = state.replyTo;
  elements['reply-banner'].classList.toggle('hidden', reply === null);
  if (!reply) {
    delete elements['reply-banner'].dataset.replyToId;
    return;
  }
  elements['reply-banner'].dataset.replyToId = String(reply.id);
  const author = reply.username ?? 'Someone';
  const excerpt = reply.deleted ? 'Message deleted.' : truncateForBanner(reply.body ?? '');
  elements['reply-banner-text'].textContent = `Replying to ${author}: “${excerpt}”`;
}

function truncateForBanner(text) {
  const collapsed = text.replace(/\s+/gu, ' ').trim();
  return collapsed.length > 80 ? `${collapsed.slice(0, 79).trimEnd()}…` : collapsed;
}

function focusReplyTarget(replyTo) {
  if (!replyTo?.available) return;
  const list = elements['message-list'];
  const target = list.querySelector(`article[data-message-id="${replyTo.message_id}"]`);
  if (!(target instanceof HTMLElement)) return;
  list.querySelectorAll('.search-result-target').forEach((node) => node.classList.remove('search-result-target'));
  list.dataset.highlightMessageId = target.dataset.messageId;
  target.classList.add('search-result-target');
  target.scrollIntoView({ block: 'center', behavior: 'auto' });
  // Focus follows to the original, and says where it went (§4).
  transcriptKeys?.focus(target);
  announce(`Original message from ${replyTo.message?.sender?.username ?? 'someone'}`);
}

function availableCommands() {
  if (state.user?.guest) return COMMANDS.filter((command) => GUEST_COMMANDS.includes(command.name));
  const room = state.currentRoom;
  const manages = Boolean(room) && (room.member_role === 'owner' || canCreateRooms(state.user));
  return COMMANDS.filter((command) => !command.manage || manages);
}

async function submitMessage(event) {
  event.preventDefault();
  const room = state.currentRoom;
  let body = elements['composer-input'].value.trim();
  if (!room || !body) {
    return;
  }

  // /me and /ping go to the server as they are; the others run here.
  const command = parseSlashCommand(body);
  if (command && !['me', 'ping'].includes(command.name)) {
    if (command.name !== 'shrug') {
      await runCommand(command, room);
      return;
    }
    body = command.args === '' ? SHRUG : `${command.args} ${SHRUG}`;
  }

  elements['send-button'].disabled = true;
  try {
    const payload = { room_id: room.id, body };
    if (state.replyTo) payload.reply_to_message_id = state.replyTo.id;
    const response = await apiPost('/api/v1/rooms/send.php', payload);
    typingSignal?.reset();
    elements['composer-input'].value = '';
    clearReplyTo();
    await presence.interact();

    if (response.message) {
      appendMessage(response.message, true);
    } else if (response.ping) {
      addPing(response.ping);
    }
  } catch (error) {
    handleApiFailure(error, MESSAGE_NOT_SENT);
  } finally {
    elements['send-button'].disabled = false;
    refocusComposer(elements['composer-input'], elements['send-button']);
  }
}

async function runCommand(command, room) {
  const input = elements['composer-input'];
  const done = () => {
    input.value = '';
    input.focus();
  };
  if (command.name === 'help') {
    done();
    showCommandHelp(availableCommands());
    return;
  }
  if (command.name === 'topic' && availableCommands().some((known) => known.name === 'topic')) {
    if (command.args === '') {
      toast('Write the new info line after /topic.', 'error');
      return;
    }
    await withButtonBusy(async () => {
      const response = await apiPost('/api/v1/rooms/update.php', {
        room_id: room.id,
        name: room.name,
        info_line: command.args,
        visibility: room.visibility,
        minimum_age: room.minimum_age,
        inactivity_timeout_seconds: room.inactivity_timeout_seconds,
      });
      if (response.room && state.currentRoom?.id === room.id) {
        Object.assign(state.currentRoom, { info_line: response.room.info_line });
        renderRoomHeader();
      }
      toast('The room’s info line is updated.');
      done();
    });
    return;
  }
  if (command.name === 'dm') {
    const target = splitTarget(command.args);
    if (!target) {
      toast('Write a name after /dm, and optionally a message.', 'error');
      return;
    }
    await withButtonBusy(async () => {
      const search = new URLSearchParams({ search: target.name, limit: '10' });
      const { users } = await apiGet(`/api/v1/direct-messages/users.php?${search.toString()}`);
      const user = (users ?? []).find((candidate) => candidate.username.toLowerCase() === target.name.toLowerCase());
      if (!user) {
        toast(`Nobody here is called ${target.name}.`, 'error');
        return;
      }
      if (target.message === '') {
        window.location.assign(`/messages.php?with=${encodeURIComponent(user.id)}`);
        return;
      }
      await apiPost('/api/v1/direct-messages/send.php', { recipient_user_id: user.id, body: target.message });
      toast(`Direct message sent to ${user.username}.`);
      done();
    });
    return;
  }
  toast(`/${command.name} is not a command here. Type /help to see what is.`, 'error');
}

async function withButtonBusy(work) {
  elements['send-button'].disabled = true;
  try {
    await work();
  } catch (error) {
    handleApiFailure(error);
  } finally {
    elements['send-button'].disabled = false;
  }
}

function appendMessage(message, scrollToEnd = false) {
  if (!message || state.messageIds.has(message.id)) {
    return false;
  }
  // Someone reading further up keeps their place; a button offers the way back.
  const own = message.sender_id === state.user?.id;
  const follow = scrollToEnd && (own || isNearBottom());
  state.messageIds.add(message.id);
  state.messages.push(message);
  state.messages.sort((left, right) => left.id - right.id);
  state.oldestMessageId = state.messages[0]?.id ?? null;
  renderMessages({ scrollToEnd: follow });
  if (scrollToEnd && !follow) state.newWhileAway += 1;
  updateJumpButton();
  if (follow) scheduleMarkRead();
  return true;
}

function isNearBottom() {
  const list = elements['message-list'];
  return list.scrollHeight - list.scrollTop - list.clientHeight < 80;
}

function onMessageListScroll() {
  if (isNearBottom()) {
    state.newWhileAway = 0;
    scheduleMarkRead();
  }
  updateJumpButton();
}

function updateJumpButton() {
  const list = elements['message-list'];
  const away = list.scrollHeight - list.scrollTop - list.clientHeight > 240;
  const button = elements['jump-latest'];
  button.classList.toggle('hidden', !state.currentRoom || !(away || state.newWhileAway > 0) || isNearBottom());
  button.textContent = state.newWhileAway > 0
    ? `${state.newWhileAway} new ${state.newWhileAway === 1 ? 'message' : 'messages'} · Jump to latest`
    : 'Jump to latest';
}

function jumpToLatest() {
  const list = elements['message-list'];
  list.scrollTop = list.scrollHeight;
  state.newWhileAway = 0;
  updateJumpButton();
  scheduleMarkRead();
  // Focus goes to the newest message, so reading can continue from there.
  if (transcriptKeys) transcriptKeys.focusNewest();
  else elements['composer-input'].focus();
}

// Reading is recorded once the newest message has been on screen, a moment
// after scrolling settles, and only while this tab is actually visible.
let markReadTimer = null;
function scheduleMarkRead() {
  window.clearTimeout(markReadTimer);
  markReadTimer = window.setTimeout(markCurrentRoomRead, 600);
}

async function markCurrentRoomRead() {
  const room = state.currentRoom;
  const latest = state.messages.at(-1)?.id;
  if (!room || !room.member_role || !Number.isInteger(latest)) return;
  if (document.visibilityState !== 'visible' || !isNearBottom()) return;
  if ((room.last_read_message_id ?? 0) >= latest && (room.unread_count ?? 0) === 0) return;
  try {
    const response = await apiPost('/api/v1/rooms/read.php', { room_id: room.id, message_id: latest });
    // The open room can be a separate copy of its room-list entry (after joining, say).
    for (const entry of new Set([room, state.rooms.find((candidate) => candidate.id === room.id)])) {
      if (!entry) continue;
      entry.last_read_message_id = response.last_read_message_id;
      entry.unread_count = 0;
      // Reading the room past its mentions clears them on the server too (#266).
      entry.unread_mention_count = 0;
    }
  } catch {
    // Unread counts are a convenience; the next attempt catches up.
  }
}

// A message in a joined room that is not on screen counts towards its badge.
function countUnread(message) {
  if (!message || message.sender_id === state.user?.id || isIgnored(message.sender_id)) return;
  const room = state.rooms.find((candidate) => candidate.id === message.room_id);
  if (!room || !room.member_role) return;
  if (room.id === state.currentRoom?.id) {
    if (document.visibilityState === 'visible' && isNearBottom()) return;
  }
  // Skips messages already read or already in the list's snapshot (#268, #279).
  if (!countLiveMessage(room, message.id)) return;
  // A live mention of you adds to the room's "@" until the next fetch says otherwise.
  // Only explicit ones: @here reaches only who's present, which the client can't know.
  if (message.mentions?.some((mention) => mention.user_id === state.user?.id && mention.broadcast !== true)) {
    room.unread_mention_count = Math.min(100, (room.unread_mention_count ?? 0) + 1);
  }
  if (room.id !== state.currentRoom?.id) renderRoomList();
}

function markMessageDeleted(messageId) {
  const message = state.messages.find((candidate) => candidate.id === messageId);
  if (!message) {
    return;
  }
  message.deleted = true;
  message.body = null;
  renderMessages();
}

// The stream stays open across reconnects and upgrades (#301): realtime-stream.js recreates
// it when the browser gives up, from the last position, and drops resent events (#286).
function startEventStream() {
  stopEventStream();
  state.stream = keepEventStream({
    settled: state.settledResume,
    attach: attachStreamListeners,
    probe: sessionProbe(apiGet),
    onStatus: (status) => {
      if (!state.user) return;
      connectionStatus().set(status);
    },
    onSignedOut: () => forceSignedOut(sessionEndedMessage()),
    onLongOutage: () => announce(LONG_OUTAGE_NOTICE),
    onRecovered: () => announce(RECOVERED_NOTICE),
  });
}

function attachStreamListeners(source) {
  source.addEventListener('room_message', (event) => {
    const envelope = parseEvent(event);
    const message = envelope?.payload?.message;
    countUnread(message);
    if (message) roomTyping?.remove(message.sender_id);
    if (message && message.room_id === state.currentRoom?.id && appendMessage(message, true)) {
      announceRoomMessage(message);
    }
    const own = state.user?.id;
    if (message && message.sender_id !== own && !isIgnored(message.sender_id) && message.mentions?.some((mention) => mention.user_id === own)) {
      alertUser('mention', `${message.username ?? 'Someone'} mentioned you`);
      // The list's "@" and the mention card come from the notification list.
      window.dispatchEvent(new CustomEvent('chitchat:notifications-changed'));
    }
  });

  source.addEventListener('typing', (event) => {
    const payload = parseEvent(event)?.payload;
    const user = payload?.user;
    if (!payload || payload.room_id !== state.currentRoom?.id || !user || user.id === state.user?.id || isIgnored(user.id)) return;
    roomTyping?.add(user);
  });

  source.addEventListener('message_deleted', (event) => {
    const envelope = parseEvent(event);
    if (envelope?.payload?.room_id === state.currentRoom?.id) {
      markMessageDeleted(envelope.payload.message_id);
    }
  });

  source.addEventListener('message_reaction_changed', (event) => {
    const envelope = parseEvent(event);
    const payload = envelope?.payload;
    if (payload?.message_kind === 'room' && payload.room_id === state.currentRoom?.id) {
      updateMessageReactions(payload.message_id, payload.reactions);
    }
  });

  source.addEventListener('ping', (event) => {
    const ping = parseEvent(event)?.payload?.ping;
    // Pings from someone this account ignores stay silent and out of view.
    if (!ping || (ping.target?.id === state.user?.id && isIgnored(ping.sender?.id))) {
      return;
    }
    addPing(ping);
    if (ping.target?.id === state.user?.id && ping.room_id === state.currentRoom?.id) {
      announceIncoming({ key: `ping:${ping.id}`, kind: 'ping', sender: ping.sender?.username, body: ping.message });
    }
    if (ping.target?.id === state.user?.id) {
      alertUser('ping', `Ping from ${ping.sender.username}`);
      window.dispatchEvent(new CustomEvent('chitchat:notifications-changed'));
      // In the open room the notice is in the timeline; elsewhere, say where it came from.
      if (ping.room_id !== state.currentRoom?.id) {
        const room = state.rooms.find((candidate) => candidate.id === ping.room_id);
        const where = room ? ` in #${room.name}` : '';
        toast(`${ping.sender.username} pinged you${where}${ping.message ? `: ${ping.message}` : ''}`);
      }
    }
  });

  source.addEventListener('room_broadcast', (event) => {
    const envelope = parseEvent(event);
    const payload = envelope?.payload;
    if (payload) {
      toast(`Room broadcast: ${payload.message}`);
    }
  });

  source.addEventListener('global_broadcast', (event) => {
    const envelope = parseEvent(event);
    const payload = envelope?.payload;
    if (payload?.lockdown) renderLockdown(payload.lockdown);
    if (payload) {
      toast(`Broadcast: ${payload.message}`);
    }
  });

  source.addEventListener('rooms_changed', scheduleRoomListRefresh);

  // Subscribing also makes realtime-bridge.js re-dispatch direct messages as
  // chitchat:realtime, which refreshes the sidebar's conversations.
  source.addEventListener('direct_message', (event) => {
    const message = parseEvent(event)?.payload?.message;
    if (message && !message.outgoing) {
      alertUser('dm', `Message from ${message.sender?.username ?? 'someone'}`);
    }
  });

  // This account's upload permission changed (#496): re-read it; the controls follow.
  source.addEventListener('uploads_allowed_changed', () => {
    void refreshUploadsAllowed().catch(handleApiFailure);
  });

  // A name changed (#164): every rendered occurrence follows; your own refreshes the session.
  source.addEventListener('user_renamed', (event) => {
    const user = renamedUser(parseEvent(event)?.payload);
    if (!user) return;
    if (user.id === state.user?.id) void refreshOwnSession();
    const changedMessages = renameInMessages(state.messages, user);
    const changedPings = renameInPings(state.pings, user);
    if (changedMessages || changedPings) renderMessages();
    roomTyping?.remove(user.id);
    if (state.currentRoom) presence.handleChanged(state.currentRoom.id).catch(handleApiFailure);
  });

  source.addEventListener('presence_changed', (event) => {
    const envelope = parseEvent(event);
    const roomId = envelope?.payload?.room_id;
    if (Number.isInteger(roomId)) {
      presence.handleChanged(roomId).catch(handleApiFailure);
    }
  });

  source.addEventListener('forced_logout', (event) => {
    let reason = state.user?.guest ? sessionEndedMessage() : 'Your session was invalidated.';
    const envelope = parseEvent(event);
    if (envelope?.reason === 'session_revoked' && state.user?.guest) {
      // A guest has no other device: a revoked visit is a visit a moderator ended (#328).
      reason = GUEST_ENDED_NOTICE;
    } else if (envelope?.reason === 'session_revoked') {
      // This login was signed out from another device (#205); the reason is a code at the top level.
      reason = REVOKED_NOTICE;
    } else if (typeof envelope?.payload?.reason === 'string' && envelope.payload.reason) {
      reason = envelope.payload.reason;
    }
    forceSignedOut(reason);
  });
}

// The transcript is not a live region; new messages from others are spoken
// here, once each, through the page's announcer.
function announceRoomMessage(message) {
  const key = `room:${message.id}`;
  if (message.sender_id === state.user?.id || isIgnored(message.sender_id)) {
    markKnown([key]);
    return;
  }
  announceIncoming({
    key,
    kind: message.type === 'system' ? 'notice' : (message.type === 'emote' ? 'emote' : 'message'),
    sender: message.username,
    body: message.body,
    mentionsMe: Boolean(message.mentions?.some((mention) => mention.user_id === state.user?.id)),
    fileName: message.attachment?.name ?? null,
  });
}

function stopEventStream() {
  state.stream?.stop();
  state.stream = null;
  connectionStatus().set('disconnected');
}

function parseEvent(event) {
  try {
    return JSON.parse(event.data);
  } catch {
    return null;
  }
}

// The status line (S7 ladder, connection-status.js): Live is quiet, "Reconnecting…" after
// three seconds down, "Offline" when the browser has no network.
let statusLine = null;
function connectionStatus() {
  statusLine ??= createConnectionStatus(elements['connection-status'] ?? null);
  return statusLine;
}

function openRoomDialog() {
  elements['room-create-form'].reset();
  elements['room-visibility'].value = 'public';
  elements['room-minimum-age'].value = '0';
  elements['room-inactivity-timeout'].value = '0';
  elements['room-guest-access'].value = 'none';
  syncRoomGuestAccess();
  elements['room-dialog-error'].textContent = '';
  elements['room-dialog'].showModal();
  elements['room-key'].focus();
}

async function createRoom(event) {
  event.preventDefault();
  setFormBusy(elements['room-create-form'], true);
  elements['room-dialog-error'].textContent = '';

  try {
    const response = await apiPost('/api/v1/rooms/create.php', {
      key: elements['room-key'].value,
      name: elements['room-name'].value,
      info_line: elements['room-info-line'].value,
      visibility: elements['room-visibility'].value,
      minimum_age: Number.parseInt(elements['room-minimum-age'].value, 10),
      inactivity_timeout_seconds: Number.parseInt(elements['room-inactivity-timeout'].value, 10),
      guest_access: elements['room-guest-access'].value,
    });
    elements['room-dialog'].close();
    await loadRooms(response.room.id);
    announceRoomOpened(response.room.id);
    toast(`Created #${response.room.name}.`);
  } catch (error) {
    elements['room-dialog-error'].textContent = errorMessage(error);
  } finally {
    setFormBusy(elements['room-create-form'], false);
  }
}

// Only public rooms without a minimum age can let guests in.
function syncRoomGuestAccess() {
  const qualifies = elements['room-visibility'].value === 'public'
    && (Number.parseInt(elements['room-minimum-age'].value, 10) || 0) === 0;
  elements['room-guest-access'].disabled = !qualifies;
  if (!qualifies) elements['room-guest-access'].value = 'none';
}

function replaceRoom(room) {
  const index = state.rooms.findIndex((candidate) => candidate.id === room.id);
  if (index === -1) {
    state.rooms.push(room);
  } else {
    state.rooms[index] = room;
  }
  state.currentRoom = room;
  renderRoomList();
  renderRoomHeader();
}

function canCreateRooms(user) {
  if (!user || !Array.isArray(user.roles)) {
    return false;
  }
  return user.roles.some((role) => ['super_admin', 'admin', 'chat_admin'].includes(role));
}

function canUsePresence(room) {
  if (!room || !state.user) {
    return false;
  }
  if (room.member_role !== null) {
    return true;
  }
  return state.user.roles?.some((role) => [
    'super_admin',
    'admin',
    'chat_admin',
    'global_moderator',
  ].includes(role)) ?? false;
}

function canReadHistory(room) {
  if (room.visibility !== 'private' || room.member_role !== null) {
    return true;
  }
  return state.user?.roles?.some((role) => [
    'super_admin',
    'admin',
    'chat_admin',
    'global_moderator',
  ].includes(role)) ?? false;
}

function handlePresenceExpired(room) {
  if (state.currentRoom?.id !== room.id) {
    return;
  }
  state.currentRoom = null;
  renderRoomList();
  renderNoRoom();
  toast(`You left #${room.name} after being inactive. Select it again to return.`, 'warning');
}

function setFormBusy(form, busy) {
  for (const control of form.querySelectorAll('button, input, select, textarea')) {
    control.disabled = busy;
  }
}

function showAuthError(error) {
  elements['auth-error'].textContent = errorMessage(error);
}

function clearAuthError() {
  elements['auth-error'].textContent = '';
}

function showEmptyState(message) {
  reconcile(elements['message-list'], []);
  elements['empty-state'].textContent = message;
  elements['empty-state'].classList.remove('hidden');
}

function toast(message, type = 'info') {
  // Nothing to say (a request cut short by leaving the page, #270): no empty toast.
  if (!message) return;
  const item = document.createElement('div');
  item.className = `toast ${type}`;
  // The region is polite; only an error interrupts (#369).
  if (type === 'error') item.setAttribute('role', 'alert');
  // Slash commands stay on one line; browsers otherwise may break right after "/".
  for (const part of String(message).split(/((?<=^|\s)\/[a-z]+(?=[\s.,;:!?)]|$))/)) {
    if (/^\/[a-z]+$/.test(part)) {
      const command = document.createElement('code');
      command.textContent = part;
      item.append(command);
    } else if (part !== '') {
      item.append(part);
    }
  }
  elements['toast-region'].append(item);
  window.setTimeout(() => item.remove(), 6000);
}


function formatDuration(seconds) {
  if (seconds < 3600) {
    return `${Math.round(seconds / 60)}m`;
  }
  return `${Math.round(seconds / 3600)}h`;
}

function errorMessage(error) {
  // A room, message or file that's gone or can't be seen says so plainly (#326).
  return errorText(error, 'An unexpected error occurred.');
}

function handleApiFailure(error, then = '') {
  // A request the page aborted on leaving shows nothing (#270).
  if (isPageLeft(error)) return;
  if (error instanceof ApiError && error.status === 401) {
    forceSignedOut(sessionEndedMessage());
    return;
  }
  // `then`: what happened to what was being sent, e.g. "Your message wasn't sent."
  toast(then ? failedSending(errorMessage(error), then) : errorMessage(error), 'error');
}

function sessionEndedMessage() {
  const guest = state.user ? state.user.guest === true : signedOutGuest;
  // A revoked login (#205) has its own line, left by api.js. For a guest only that
  // "another device" line becomes "your visit ended" (#328); any other stated reason stays.
  const stored = takeSignedOutNotice();
  if (guest && (stored === null || stored === REVOKED_NOTICE)) return GUEST_ENDED_NOTICE;
  return stored ?? 'Your session has ended. Please sign in again.';
}

/** Your own name changed (#164): the session says the new name and whether writing is still paused. */
async function refreshOwnSession() {
  try {
    const session = await apiGet('/api/v1/session.php');
    if (!session.user || session.user.id !== state.user?.id) return;
    state.user = session.user;
    elements['current-user'].textContent = session.user.username;
    startUsernameGate(session.user);
  } catch (error) {
    handleApiFailure(error);
  }
}

function forceSignedOut(message) {
  // Already signed out: a late 401 never replaces a weightier line (#205).
  const already = state.user === null && !elements['auth-shell'].classList.contains('hidden');
  stopEventStream();
  stopUsernameGate();
  presence?.stop();
  if (state.user) signedOutGuest = state.user.guest === true;
  state.user = null;
  state.rooms = [];
  state.currentRoom = null;
  state.messages = [];
  state.messageIds = new Set();
  state.oldestMessageId = null;
  clearReplyTo();
  window.chitchatTheme?.setGuest(false);
  try {
    window.sessionStorage.removeItem(GUEST_BANNER_KEY);
  } catch {
    // Nothing to forget.
  }
  elements['guest-banner'].classList.add('hidden');
  elements['chat-shell'].classList.add('hidden');
  elements['chat-shell'].classList.remove('guest-mode');
  elements['auth-shell'].classList.remove('hidden');
  if (!already) showAuthMode('login');
  showAuthNotice(message, { keepWeightier: true });
  apiGet('/api/v1/session.php')
    .then((session) => {
      setCsrfToken(session.csrf_token);
      renderLockdown(session.lockdown);
      renderSeason(session.sign_in_decoration);
      state.guestAccess = session.guest_access === true;
      renderGuestEntry();
    })
    .catch(() => setCsrfToken(''));
}

// Signing up with Google or Twitch: the provider is confirmed, the person
// still chooses a username, and the password field goes away.
function setProviderSignUp(provider) {
  state.providerSignUp = provider;
  elements['register-provider-note'].classList.toggle('hidden', !provider);
  elements['register-password-field'].classList.toggle('hidden', Boolean(provider));
  elements['register-password'].required = !provider;
  elements['register-provider-text'].textContent = provider
    ? `Signing up with ${provider.label}. Choose the username people will see here. You can add a password later on your Account page.`
    : '';
  const parameters = new URLSearchParams(window.location.search);
  if (parameters.has('sign_up')) {
    parameters.delete('sign_up');
    const query = parameters.toString();
    window.history.replaceState(null, '', `${window.location.pathname}${query ? `?${query}` : ''}`);
  }
}

async function cancelProviderSignUp() {
  try {
    await apiPost('/api/v1/oidc/cancel-sign-up.php');
  } catch {
    // The pending sign-up expires on its own anyway.
  }
  setProviderSignUp(null);
  elements['register-password'].focus();
}

// "Continue with Google/Twitch": plain links into the provider's sign-in.
function renderSignInProviders(providers) {
  const container = document.getElementById('sign-in-providers');
  if (!container || !Array.isArray(providers) || providers.length === 0) return;
  container.querySelectorAll('a.provider-button').forEach((link) => link.remove());
  for (const provider of providers) {
    const link = document.createElement('a');
    link.className = 'secondary-button provider-button';
    link.href = `/api/v1/oidc/start.php?provider=${encodeURIComponent(provider.id)}`;
    withProviderIcon(link, provider.id, `Continue with ${provider.label}`);
    container.append(link);
  }
  container.classList.remove('hidden');
}

// A provider sign-in that could not finish comes back with the reason in the address.
function showSignInErrorFromRedirect() {
  const parameters = new URLSearchParams(window.location.search);
  const message = parameters.get('sign_in_error');
  if (!message) return;
  elements['auth-error'].textContent = message;
  parameters.delete('sign_in_error');
  const query = parameters.toString();
  window.history.replaceState(null, '', `${window.location.pathname}${query ? `?${query}` : ''}`);
}

// During a maintenance lockdown both the sign-in card and the chat say so.
function renderLockdown(lockdown) {
  const on = Boolean(lockdown?.enabled);
  for (const notice of [document.getElementById('auth-lockdown'), document.getElementById('chat-lockdown')]) {
    if (!notice) continue;
    notice.classList.toggle('hidden', !on);
    const text = notice.querySelector('[data-lockdown-text]');
    if (text) text.textContent = on ? (lockdown.message ?? '') : '';
  }
}

function handleFatalError(error) {
  // Nothing to show for a request the page aborted on leaving (#270).
  if (isPageLeft(error)) return;
  elements['app-loading'].textContent = errorMessage(error);
  elements['app-loading'].classList.remove('hidden');
  logError(error);
}

function formatPageDateTime(value) {
  return formatDateTime(value, { dateStyle: 'short', timeStyle: 'short' });
}
