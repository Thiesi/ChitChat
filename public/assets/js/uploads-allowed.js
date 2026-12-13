// Uploads can require a trusted account (#496). session.php's uploads_allowed says whether this
// account may upload attachments or a profile picture right now; the server refuses an upload
// it may not make (403 upload_trust_required) whatever the page shows. While it is false, every
// `.uploads-only` control is hidden (app.css) and a file already chosen is let go.
//
// Only an explicit false hides anything: this page always talks to its own server, which sends
// the field. (The app, which may meet an older server, treats a missing field as not allowed.)
import { apiGet } from './api.js';

export function applyUploadsAllowed(session) {
  const blocked = session?.uploads_allowed === false;
  const root = document.documentElement;
  if (root.hasAttribute('data-uploads-blocked') === blocked) return;
  root.toggleAttribute('data-uploads-blocked', blocked);
  if (!blocked) return;
  for (const input of document.querySelectorAll('input[type="file"].uploads-only')) {
    if (input.value === '') continue;
    input.value = '';
    input.dispatchEvent(new Event('change', { bubbles: true }));
  }
}

/** uploads_allowed_changed is a hint: re-read the session and apply its answer. */
export async function refreshUploadsAllowed() {
  applyUploadsAllowed(await apiGet('/api/v1/session.php'));
}
