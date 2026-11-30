// The sign-in page's description (#429; docs/api/system-settings.md): a few
// plain-text words for people who aren't signed in, with the language they're
// written in. Saving needs a fresh step-up, like the application name.
import { apiGet, apiPost } from './api.js';
import { withPrivilegedStepUp } from './step-up.js';

const BASE = '/api/v1/admin/settings/sign-in-description/';
const LANGUAGES = ['de', 'en'];

const $ = (id) => document.getElementById(id);
let saved = { text: '', lang: 'en' };
let maximum = 1000;
let busy = false;

window.addEventListener('DOMContentLoaded', () => {
  const form = $('description-settings');
  if (!form) return;
  form.addEventListener('input', changed);
  form.addEventListener('change', changed);
  form.addEventListener('submit', (event) => {
    event.preventDefault();
    void save();
  });
  void load();
});

async function load() {
  try {
    const description = (await apiGet(`${BASE}get.php`)).sign_in_description;
    // Not a Super-Administrator, or an older server without the setting: the card stays away.
    if (!description || typeof description !== 'object' || !('text' in description)) return;
    render(description);
    $('description-settings').hidden = false;
  } catch {
    // As above.
  }
}

function render(description) {
  saved = {
    text: typeof description.text === 'string' ? description.text : '',
    lang: LANGUAGES.includes(description.lang) ? description.lang : 'en',
  };
  if (Number.isInteger(description.maximum_length) && description.maximum_length > 0) maximum = description.maximum_length;
  $('description-text').value = saved.text;
  $('description-lang').value = saved.lang;
  sync();
}

function changed() {
  $('description-error').textContent = '';
  $('description-status').textContent = dirty() ? 'Not saved yet.' : '';
  sync();
}

/** The text as the server will store it: line endings as \n, no surrounding whitespace. */
function normalised() {
  return $('description-text').value.replace(/\r\n?/g, '\n').trim();
}

function dirty() {
  return normalised() !== saved.text || $('description-lang').value !== saved.lang;
}

function sync() {
  const textarea = $('description-text');
  textarea.lang = $('description-lang').value;
  // Characters as the server counts them (code points), not UTF-16 units.
  const used = [...normalised()].length;
  $('description-count').textContent = `${used} of ${maximum} characters`;
  textarea.disabled = busy;
  $('description-lang').disabled = busy;
  $('description-save').disabled = busy || !dirty();
}

async function save() {
  if ([...normalised()].length > maximum) {
    $('description-error').textContent = `The description is too long: at most ${maximum} characters.`;
    $('description-text').focus();
    return;
  }
  busy = true;
  sync();
  $('description-error').textContent = '';
  $('description-status').textContent = 'Saving…';
  try {
    const text = normalised();
    const response = await withPrivilegedStepUp(() => apiPost(`${BASE}update.php`, {
      text: text === '' ? null : text,
      lang: $('description-lang').value,
    }));
    busy = false;
    render(response.sign_in_description ?? {});
    $('description-status').textContent = saved.text === ''
      ? 'Saved. The sign-in page shows no description.'
      : 'Saved. The sign-in page shows it from its next load.';
  } catch (error) {
    busy = false;
    // Cancelling the step-up isn't a failure: the text simply wasn't saved.
    const cancelled = error?.code === 'step_up_cancelled';
    $('description-status').textContent = cancelled ? 'Not saved.' : '';
    $('description-error').textContent = cancelled ? '' : (error instanceof Error && error.message ? error.message : 'That didn’t save. Try again.');
    sync();
  }
}
