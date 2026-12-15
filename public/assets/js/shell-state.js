// What the navigation showed last, kept for this tab: shell-memory.js shows it on
// the next page before the session answers. Whether it is a guest visit, where
// Stewarding leads, and the two unread counts; nothing about who is signed in.
const KEY = 'chitchat-shell';

export function rememberShell(part) {
  try {
    const known = JSON.parse(window.sessionStorage.getItem(KEY) ?? 'null');
    window.sessionStorage.setItem(KEY, JSON.stringify({ ...known, ...part }));
  } catch {
    // Without storage the navigation appears when the session answers, as it always did.
  }
}

export function forgetShell() {
  try {
    window.sessionStorage.removeItem(KEY);
  } catch {
    // Nothing was kept.
  }
}
