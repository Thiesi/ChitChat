// Shows the signed-in navigation while the page is still being read, as it was
// on the page before. Every page is its own document, and shell.js only knows
// who is signed in once the session answers: until then the rail and the phone
// bar were missing, so they blinked out and back at every change of page.
// A classic script placed right after the navigation (AppShell.php), so it runs
// before the first paint. What it shows is a memory, for this tab only, of what
// shell.js last showed; the session's answer follows and corrects it, and
// signing out forgets it (api.js). It decides nothing: the server does.
(() => {
  const nav = document.getElementById('app-nav');
  const frame = nav?.closest('.app-frame');
  if (!nav || !frame) return;
  let memory;
  try {
    memory = JSON.parse(window.sessionStorage.getItem('chitchat-shell') ?? 'null');
  } catch {
    return;
  }
  if (memory === null || typeof memory !== 'object') return;

  for (const entry of nav.querySelectorAll('[data-members-only]')) entry.hidden = memory.guest === true;
  // Only the two pages Stewarding ever leads to.
  const steward = nav.querySelector('.app-nav-steward');
  const stewardLink = steward?.querySelector('a');
  if (stewardLink && ['/admin.php', '/moderation.php'].includes(memory.steward)) {
    stewardLink.href = memory.steward;
    steward.hidden = false;
  }
  for (const key of ['direct', 'activity']) {
    const unread = memory[key];
    const badge = nav.querySelector(`[data-badge="${key}"]`);
    const spoken = nav.querySelector(`[data-badge-label="${key}"]`);
    if (!badge || !Number.isInteger(unread) || unread <= 0) continue;
    badge.textContent = unread > 99 ? '99+' : String(unread);
    badge.hidden = false;
    if (spoken) spoken.textContent = `, ${unread} unread`;
  }
  nav.hidden = false;
  frame.classList.add('has-nav');
})();
